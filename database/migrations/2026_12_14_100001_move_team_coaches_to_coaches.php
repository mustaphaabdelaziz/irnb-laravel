<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coach fees P1: team coaches come from the coaches list. Each user who is a
 * team coach today gets one coach file (kind "user", volunteer, no price) and
 * every team_coaches row points at it. The new table is built and filled first,
 * and only then replaces the old one (MySQL DDL is not transactional, so the
 * old rows must never be dropped before their copy exists). team_coaches has
 * no child tables. Idempotent: does nothing once coach_id exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->recoverCrashedSwap();

        if (Schema::hasColumn('team_coaches', 'coach_id')) {
            return;
        }

        // Rows whose user is gone (a desktop DB that once ran with FKs off) are skipped.
        $rows = DB::table('team_coaches')
            ->join('users', 'users.id', '=', 'team_coaches.user_id')
            ->orderBy('team_coaches.id')
            ->get(['team_coaches.*']);
        $coachOf = [];
        foreach ($rows->pluck('user_id')->unique() as $userId) {
            $existing = DB::table('coaches')->where('user_id', $userId)->value('id');
            if ($existing !== null) {
                $coachOf[$userId] = (int) $existing;

                continue;
            }
            $user = DB::table('users')->where('id', $userId)->first(['firstname', 'lastname', 'name']);
            $full = trim(trim((string) ($user->firstname ?? '')).' '.trim((string) ($user->lastname ?? '')));
            $coachOf[$userId] = (int) DB::table('coaches')->insertGetId([
                'kind' => 'user',
                'user_id' => $userId,
                'name' => $full !== '' ? $full : (string) ($user->name ?? ''),
                'is_paid' => false,
                'withholding_rate' => 0,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::dropIfExists('team_coaches_new');
        $this->createTable('team_coaches_new', 'coach_id', 'coaches', 'team_coaches_team_season_coach_unique', 'team_coaches_team_fk', 'team_coaches_coach_fk');
        foreach ($rows->chunk(500) as $chunk) {
            DB::table('team_coaches_new')->insert($chunk->map(fn ($row) => [
                'id' => $row->id,
                'team_id' => $row->team_id,
                'season_start_year' => $row->season_start_year,
                'coach_id' => $coachOf[$row->user_id],
                'role' => $row->role,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])->values()->all());
        }
        Schema::drop('team_coaches');
        Schema::rename('team_coaches_new', 'team_coaches');
    }

    /** Back to user accounts: rows whose coach has no login are dropped. */
    public function down(): void
    {
        $this->recoverCrashedSwap();

        if (! Schema::hasColumn('team_coaches', 'coach_id')) {
            return;
        }

        $rows = DB::table('team_coaches')
            ->join('coaches', 'coaches.id', '=', 'team_coaches.coach_id')
            ->whereNotNull('coaches.user_id')
            ->orderBy('team_coaches.id')
            ->get(['team_coaches.*', 'coaches.user_id']);

        Schema::dropIfExists('team_coaches_new');
        $this->createTable('team_coaches_new', 'user_id', 'users', 'team_coaches_team_id_season_start_year_user_id_unique', 'team_coaches_team_id_foreign', 'team_coaches_user_id_foreign');
        foreach ($rows->chunk(500) as $chunk) {
            DB::table('team_coaches_new')->insert($chunk->map(fn ($row) => [
                'id' => $row->id,
                'team_id' => $row->team_id,
                'season_start_year' => $row->season_start_year,
                'user_id' => $row->user_id,
                'role' => $row->role,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])->values()->all());
        }
        Schema::drop('team_coaches');
        Schema::rename('team_coaches_new', 'team_coaches');
    }

    /** A crash between drop and rename leaves only the new table: it is the data, put it back. */
    private function recoverCrashedSwap(): void
    {
        if (! Schema::hasTable('team_coaches') && Schema::hasTable('team_coaches_new')) {
            Schema::rename('team_coaches_new', 'team_coaches');
        }
    }

    /**
     * Foreign key names are unique per database on MySQL and survive a table
     * rename, so each direction gets its own names (the temp table must never
     * reuse the ones the live table holds).
     */
    private function createTable(string $name, string $personColumn, string $personTable, string $uniqueName, string $teamFk, string $personFk): void
    {
        Schema::create($name, function (Blueprint $table) use ($personColumn, $personTable, $uniqueName, $teamFk, $personFk) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedSmallInteger('season_start_year');
            $table->unsignedBigInteger($personColumn);
            $table->string('role', 16);
            $table->timestamps();
            $table->unique(['team_id', 'season_start_year', $personColumn], $uniqueName);
            $table->foreign('team_id', $teamFk)->references('id')->on('teams')->cascadeOnDelete();
            $person = $table->foreign($personColumn, $personFk)->references('id')->on($personTable);
            $personTable === 'coaches' ? $person->restrictOnDelete() : $person->cascadeOnDelete();
        });
    }
};
