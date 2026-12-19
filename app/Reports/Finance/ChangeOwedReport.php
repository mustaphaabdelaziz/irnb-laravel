<?php

namespace App\Reports\Finance;

use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Reports\Column;
use App\Reports\Concerns\FiltersPlayers;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Illuminate\Support\Collection;

/**
 * Players the club owes change to (spec 2026-12-18, P5): what they paid
 * beyond what was due and kept as change, minus what was given back or used.
 * With no filter, the remaining total equals the sum of players' change_owed.
 */
class ChangeOwedReport extends Report
{
    use FiltersPlayers;

    /** @var array<string, Collection<int, array<string, mixed>>> */
    private array $memo = [];

    public function key(): string
    {
        return 'change_owed';
    }

    public function category(): string
    {
        return 'finance';
    }

    public function module(): string
    {
        return 'finance';
    }

    public function icon(): string
    {
        return 'wallet';
    }

    public function filters(): array
    {
        return [$this->branchFilter()];
    }

    public function columns(): array
    {
        return [
            new Column('membership_id', 'col.membership_id'),
            new Column('name', 'col.full_name'),
            new Column('phone', 'col.phone'),
            new Column('lines', 'reports.col.change_lines', Column::NUMBER),
            new Column('owed', 'reports.col.change_owed', Column::MONEY, true),
            new Column('settled', 'reports.col.change_settled', Column::MONEY, true),
            new Column('remaining', 'reports.col.remaining', Column::MONEY, true),
            new Column('since', 'reports.col.change_since', Column::DATE),
        ];
    }

    public function sortable(): array
    {
        return ['name' => 'name', 'remaining' => 'remaining', 'since' => 'since'];
    }

    public function defaultSort(): array
    {
        return ['remaining', 'desc'];
    }

    public function landscape(): bool
    {
        return false;
    }

    public function rows(ReportFilters $filters): Collection
    {
        return $this->memo[serialize($filters->values())] ??= $this->build($filters);
    }

    public function totals(ReportFilters $filters): array
    {
        $rows = $this->rows($filters);

        return [
            'owed' => round($rows->sum('owed'), 2),
            'settled' => round($rows->sum('settled'), 2),
            'remaining' => round($rows->sum('remaining'), 2),
        ];
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = $this->rows($filters);

        return [
            ['label' => 'reports.kpi.change_players', 'value' => $rows->count(), 'format' => 'number'],
            ['label' => 'reports.kpi.change_total', 'value' => round($rows->sum('remaining'), 2), 'format' => 'money'],
        ];
    }

    /** One row per player with open change. */
    private function build(ReportFilters $filters): Collection
    {
        $branches = $filters->filled('branch_id') ? $filters->get('branch_id') : null;

        $groups = PlayerChangeOwed::query()
            ->where('status', PlayerChangeOwed::OPEN)
            ->when($branches !== null, fn ($query) => $query->whereIn(
                'player_id',
                Player::query()->select('players.id')->registeredWhere(branches: $branches),
            ))
            ->groupBy('player_id')
            ->selectRaw('player_id, COUNT(*) as line_count, SUM(amount) as owed, SUM(settled_amount) as settled, MIN(created_at) as since')
            ->toBase()
            ->get();

        $players = Player::query()
            ->whereIn('id', $groups->pluck('player_id'))
            ->get(['id', 'membership_id', 'phones', ...Player::NAME_COLUMNS])
            ->keyBy('id');

        return $groups->map(function (object $group) use ($players) {
            $player = $players->get($group->player_id);

            return [
                'player_id' => (int) $group->player_id,
                'membership_id' => $player?->membership_id,
                'name' => $player?->fullname,
                'phone' => collect($player?->phones ?? [])->filter()->first(),
                'lines' => (int) $group->line_count,
                'owed' => round((float) $group->owed, 2),
                'settled' => round((float) $group->settled, 2),
                'remaining' => round((float) $group->owed - (float) $group->settled, 2),
                'since' => $group->since ? substr((string) $group->since, 0, 10) : null,
            ];
        })->filter(fn (array $row) => $row['remaining'] > 0)->values();
    }
}
