<?php

namespace App\Services\Coaches;

use App\Enums\CoachPresence;
use App\Enums\SessionState;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Coach;
use App\Models\SessionCoach;
use App\Models\TrainingGroup;
use App\Models\TrainingSchedule;
use Illuminate\Database\Eloquent\Builder;

/** A coach's weekly slots and session lines, as the coach page shows them. */
final class CoachSessions
{
    /** @return list<array<string, mixed>> lines on sessions dated within [from, to], oldest first */
    public function inRange(Coach $coach, string $from, string $to, bool $money): array
    {
        return $this->lines($coach)
            ->whereHas('trainingSession', fn (Builder $q) => $q->whereBetween('date', [$from, $to]))
            ->get()
            ->sortBy(fn (SessionCoach $l) => $l->trainingSession->date.' '.$l->trainingSession->start_time)
            ->map(fn (SessionCoach $l) => $this->row($l, $money))
            ->values()->all();
    }

    /** @return list<array<string, mixed>> past sessions (before today), not cancelled, with no answer for this coach; newest first */
    public function unanswered(Coach $coach): array
    {
        return $this->lines($coach)
            ->whereNull('presence')
            ->whereHas('trainingSession', fn (Builder $q) => $q->where('date', '<', now()->toDateString())
                ->where('state', '!=', SessionState::Cancelled->value))
            ->get()
            ->sortByDesc(fn (SessionCoach $l) => $l->trainingSession->date.' '.$l->trainingSession->start_time)
            ->take(100)
            ->map(fn (SessionCoach $l) => $this->row($l, false))
            ->values()->all();
    }

    /** @return list<array<string, mixed>> weekly slots still running (no end, or ending today or later) */
    public function slots(Coach $coach, bool $money): array
    {
        return $coach->schedules()->with(['branch', 'category', 'group'])
            ->where(fn (Builder $q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', now()->toDateString()))
            ->orderBy('weekday')->orderBy('start_time')->get()
            ->map(fn (TrainingSchedule $s) => [
                'id' => $s->id,
                'where' => $this->where($s->branch, $s->category, $s->group),
                'weekday' => (int) $s->weekday,
                'time' => "{$s->start_time}–{$s->end_time}",
                'role' => $s->pivot->role,
                ...($money ? ['rate' => $s->pivot->rate === null ? null : number_format((float) $s->pivot->rate, 2, '.', '')] : []),
            ])->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $rows  rows of inRange()
     * @return array{counted: int, absent: int, replacements: int, unanswered: int}
     */
    public static function totals(array $rows): array
    {
        $count = fn (callable $test) => count(array_filter($rows, $test));
        $today = now()->toDateString();

        return [
            'counted' => $count(fn (array $r) => $r['counted']),
            'absent' => $count(fn (array $r) => $r['presence'] === CoachPresence::Absent->value),
            'replacements' => $count(fn (array $r) => $r['replaces'] !== null),
            // Same rule as unanswered(): past sessions only.
            'unanswered' => $count(fn (array $r) => $r['presence'] === null && $r['state'] !== SessionState::Cancelled->value && $r['date'] < $today),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>> rows with price, keyed by line id
     */
    public function byLineIds(array $ids): array
    {
        return SessionCoach::query()->whereIn('id', $ids)
            ->with(['trainingSession.branch', 'trainingSession.category', 'trainingSession.group', 'replaces.coach:id,name'])
            ->get()->mapWithKeys(fn (SessionCoach $l) => [$l->id => $this->row($l, true)])->all();
    }

    private function lines(Coach $coach): Builder
    {
        return SessionCoach::query()->where('coach_id', $coach->id)
            ->with(['trainingSession.branch', 'trainingSession.category', 'trainingSession.group', 'replaces.coach:id,name']);
    }

    /** @return array<string, mixed> */
    private function row(SessionCoach $line, bool $money): array
    {
        $session = $line->trainingSession;

        return [
            'line_id' => $line->id,
            'session_id' => $session->id,
            'date' => $session->date,
            'time' => "{$session->start_time}–{$session->end_time}",
            'where' => $this->where($session->branch, $session->category, $session->group),
            'kind' => $session->kind->value,
            'state' => $session->state->value,
            'role' => $line->role->value,
            'presence' => $line->presence?->value,
            'replaces' => $line->replaces?->coach?->name,
            // Counts for pay: present on a held session.
            'counted' => $line->presence === CoachPresence::Present && $session->state === SessionState::Held,
            ...($money ? ['rate' => $line->rate] : []),
        ];
    }

    private function where(?Branch $branch, ?Category $category, ?TrainingGroup $group): string
    {
        return implode(' · ', array_filter([$branch?->localized_name, $category?->localized_name, $group?->name]));
    }
}
