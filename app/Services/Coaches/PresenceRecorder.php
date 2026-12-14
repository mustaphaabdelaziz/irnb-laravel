<?php

namespace App\Services\Coaches;

use App\Enums\CoachPresence;
use App\Enums\SessionState;
use App\Models\Coach;
use App\Models\SessionCoach;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves a session's full set of coach lines from the session page; lines
 * left out are removed. Presence is answered on the session day or after,
 * never on a cancelled session, and a coach present on a planned session
 * makes it held. A line's price is frozen when it becomes present
 * (CoachRates); after that it changes only by hand with Finance edit. A
 * volunteer's price is always 0.
 *
 * Touching a paid line asks for a confirmation, but only of a user who sees
 * money (Finance → view): anyone else is refused with a neutral message that
 * does not say the line is paid (money gate, D3).
 */
final class PresenceRecorder
{
    public function __construct(private readonly CoachRates $rates, private readonly CoachLedger $ledgers) {}

    /** @param list<array{coach_id: int|string, role: string, presence?: ?string, replaces_coach_id?: int|string|null, rate?: mixed}> $lines */
    public function save(TrainingSession $session, array $lines, ?User $user, bool $editsMoney, bool $confirmPaid = false, bool $seesMoney = true): void
    {
        $byCoach = collect($lines)->keyBy(fn (array $line) => (int) $line['coach_id']);
        $existing = $session->coachLines()->with('coach:id,name')->get()->keyBy('coach_id');
        $this->validate($session, $byCoach, $existing);
        $paidChanged = $this->changesPaidLine($existing, $byCoach, $editsMoney);
        if ($paidChanged && ! $seesMoney) {
            throw ValidationException::withMessages(['lines' => 'att.error.coach_lines_finance_only']);
        }
        if ($paidChanged && ! $confirmPaid) {
            throw ValidationException::withMessages(['lines' => 'att.error.coach_paid_confirm']);
        }
        $coaches = Coach::whereIn('id', $byCoach->keys())->get()->keyBy('id');

        DB::transaction(function () use ($session, $byCoach, $existing, $coaches, $user, $editsMoney, $paidChanged) {
            $changes = [];
            // Not Eloquent's except(): it drops models by primary key (line id), not by coach id.
            $removed = $existing->reject(fn (SessionCoach $line) => $byCoach->has($line->coach_id));
            foreach ($removed as $line) {
                $changes[] = ['coach' => $line->coach?->name, 'from' => $line->presence?->value, 'to' => 'removed', 'rate_from' => $line->rate, 'rate_to' => null];
            }
            SessionCoach::whereIn('id', $removed->pluck('id'))->delete();

            $saved = [];
            // A replacement points at the line it replaces: those are saved first.
            foreach ($byCoach->sortBy(fn (array $l) => empty($l['replaces_coach_id']) ? 0 : 1) as $coachId => $input) {
                $coach = $coaches[$coachId];
                $line = $existing->get($coachId) ?? new SessionCoach(['training_session_id' => $session->id, 'coach_id' => $coachId]);
                $wasNew = ! $line->exists;
                $oldPresence = $line->presence?->value;
                $oldRate = $line->rate;
                $presence = $input['presence'] ?? null;

                $line->role = $input['role'];
                $line->replaces_id = empty($input['replaces_coach_id']) ? null : $saved[(int) $input['replaces_coach_id']]->id;
                $line->presence = $presence;
                $line->rate = $this->rate($session, $coach, $line, $input, $oldPresence, $editsMoney);
                if ($oldPresence !== $presence) {
                    $line->recorded_by = $user?->id;
                    $line->recorded_at = now();
                }
                $line->save();
                $saved[$coachId] = $line;

                if ($wasNew || $oldPresence !== $presence || (string) $oldRate !== (string) $line->rate) {
                    $changes[] = ['coach' => $coach->name, 'from' => $wasNew ? 'added' : $oldPresence, 'to' => $presence, 'rate_from' => $oldRate, 'rate_to' => $line->rate];
                }
            }

            $anyPresent = $byCoach->contains(fn (array $l) => ($l['presence'] ?? null) === CoachPresence::Present->value);
            if ($anyPresent && $session->state === SessionState::Planned) {
                $session->update(['state' => SessionState::Held]);
            }
            if ($changes !== []) {
                ActivityRecorder::record($user, ActivityAction::COACH_PRESENCE_SAVED, $session, ['changes' => $changes] + ($paidChanged ? ['paid_changed' => true] : []));
            }
        });
    }

    /**
     * Would this save remove a paid / partly paid line, take it off present, or reprice it?
     *
     * @param  Collection<int, SessionCoach>  $existing
     * @param  Collection<int, array<string, mixed>>  $byCoach
     */
    private function changesPaidLine(Collection $existing, Collection $byCoach, bool $editsMoney): bool
    {
        $touched = $existing->filter(function (SessionCoach $line) use ($byCoach, $editsMoney) {
            if ($line->presence !== CoachPresence::Present || (float) $line->rate <= 0) {
                return false;
            }
            $input = $byCoach->get($line->coach_id);
            if ($input === null || ($input['presence'] ?? null) !== CoachPresence::Present->value) {
                return true;
            }
            $sent = $input['rate'] ?? null;

            return $editsMoney && $sent !== null && $sent !== '' && number_format((float) $sent, 2, '.', '') !== (string) $line->rate;
        });
        if ($touched->isEmpty()) {
            return false;
        }

        return Coach::whereIn('id', $touched->pluck('coach_id'))->where('is_paid', true)->get()
            ->contains(function (Coach $coach) use ($touched) {
                $statuses = $this->ledgers->build($coach)['statuses'];

                return $touched->where('coach_id', $coach->id)
                    ->contains(fn (SessionCoach $line) => in_array($statuses['s'.$line->id] ?? null, [CoachLedger::PAID, CoachLedger::PARTIAL], true));
            });
    }

    private function rate(TrainingSession $session, Coach $coach, SessionCoach $line, array $input, ?string $oldPresence, bool $editsMoney): ?string
    {
        if ($line->presence !== CoachPresence::Present) {
            return null;
        }
        if (! $coach->is_paid) {
            return '0.00';
        }
        $sent = $input['rate'] ?? null;
        if ($editsMoney && $sent !== null && $sent !== '') {
            return number_format((float) $sent, 2, '.', '');
        }
        if ($oldPresence === CoachPresence::Present->value && $line->rate !== null) {
            return $line->rate; // frozen
        }

        return $this->rates->for($session, $coach, $line->replaces_id !== null);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $byCoach
     * @param  Collection<int, SessionCoach>  $existing
     */
    private function validate(TrainingSession $session, Collection $byCoach, Collection $existing): void
    {
        if ($session->state === SessionState::Cancelled) {
            throw ValidationException::withMessages(['lines' => 'att.error.cancelled']);
        }
        $new = $byCoach->keys()->diff($existing->keys());
        if ($new->isNotEmpty() && Coach::whereIn('id', $new)->where('is_active', false)->exists()) {
            throw ValidationException::withMessages(['lines' => 'att.error.coach_inactive']);
        }

        $future = $session->date > now()->toDateString();
        $replaced = [];
        foreach ($byCoach as $coachId => $line) {
            $presence = $line['presence'] ?? null;
            if ($presence !== null && $future) {
                throw ValidationException::withMessages(['lines' => 'att.error.coach_future']);
            }
            if (empty($line['replaces_coach_id'])) {
                continue;
            }
            $targetId = (int) $line['replaces_coach_id'];
            $target = $byCoach->get($targetId);
            if ($targetId === $coachId || $target === null || isset($replaced[$targetId])
                || ($target['presence'] ?? null) !== CoachPresence::Absent->value
                || ! empty($target['replaces_coach_id'])
                || $presence !== CoachPresence::Present->value) {
                throw ValidationException::withMessages(['lines' => 'att.error.coach_replacement']);
            }
            $replaced[$targetId] = true;
        }
    }
}
