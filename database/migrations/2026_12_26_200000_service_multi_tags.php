<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A service lists several branches, categories and groups (2026-12-26): the
 * same bus carries group 1 then group 2 of the swimming juniors, the seniors,
 * and the football categories. services.branch_id / category_id / group_id
 * move into link tables and are dropped. A trip keeps its single tags.
 *
 * Runs outside a transaction (as 2026_12_11_100000_create_category_team_table):
 * on SQLite dropping a foreign key rebuilds the services table, and only
 * outside a transaction can foreign keys be switched off for it — inside one,
 * dropping the old table would cascade away the links just copied and trip
 * over the trips and payments that restrict it. Every step checks its own
 * work, so a run that stopped half way finishes on the next run.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** column on services => [link table, related table, foreign key on services] */
    private const LINKS = [
        'branch_id' => ['service_branch', 'branches', 'services_branch_fk'],
        'category_id' => ['service_category', 'categories', 'services_category_fk'],
        'group_id' => ['service_group', 'training_groups', 'services_group_fk'],
    ];

    public function up(): void
    {
        foreach (self::LINKS as $column => [$link, $related]) {
            if (Schema::hasTable($link)) {
                continue;
            }
            Schema::create($link, function (Blueprint $table) use ($link, $column, $related) {
                $table->unsignedBigInteger('service_id');
                $table->unsignedBigInteger($column);
                $table->primary(['service_id', $column], "{$link}_primary");
                $table->index($column, "{$link}_{$column}_index");
                $table->foreign('service_id', "{$link}_service_fk")->references('id')->on('services')->cascadeOnDelete();
                $table->foreign($column, "{$link}_{$column}_fk")->references('id')->on($related)->cascadeOnDelete();
            });
        }

        foreach (self::LINKS as $column => [$link, , $foreignKey]) {
            if (! Schema::hasColumn('services', $column)) {
                continue;
            }
            DB::table($link)->insertOrIgnoreUsing(
                ['service_id', $column],
                DB::table('services')->whereNotNull($column)->select('id', $column)
            );
            if ($this->hasForeignKey($column)) {
                Schema::table('services', fn (Blueprint $t) => $t->dropForeign($this->isSqlite() ? [$column] : $foreignKey));
            }
            Schema::table('services', fn (Blueprint $t) => $t->dropColumn($column));
        }
    }

    public function down(): void
    {
        foreach (self::LINKS as $column => [$link, $related, $foreignKey]) {
            if (! Schema::hasColumn('services', $column)) {
                Schema::table('services', function (Blueprint $t) use ($column, $related, $foreignKey) {
                    $t->unsignedBigInteger($column)->nullable();
                    $t->foreign($column, $foreignKey)->references('id')->on($related)->nullOnDelete();
                });
            }
            if (Schema::hasTable($link)) {
                foreach (DB::table($link)->groupBy('service_id')->selectRaw("service_id, MIN({$column}) as tag")->get() as $row) {
                    DB::table('services')->where('id', $row->service_id)->update([$column => $row->tag]);
                }
            }
        }

        foreach (self::LINKS as [$link]) {
            Schema::dropIfExists($link);
        }
    }

    private function isSqlite(): bool
    {
        return DB::getDriverName() === 'sqlite';
    }

    private function hasForeignKey(string $column): bool
    {
        foreach (Schema::getForeignKeys('services') as $key) {
            if ($key['columns'] === [$column]) {
                return true;
            }
        }

        return false;
    }
};
