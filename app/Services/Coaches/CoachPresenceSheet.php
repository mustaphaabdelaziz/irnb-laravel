<?php

namespace App\Services\Coaches;

use App\Enums\CoachPresence;
use App\Enums\SessionState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The monthly coach presence sheet: coaches × days. P present, R present as
 * a replacement, A absent, — cancelled session, ? not answered; two sessions
 * on one day are joined with "/". No money on it.
 */
final class CoachPresenceSheet
{
    /** @return array{days: list<int>, rows: list<array{name: string, cells: array<int, string>, present: int, absent: int, replacements: int}>} */
    public function build(string $month, ?int $branchId): array
    {
        $first = CarbonImmutable::createFromFormat('!Y-m', $month);
        $lines = DB::table('session_coaches')
            ->join('training_sessions', 'training_sessions.id', '=', 'session_coaches.training_session_id')
            ->join('coaches', 'coaches.id', '=', 'session_coaches.coach_id')
            ->whereBetween('training_sessions.date', [$first->toDateString(), $first->endOfMonth()->toDateString()])
            ->when($branchId !== null, fn ($q) => $q->where('training_sessions.branch_id', $branchId))
            ->orderBy('coaches.name')->orderBy('coaches.id')->orderBy('training_sessions.date')->orderBy('training_sessions.start_time')
            ->get(['session_coaches.coach_id', 'session_coaches.presence', 'session_coaches.replaces_id', 'coaches.name', 'training_sessions.date', 'training_sessions.state']);

        $rows = [];
        foreach ($lines->groupBy('coach_id') as $coachLines) {
            $cells = [];
            $present = $absent = $replacements = 0;
            foreach ($coachLines as $line) {
                $code = match (true) {
                    $line->state === SessionState::Cancelled->value => '—',
                    $line->presence === CoachPresence::Present->value => $line->replaces_id !== null ? 'R' : 'P',
                    $line->presence === CoachPresence::Absent->value => 'A',
                    default => '?',
                };
                $day = (int) substr((string) $line->date, 8, 2);
                $cells[$day] = isset($cells[$day]) ? $cells[$day].'/'.$code : $code;
                if (($code === 'P' || $code === 'R') && $line->state === SessionState::Held->value) {
                    $present++;
                }
                $absent += $code === 'A' ? 1 : 0;
                $replacements += $code === 'R' ? 1 : 0;
            }
            $rows[] = ['name' => (string) $coachLines->first()->name, 'cells' => $cells, 'present' => $present, 'absent' => $absent, 'replacements' => $replacements];
        }

        return ['days' => range(1, (int) $first->daysInMonth), 'rows' => $rows];
    }
}
