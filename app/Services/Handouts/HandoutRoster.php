<?php

namespace App\Services\Handouts;

use App\Models\Category;
use App\Models\Handout;
use App\Models\Player;
use App\Models\PlayerHandout;
use App\Services\Player\RegistrationDisplay;
use App\Support\ListFilter;
use Illuminate\Http\Request;

/**
 * A handout's players as the page, the Excel export and the PDF show them:
 * that branch's registration (else the main one) for category and status,
 * the ticked pieces and the computed state, A→Z by full name.
 */
final class HandoutRoster
{
    /**
     * @param  array{state?: list<string>, category_id?: list<string>, branch_id?: list<string>, status_id?: list<string>, search?: string}  $filters
     * @return list<array<string, mixed>>
     */
    public function rows(Handout $handout, array $filters = []): array
    {
        $handout->loadMissing(['pieces', 'branches']);
        $total = $handout->pieces->count();
        $branchId = RegistrationDisplay::singleBranch($handout->branches->pluck('id'));
        $display = RegistrationDisplay::make();
        $search = trim((string) ($filters['search'] ?? ''));

        return PlayerHandout::query()
            ->where('handout_id', $handout->id)
            ->when($search !== '', fn ($q) => $q->whereHas('player', fn ($player) => $player->search($search)))
            ->with([
                'pieces' => fn ($q) => $q->select('handout_pieces.id'),
                'handedBy:id,name',
                'player' => fn ($player) => $player->select(['id', 'membership_id', 'category_id', 'status_id', 'left_at', ...Player::NAME_COLUMNS]),
                'player.category',
                'player.registrations.category',
            ])
            ->get()
            ->map(fn (PlayerHandout $row) => $this->row($row, $total, $branchId, $display))
            ->filter(fn (array $row) => self::checked($filters['state'] ?? [], $row['state'])
                && self::checked($filters['category_id'] ?? [], $row['category']['id'] ?? null)
                && self::checked($filters['branch_id'] ?? [], $row['category']['branch_id'] ?? null)
                && self::checked($filters['status_id'] ?? [], $row['status_id']))
            ->sortBy('player.fullname', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function row(PlayerHandout $row, int $total, ?int $branchId, RegistrationDisplay $display): array
    {
        $player = $row->player;
        $shown = $player === null
            ? ['membership_id' => null, 'category' => null, 'status_id' => null]
            : self::shownValues($player, $branchId, $display);
        $pieceIds = $row->pieces->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        return [
            'id' => $row->id,
            'player_id' => $row->player_id,
            'player' => $player === null ? null : [
                'id' => $player->id,
                'fullname' => $player->fullname,
                'membership_id' => $shown['membership_id'],
            ],
            'category' => self::category($shown['category']),
            'status_id' => $shown['status_id'],
            'piece_ids' => $pieceIds,
            'state' => PlayerHandout::stateFor(count($pieceIds), $total),
            'taken_at' => $row->taken_at?->toDateString(),
            'size' => $row->size,
            'shirt_number' => $row->shirt_number,
            'note' => $row->note,
            'handed_by_name' => $row->handedBy?->name,
        ];
    }

    /** @return array{id: int, name: string, branch_id: ?int}|null */
    private static function category(?Category $category): ?array
    {
        return $category === null ? null : [
            'id' => $category->id,
            'name' => $category->localized_name ?: $category->name,
            'branch_id' => $category->branch_id,
        ];
    }

    /**
     * What the lists show for a player: that branch's registration, else the
     * main one; a player with no registration shows their own values.
     *
     * @return array{membership_id: ?string, category: ?Category, status_id: ?int}
     */
    public static function shownValues(Player $player, ?int $branchId, RegistrationDisplay $display): array
    {
        $registration = $display->shown($player, $branchId);
        $status = $display->values($player, $branchId)['status_id'];

        return [
            'membership_id' => $registration === null ? $player->membership_id : $registration->membership_id,
            'category' => $registration ? $registration->category : $player->category,
            'status_id' => $status === null ? null : (int) $status,
        ];
    }

    /** @return array{state: list<string>, category_id: list<string>, branch_id: list<string>, status_id: list<string>, search: string} */
    public static function filtersFrom(Request $request): array
    {
        return [
            'state' => ListFilter::get($request, 'state', PlayerHandout::STATES),
            'category_id' => ListFilter::get($request, 'category_id', 'ids|none'),
            'branch_id' => ListFilter::get($request, 'branch_id', 'ids|none'),
            'status_id' => ListFilter::get($request, 'status_id', 'ids|none'),
            'search' => trim((string) $request->query('search', '')),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{total: int, not_taken: int, partial: int, taken: int}
     */
    public static function stats(array $rows): array
    {
        $counts = array_count_values(array_column($rows, 'state'));

        return [
            'total' => count($rows),
            'not_taken' => $counts[PlayerHandout::STATE_NOT_TAKEN] ?? 0,
            'partial' => $counts[PlayerHandout::STATE_PARTIAL] ?? 0,
            'taken' => $counts[PlayerHandout::STATE_TAKEN] ?? 0,
        ];
    }

    /**
     * Active players not on the list yet; $outside: members of its branches in
     * other categories (the hand-add dialog's second list).
     *
     * @return list<array{id: int, fullname: string, membership_id: ?string, category: ?string}>
     */
    public function unassigned(Handout $handout, bool $outside = false): array
    {
        $handout->loadMissing(['categories', 'branches', 'statuses']);
        $display = RegistrationDisplay::make();
        $branchId = RegistrationDisplay::singleBranch($handout->branches->pluck('id'));

        return Player::query()->eligibleFor($handout, anyCategory: $outside)
            ->when($outside, fn ($q) => $q->whereNotIn('id', Player::query()->select('id')->eligibleFor($handout)))
            ->where('archived', false)
            ->whereNotIn('id', PlayerHandout::query()->select('player_id')->where('handout_id', $handout->id))
            ->with(['category', 'registrations.category'])
            ->orderBy('lastname')
            ->get(['id', ...Player::NAME_COLUMNS, 'category_id', 'membership_id', 'status_id'])
            ->map(function (Player $player) use ($display, $branchId) {
                $shown = self::shownValues($player, $branchId, $display);

                return [
                    'id' => $player->id,
                    'fullname' => $player->fullname,
                    'membership_id' => $shown['membership_id'],
                    'category' => $shown['category'] ? ($shown['category']->localized_name ?: $shown['category']->name) : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * The player page's block: each handout the player is on.
     *
     * @return list<array<string, mixed>>
     */
    public function forPlayer(Player $player): array
    {
        return PlayerHandout::query()
            ->where('player_id', $player->id)
            ->with(['handout.pieces', 'pieces' => fn ($q) => $q->select('handout_pieces.id'), 'handedBy:id,name'])
            ->get()
            ->filter(fn (PlayerHandout $row) => $row->handout !== null)
            ->sortBy(fn (PlayerHandout $row) => $row->handout->name, SORT_NATURAL | SORT_FLAG_CASE)
            ->map(function (PlayerHandout $row) {
                $pieceIds = $row->pieces->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

                return [
                    'id' => $row->id,
                    'handout' => [
                        'id' => $row->handout->id,
                        'name' => $row->handout->name,
                        'pieces' => $row->handout->pieces->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values()->all(),
                    ],
                    'piece_ids' => $pieceIds,
                    'state' => PlayerHandout::stateFor(count($pieceIds), $row->handout->pieces->count()),
                    'taken_at' => $row->taken_at?->toDateString(),
                    'size' => $row->size,
                    'shirt_number' => $row->shirt_number,
                    'note' => $row->note,
                    'handed_by_name' => $row->handedBy?->name,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Whether a value passes a multi-select: nothing checked, its value
     * checked, or "none" checked for a row without one.
     *
     * @param  list<string>  $checked
     */
    private static function checked(array $checked, int|string|null $value): bool
    {
        return $checked === [] || in_array($value === null ? 'none' : (string) $value, $checked, true);
    }
}
