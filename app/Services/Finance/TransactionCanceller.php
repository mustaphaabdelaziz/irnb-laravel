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
            // Read again, locked: a row another request cancelled meanwhile is
            // left alone (no second reason, no second log entry).
            $live = Transaction::whereKey($cancellable->modelKeys())->where('archived', false)
                ->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $cancellable = $cancellable->filter(fn (Transaction $tx) => in_array((int) $tx->id, $live, true))->values();

            // Checked here, with the change rows locked: a give-back landing
            // meanwhile either is seen now or waits for this batch.
            [$refused, $cancellable] = $cancellable->partition(fn (Transaction $tx) => $this->change->cancelRefusal($tx) !== null);

            // The change ledger undoes its part; a change pair joins the batch whole.
            $linked = $cancellable->flatMap(fn (Transaction $tx) => $this->change->release($tx)->all());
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
     * @param  array{amount: float|string, payment_method?: ?string, description?: ?string, finance_account_id?: int|string|null, transaction_date?: ?string}  $copy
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
            // The payment left change: cancel() takes that change along, and the
            // correction keeps the choice, its surplus is change again (not a donation).
            $surplus = $this->change->changeLineOf($original)
                ? PlayerPaymentRecorder::SURPLUS_CHANGE
                : PlayerPaymentRecorder::SURPLUS_DONATION;

            // One event for the edit (PAYMENT_EDITED below), not a cancellation plus a new payment.
            $this->cancel($original, $user, $reason, log: false, refreshPlayer: false);

            $amount = (float) $copy['amount'];
            $method = $copy['payment_method'] ?? null;
            $description = $copy['description'] ?? null;
            $userId = $user?->id;
            $accountId = ! empty($copy['finance_account_id']) ? (int) $copy['finance_account_id'] : $original->finance_account_id;
            // The correction keeps the day the money came in, unless the form changed it.
            $date = ! empty($copy['transaction_date']) ? Carbon::parse($copy['transaction_date']) : $original->transaction_date;

            if ($original->category === 'subscription' && $original->player_subscription_id) {
                $sub = PlayerSubscription::find($original->player_subscription_id);
                // amount_paid was recomputed (minus the cancelled row) by the observer.
                $created = $sub
                    ? $this->payments->subscription($sub->refresh(), $player, $amount, $method, $description, $userId, $accountId, $date, $surplus)
                    : [];
            } elseif ($original->category === 'debt_payment' && ! $original->player_subscription_id) {
                $created = $this->payments->debt($player, $amount, $method, $description, $userId, $accountId, $date, $surplus);
            } else {
                $created = [$this->payments->playerLevel($player, $original->category, $amount, $method, $description, $userId, $accountId, $date)];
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

    /** A change line is paired by the ledger: cancel it, never copy or edit its money. */
    private function assertNotChangeLocked(Transaction $transaction): void
    {
        if ($transaction->isChangeLocked()) {
            throw ValidationException::withMessages(['amount' => __('validation.change_line_locked')]);
        }
    }
}
