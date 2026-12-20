<?php

namespace App\Services\Player;

use App\Models\EquipmentRental;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Attendance\AtRisk;
use App\Services\Attendance\AttendanceStats;
use App\Services\Attendance\InjurySpells;
use App\Services\Competitions\MatchStats;
use App\Support\PlayerTab;
use App\Support\Season;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The player page's Overview tab (spec 2026-12-20 §3): what needs doing, a few
 * numbers, and the tab badges. Every line and tile sits behind the right that
 * owns its data; money only comes in through $money (the page's own money
 * props, absent without money access), so the money gate stays where it was.
 */
final class PlayerOverview
{
    public const DOCUMENT_NAMES = 3;

    public function __construct(
        private readonly AttendanceStats $stats,
        private readonly AtRisk $risk,
        private readonly MatchStats $matches,
        private readonly InjurySpells $injuries,
    ) {}

    /**
     * The overview of one branch: its documents and attendance, beside the
     * player-wide money, equipment and matches.
     *
     * @param  array<string, mixed>|null  $money  the page's money props (totalDebt, changeOwed, transactions); null without money access
     * @param  array<string, mixed>|null  $documents  DocumentChecklist::forPlayer(); null without documents → view
     * @return array{todo: list<array<string, mixed>>, tiles: object, badges: object}
     */
    public function build(Player $player, ?User $user, ?array $money, ?array $documents, ?int $branchId, ?CarbonInterface $today = null): array
    {
        $today = self::day($today);

        return self::merge($this->playerWide($player, $user, $money, $today), $this->branchPart($player, $user, $documents, $branchId, $today));
    }

    /**
     * The overview of each branch the player is registered in, keyed by branch
     * id (owner 2026-12-20: the badges, chips and lines follow the branch picked
     * on the page). The player-wide part is built once and shared.
     *
     * @param  array<string, mixed>|null  $money  as build()
     * @param  array<string, mixed>|null  $documents  as build()
     * @param  list<int>  $branchIds
     * @return array<int, array{todo: list<array<string, mixed>>, tiles: object, badges: object}>
     */
    public function forBranches(Player $player, ?User $user, ?array $money, ?array $documents, array $branchIds, ?CarbonInterface $today = null): array
    {
        $today = self::day($today);
        $shared = $this->playerWide($player, $user, $money, $today);
        $overviews = [];
        foreach ($branchIds as $branchId) {
            $overviews[$branchId] = self::merge($shared, $this->branchPart($player, $user, $documents, $branchId, $today));
        }

        return $overviews;
    }

    /** @return array{todo: list<array<string, mixed>>, tiles: array<string, mixed>, badges: array<string, mixed>} money, equipment and matches: the same in every branch */
    private function playerWide(Player $player, ?User $user, ?array $money, CarbonImmutable $today): array
    {
        $todo = [];
        $tiles = [];
        $badges = [];

        if ($money !== null) {
            $debt = (float) ($money['totalDebt'] ?? 0);
            $change = (float) ($money['changeOwed']['total'] ?? 0);
            if ($debt > 0) {
                $todo[] = ['type' => 'debt', 'tab' => PlayerTab::MONEY, 'tone' => 'red', 'amount' => $debt, ...$this->oldestUnpaid($player)];
            }
            if ($change > 0) {
                $todo[] = ['type' => 'change', 'tab' => PlayerTab::MONEY, 'tone' => 'red', 'amount' => $change];
            }
            $tiles['debt'] = ['amount' => $debt, 'last_payment' => $this->lastPayment($money['transactions'] ?? [])];
            $badges['money'] = $debt;
        }

        $held = $player->equipmentRentals->filter(fn (EquipmentRental $rental) => $rental->return_date === null);
        if ($held->isNotEmpty()) {
            $todo[] = [
                'type' => 'equipment', 'tab' => PlayerTab::EQUIPMENT, 'tone' => 'slate',
                'count' => $held->count(),
                'overdue' => $held->filter(fn (EquipmentRental $rental) => (bool) $rental->is_overdue)->count(),
            ];
            $badges['equipment'] = $held->count();
        }

        if ($user?->hasPermission('games', 'view')) {
            $rows = collect($this->matches->players(Season::forDate($today)->startYear, null, null, $player->id));
            $tiles['matches'] = ['appearances' => (int) $rows->sum('appearances'), 'goals' => (int) $rows->sum('goals')];
        }

        return ['todo' => $todo, 'tiles' => $tiles, 'badges' => $badges];
    }

    /** @return array{todo: list<array<string, mixed>>, tiles: array<string, mixed>, badges: array<string, mixed>} the branch's documents and attendance */
    private function branchPart(Player $player, ?User $user, ?array $documents, ?int $branchId, CarbonImmutable $today): array
    {
        $todo = [];
        $tiles = [];
        $badges = [];

        $documents = self::documentsOf($documents, $branchId);
        if ($documents !== null) {
            $items = collect($documents['items'] ?? []);
            $missing = $items->filter(fn (array $item) => $item['counts_missing']);
            // The tile's denominator: the documents this registration owes (an
            // active, required type that applies; not exempt, not a left
            // registration). An optional one received counts in neither number.
            $required = ($documents['left'] ?? false) ? collect() : $items->filter(fn (array $item) => $item['type']['is_required']
                && $item['type']['is_active']
                && $item['state'] !== DocumentChecklist::NOT_REQUIRED);
            if ($missing->isNotEmpty()) {
                $todo[] = [
                    'type' => 'documents', 'tab' => PlayerTab::DOCUMENTS, 'tone' => 'amber',
                    'count' => $missing->count(),
                    'names' => $missing->take(self::DOCUMENT_NAMES)->map(fn (array $item) => $item['type']['name'])->values()->all(),
                ];
            }
            $tiles['documents'] = ['received' => $required->reject(fn (array $item) => $item['counts_missing'])->count(), 'required' => $required->count()];
            $badges['documents'] = $missing->count();
        }

        if ($user?->hasPermission('attendance', 'view')) {
            // The whole current season, as the Alerts page and the Attendance
            // tab read it by default, so the three always agree (owner 2026-12-20).
            $season = Season::forDate($today);
            $from = $season->start()->toDateString();
            $to = $season->end()->toDateString();
            $row = $this->stats->players($from, $to, null, $player->id, $branchId)[$player->id] ?? $this->stats->emptyRow($player->id);
            $atRisk = (bool) $this->risk->forPlayer($player->id, $from, $to, $row, $branchId)['at_risk'];
            $rate = $row['score_pct'] === null ? null : (float) $row['score_pct'];
            if ($atRisk) {
                $todo[] = ['type' => 'attendance', 'tab' => PlayerTab::ATTENDANCE, 'tone' => 'amber', 'rate' => $rate];
            }
            $injury = $this->openInjury($player, $today->toDateString(), $branchId);
            if ($injury !== null) {
                $todo[] = ['type' => 'injury', 'tab' => PlayerTab::ATTENDANCE, 'tone' => 'amber', 'since' => $injury['start'], 'body_part' => $injury['note']['body_part'] ?? null];
            }
            $tiles['attendance'] = ['rate' => $rate, 'at_risk' => $atRisk];
            $badges['attendance'] = ['rate' => $rate, 'at_risk' => $atRisk];
        }

        return ['todo' => $todo, 'tiles' => $tiles, 'badges' => $badges];
    }

    /**
     * The branch's checklist: its registration's tab, else the whole checklist
     * (a player with no registration, or a branch it has no tab for).
     *
     * @param  array<string, mixed>|null  $documents
     * @return array<string, mixed>|null
     */
    private static function documentsOf(?array $documents, ?int $branchId): ?array
    {
        if ($documents === null) {
            return null;
        }

        foreach ($documents['tabs'] ?? [] as $tab) {
            if ($branchId !== null && (int) $tab['branch_id'] === $branchId) {
                return $tab;
            }
        }

        return $documents;
    }

    /**
     * @param  array{todo: list<array<string, mixed>>, tiles: array<string, mixed>, badges: array<string, mixed>}  $a
     * @param  array{todo: list<array<string, mixed>>, tiles: array<string, mixed>, badges: array<string, mixed>}  $b
     * @return array{todo: list<array<string, mixed>>, tiles: object, badges: object}
     */
    private static function merge(array $a, array $b): array
    {
        return [
            'todo' => self::ordered([...$a['todo'], ...$b['todo']]),
            'tiles' => (object) [...$a['tiles'], ...$b['tiles']],
            'badges' => (object) [...$a['badges'], ...$b['badges']],
        ];
    }

    private static function day(?CarbonInterface $today): CarbonImmutable
    {
        return CarbonImmutable::parse($today ?? CarbonImmutable::today())->startOfDay();
    }

    /**
     * The player's open injury spell in the branch (InjurySpells: built from
     * the marks, the note only its detail), or null. An open spell overlaps
     * any period that ends today, whenever it began, so [today, today] finds
     * one begun long before the attendance window.
     *
     * @return array<string, mixed>|null
     */
    private function openInjury(Player $player, string $today, ?int $branchId): ?array
    {
        foreach ($this->injuries->forPlayer($player->id, $today, $today, $branchId)['spells'] as $spell) {
            if ($spell['open']) {
                return $spell;
            }
        }

        return null;
    }

    /** @return array{name: ?string, since: ?string} the oldest obligation still owing (season, then order added). */
    private function oldestUnpaid(Player $player): array
    {
        $oldest = $player->playerSubscriptions
            ->filter(fn (PlayerSubscription $sub) => (float) $sub->remaining_amount > 0)
            ->sortBy([['year', 'asc'], ['id', 'asc']])
            ->first();

        if ($oldest === null) {
            return ['name' => null, 'since' => null];
        }

        $since = $oldest->due_date ?? $oldest->created_at;

        return [
            'name' => $oldest->subscription?->name ?? $oldest->label,
            'since' => $since === null ? null : CarbonImmutable::parse($since)->toDateString(),
        ];
    }

    /** @param  iterable<Transaction>  $transactions  newest first */
    private function lastPayment(iterable $transactions): ?string
    {
        foreach ($transactions as $transaction) {
            if ($transaction->transaction_type === 'income' && $transaction->cancelled_at === null) {
                return CarbonImmutable::parse($transaction->transaction_date)->toDateString();
            }
        }

        return null;
    }

    /** @param  list<array<string, mixed>>  $todo  @return list<array<string, mixed>> in the spec's order */
    private static function ordered(array $todo): array
    {
        $rank = array_flip(['debt', 'change', 'documents', 'equipment', 'attendance', 'injury']);
        usort($todo, fn (array $a, array $b) => $rank[$a['type']] <=> $rank[$b['type']]);

        return $todo;
    }
}
