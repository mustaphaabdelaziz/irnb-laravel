<?php

namespace App\Services\Coaches;

use App\Enums\CoachPresence;
use App\Enums\CoachRole;
use App\Enums\SessionState;
use App\Models\Coach;
use App\Models\CoachNameLink;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One-time tool for the coach names typed on sessions before coach lines
 * existed: each name (trimmed) is linked to a coach once, which gives every
 * held session with that name and no coach line yet a present line, or it is
 * skipped. The typed text stays on the sessions as history.
 */
final class CoachNameLinker
{
    /** @return list<array{name: string, sessions: int, first: string, last: string, coach: ?string, handled: bool, skipped: bool, linked: int}> */
    public function names(): array
    {
        $links = CoachNameLink::with('coach:id,name')->get()->keyBy('name');

        return $this->heldSessions()
            ->groupBy(fn (object $s) => trim($s->coach))
            ->map(function (Collection $sessions, string $name) use ($links) {
                $link = $links->get($name);

                return [
                    'name' => $name,
                    'sessions' => $sessions->count(),
                    'first' => (string) $sessions->min('date'),
                    'last' => (string) $sessions->max('date'),
                    'coach' => $link?->coach?->name,
                    'handled' => $link !== null,
                    'skipped' => $link !== null && $link->coach_id === null,
                    'linked' => (int) ($link?->sessions_linked ?? 0),
                ];
            })
            ->sort(fn (array $a, array $b) => [$a['handled'], -$a['sessions'], $a['name']] <=> [$b['handled'], -$b['sessions'], $b['name']])
            ->values()->all();
    }

    /** Links (or, with no coach, skips) a typed name. Returns the lines created; an existing line is never doubled. */
    public function link(string $name, ?Coach $coach, ?string $rate, ?User $user): int
    {
        $name = trim($name);

        return DB::transaction(function () use ($name, $coach, $rate, $user) {
            $created = 0;
            $value = null;
            if ($coach !== null) {
                $value = $coach->is_paid ? number_format((float) ($rate ?? 0), 2, '.', '') : '0.00';
                $now = now();
                // A session that already has coach lines (e.g. recorded by hand) is left as it is.
                $ids = $this->heldSessions(withoutLines: true)->filter(fn (object $s) => trim($s->coach) === $name)->pluck('id');
                foreach ($ids->chunk(500) as $chunk) {
                    $created += DB::table('session_coaches')->insertOrIgnore($chunk->map(fn ($id) => [
                        'training_session_id' => (int) $id,
                        'coach_id' => $coach->id,
                        'role' => CoachRole::Head->value,
                        'presence' => CoachPresence::Present->value,
                        'rate' => $value,
                        'recorded_by' => $user?->id,
                        'recorded_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->values()->all());
                }
            }

            // Exact match in PHP: a case-insensitive DB collation must not join two names.
            $link = CoachNameLink::where('name', $name)->get()->first(fn (CoachNameLink $l) => $l->name === $name)
                ?? new CoachNameLink(['name' => $name]);
            $link->coach_id = $coach?->id;
            $link->rate = $value;
            $link->sessions_linked = (int) $link->sessions_linked + $created;
            $link->created_by ??= $user?->id;
            $link->save();

            return $created;
        });
    }

    /** @return Collection<int, object{id: int, coach: string, date: string}> held sessions with a typed coach name (optionally only those with no coach line) */
    private function heldSessions(bool $withoutLines = false): Collection
    {
        return DB::table('training_sessions')
            ->where('state', SessionState::Held->value)
            ->whereNotNull('coach')
            ->when($withoutLines, fn ($query) => $query->whereNotExists(fn ($lines) => $lines->selectRaw('1')
                ->from('session_coaches')->whereColumn('session_coaches.training_session_id', 'training_sessions.id')))
            ->get(['id', 'coach', 'date'])
            ->filter(fn (object $s) => trim((string) $s->coach) !== '')
            ->values();
    }
}
