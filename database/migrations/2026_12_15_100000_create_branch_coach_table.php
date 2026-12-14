<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The branches (sports) a coach coaches, picked on the coach form. Filled once
 * from what the club already recorded: the branches of the coach's weekly
 * slots, session lines and teams. Slots and sessions of the whole club
 * (branch_id null) give no branch. Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('branch_coach')) {
            Schema::create('branch_coach', function (Blueprint $table) {
                $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
                $table->foreignId('coach_id')->constrained()->cascadeOnDelete();
                $table->primary(['branch_id', 'coach_id']);
                $table->index('coach_id');
            });
        }

        $this->fill();
    }

    /** Adds every (branch, coach) pair the slots, session lines and teams show. */
    public function fill(): void
    {
        $pairs = DB::table('schedule_coaches')
            ->join('training_schedules', 'training_schedules.id', '=', 'schedule_coaches.training_schedule_id')
            ->whereNotNull('training_schedules.branch_id')
            ->select('training_schedules.branch_id', 'schedule_coaches.coach_id')
            ->union(DB::table('session_coaches')
                ->join('training_sessions', 'training_sessions.id', '=', 'session_coaches.training_session_id')
                ->whereNotNull('training_sessions.branch_id')
                ->select('training_sessions.branch_id', 'session_coaches.coach_id'))
            ->union(DB::table('team_coaches')
                ->join('teams', 'teams.id', '=', 'team_coaches.team_id')
                ->whereNotNull('teams.branch_id')
                ->select('teams.branch_id', 'team_coaches.coach_id'))
            ->get();

        foreach ($pairs->chunk(500) as $chunk) {
            DB::table('branch_coach')->insertOrIgnore($chunk->map(fn ($p) => [
                'branch_id' => (int) $p->branch_id,
                'coach_id' => (int) $p->coach_id,
            ])->values()->all());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_coach');
    }
};
