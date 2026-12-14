<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coach fees P1: team coaches come from the coaches list. Each user who is a
 * team coach today gets one coach file (kind "user", volunteer, no price) and
 * every team_coaches row points at it. team_coaches has no child tables, so
 * it is rebuilt (SQLite) safely. Idempotent: does nothing once coach_id exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('team_coaches', 'coach_id')) {
            return;
        }

        $rows = DB::table('team_coaches')->orderBy('id')->get();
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

        Schema::drop('team_coaches');
        $this->createTable('coach_id', 'coaches', 'team_coaches_team_season_coach_unique');
        foreach ($rows->chunk(500) as $chunk) {
            DB::table('team_coaches')->insert($chunk->map(fn ($row) => [
                'id' => $row->id,
                'team_id' => $row->team_id,
                'season_start_year' => $row->season_start_year,
                'coach_id' => $coachOf[$row->user_id],
                'role' => $row->role,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])->values()->all());
        }
    }

    /** Back to user accounts: rows whose coach has no login are dropped. */
    public function down(): void
    {
        if (! Schema::hasColumn('team_coaches', 'coach_id')) {
            return;
        }

        $rows = DB::table('team_coaches')
            ->join('coaches', 'coaches.id', '=', 'team_coaches.coach_id')
            ->whereNotNull('coaches.user_id')
            ->orderBy('team_coaches.id')
            ->get(['team_coaches.*', 'coaches.user_id']);

        Schema::drop('team_coaches');
        $this->createTable('user_id', 'users', 'team_coaches_team_id_season_start_year_user_id_unique');
        foreach ($rows->chunk(500) as $chunk) {
            DB::table('team_coaches')->insert($chunk->map(fn ($row) => [
                'id' => $row->id,
                'team_id' => $row->team_id,
                'season_start_year' => $row->season_start_year,
                'user_id' => $row->user_id,
                'role' => $row->role,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])->values()->all());
        }
    }

    private function createTable(string $personColumn, string $personTable, string $uniqueName): void
    {
        Schema::create('team_coaches', function (Blueprint $table) use ($personColumn, $personTable, $uniqueName) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('season_start_year');
            $person = $table->foreignId($personColumn)->constrained($personTable);
            $personTable === 'coaches' ? $person->restrictOnDelete() : $person->cascadeOnDelete();
            $table->string('role', 16);
            $table->timestamps();
            $table->unique(['team_id', 'season_start_year', $personColumn], $uniqueName);
        });
    }
};
