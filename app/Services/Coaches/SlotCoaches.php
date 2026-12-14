<?php

namespace App\Services\Coaches;

use App\Enums\SessionState;
use App\Models\Coach;
use App\Models\SessionCoach;
use App\Models\TrainingSchedule;
use App\Models\TrainingSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The coaches of a weekly slot and how they reach its sessions: a new session
 * copies them (SessionGenerator), and a change reaches the slot's future
 * planned sessions whose lines nobody answered. Past and answered sessions
 * keep their lines.
 */
final class SlotCoaches
{
    /**
     * Saves a slot's coaches. Without Finance edit ($editsMoney false) the sent
     * prices are ignored: a coach already on the slot keeps its price, a new
     * one gets none (= the coach's own price).
     *
     * @param  list<array{coach_id: int|string, role: string, rate?: mixed}>  $rows
     */
    public function save(TrainingSchedule $schedule, array $rows, bool $editsMoney): void
    {
        $current = $schedule->coaches()->get()->mapWithKeys(fn (Coach $c) => [$c->id => $c->pivot->rate]);
        $sync = [];
        foreach ($rows as $row) {
            $coachId = (int) $row['coach_id'];
            $sent = $row['rate'] ?? null;
            $sync[$coachId] = [
                'role' => $row['role'],
                'rate' => $editsMoney ? ($sent === null || $sent === '' ? null : $sent) : ($current[$coachId] ?? null),
            ];
        }

        DB::transaction(function () use ($schedule, $sync) {
            $schedule->coaches()->sync($sync);
            $this->propagate($schedule);
        });
    }

    /** The slot's future planned sessions (today included) whose lines nobody answered take its coaches again. */
    public function propagate(TrainingSchedule $schedule): void
    {
        $sessionIds = TrainingSession::where('schedule_id', $schedule->id)
            ->where('state', SessionState::Planned->value)
            ->where('date', '>=', now()->toDateString())
            ->whereDoesntHave('coachLines', fn (Builder $lines) => $lines->whereNotNull('presence'))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        foreach (array_chunk($sessionIds, 500) as $chunk) {
            SessionCoach::whereIn('training_session_id', $chunk)->delete();
        }
        $this->copy($sessionIds);
    }

    /**
     * Gives each session an unanswered line per active coach of its slot. A
     * line already there stays as it is (unique session + coach).
     *
     * @param  list<int>  $sessionIds
     */
    public function copy(array $sessionIds): void
    {
        $now = now()->toDateTimeString();
        foreach (array_chunk($sessionIds, 500) as $chunk) {
            DB::table('session_coaches')->insertOrIgnoreUsing(
                ['training_session_id', 'coach_id', 'role', 'created_at', 'updated_at'],
                DB::table('training_sessions as s')
                    ->join('schedule_coaches as sc', 'sc.training_schedule_id', '=', 's.schedule_id')
                    ->join('coaches as c', 'c.id', '=', 'sc.coach_id')
                    ->where('c.is_active', true)
                    ->whereIn('s.id', $chunk)
                    ->select(['s.id', 'sc.coach_id', 'sc.role'])
                    ->selectRaw('? as created_at, ? as updated_at', [$now, $now]),
            );
        }
    }
}
