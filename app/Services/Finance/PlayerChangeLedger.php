<?php

namespace App\Services\Finance;

use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerChangeSettlement;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
