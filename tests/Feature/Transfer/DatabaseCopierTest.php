<?php

namespace Tests\Feature\Transfer;

use App\Services\Transfer\DatabaseCopier;
use App\Services\Transfer\TransferException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The copier on hand-built SQLite schemas: fast, and it can be made to refuse rows.
 * The real schema (all migrations, desktop data → MariaDB) is covered by BackupImportTest
 * and by the MariaDB dry run.
 */
class DatabaseCopierTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'copier-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir);

        foreach (['src', 'dst'] as $name) {
            touch($this->dir.DIRECTORY_SEPARATOR.$name.'.sqlite');
            config(["database.connections.{$name}" => [
                'driver' => 'sqlite',
                'database' => $this->dir.DIRECTORY_SEPARATOR.$name.'.sqlite',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]]);
        }
    }

    protected function tearDown(): void
    {
        DB::purge('src');
        DB::purge('dst');
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    private function things(string $connection, bool $strictName = false): void
    {
        DB::connection($connection)->getSchemaBuilder()->create('things', function (Blueprint $table) use ($strictName) {
            $table->id();
            $strictName ? $table->string('name') : $table->string('name')->nullable();
            $table->date('day')->nullable();
            $table->dateTime('seen_at')->nullable();
            $table->string('name_upper')->nullable()->virtualAs('upper(name)');
        });
    }

    private function copier(): DatabaseCopier
    {
        return app(DatabaseCopier::class);
    }

    #[Test]
    public function it_copies_every_row_keeps_ids_and_replaces_what_the_target_had(): void
    {
        $this->things('src');
        $this->things('dst');
        DB::connection('src')->table('things')->insert([['id' => 3, 'name' => 'a'], ['id' => 9, 'name' => 'b']]);
        DB::connection('dst')->table('things')->insert(['id' => 1, 'name' => 'seeded default']);

        $counts = $this->copier()->copy('src', 'dst');

        $this->assertSame(['things' => 2], $counts);
        $this->assertSame([3, 9], DB::connection('dst')->table('things')->orderBy('id')->pluck('id')->all());
        // The generated column is computed by the target, never copied.
        $this->assertSame('B', DB::connection('dst')->table('things')->where('id', 9)->value('name_upper'));
    }

    #[Test]
    public function it_pages_through_tables_bigger_than_one_chunk(): void
    {
        $this->things('src');
        $this->things('dst');
        DB::connection('src')->table('things')->insert(
            array_map(fn ($i) => ['id' => $i, 'name' => "n{$i}"], range(1, 1203))
        );

        $this->assertSame(['things' => 1203], $this->copier()->copy('src', 'dst'));
        $this->assertSame(1203, DB::connection('dst')->table('things')->distinct()->count('id'));
    }

    #[Test]
    public function dates_sqlite_accepted_become_values_a_strict_database_stores(): void
    {
        $this->things('src');
        $this->things('dst');
        DB::connection('src')->table('things')->insert([
            ['id' => 1, 'name' => 'x', 'day' => '2026-03-04 00:00:00', 'seen_at' => '2026-03-04T10:20:30.000000Z'],
            ['id' => 2, 'name' => 'y', 'day' => '', 'seen_at' => '2026-03-04 10:20:30'],
        ]);

        config(['app.timezone' => 'Africa/Algiers']);
        $this->copier()->copy('src', 'dst');

        $rows = DB::connection('dst')->table('things')->orderBy('id')->get();
        $this->assertSame('2026-03-04', $rows[0]->day);
        $this->assertSame('2026-03-04 11:20:30', $rows[0]->seen_at); // Z → club time (UTC+1)
        $this->assertNull($rows[1]->day);
        $this->assertSame('2026-03-04 10:20:30', $rows[1]->seen_at);
    }

    #[Test]
    public function a_refused_row_rolls_everything_back_and_names_the_row(): void
    {
        $this->things('src');
        $this->things('dst', strictName: true);
        DB::connection('src')->table('things')->insert([['id' => 1, 'name' => 'ok'], ['id' => 2, 'name' => null]]);
        DB::connection('dst')->table('things')->insert(['id' => 50, 'name' => 'kept']);

        try {
            $this->copier()->copy('src', 'dst');
            $this->fail('The copy should have stopped.');
        } catch (TransferException $e) {
            $this->assertStringContainsString('Table things, row 2', $e->getMessage());
        }

        $this->assertSame(['kept'], DB::connection('dst')->table('things')->pluck('name')->all());
    }

    #[Test]
    public function names_that_differ_only_by_case_or_accents_are_reported_before_copying(): void
    {
        DB::connection('src')->getSchemaBuilder()->create('people', function (Blueprint $table) {
            $table->id();
            $table->string('username')->unique();
        });
        DB::connection('src')->table('people')->insert([
            ['username' => 'Admin'], ['username' => 'admin '], ['username' => 'Hélène'], ['username' => 'helene'], ['username' => 'other'],
        ]);

        $messages = $this->copier()->collationCollisions('src');

        $this->assertCount(2, $messages);
        $this->assertStringContainsString('«Admin» and «admin »', $messages[0]);
        $this->assertStringContainsString('«Hélène» and «helene»', $messages[1]);
    }

    #[Test]
    public function rows_pointing_at_a_missing_parent_are_a_warning_and_still_copied(): void
    {
        foreach (['src', 'dst'] as $connection) {
            $schema = DB::connection($connection)->getSchemaBuilder();
            $schema->create('teams', fn (Blueprint $t) => $t->id());
            $schema->create('members', function (Blueprint $t) {
                $t->id();
                $t->foreignId('team_id')->constrained();
            });
        }
        DB::connection('src')->statement('PRAGMA foreign_keys = OFF');
        DB::connection('src')->table('members')->insert(['id' => 1, 'team_id' => 77]);

        $check = $this->copier()->preflight('src', 'dst');

        $this->assertSame([], $check['errors']);
        $this->assertStringContainsString('1 row(s) in members → teams', $check['warnings'][0]);
        $this->assertSame(['members' => 1, 'teams' => 0], $this->copier()->copy('src', 'dst'));
    }

    #[Test]
    public function an_install_with_only_migration_defaults_counts_as_empty(): void
    {
        DB::connection('dst')->getSchemaBuilder()->create('users', fn (Blueprint $t) => $t->id());
        DB::connection('dst')->getSchemaBuilder()->create('roles', fn (Blueprint $t) => $t->id());
        DB::connection('dst')->table('roles')->insert(['id' => 1]);

        $this->assertFalse($this->copier()->hasData('dst'));

        DB::connection('dst')->table('users')->insert(['id' => 1]);
        $this->assertTrue($this->copier()->hasData('dst'));
    }
}
