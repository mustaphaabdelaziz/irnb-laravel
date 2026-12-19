<?php

namespace App\Services\Finance;

use App\Models\FiscalYear;
use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerSubscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\FinanceService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The only way a transaction leaves the books: cancelled (kept, with who,
 * when and why), never deleted. A corrected copy may replace it and points
 * back at it through replaces_transaction_id. Lines of the change ledger
 * (spec 2026-12-18, P5) are only cancelled, through PlayerChangeLedger.
 */
class TransactionCanceller
{
    public function __construct(
        private readonly PlayerPaymentRecorder $payments,
        private readonly RecalculatePlayerDebtService $debts,
        private readonly FinanceService $finance,
        private readonly PlayerChangeLedger $change,
    ) {}

    public function cancel(Transaction $transaction, ?User $user, string $reason, bool $log = true, bool $refreshPlayer = true): void
    {
        $linked = DB::transaction(function () use ($transaction, $user, $reason, $log) {
            $this->lockGroups([$transaction]);

            // Read again, locked: a double submit must not cancel (and replace)
            // twice, even when both requests reach this line at once (MySQL).
            if (Transaction::whereKey($transaction->id)->lockForUpdate()->value('archived')) {
                throw ValidationException::withMessages(['reason' => __('validation.transaction_already_cancelled')]);
            }

            if ($refusal = $this->change->cancelRefusal($transaction)) {
                throw ValidationException::withMessages(['reason' => $refusal]);
            }

            $linked = $this->change->release($transaction);

            $this->archive($transaction, $user, $reason, $log);
            // A payment made with change and its change_applied expense leave together.
            $linked->each(fn (Transaction $other) => $this->archive($other, $user, $reason, $log));

            return $linked;
        });

        // Rows tied to a subscription are covered by the observer; a payment on
        // the player alone (debt, donation, change) only moves the player here.
        if ($refreshPlayer) {
            $this->refreshPlayers([$transaction, ...$linked->all()]);
        }
    }

    /** Archive one row; the observer locks closed seasons and recomputes balances and debt. */
    private function archive(Transaction $transaction, ?User $user, string $reason, bool $log): void
    {
        $transaction->update([
            'archived' => true,
            'cancelled_at' => now(),
            'cancelled_by' => $user?->id,
            'cancel_reason' => $reason,
        ]);

        if ($log) {
            // No free text in the log: the reason stays on the row.
            ActivityRecorder::record($user, ActivityAction::TRANSACTION_CANCELLED, $transaction, [
                'amount' => (float) $transaction->amount,
            ]);
        }
    }

    /**
     * Recompute the debt and change of each distinct player the given rows belong to.
     *
     * @param  iterable<Transaction>  $transactions
     */
    private function refreshPlayers(iterable $transactions): void
    {
        $ids = collect($transactions)
            ->filter(fn (Transaction $tx) => $tx->related_entity_type === 'Player' && $tx->related_entity_id)
            ->pluck('related_entity_id')
            ->unique();

        Player::whereIn('id', $ids)->get()->each(fn (Player $player) => $this->debts->forPlayer($player));
    }

    /**
     * Cancel several at once. Rows in a closed season, and change already
     * given back or used (or the payment it came from), are left alone and
     * counted rather than failing the batch; already-cancelled ones are
     * ignored. A change pair, and a payment with its change, leave whole.
     *
     * @param  list<int>  $ids
     * @return array{0: int, 1: int, 2: int} [cancelled, skipped (closed season), refused (settled change)]
     */
    public function cancelMany(array $ids, ?User $user, string $reason): array
    {
        $transactions = Transaction::whereIn('id', $ids)->where('archived', false)->get();
        $closedYears = FiscalYear::where('status', 'closed')
            ->whereIn('year', $transactions->pluck('fiscal_year')->filter()->unique())
            ->pluck('year')
            ->all();
        [$skipped, $cancellable] = $transactions->partition(fn (Transaction $tx) => in_array((int) $tx->fiscal_year, $closedYears, true));

        [$cancellable, $refused] = DB::transaction(function () use ($cancellable, $user, $reason) {
            $this->lockGroups($cancellable);

            // Read again, locked: a row another request cancelled meanwhile is
            // left alone (no second reason, no second log entry).
            $live = Transaction::whereKey($cancellable->modelKeys())->where('archived', false)
                ->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $cancellable = $cancellable->filter(fn (Transaction $tx) => in_array((int) $tx->id, $live, true))->values();

            // Checked here, with the change rows locked: a give-back landing
            // meanwhile either is seen now or waits for this batch. The batch
            // counts as gone: a group's change leaves with its last payment.
            $leaving = $cancellable->map(fn (Transaction $tx) => (int) $tx->id)->values()->all();
            [$refused, $cancellable] = $cancellable->partition(fn (Transaction $tx) => $this->change->cancelRefusal($tx, $leaving) !== null);

            // The change ledger undoes its part; a change pair joins the batch whole.
            $leaving = $cancellable->map(fn (Transaction $tx) => (int) $tx->id)->values()->all();
            $linked = $cancellable->flatMap(fn (Transaction $tx) => $this->change->release($tx, $leaving)->all());
            $cancellable = (new EloquentCollection([...$cancellable->all(), ...$linked->all()]))->unique('id')->values();

            // One query instead of one observer round per row; totals are
            // recomputed once below.
            Transaction::whereKey($cancellable->modelKeys())->where('archived', false)->update([
                'archived' => true,
                'cancelled_at' => now(),
                'cancelled_by' => $user?->id,
                'cancel_reason' => $reason,
            ]);

            foreach ($cancellable as $transaction) {
                ActivityRecorder::record($user, ActivityAction::TRANSACTION_CANCELLED, $transaction, [
                    'amount' => (float) $transaction->amount,
                ]);
            }

            $this->finance->recomputeAccountBalances();
            FiscalYear::whereIn('id', $cancellable->pluck('fiscal_year_id')->filter()->unique())
                ->get()
                ->each(fn (FiscalYear $year) => $this->finance->recomputeYear($year));
            PlayerSubscription::whereIn('id', $cancellable->pluck('player_subscription_id')->filter()->unique())
                ->get()
                ->each(fn (PlayerSubscription $sub) => $this->debts->forSubscription($sub));

            return [$cancellable, $refused->count()];
        });

        $this->refreshPlayers($cancellable);

        return [$cancellable->count(), $skipped->count(), $refused];
    }

    /** Cancel a general transaction and record its corrected copy, in one go. */
    public function replace(Transaction $original, array $attributes, ?User $user, string $reason): Transaction
    {
        $this->assertNotChangeLocked($original);

        return DB::transaction(function () use ($original, $attributes, $user, $reason) {
            $this->cancel($original, $user, $reason);

            // No new file chosen: the copy keeps the original's receipt.
            if (empty($attributes['receipt_filename'])) {
                $attributes['receipt_filename'] = $original->receipt_filename;
                $attributes['receipt_url'] = $original->getRawOriginal('receipt_url');
            }

            $copy = Transaction::create([
                ...$attributes,
                'recorded_by_user_id' => $user?->id,
                'replaces_transaction_id' => $original->id,
                'payment_group' => $original->payment_group,
            ]);

            ActivityRecorder::record($user, ActivityAction::TRANSACTION_RECORDED, $copy, [
                'amount' => (float) $copy->amount,
                'type' => $copy->transaction_type,
            ]);

            return $copy;
        });
    }

    /**
     * Cancel a player payment and record its correction through the payment
     * paths, so the subscription split and the debt stay right.
     *
     * When this line takes the hand-over's change along (see
     * PlayerChangeLedger::changeLeavingWith()), change_amount sets that change
     * again (owner 2026-12-19: lower it, 0 removes it, or raise it); without
     * it the change stays as it was. Other lines ignore it.
     *
     * @param  array{amount: float|string, change_amount?: float|string|null, payment_method?: ?string, description?: ?string, finance_account_id?: int|string|null, transaction_date?: ?string}  $copy
     * @return list<Transaction>
     */
    public function replacePlayerPayment(Transaction $original, Player $player, array $copy, ?User $user, string $reason): array
    {
        $this->assertNotChangeLocked($original);

        // The payment paths only write player income: an expense or a general
        // row linked to a player would come back as income (the Correct page fixes those).
        if (! $original->is_player_payment) {
            throw new InvalidArgumentException("Transaction #{$original->id} is not a player payment.");
        }

        // Change from this payment already given back or used: the payment stays
        // (cancel() checks again, locked). The message sits on the amount field.
        if ($refusal = $this->change->cancelRefusal($original)) {
            throw ValidationException::withMessages(['amount' => $refusal]);
        }

        $created = DB::transaction(function () use ($original, $player, $copy, $user, $reason) {
            // Read under the locks cancel() takes (the whole group, ascending
            // id), so the choices below cannot go stale.
            $this->lockGroups([$original]);
            $groupChange = $this->change->changeLinesOf($original);
            // The hand-over gave its surplus as a donation: the correction's surplus stays one.
            $groupDonation = $original->payment_group !== null && Transaction::query()
                ->where('payment_group', $original->payment_group)
                ->where('category', 'donation')
                ->where('archived', false)
                ->whereKeyNot($original->id)
                ->exists();

            // One event for the edit (PAYMENT_EDITED below), not a cancellation plus a new payment.
            $this->cancel($original, $user, $reason, log: false, refreshPlayer: false);

            // The typed amount is this line's payment, never the cash handed over.
            // Change that left with it (the group's last payment) is recorded again:
            // the typed change when the form sent one, else the same amount, so the
            // player is owed exactly what they were before.
            $keptChange = $groupChange->isEmpty() ? collect() : Transaction::whereKey($groupChange->pluck('id'))->where('archived', true)->get();
            $typedChange = $copy['change_amount'] ?? null;
            $reChange = $keptChange->isNotEmpty() && $typedChange !== null && $typedChange !== ''
                ? round(max(0.0, (float) $typedChange), 2)
                : round((float) $keptChange->sum('amount'), 2);
            // A surplus is change owed by default (owner rule), a donation only
            // when the original hand-over chose one.
            $surplus = $groupDonation ? PlayerPaymentRecorder::SURPLUS_DONATION : PlayerPaymentRecorder::SURPLUS_CHANGE;

            $amount = (float) $copy['amount'];
            $method = $copy['payment_method'] ?? null;
            $description = $copy['description'] ?? null;
            $userId = $user?->id;
            $accountId = ! empty($copy['finance_account_id']) ? (int) $copy['finance_account_id'] : $original->finance_account_id;
            // The correction keeps the day the money came in, unless the form changed it.
            $date = ! empty($copy['transaction_date']) ? Carbon::parse($copy['transaction_date']) : $original->transaction_date;

            // When the typed amount itself goes beyond what is due, its surplus and the
            // kept change are one change line (one live change row for the hand-over).
            $merge = fn (float $due) => $reChange > 0 && PlayerChangeLedger::cents($amount) > PlayerChangeLedger::cents($due);

            if ($original->category === 'subscription' && $original->player_subscription_id) {
                $sub = PlayerSubscription::find($original->player_subscription_id);
                $created = [];
                if ($sub) {
                    // amount_paid was recomputed (minus the cancelled row) by the observer.
                    $sub->refresh();
                    if ($merge((float) $sub->remaining_amount)) {
                        $amount = round($amount + $reChange, 2);
                        $reChange = 0.0;
                    }
                    $created = $this->payments->subscription($sub, $player, $amount, $method, $description, $userId, $accountId, $date, $surplus);
                }
            } elseif ($original->category === 'debt_payment' && ! $original->player_subscription_id) {
                $due = (float) $this->payments->unpaidOldestFirst($player)->sum(fn (PlayerSubscription $sub) => (float) $sub->remaining_amount);
                if ($merge($due)) {
                    $amount = round($amount + $reChange, 2);
                    $reChange = 0.0;
                }
                $created = $this->payments->debt($player, $amount, $method, $description, $userId, $accountId, $date, $surplus);
            } else {
                $created = [$this->payments->playerLevel($player, $original->category, $amount, $method, $description, $userId, $accountId, $date)];
            }

            if ($reChange > 0) {
                $created[] = $this->payments->change($player, $reChange, $method, $description, $userId, $accountId, $date);
            }

            if ($created !== []) {
                $link = ['replaces_transaction_id' => $original->id];
                // Only a real group: an original paid alone must not wipe the
                // group a split correction has just given its new rows.
                if ($original->payment_group) {
                    $link['payment_group'] = $original->payment_group;
                }
                $createdIds = array_map(fn (Transaction $t) => $t->id, $created);
                Transaction::whereKey($createdIds)->update($link);
                // A change row follows its line into the group.
                if ($original->payment_group) {
                    PlayerChangeOwed::whereIn('source_transaction_id', $createdIds)->update(['payment_group' => $original->payment_group]);
                }
                // The change recorded again replaces the change line cancelled with the payment.
                if ($keptChange->isNotEmpty()) {
                    $newChangeIds = collect($created)->where('category', Transaction::CHANGE_OWED)->pluck('id');
                    Transaction::whereKey($newChangeIds)->update(['replaces_transaction_id' => $keptChange->first()->id]);
                }

                ActivityRecorder::record($user, ActivityAction::PAYMENT_EDITED, $created[0], [
                    'amount' => round(array_sum(array_map(fn (Transaction $t) => (float) $t->amount, $created)), 2),
                ]);
            }

            return $created;
        });

        // Read again: the observer already wrote this player (another instance)
        // mid-way, and a stale copy whose values match would skip the save.
        $this->debts->forPlayer($player->refresh());

        return $created;
    }

    /**
     * Lock these rows and every live line of their payment groups, in
     * ascending id order, before anything reads siblings or change: two
     * cancels touching one group (both halves of a change pair, two lines of
     * one hand-over) then queue instead of deadlocking or leaving a group's
     * change with no live payment (MySQL; a no-op on SQLite).
     *
     * @param  iterable<Transaction>  $transactions
     */
    private function lockGroups(iterable $transactions): void
    {
        $ids = collect($transactions)->map(fn (Transaction $tx) => (int) $tx->id)->all();
        if ($ids === []) {
            return;
        }

        $groups = Transaction::whereKey($ids)->whereNotNull('payment_group')->distinct()->pluck('payment_group')->all();
        $lineIds = $groups === [] ? [] : Transaction::query()
            ->whereIn('payment_group', $groups)
            ->where('archived', false)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // One locking read by primary key, ascending: every request takes the locks in the same order.
        Transaction::whereKey(array_values(array_unique([...$ids, ...$lineIds])))
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');
    }

    /** A change line is paired by the ledger: cancel it, never copy or edit its money. */
    private function assertNotChangeLocked(Transaction $transaction): void
    {
        if ($transaction->isChangeLocked()) {
            throw ValidationException::withMessages(['amount' => __('validation.change_line_locked')]);
        }
    }
}
