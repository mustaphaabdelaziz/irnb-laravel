<?php

namespace App\Services\Finance;

use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerChangeSettlement;
use App\Models\PlayerSubscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The change a club owes a player (what they paid beyond what was due, kept
 * as change rather than a donation) and how it is settled: given back in
 * cash, or used to pay their subscriptions and debts (spec 2026-12-18, P5).
 * Rows are settled oldest first.
 */
class PlayerChangeLedger
{
    public function __construct(
        private readonly PlayerPaymentRecorder $payments,
        private readonly RecalculatePlayerDebtService $debts,
    ) {}

    /** Hand change back in cash: a change_returned expense out of the caisse. */
    public function giveBack(Player $player, float $amount, ?int $accountId, ?string $description, ?User $user): Transaction
    {
        $expense = DB::transaction(function () use ($player, $amount, $accountId, $description, $user) {
            $rows = $this->openRows($player);
            $this->assertWithinChange($rows, $amount);

            $expense = Transaction::create([
                'amount' => round($amount, 2),
                'transaction_date' => now(),
                'transaction_type' => 'expense',
                'category' => Transaction::CHANGE_RETURNED,
                'description' => $description,
                'payment_method' => 'cash',
                'related_entity_type' => 'Player',
                'related_entity_id' => $player->id,
                'recorded_by_user_id' => $user?->id,
                'finance_account_id' => $accountId ?? $this->defaultRegisterId($player),
                'status' => 'Paid',
            ]);

            $this->settle($rows, $amount, PlayerChangeSettlement::CASH_BACK, $expense->id, null, $user);

            ActivityRecorder::record($user, ActivityAction::TRANSACTION_RECORDED, $expense, [
                'amount' => (float) $expense->amount,
                'type' => 'expense',
            ]);

            return $expense;
        });

        $this->debts->forPlayer($player);

        return $expense;
    }

    /**
     * Pay the player's own obligations with their change, in the order given:
     * subscription/debt payments with method «change owed», and a
     * change_applied expense of the same amount, same caisse, same new group.
     * Net cash zero.
     *
     * @param  list<int>  $playerSubscriptionIds
     * @return list<Transaction> the payments, then the change_applied expense
     */
    public function apply(Player $player, array $playerSubscriptionIds, float $amount, ?int $accountId, ?string $description, ?User $user): array
    {
        $created = DB::transaction(function () use ($player, $playerSubscriptionIds, $amount, $accountId, $description, $user) {
            $rows = $this->openRows($player);
            $this->assertWithinChange($rows, $amount);

            $byId = PlayerSubscription::whereIn('id', $playerSubscriptionIds)->get()->keyBy('id');
            $subs = collect($playerSubscriptionIds)
                ->map(fn ($id) => $byId->get((int) $id))
                ->filter()
                ->unique('id')
                ->values();
            if ($subs->contains(fn (PlayerSubscription $sub) => (int) $sub->player_id !== (int) $player->id)) {
                throw ValidationException::withMessages(['player_subscription_ids' => __('validation.change_not_this_player')]);
            }

            $subs = $subs->filter(fn (PlayerSubscription $sub) => (float) $sub->remaining_amount > 0)->values();
            $due = round((float) $subs->sum(fn (PlayerSubscription $sub) => (float) $sub->remaining_amount), 2);
            if ($subs->isEmpty() || self::cents($amount) > self::cents($due)) {
                throw ValidationException::withMessages([
                    'amount' => __('validation.change_more_than_due', ['max' => number_format($due, 2)]),
                ]);
            }

            $accountId ??= $this->defaultRegisterId($player);
            $amount = round($amount, 2);
            // amount ≤ due: group() leaves no surplus.
            $payments = $this->payments->group($subs, $player, $amount, Transaction::CHANGE_METHOD, $description, $user?->id, $accountId);

            $expense = Transaction::create([
                'amount' => $amount,
                'transaction_date' => now(),
                'transaction_type' => 'expense',
                'category' => Transaction::CHANGE_APPLIED,
                'description' => $description,
                'payment_method' => Transaction::CHANGE_METHOD,
                'related_entity_type' => 'Player',
                'related_entity_id' => $player->id,
                'recorded_by_user_id' => $user?->id,
                'finance_account_id' => $accountId,
                'status' => 'Paid',
            ]);

            // One group for the pair: cancelling either side cancels both (TransactionCanceller).
            Transaction::whereKey([...array_map(fn (Transaction $t) => $t->id, $payments), $expense->id])
                ->update(['payment_group' => (string) Str::uuid()]);

            $this->settle($rows, $amount, PlayerChangeSettlement::APPLIED, $expense->id, $payments[0]->id, $user);

            ActivityRecorder::record($user, ActivityAction::PAYMENT_RECORDED, $payments[0], ['amount' => $amount]);

            return [...$payments, $expense];
        });

        $this->debts->forPlayer($player);

        return $created;
    }

    /**
     * Why this line cannot be cancelled now (a message), or null. Inside a
     * transaction the change row is read locked, so a give-back or a use
     * landing at the same moment waits for the cancel (MySQL).
     *
     * @param  list<int>  $leavingIds  other lines cancelled in the same batch
     */
    public function cancelRefusal(Transaction $transaction, array $leavingIds = []): ?string
    {
        if ($transaction->category === Transaction::CHANGE_OWED) {
            // Change already given back or used cannot vanish with its payment.
            return $this->changeRowSettled($transaction->id) ? __('validation.change_owed_settled') : null;
        }

        // The last payment of the hand-over the change came from (spec
        // 2026-12-18, P5): it takes the change along, so only while nothing of
        // that change is settled.
        $settled = $this->changeLeavingWith($transaction, $leavingIds)
            ->contains(fn (Transaction $line) => $this->changeRowSettled($line->id));

        return $settled ? __('validation.change_source_settled') : null;
    }

    /**
     * Undo what this line did to the change ledger, just before it is
     * cancelled, and return the live lines that must be cancelled with it.
     * - the change itself: its row is cancelled (cancelRefusal() ran first);
     * - the last live payment of the hand-over the change came from: its
     *   change line and row go too (see changeLeavingWith());
     * - a give-back: its settlements go, the change reopens;
     * - a payment made with change or its change_applied expense: the pair
     *   leaves together, its settlements go, the change reopens.
     *
     * @param  list<int>  $leavingIds  other lines cancelled in the same batch
     * @return Collection<int, Transaction>
     */
    public function release(Transaction $transaction, array $leavingIds = []): Collection
    {
        if ($transaction->category === Transaction::CHANGE_OWED) {
            $this->cancelChangeRow($transaction->id, 'validation.change_owed_settled');

            return collect();
        }

        if ($transaction->category === Transaction::CHANGE_RETURNED) {
            $this->dropSettlements(PlayerChangeSettlement::where('transaction_id', $transaction->id)->get());

            return collect();
        }

        if (! $transaction->isChangeLocked()) {
            $lines = $this->changeLeavingWith($transaction, $leavingIds);
            $lines->each(fn (Transaction $line) => $this->cancelChangeRow($line->id, 'validation.change_source_settled'));

            return $lines->values();
        }

        if (! $transaction->payment_group) {
            return collect();
        }

        $siblings = Transaction::query()
            ->where('payment_group', $transaction->payment_group)
            ->where('archived', false)
            ->whereKeyNot($transaction->id)
            ->get();
        $expenseIds = collect([$transaction])->merge($siblings)
            ->where('category', Transaction::CHANGE_APPLIED)
            ->pluck('id');

        $this->dropSettlements(PlayerChangeSettlement::whereIn('transaction_id', $expenseIds)->get());

        return $siblings->values();
    }

    /**
     * The live change_owed lines recorded with this payment (same payment
     * group). Inside a transaction they are read locked.
     *
     * @return Collection<int, Transaction>
     */
    public function changeLinesOf(Transaction $transaction): Collection
    {
        if ($transaction->isChangeLocked() || ! $transaction->payment_group) {
            return collect();
        }

        $query = Transaction::query()
            ->where('payment_group', $transaction->payment_group)
            ->where('category', Transaction::CHANGE_OWED)
            ->where('archived', false)
            ->whereKeyNot($transaction->id)
            ->orderBy('id');
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        return $query->get()->toBase();
    }

    /**
     * The change lines that leave with this payment: the change belongs to the
     * whole cash hand-over, so it goes with the group's last live payment line
     * only (a multi-subscription payment keeps it while another line stays).
     *
     * @param  list<int>  $leavingIds  other lines cancelled in the same batch, counted as gone
     * @return Collection<int, Transaction>
     */
    public function changeLeavingWith(Transaction $transaction, array $leavingIds = []): Collection
    {
        $lines = $this->changeLinesOf($transaction);
        if ($lines->isEmpty()) {
            return $lines;
        }

        $paymentStays = Transaction::query()
            ->where('payment_group', $transaction->payment_group)
            ->where('category', '!=', Transaction::CHANGE_OWED)
            ->where('archived', false)
            ->whereKeyNot([$transaction->id, ...$leavingIds])
            ->exists();

        return $paymentStays ? collect() : $lines;
    }

    /**
     * Which of these rows would cancel open change, for the cancel dialog's
     * hint? 'source': the last live payment of a hand-over that left change
     * (the change goes too); 'direct': a live change_owed line itself (its
     * cash leaves the caisse with no give-back). Only while nothing of that
     * change is settled: settled change refuses the cancel anyway. At most
     * three queries for any number of rows.
     *
     * @param  iterable<Transaction>  $transactions
     * @return array<int, 'source'|'direct'> keyed by id
     */
    public function changeCancellingIds(iterable $transactions): array
    {
        $live = collect($transactions)->filter(fn (Transaction $tx) => ! $tx->archived);
        $direct = $live->filter(fn (Transaction $tx) => $tx->category === Transaction::CHANGE_OWED);
        $candidates = $live->filter(fn (Transaction $tx) => $tx->payment_group
            && $tx->category !== Transaction::CHANGE_OWED
            && ! $tx->isChangeLocked());
        if ($direct->isEmpty() && $candidates->isEmpty()) {
            return [];
        }

        $groups = $candidates->isEmpty() ? collect() : Transaction::query()
            ->whereIn('payment_group', $candidates->pluck('payment_group')->unique()->values())
            ->where('archived', false)
            ->get(['id', 'payment_group', 'category'])
            ->groupBy('payment_group');

        $changeIds = $direct->pluck('id')
            ->merge($groups->flatten(1)->where('category', Transaction::CHANGE_OWED)->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $settled = $changeIds->isEmpty() ? [] : PlayerChangeOwed::query()
            ->whereIn('source_transaction_id', $changeIds)
            ->get(['source_transaction_id', 'settled_amount'])
            ->filter(fn (PlayerChangeOwed $row) => self::cents($row->settled_amount) > 0)
            ->mapWithKeys(fn (PlayerChangeOwed $row) => [(int) $row->source_transaction_id => true])
            ->all();

        $ids = [];
        foreach ($direct as $tx) {
            if (! isset($settled[(int) $tx->id])) {
                $ids[(int) $tx->id] = 'direct';
            }
        }
        foreach ($candidates as $tx) {
            $group = $groups->get($tx->payment_group, collect());
            $change = $group->where('category', Transaction::CHANGE_OWED);
            $lastPayment = ! $group->contains(fn (Transaction $other) => $other->category !== Transaction::CHANGE_OWED && (int) $other->id !== (int) $tx->id);
            if ($change->isNotEmpty() && $lastPayment
                && ! $change->contains(fn (Transaction $line) => isset($settled[(int) $line->id]))) {
                $ids[(int) $tx->id] = 'source';
            }
        }

        return $ids;
    }

    /**
     * The open change each row's pencil can set again: for the 'source' rows
     * of changeCancellingIds() only (last live payment of a hand-over whose
     * change is not settled), the sum of its group's live change lines.
     *
     * @param  array<int, 'source'|'direct'>  $cancelling  changeCancellingIds() of the same rows
     * @param  iterable<Transaction>  $transactions
     * @return array<int, float> keyed by id
     */
    public function changeCarried(array $cancelling, iterable $transactions): array
    {
        $sources = collect($transactions)->filter(fn (Transaction $tx) => ($cancelling[(int) $tx->id] ?? null) === 'source');
        if ($sources->isEmpty()) {
            return [];
        }

        $byGroup = Transaction::query()
            ->whereIn('payment_group', $sources->pluck('payment_group')->unique()->values())
            ->where('category', Transaction::CHANGE_OWED)
            ->where('archived', false)
            ->get(['payment_group', 'amount'])
            ->groupBy('payment_group')
            ->map(fn ($lines) => round((float) $lines->sum('amount'), 2));

        return $sources->mapWithKeys(fn (Transaction $tx) => [(int) $tx->id => (float) ($byGroup[$tx->payment_group] ?? 0.0)])->all();
    }

    /** Is part of the change from this change_owed line already given back or used? */
    private function changeRowSettled(int $sourceId): bool
    {
        $query = PlayerChangeOwed::where('source_transaction_id', $sourceId);
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        return $query->get()->contains(fn (PlayerChangeOwed $row) => self::cents($row->settled_amount) > 0);
    }

    /**
     * Cancel the change row of this change_owed line, only while nothing of it
     * is settled: a settlement that slipped in after the check refuses the
     * cancel (and rolls back the transaction it runs in).
     */
    private function cancelChangeRow(int $sourceId, string $refusal): void
    {
        $rows = PlayerChangeOwed::where('source_transaction_id', $sourceId)
            ->where('status', '!=', PlayerChangeOwed::CANCELLED)
            ->lockForUpdate()
            ->get();

        foreach ($rows as $row) {
            $updated = PlayerChangeOwed::whereKey($row->id)
                ->where('settled_amount', 0)
                ->where('status', '!=', PlayerChangeOwed::CANCELLED)
                ->update(['status' => PlayerChangeOwed::CANCELLED, 'updated_at' => now()]);

            if ($updated !== 1) {
                throw ValidationException::withMessages(['reason' => __($refusal)]);
            }
        }
    }

    /** @param  Collection<int, PlayerChangeSettlement>  $settlements */
    private function dropSettlements(Collection $settlements): void
    {
        if ($settlements->isEmpty()) {
            return;
        }

        $rowIds = $settlements->pluck('player_change_owed_id')->unique();
        PlayerChangeSettlement::whereKey($settlements->modelKeys())->delete();
        PlayerChangeOwed::whereKey($rowIds)->get()->each->refreshSettled();
    }

    /**
     * What the player page shows: the open total, and each live change line
     * (newest first) with how it was settled.
     *
     * @return array{total: float, lines: list<array<string, mixed>>}
     */
    public function summary(Player $player): array
    {
        $rows = PlayerChangeOwed::query()
            ->where('player_id', $player->id)
            ->where('status', '!=', PlayerChangeOwed::CANCELLED)
            ->with(['settlements' => fn ($query) => $query->orderBy('id'), 'settlements.user:id,name'])
            ->orderByDesc('id')
            ->get();

        return [
            'total' => round((float) $rows->sum(fn (PlayerChangeOwed $row) => $row->remaining()), 2),
            'lines' => $rows->map(fn (PlayerChangeOwed $row) => [
                'id' => $row->id,
                'date' => $row->created_at?->toDateString(),
                'amount' => (float) $row->amount,
                'settled' => (float) $row->settled_amount,
                'remaining' => $row->remaining(),
                'status' => $row->status,
                'settlements' => $row->settlements->map(fn (PlayerChangeSettlement $settlement) => [
                    'id' => $settlement->id,
                    'kind' => $settlement->kind,
                    'amount' => (float) $settlement->amount,
                    'date' => $settlement->created_at?->toDateString(),
                    'by' => $settlement->user?->name,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /** Money compared in whole cents, never as floats. */
    public static function cents(float|int|string|null $value): int
    {
        return (int) round(((float) $value) * 100);
    }

    /** The player's open change lines, oldest first, locked for this settlement. */
    private function openRows(Player $player): Collection
    {
        return PlayerChangeOwed::query()
            ->where('player_id', $player->id)
            ->where('status', PlayerChangeOwed::OPEN)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function assertWithinChange(Collection $rows, float $amount): void
    {
        $open = round((float) $rows->sum(fn (PlayerChangeOwed $row) => $row->remaining()), 2);

        if ($open <= 0) {
            throw ValidationException::withMessages(['amount' => __('validation.change_none_open')]);
        }
        if (self::cents($amount) > self::cents($open)) {
            throw ValidationException::withMessages([
                'amount' => __('validation.change_amount_too_high', ['max' => number_format($open, 2)]),
            ]);
        }
    }

    /** One settlement per row reached, oldest row first, until the amount is used. */
    private function settle(Collection $rows, float $amount, string $kind, int $transactionId, ?int $appliedId, ?User $user): void
    {
        $left = self::cents($amount);

        foreach ($rows as $row) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, self::cents($row->remaining()));
            if ($take <= 0) {
                continue;
            }

            PlayerChangeSettlement::create([
                'player_change_owed_id' => $row->id,
                'kind' => $kind,
                'amount' => $take / 100,
                'transaction_id' => $transactionId,
                'applied_transaction_id' => $appliedId,
                'user_id' => $user?->id,
            ]);
            $row->refreshSettled();
            $left -= $take;
        }
    }

    /** Where change leaves when the form left the caisse empty: the player's default register. */
    private function defaultRegisterId(Player $player): ?int
    {
        $player->loadMissing('registrations');

        return DefaultRegisterResolver::load()->forPlayer($player)?->id;
    }
}
