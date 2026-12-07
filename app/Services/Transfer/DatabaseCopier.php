<?php

namespace App\Services\Transfer;

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Copies every row of one database into another that has the same migrations,
 * whatever the two drivers are (desktop SQLite → web MySQL for an import, web
 * MySQL → a fresh SQLite file for a backup the desktop can restore).
 *
 * The target's schema always comes from the migrations, never from the source's
 * DDL, so MySQL gets the column types, indexes and foreign keys of a fresh install.
 *
 * The whole copy is ONE transaction on the target: a row MySQL refuses (text too
 * long for its column, a duplicate under the case-insensitive collation) rolls
 * everything back and the error names the table, row and column. Nothing is ever
 * dropped silently: rows are copied as they are, and the counts are compared table
 * by table before committing.
 */
class DatabaseCopier
{
    private const CHUNK = 500;

    /** Tables that belong to the schema, not to the data. */
    private const SKIP = ['migrations'];

    public function __construct(private Migrator $migrator) {}

    /** Runs every migration file on the connection (creates the repository first when needed). */
    public function migrate(string $connection): void
    {
        $this->migrator->usingConnection($connection, function () {
            if (! $this->migrator->repositoryExists()) {
                $this->migrator->getRepository()->createRepository();
            }

            $this->migrator->run($this->migrationPaths());
        });
    }

    /** Drops every table on the connection, then migrates it: a fresh install. */
    public function fresh(string $connection): void
    {
        DB::connection($connection)->getSchemaBuilder()->dropAllTables();
        DB::purge($connection);

        $this->migrate($connection);
    }

    /**
     * Migrations the source has run that this code does not know: the source comes
     * from a NEWER app version, and its data would not fit this schema.
     *
     * @return list<string>
     */
    public function unknownMigrations(string $connection): array
    {
        $ran = DB::connection($connection)->table('migrations')->pluck('migration')->all();
        $known = array_keys($this->migrator->getMigrationFiles($this->migrationPaths()));

        return array_values(array_diff($ran, $known));
    }

    /**
     * True when the database holds a club's data: users or players. Migrations seed
     * defaults (roles, settings…) into other tables, so an install that was only
     * migrated — or an import that failed and rolled back — still counts as empty.
     */
    public function hasData(string $connection): bool
    {
        $db = DB::connection($connection);

        foreach (['users', 'players'] as $table) {
            if ($db->getSchemaBuilder()->hasTable($table) && $db->table($table)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Problems found by reading the SOURCE only, before anything is written.
     *
     * 'errors' would make the copy fail (a duplicate under MySQL's case-insensitive
     * unique index). 'warnings' are copied as they are (rows that point at a missing
     * parent: SQLite never checked them, and dropping them would lose data).
     *
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public function preflight(string $from, string $to): array
    {
        $source = DB::connection($from);
        $errors = [];
        $warnings = [];

        if ($source->getDriverName() === 'sqlite') {
            $orphans = [];
            foreach ($source->select('PRAGMA foreign_key_check') as $row) {
                $key = "{$row->table} → {$row->parent}";
                $orphans[$key] = ($orphans[$key] ?? 0) + 1;
            }
            foreach ($orphans as $key => $count) {
                $warnings[] = "{$count} row(s) in {$key} point at a missing record (kept as they are).";
            }
        }

        if (in_array(DB::connection($to)->getDriverName(), ['mysql', 'mariadb'], true)) {
            $errors = $this->collationCollisions($from);
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Values a case- and accent-insensitive unique index (MySQL's utf8mb4_unicode_ci)
     * would refuse as duplicates, though the source's unique index allowed them.
     *
     * @return list<string>
     */
    public function collationCollisions(string $from): array
    {
        $source = DB::connection($from);
        $messages = [];

        foreach ($this->tables($source) as $table) {
            foreach ($source->getSchemaBuilder()->getIndexes($table) as $index) {
                if (! $index['unique'] || $index['primary']) {
                    continue;
                }
                array_push($messages, ...$this->caseInsensitiveDuplicates($source, $table, $index['columns']));
            }
        }

        return $messages;
    }

    /**
     * Replaces every data table of $to with the rows of $from, in one transaction.
     *
     * @return array<string, int> table => rows copied
     */
    public function copy(string $from, string $to): array
    {
        $source = DB::connection($from);
        $target = DB::connection($to);

        $sourceTables = $this->tables($source);
        $counts = [];

        $target->getSchemaBuilder()->disableForeignKeyConstraints();

        try {
            $target->transaction(function () use ($source, $target, $sourceTables, &$counts) {
                foreach ($this->tables($target) as $table) {
                    // Migrations seed some defaults; the source's rows replace them.
                    $target->table($table)->delete();

                    if (! in_array($table, $sourceTables, true)) {
                        $counts[$table] = 0;

                        continue;
                    }

                    $counts[$table] = $this->copyTable($source, $target, $table);
                }

                foreach ($counts as $table => $copied) {
                    $expected = in_array($table, $sourceTables, true) ? $source->table($table)->count() : 0;
                    $actual = $target->table($table)->count();

                    if ($expected !== $actual || $copied !== $actual) {
                        throw new TransferException(
                            "Table {$table}: {$expected} row(s) in the source but {$actual} after the copy (rolled back)."
                        );
                    }
                }
            });
        } finally {
            $target->getSchemaBuilder()->enableForeignKeyConstraints();
        }

        $this->resetSequences($target, array_keys($counts));

        return $counts;
    }

    /** @return list<string> data tables of the connection, sorted */
    public function tables(Connection $connection): array
    {
        $names = array_map(
            fn (array $table) => $table['name'],
            $connection->getSchemaBuilder()->getTables($connection->getSchemaBuilder()->getCurrentSchemaName()),
        );

        $names = array_values(array_filter(
            $names,
            fn (string $name) => ! in_array($name, self::SKIP, true) && ! str_starts_with($name, 'sqlite_'),
        ));
        sort($names);

        return $names;
    }

    private function copyTable(Connection $source, Connection $target, string $table): int
    {
        $targetColumns = [];
        foreach ($target->getSchemaBuilder()->getColumns($table) as $column) {
            $targetColumns[$column['name']] = $column;
        }

        $sourceColumns = array_column($source->getSchemaBuilder()->getColumns($table), 'name');

        // Generated columns are computed by the target itself, and refuse a value.
        $storable = array_keys(array_filter($targetColumns, fn (array $column) => empty($column['generation'])));
        $columns = array_values(array_intersect($sourceColumns, $storable));

        if ($columns === []) {
            return 0;
        }

        $copied = 0;
        $offset = 0;

        do {
            $query = $source->table($table)->select($columns)->offset($offset)->limit(self::CHUNK);
            foreach ($this->orderColumns($source, $table, $columns) as $column) {
                $query->orderBy($column);
            }
            $rows = $query->get();

            if ($rows->isEmpty()) {
                break;
            }

            $batch = [];
            foreach ($rows as $row) {
                $values = [];
                foreach ($columns as $column) {
                    $values[$column] = $this->convert($row->{$column}, $targetColumns[$column], $table, $column);
                }
                $batch[] = $values;
            }

            $this->insert($target, $table, $batch);

            $copied += count($batch);
            $offset += self::CHUNK;
        } while ($rows->count() === self::CHUNK);

        return $copied;
    }

    /**
     * Inserts a batch; when the target refuses it, finds the exact row and says why.
     *
     * @param  list<array<string, mixed>>  $batch
     */
    private function insert(Connection $target, string $table, array $batch): void
    {
        try {
            // A savepoint of its own: on PostgreSQL a refused statement poisons the
            // whole transaction otherwise.
            $target->transaction(fn () => $target->table($table)->insert($batch));

            return;
        } catch (QueryException $batchError) {
            // Pin the refused row down, one row at a time, inside a savepoint each.
        }

        foreach ($batch as $row) {
            try {
                $target->transaction(fn () => $target->table($table)->insert($row));
            } catch (QueryException $e) {
                $id = $row['id'] ?? json_encode(array_slice($row, 0, 3, true), JSON_UNESCAPED_UNICODE);

                throw new TransferException(
                    "Table {$table}, row {$id}: the database refused it — ".$this->reason($e),
                    0,
                    $e,
                );
            }
        }

        // Every row went in alone, so the batch failed for a reason of its own (a
        // placeholder limit, say). The rows are in: carry on.
    }

    private function reason(QueryException $e): string
    {
        $info = $e->errorInfo[2] ?? $e->getPrevious()?->getMessage() ?? $e->getMessage();

        return rtrim((string) $info, '.').'.';
    }

    /** Values SQLite accepts but a strict database does not, made storable without changing what they mean. */
    private function convert(mixed $value, array $column, string $table, string $name): mixed
    {
        if ($value === null) {
            return null;
        }

        $type = strtolower((string) $column['type_name']);

        if (in_array($type, ['date', 'datetime', 'timestamp', 'time'], true) && is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '') {
                return $column['nullable'] ? null : $value;
            }

            $canonical = match ($type) {
                'date' => '/^\d{4}-\d{2}-\d{2}$/',
                'time' => '/^\d{2}:\d{2}(:\d{2})?$/',
                default => '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/',
            };

            if (preg_match($canonical, $trimmed)) {
                return $trimmed;
            }

            try {
                $parsed = Carbon::parse($trimmed);
            } catch (Throwable) {
                return $value; // the target says no, and copy() reports the row
            }

            // An offset or Z suffix means the moment was stored in that zone; the app
            // stores local wall-clock time.
            if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $trimmed)) {
                $parsed = $parsed->setTimezone(config('app.timezone'));
            }

            return match ($type) {
                'date' => $parsed->format('Y-m-d'),
                'time' => $parsed->format('H:i:s'),
                default => $parsed->format('Y-m-d H:i:s'),
            };
        }

        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        return $value;
    }

    /** @return list<string> a stable order to page through the table */
    private function orderColumns(Connection $connection, string $table, array $columns): array
    {
        foreach ($connection->getSchemaBuilder()->getIndexes($table) as $index) {
            if ($index['primary']) {
                return $index['columns'];
            }
        }

        return in_array('id', $columns, true) ? ['id'] : $columns;
    }

    /**
     * Groups of values a case- and accent-insensitive unique index would treat as one.
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    private function caseInsensitiveDuplicates(Connection $source, string $table, array $columns): array
    {
        $groups = [];

        foreach ($source->table($table)->select($columns)->cursor() as $row) {
            $parts = [];
            foreach ($columns as $column) {
                $value = $row->{$column};
                if ($value === null) {
                    continue 2; // NULLs never collide in a unique index
                }
                $parts[] = is_string($value) ? $this->collationKey($value) : (string) $value;
            }

            $key = implode("\u{1F}", $parts);
            $original = implode(' / ', array_map(fn ($c) => (string) $row->{$c}, $columns));
            $groups[$key][$original] = true;
        }

        $messages = [];
        foreach ($groups as $originals) {
            if (count($originals) > 1) {
                $messages[] = "Table {$table} (".implode(', ', $columns).'): «'.implode('» and «', array_keys($originals))
                    .'» count as the same value on MySQL. Rename one of them in the desktop app, make a new backup, and import again.';
            }
        }

        return $messages;
    }

    /** Close to utf8mb4_unicode_ci: case, accents and trailing spaces do not count. */
    private function collationKey(string $value): string
    {
        $value = rtrim($value, ' ');

        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($value, \Normalizer::FORM_D);
            if ($decomposed !== false) {
                $value = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $value;
            }
        }

        return mb_strtolower($value);
    }

    /** PostgreSQL sequences do not follow explicit ids (MySQL's AUTO_INCREMENT and SQLite's rowid do). */
    private function resetSequences(Connection $target, array $tables): void
    {
        if ($target->getDriverName() !== 'pgsql') {
            return;
        }

        foreach ($tables as $table) {
            if (! $target->getSchemaBuilder()->hasColumn($table, 'id')) {
                continue;
            }
            $target->statement(
                "SELECT setval(pg_get_serial_sequence(?, 'id'), COALESCE((SELECT MAX(id) FROM \"{$table}\"), 0) + 1, false)",
                [$table],
            );
        }
    }

    /** @return list<string> */
    private function migrationPaths(): array
    {
        return array_merge([database_path('migrations')], $this->migrator->paths());
    }
}
