<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A team takes several categories (Minimes play with Cadets): teams.category_id
 * moves into the category_team link table and is dropped.
 *
 * Runs outside a transaction: on SQLite dropping the foreign key rebuilds the
 * teams table, and only outside a transaction can foreign keys be switched off
 * for it — inside one, dropping the old table would cascade away rosters,
 * coaches, competitions and games. Every step checks its own work, so a run
 * that stopped half way finishes on the next run.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasTable('category_team')) {
            Schema::create('category_team', function (Blueprint $table) {
                $table->foreignId('team_id')->constrained()->cascadeOnDelete();
                $table->foreignId('category_id')->constrained()->restrictOnDelete();
                $table->primary(['team_id', 'category_id']);
                $table->index('category_id');
            });
        }

        if (! Schema::hasColumn('teams', 'category_id')) {
            return;
        }

        DB::table('category_team')->insertOrIgnoreUsing(
            ['team_id', 'category_id'],
            DB::table('teams')->whereNotNull('category_id')->select('id', 'category_id')
        );

        if ($this->hasForeignKey()) {
            Schema::table('teams', fn (Blueprint $t) => $t->dropForeign(['category_id']));
        }
        Schema::table('teams', fn (Blueprint $t) => $t->dropColumn('category_id'));
    }

    public function down(): void
    {
        if (! Schema::hasColumn('teams', 'category_id')) {
            Schema::table('teams', fn (Blueprint $t) => $t->foreignId('category_id')->nullable()->after('branch_id'));
        }
        if (Schema::hasTable('category_team')) {
            foreach (DB::table('category_team')->groupBy('team_id')->selectRaw('team_id, MIN(category_id) as category_id')->get() as $row) {
                DB::table('teams')->where('id', $row->team_id)->update(['category_id' => $row->category_id]);
            }
        }
        Schema::dropIfExists('category_team');
    }

    private function hasForeignKey(): bool
    {
        foreach (Schema::getForeignKeys('teams') as $key) {
            if ($key['columns'] === ['category_id']) {
                return true;
            }
        }

        return false;
    }
};
