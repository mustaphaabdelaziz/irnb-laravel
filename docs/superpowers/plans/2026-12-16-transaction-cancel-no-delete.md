# Transactions Cancelled, Never Deleted: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Nobody (superadmin included) can delete a financial transaction. "Delete" becomes "cancel": a required reason, plus an optional corrected copy. Cancelled rows stay visible and traceable.

**Architecture:** A new `TransactionCanceller` service becomes the only way a transaction leaves the books. It archives the row with who/when/why, and when asked it records a corrected copy linked through `replaces_transaction_id`. Player payments go through `PlayerPaymentRecorder`; other transactions go through the general store path. Every delete route, the finance-reset tool and the delete code paths go away. A model guard and a code-scan test keep it that way.

**Tech Stack:** Laravel 13 (PHP 8.x, PHPUnit attributes), Inertia + Vue 3 `<script setup>`, vue-i18n flat dotted keys (`resources/js/i18n/{ar,fr,en}.json`), SQLite dev DB (MariaDB/PostgreSQL for dry runs).

**Spec:** `docs/superpowers/specs/2026-12-16-transaction-cancel-no-delete-design.md`

## Global Constraints

- No code path may delete a `transactions` row. Cancel = `archived = true` + `cancelled_at`, `cancelled_by`, `cancel_reason`.
- Reason: required, `string`, max 500.
- A transaction in a closed season cannot be cancelled: the existing `TransactionObserver::saving` throws `ClosedFiscalYearException`. Keep relying on it.
- The cancel right is the existing Transactions → `delete` right (route overrides in `config/permissions.php`). A corrected copy additionally needs Transactions → `add`.
- The activity log never stores free text (owner decision 2026-11-20). The reason lives only in `transactions.cancel_reason`, not in log properties. *This deviates from the spec wording "reason in the properties" and is intentional.*
- Coach-locked transactions (`CoachPayment::locksTransaction`) can be cancelled but never get a copy, and a category edit on one stays in place, because `coach_payments` points at the transaction id.
- Player payments (`is_player_payment`, see Task 1) are corrected only through the player paths. The general form never creates a general copy of one.
- On the general edit form, a player payment's amount change goes through the player path. Its type/category changes stay in-place edits (the player path cannot change them).
- Arabic UI words: «إلغاء» (cancel), «ملغاة» (cancelled), «سارية» (active). Every new UI string is added to `ar.json`, `fr.json` and `en.json`. Run `npm run i18n:check`.
- The permanent-delete button on players is **not** disabled in advance. The server refuses with a flash instead (simplification of spec §4, YAGNI).
- Work in a worktree: `git worktree add D:/irnb-tx-cancel -b feat/tx-cancel main`. Copy `vendor/` and `node_modules/` from `D:/irnb-laravel` (no junctions), then `copy .env`, `php artisan config:clear` and `npm run build` once. Stage explicit files only, never `git add -A`.
- PHP tests: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter <Name>`. If you see "Cached config detected", run `php artisan config:clear`. Never run two test processes at once.

## File Map

| File | Responsibility |
|---|---|
| `database/migrations/2026_12_16_100001_add_cancellation_to_transactions.php` | new columns + backfill |
| `app/Models/Transaction.php` | fillable/casts, `cancelledBy()`, `is_player_payment` accessor |
| `app/Exceptions/TransactionDeletionForbidden.php` | thrown on any Eloquent delete |
| `app/Observers/TransactionObserver.php` | `deleting` throws it |
| `app/Services/Finance/TransactionCanceller.php` | cancel / cancelMany / replace / replacePlayerPayment |
| `app/Http/Requests/Transaction/CancelTransactionRequest.php` | reason + optional copy rules |
| `app/Http/Controllers/TransactionController.php` | cancel, bulkCancel, correct, edit-replaces, state filter |
| `app/Http/Controllers/PlayerTransactionController.php` | cancel (replaces destroy); update via canceller |
| `app/Http/Controllers/FiscalYearController.php`, `app/Models/FiscalYear.php` | no purge, no delete with rows |
| `app/Http/Controllers/PlayerController.php` | refuse permanent delete with transactions |
| `app/Console/Commands/FixSubscriptionBilling.php` | archive bills instead of deleting |
| `app/Services/Finance/TransactionHistory.php` | cancellation block gets reason + column fallback |
| Finance reset files (deleted) | see Task 5 |
| `resources/js/Components/Finance/CancelTransactionModal.vue` | one modal: single, bulk, player copy |
| `resources/js/Pages/Transactions/{Index,Show,Correct}.vue`, `Partials/TransactionForm.vue` | UI |
| `resources/js/Pages/Players/Show.vue` | remove → cancel modal |
| `resources/js/Pages/Finance/Settings.vue` | reset card removed |
| `resources/help/{ar,fr,en}/finance/*.md` | Help Center |

---

### Task 1: Cancellation columns, backfill, model

**Files:**
- Create: `database/migrations/2026_12_16_100001_add_cancellation_to_transactions.php`
- Modify: `app/Models/Transaction.php`
- Test: `tests/Feature/TransactionCancellationSchemaTest.php`

**Interfaces:**
- Produces: columns `cancelled_at` (datetime), `cancelled_by` (FK users, nullOnDelete), `cancel_reason` (string 500); `Transaction::cancelledBy(): BelongsTo`; accessor `$transaction->is_player_payment` (bool); const `Transaction::PLAYER_PAYMENT_CATEGORIES`; fillable now includes `replaces_transaction_id`, `cancelled_at`, `cancelled_by`, `cancel_reason`.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TransactionCancellationSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function tx(array $extra = []): Transaction
    {
        return Transaction::create([
            'amount' => 100, 'transaction_date' => '2026-03-01', 'transaction_type' => 'income',
            'category' => 'donation', 'payment_method' => 'cash', 'status' => 'Paid',
        ] + $extra);
    }

    private function runBackfill(): void
    {
        $migration = require database_path('migrations/2026_12_16_100001_add_cancellation_to_transactions.php');
        (fn () => $this->backfill())->call($migration);
    }

    #[Test]
    public function the_cancellation_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('transactions', ['cancelled_at', 'cancelled_by', 'cancel_reason']));
    }

    #[Test]
    public function backfill_takes_who_and_when_from_the_cancel_log(): void
    {
        $user = User::factory()->admin()->create();
        $tx = $this->tx();
        $tx->update(['archived' => true]);
        ActivityRecorder::record($user, ActivityAction::TRANSACTION_CANCELLED, $tx, ['amount' => 100.0]);

        $this->runBackfill();

        $row = DB::table('transactions')->find($tx->id);
        $this->assertSame($user->id, (int) $row->cancelled_by);
        $this->assertNotNull($row->cancelled_at);
        $this->assertSame('—', $row->cancel_reason);
    }

    #[Test]
    public function backfill_falls_back_to_the_replacement_then_the_row_clock(): void
    {
        $recorder = User::factory()->admin()->create();
        $replaced = $this->tx();
        $replaced->update(['archived' => true]);
        $this->tx(['replaces_transaction_id' => $replaced->id, 'recorded_by_user_id' => $recorder->id]);
        $silent = $this->tx();
        $silent->update(['archived' => true]);

        $this->runBackfill();

        $this->assertSame($recorder->id, (int) DB::table('transactions')->find($replaced->id)->cancelled_by);
        $silentRow = DB::table('transactions')->find($silent->id);
        $this->assertNull($silentRow->cancelled_by);
        $this->assertNotNull($silentRow->cancelled_at);
    }

    #[Test]
    public function live_rows_are_not_backfilled(): void
    {
        $live = $this->tx();

        $this->runBackfill();

        $this->assertNull(DB::table('transactions')->find($live->id)->cancelled_at);
    }

    #[Test]
    public function a_player_payment_is_recognised(): void
    {
        $this->assertTrue($this->tx(['related_entity_type' => 'Player', 'related_entity_id' => 1, 'category' => 'subscription'])->is_player_payment);
        $this->assertFalse($this->tx(['related_entity_type' => 'Player', 'related_entity_id' => 1, 'category' => 'equipment'])->is_player_payment);
        $this->assertFalse($this->tx(['category' => 'donation'])->is_player_payment);
    }
}
```

The `related_entity_id => 1` row may hit a players FK. If it does, create a player with the factory used in `tests/Feature/PlayerPaymentFlowTest.php` and use its id instead.

- [ ] **Step 2: Run it and check it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter TransactionCancellationSchemaTest`
Expected: FAIL (columns missing / migration file not found).

- [ ] **Step 3: Write the migration**

First check the activity table name with `grep -n "table" app/Models/ActivityLog.php`. The default is `activity_logs`; use whatever the model says.

```php
<?php

use App\Models\Transaction;
use App\Services\Activity\ActivityAction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Transactions are cancelled, never deleted (spec 2026-12-16): who, when and
 * why are kept on the row. Rows cancelled before this get who/when from the
 * activity log, else from their replacement, else their own clock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 500)->nullable();
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cancelled_at', 'cancel_reason']);
        });
    }

    private function backfill(): void
    {
        $morph = (new Transaction)->getMorphClass();

        DB::table('transactions')->where('archived', true)->whereNull('cancelled_at')
            ->select(['id', 'updated_at'])
            ->chunkById(500, function ($rows) use ($morph) {
                foreach ($rows as $row) {
                    $log = DB::table('activity_logs')
                        ->where('subject_type', $morph)
                        ->where('subject_id', $row->id)
                        ->where('action', ActivityAction::TRANSACTION_CANCELLED)
                        ->orderByDesc('id')
                        ->first(['user_id', 'occurred_at']);
                    $replacement = $log ? null : DB::table('transactions')
                        ->where('replaces_transaction_id', $row->id)
                        ->orderBy('id')
                        ->first(['recorded_by_user_id', 'created_at']);

                    $userId = $log->user_id ?? $replacement->recorded_by_user_id ?? null;
                    if ($userId && ! DB::table('users')->where('id', $userId)->exists()) {
                        $userId = null;
                    }

                    DB::table('transactions')->where('id', $row->id)->update([
                        'cancelled_at' => $log->occurred_at ?? $replacement->created_at ?? $row->updated_at,
                        'cancelled_by' => $userId,
                        'cancel_reason' => '—',
                    ]);
                }
            });
    }
};
```

- [ ] **Step 4: Update the model**

In `app/Models/Transaction.php`:
- Add to `$fillable` after `'archived',`: `'replaces_transaction_id', 'cancelled_at', 'cancelled_by', 'cancel_reason',`
- Add to `casts()`: `'cancelled_at' => 'datetime',`
- Add below the class constants:

```php
    /** Categories the player page records; such rows are corrected there, through the payment paths. */
    public const PLAYER_PAYMENT_CATEGORIES = ['subscription', 'donation', 'debt_payment'];
```

- Add the relation and the accessor (after `receivedBy()`):

```php
    /** Who cancelled it (null when unknown, or for a live transaction). */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * A payment taken on the player page: its correction must go through
     * PlayerPaymentRecorder (subscription split, «دفع دين»), so debts stay right.
     */
    protected function isPlayerPayment(): Attribute
    {
        return Attribute::make(get: fn ($value, array $attributes) => ($attributes['related_entity_type'] ?? null) === 'Player'
            && ! empty($attributes['related_entity_id'])
            && (! empty($attributes['player_subscription_id'])
                || in_array($attributes['category'] ?? null, self::PLAYER_PAYMENT_CATEGORIES, true)));
    }
```

- [ ] **Step 5: Run the tests and check they pass**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter TransactionCancellationSchemaTest`
Expected: PASS (5 tests).

- [ ] **Step 6: Commit**

```bash
git add database/migrations/2026_12_16_100001_add_cancellation_to_transactions.php app/Models/Transaction.php tests/Feature/TransactionCancellationSchemaTest.php
git commit -m "feat(finance): cancellation columns on transactions, backfilled from the log"
```

---

### Task 2: TransactionCanceller service

**Files:**
- Create: `app/Services/Finance/TransactionCanceller.php`
- Modify: `lang/ar/validation.php`, `lang/fr/validation.php`, `lang/en/validation.php` (add one key each)
- Test: `tests/Feature/TransactionCancellerTest.php`

**Interfaces:**
- Consumes: Task 1 columns, `is_player_payment`.
- Produces:
  - `cancel(Transaction $transaction, ?User $user, string $reason, bool $log = true): void`. Throws `ValidationException` (key `reason`) when already cancelled, and `ClosedFiscalYearException` (from the observer) in a closed season.
  - `cancelMany(array $ids, ?User $user, string $reason): array{0: int, 1: int}`, returning [cancelled, skipped closed-season].
  - `replace(Transaction $original, array $attributes, ?User $user, string $reason): Transaction`. `$attributes` are fillable copy fields, with category slug and receipt already resolved.
  - `replacePlayerPayment(Transaction $original, Player $player, array $copy, ?User $user, string $reason): list<Transaction>`. `$copy` keys: `amount` (required), `payment_method`, `description`, `finance_account_id`, `transaction_date` (all optional).

- [ ] **Step 1: Write the failing test**

Copy the player and subscription setup helpers (`makePlayer`, `makeSub`, `pay` or their equivalents) from `tests/Feature/DeleteTransactionDebtTest.php`, keeping their exact bodies. The tests below call them `makePlayer()`, `makeSub(Player, float)` and `pay(PlayerSubscription, float)`. If that file names them differently, rename them here to match.

```php
<?php

namespace Tests\Feature;

use App\Exceptions\ClosedFiscalYearException;
use App\Models\FiscalYear;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Finance\TransactionCanceller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TransactionCancellerTest extends TestCase
{
    use RefreshDatabase;

    // makePlayer(), makeSub(), pay(): copied from DeleteTransactionDebtTest.

    private function canceller(): TransactionCanceller
    {
        return app(TransactionCanceller::class);
    }

    private function tx(float $amount = 100, string $date = '2026-03-01', array $extra = []): Transaction
    {
        return Transaction::create([
            'amount' => $amount, 'transaction_date' => $date, 'transaction_type' => 'income',
            'category' => 'donation', 'payment_method' => 'cash', 'status' => 'Paid',
        ] + $extra);
    }

    #[Test]
    public function cancel_archives_with_who_when_why_and_logs_without_the_reason(): void
    {
        $user = User::factory()->admin()->create();
        $tx = $this->tx();

        $this->canceller()->cancel($tx, $user, 'Duplicate entry');

        $tx->refresh();
        $this->assertTrue($tx->archived);
        $this->assertSame($user->id, $tx->cancelled_by);
        $this->assertSame('Duplicate entry', $tx->cancel_reason);
        $this->assertNotNull($tx->cancelled_at);
        $log = DB::table('activity_logs')->where('action', ActivityAction::TRANSACTION_CANCELLED)->first();
        $this->assertNotNull($log);
        $this->assertStringNotContainsString('Duplicate', (string) $log->properties);
    }

    #[Test]
    public function a_second_cancel_is_refused(): void
    {
        $tx = $this->tx();
        $this->canceller()->cancel($tx, null, 'once');

        $this->expectException(ValidationException::class);
        $this->canceller()->cancel(Transaction::find($tx->id), null, 'twice');
    }

    #[Test]
    public function a_closed_season_cannot_be_cancelled(): void
    {
        $tx = $this->tx(date: '2025-10-01');
        FiscalYear::where('year', $tx->fiscal_year)->update(['status' => 'closed']);

        $this->expectException(ClosedFiscalYearException::class);
        $this->canceller()->cancel($tx->fresh(), null, 'late');
    }

    #[Test]
    public function replace_records_a_linked_copy_that_keeps_the_receipt_file(): void
    {
        $user = User::factory()->admin()->create();
        $tx = $this->tx(100, '2026-03-01', ['payment_group' => 'g-1', 'receipt_filename' => 'receipts/a.pdf']);

        $copy = $this->canceller()->replace($tx, [
            'title' => 'Fixed', 'amount' => 150, 'transaction_date' => '2026-03-01',
            'transaction_type' => 'income', 'category' => 'donation',
            'finance_category_id' => $tx->finance_category_id,
        ], $user, 'Wrong amount');

        $this->assertTrue($tx->fresh()->archived);
        $this->assertSame($tx->id, $copy->replaces_transaction_id);
        $this->assertSame('g-1', $copy->payment_group);
        $this->assertSame('receipts/a.pdf', $copy->receipt_filename);
        $this->assertSame($user->id, $copy->recorded_by_user_id);
        $this->assertSame('150.00', $copy->amount);
    }

    #[Test]
    public function replace_player_payment_resplits_and_fixes_the_debt(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);
        $payment = $this->pay($sub, 1200);

        $created = $this->canceller()->replacePlayerPayment($payment, $player, ['amount' => 500], null, 'Typo');

        $this->assertTrue($payment->fresh()->archived);
        $this->assertSame('Typo', $payment->fresh()->cancel_reason);
        $this->assertSame($payment->id, $created[0]->fresh()->replaces_transaction_id);
        $this->assertSame(1500.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function cancel_many_skips_closed_season_rows_and_stores_the_reason(): void
    {
        // Seasons are keyed by end year: 2026-10-01 is season 2027, 2025-10-01 season 2026.
        $open = $this->tx(date: '2026-10-01');
        $closed = $this->tx(date: '2025-10-01');
        FiscalYear::where('year', $closed->fiscal_year)->update(['status' => 'closed']);

        [$done, $skipped] = $this->canceller()->cancelMany([$open->id, $closed->id], null, 'Cleanup');

        $this->assertSame([1, 1], [$done, $skipped]);
        $this->assertSame('Cleanup', $open->fresh()->cancel_reason);
        $this->assertFalse($closed->fresh()->archived);
    }
}
```

- [ ] **Step 2: Run it and check it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter TransactionCancellerTest`
Expected: FAIL ("Class App\Services\Finance\TransactionCanceller not found").

- [ ] **Step 3: Write the service**

The recreate logic is copied **from `PlayerTransactionController::update`**, the body inside its `DB::transaction`. Task 3 removes it from there.

```php
<?php

namespace App\Services\Finance;

use App\Models\FiscalYear;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\FinanceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only way a transaction leaves the books: cancelled (kept, with who,
 * when and why), never deleted. A corrected copy may replace it and points
 * back at it through replaces_transaction_id.
 */
class TransactionCanceller
{
    public function __construct(
        private readonly PlayerPaymentRecorder $payments,
        private readonly RecalculatePlayerDebtService $debts,
        private readonly FinanceService $finance,
    ) {}

    public function cancel(Transaction $transaction, ?User $user, string $reason, bool $log = true): void
    {
        DB::transaction(function () use ($transaction, $user, $reason, $log) {
            // Read again: a double submit must not cancel (and replace) twice.
            if (Transaction::whereKey($transaction->id)->value('archived')) {
                throw ValidationException::withMessages(['reason' => __('validation.transaction_already_cancelled')]);
            }

            // The observer locks closed seasons and recomputes balances and debt.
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
        });
    }

    /**
     * Cancel several at once. Rows in a closed season are skipped and counted
     * rather than failing the batch; already-cancelled ones are ignored.
     *
     * @param  list<int>  $ids
     * @return array{0: int, 1: int} [cancelled, skipped]
     */
    public function cancelMany(array $ids, ?User $user, string $reason): array
    {
        $transactions = Transaction::whereIn('id', $ids)->where('archived', false)->get();
        $closedYears = FiscalYear::where('status', 'closed')
            ->whereIn('year', $transactions->pluck('fiscal_year')->filter()->unique())
            ->pluck('year')
            ->all();
        [$skipped, $cancellable] = $transactions->partition(fn (Transaction $tx) => in_array((int) $tx->fiscal_year, $closedYears, true));

        DB::transaction(function () use ($cancellable, $user, $reason) {
            // One query instead of one observer round per row; totals are
            // recomputed once below.
            Transaction::whereIn('id', $cancellable->modelKeys())->update([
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
        });

        return [$cancellable->count(), $skipped->count()];
    }

    /** Cancel a general transaction and record its corrected copy, in one go. */
    public function replace(Transaction $original, array $attributes, ?User $user, string $reason): Transaction
    {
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
        $created = DB::transaction(function () use ($original, $player, $copy, $user, $reason) {
            // One event for the edit (PAYMENT_EDITED below), not a cancellation plus a new payment.
            $this->cancel($original, $user, $reason, log: false);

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
                    ? $this->payments->subscription($sub->refresh(), $player, $amount, $method, $description, $userId, $accountId, $date)
                    : [];
            } elseif ($original->category === 'debt_payment' && ! $original->player_subscription_id) {
                $created = $this->payments->debt($player, $amount, $method, $description, $userId, $accountId, $date);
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
                Transaction::whereKey(array_map(fn (Transaction $t) => $t->id, $created))->update($link);

                ActivityRecorder::record($user, ActivityAction::PAYMENT_EDITED, $created[0], [
                    'amount' => round(array_sum(array_map(fn (Transaction $t) => (float) $t->amount, $created)), 2),
                ]);
            }

            return $created;
        });

        $this->debts->forPlayer($player);

        return $created;
    }
}
```

Check before running: `PlayerPaymentRecorder::debt()` must accept a trailing `?DateTimeInterface $date` the way `subscription()` and `playerLevel()` do. The current `update()` already passes `$date` to it, so it should.

- [ ] **Step 4: Add the validation message**

In each `lang/{ar,fr,en}/validation.php`, next to `coach_payment_amount_locked`, add:
- ar: `'transaction_already_cancelled' => 'هذه المعاملة ملغاة من قبل.',`
- fr: `'transaction_already_cancelled' => 'Cette transaction est déjà annulée.',`
- en: `'transaction_already_cancelled' => 'This transaction is already cancelled.',`

- [ ] **Step 5: Run the tests and check they pass**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter TransactionCancellerTest`
Expected: PASS (6 tests).

- [ ] **Step 6: Commit**

```bash
git add app/Services/Finance/TransactionCanceller.php lang/ar/validation.php lang/fr/validation.php lang/en/validation.php tests/Feature/TransactionCancellerTest.php
git commit -m "feat(finance): TransactionCanceller, the one way a transaction leaves the books"
```

---

### Task 3: Cancel routes replace delete routes

**Files:**
- Create: `app/Http/Requests/Transaction/CancelTransactionRequest.php`
- Modify: `routes/web.php:273-275,317-319`, `config/permissions.php:68-81`, `app/Http/Controllers/TransactionController.php`, `app/Http/Controllers/PlayerTransactionController.php`
- Modify tests: `ActivityMoneyEventsTest`, `ClosedSeasonLockTest` (route calls only), `Coaches/CoachLinkedRecordsLockTest`, `DeleteTransactionDebtTest`, `MultiSubscriptionPaymentTest`, `PlayerPaymentFlowTest`, `TransactionBulkDeleteAndFiscalYearDeleteTest` (bulk part), `TransactionHistoryTest`, `TransactionShowTraceTest`
- Test: `tests/Feature/TransactionCancelRoutesTest.php`

**Interfaces:**
- Consumes: `TransactionCanceller` (Task 2).
- Produces routes:
  - `POST transactions.cancel` `{reason, with_copy?, ...StoreTransactionRequest fields when with_copy}`
  - `POST transactions.bulkCancel` `{ids[], reason}`
  - `GET transactions.correct?reason=` (Inertia `Transactions/Correct`, props `transaction`, `reason`, plus `formOptions`)
  - `POST players.transactions.cancel` `{reason, with_copy?, amount, payment_method, description, finance_account_id}`
- Flash keys (added to i18n in Task 7): `flash.transaction_archived` (kept), `flash.transactions_archived` and `flash.transactions_archived_some_skipped` (kept), new `flash.transaction_replaced`, `flash.transaction_edit_replaced`, `flash.transaction_already_cancelled`, `flash.transaction_copy_player_page`, `flash.transaction_copy_coach_locked`.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Models\FinanceCategory;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TransactionCancelRoutesTest extends TestCase
{
    use RefreshDatabase;

    // makePlayer(), makeSub(), pay(): copied from DeleteTransactionDebtTest.

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function userWith(array $permissions): User
    {
        $role = Role::factory()->create(['permissions' => $permissions]);

        return User::factory()->create([
            'privileges' => ['user'], 'approved' => true, 'email_verified_at' => now(), 'role_id' => $role->id,
        ]);
    }

    private function tx(array $extra = []): Transaction
    {
        return Transaction::create([
            'title' => 'Gift', 'amount' => 100, 'transaction_date' => '2026-03-01', 'transaction_type' => 'income',
            'category' => 'donation', 'payment_method' => 'cash', 'status' => 'Paid',
        ] + $extra);
    }

    private function copyFields(Transaction $tx, array $override = []): array
    {
        return [
            'title' => 'Gift fixed', 'amount' => 250, 'transaction_date' => '2026-03-01',
            'transaction_type' => 'income', 'finance_category_id' => $tx->finance_category_id,
            'payment_method' => 'cash',
        ] + $override;
    }

    #[Test]
    public function no_route_deletes_a_transaction(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (in_array('DELETE', $route->methods(), true)) {
                $this->assertStringNotContainsString('transactions', $route->uri(), $route->uri());
            }
        }
        $this->assertFalse(Route::has('transactions.destroy'));
        $this->assertFalse(Route::has('transactions.bulkDestroy'));
        $this->assertFalse(Route::has('players.transactions.destroy'));
    }

    #[Test]
    public function cancel_needs_a_reason(): void
    {
        $tx = $this->tx();

        $this->actingAs($this->admin())->post(route('transactions.cancel', $tx), [])
            ->assertSessionHasErrors('reason');
        $this->assertFalse($tx->fresh()->archived);
    }

    #[Test]
    public function cancel_without_copy_keeps_the_row_with_its_reason(): void
    {
        $tx = $this->tx();

        $this->actingAs($this->admin())->post(route('transactions.cancel', $tx), ['reason' => 'Duplicate'])
            ->assertRedirect()->assertSessionHas('success', 'flash.transaction_archived');

        $this->assertDatabaseHas('transactions', ['id' => $tx->id, 'archived' => true, 'cancel_reason' => 'Duplicate']);
    }

    #[Test]
    public function cancel_with_copy_records_the_corrected_transaction(): void
    {
        $tx = $this->tx();

        $response = $this->actingAs($this->admin())->post(route('transactions.cancel', $tx), [
            'reason' => 'Wrong amount', 'with_copy' => true, ...$this->copyFields($tx),
        ]);

        $copy = Transaction::where('replaces_transaction_id', $tx->id)->firstOrFail();
        $response->assertRedirect(route('transactions.show', $copy))->assertSessionHas('success', 'flash.transaction_replaced');
        $this->assertSame('250.00', $copy->amount);
        $this->assertTrue($tx->fresh()->archived);
    }

    #[Test]
    public function a_copy_needs_the_add_right_too(): void
    {
        $tx = $this->tx();
        $user = $this->userWith(['transactions' => ['view', 'delete']]);

        $this->actingAs($user)->post(route('transactions.cancel', $tx), [
            'reason' => 'x', 'with_copy' => true, ...$this->copyFields($tx),
        ])->assertForbidden();
        $this->assertFalse($tx->fresh()->archived);
    }

    #[Test]
    public function a_player_payment_gets_no_general_copy(): void
    {
        $player = $this->makePlayer();
        $payment = $this->pay($this->makeSub($player, 2000), 500);

        $this->actingAs($this->admin())->post(route('transactions.cancel', $payment), [
            'reason' => 'x', 'with_copy' => true, ...$this->copyFields($payment),
        ])->assertSessionHas('error', 'flash.transaction_copy_player_page');
        $this->assertFalse($payment->fresh()->archived);
    }

    #[Test]
    public function the_correct_page_prefills_the_original_and_the_reason(): void
    {
        $tx = $this->tx();

        $this->actingAs($this->admin())->get(route('transactions.correct', [$tx, 'reason' => 'Typo']))
            ->assertInertia(fn ($page) => $page->component('Transactions/Correct')
                ->where('transaction.id', $tx->id)->where('reason', 'Typo'));
    }

    #[Test]
    public function bulk_cancel_stores_one_reason_on_every_row(): void
    {
        $a = $this->tx();
        $b = $this->tx();

        $this->actingAs($this->admin())
            ->post(route('transactions.bulkCancel'), ['ids' => [$a->id, $b->id], 'reason' => 'Imported twice'])
            ->assertSessionHas('success', fn ($flash) => $flash['params']['count'] === 2);

        $this->assertSame(2, Transaction::where('cancel_reason', 'Imported twice')->count());
    }

    #[Test]
    public function the_cancel_right_is_the_delete_right(): void
    {
        $tx = $this->tx();
        $user = $this->userWith(['transactions' => ['view', 'edit']]);

        $this->actingAs($user)->post(route('transactions.cancel', $tx), ['reason' => 'x'])->assertForbidden();
    }

    #[Test]
    public function player_cancel_with_and_without_copy(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);
        $first = $this->pay($sub, 1200);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('players.transactions.cancel', [$player, $first]), [
            'reason' => 'Typo', 'with_copy' => true, 'amount' => 1000,
        ])->assertRedirect(route('players.show', $player));
        $this->assertSame(1000.0, (float) $player->fresh()->outstanding_debt);

        $copy = Transaction::where('replaces_transaction_id', $first->id)->firstOrFail();
        $this->actingAs($admin)->post(route('players.transactions.cancel', [$player, $copy]), ['reason' => 'Refund'])
            ->assertSessionHas('success', 'flash.payment_removed');
        $this->assertSame(2000.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function editing_the_amount_cancels_and_replaces(): void
    {
        $tx = $this->tx();

        $response = $this->actingAs($this->admin())->put(route('transactions.update', $tx), $this->copyFields($tx, ['title' => 'Gift']));

        $copy = Transaction::where('replaces_transaction_id', $tx->id)->firstOrFail();
        $response->assertRedirect(route('transactions.show', $copy))->assertSessionHas('success', 'flash.transaction_edit_replaced');
        $this->assertTrue($tx->fresh()->archived);
        $this->assertNotEmpty($tx->fresh()->cancel_reason);
    }

    #[Test]
    public function editing_only_the_description_stays_in_place(): void
    {
        $tx = $this->tx();

        $this->actingAs($this->admin())->put(route('transactions.update', $tx), $this->copyFields($tx, [
            'amount' => 100, 'title' => 'Gift', 'description' => 'note',
        ]))->assertRedirect(route('transactions.show', $tx));

        $this->assertFalse($tx->fresh()->archived);
        $this->assertSame('note', $tx->fresh()->description);
    }

    #[Test]
    public function a_cancelled_transaction_cannot_be_edited(): void
    {
        $tx = $this->tx();
        $tx->update(['archived' => true]);

        $this->actingAs($this->admin())->get(route('transactions.edit', $tx))
            ->assertRedirect(route('transactions.show', $tx));
    }
}
```

Before running: check the role `permissions` shape that `userWith()` callers use in `tests/Feature/TransactionBulkDeleteAndFiscalYearDeleteTest.php`, and match it. The tests above assume `['module' => ['action', ...]]`.

- [ ] **Step 2: Run it and check it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter TransactionCancelRoutesTest`
Expected: FAIL ("Route [transactions.cancel] not defined").

- [ ] **Step 3: Routes**

In `routes/web.php`, replace lines 317-319:

```php
    // Before the resource so "bulk-cancel" is not read as a {transaction} id.
    // Transactions are never deleted (spec 2026-12-16): cancelled instead, so the resource has no destroy.
    Route::post('/transactions/bulk-cancel', [TransactionController::class, 'bulkCancel'])->name('transactions.bulkCancel');
    Route::resource('transactions', TransactionController::class)->except(['destroy']);
    Route::post('/transactions/{transaction}/cancel', [TransactionController::class, 'cancel'])->name('transactions.cancel');
    Route::get('/transactions/{transaction}/correct', [TransactionController::class, 'correct'])->name('transactions.correct');
```

Replace line 275 (`players.transactions.destroy`) with:

```php
    Route::post('/players/{player}/transactions/{transaction}/cancel', [PlayerTransactionController::class, 'cancel'])->name('players.transactions.cancel');
```

- [ ] **Step 4: Permissions**

In `config/permissions.php` `overrides`, replace `'players.transactions.destroy' => ['transactions', 'delete'],` with `'players.transactions.cancel' => ['transactions', 'delete'],`. Replace `'transactions.bulkDestroy' => ['transactions', 'delete'],` with:

```php
        // Cancelling replaces deleting: the same right (spec 2026-12-16).
        'transactions.bulkCancel' => ['transactions', 'delete'],
        'transactions.cancel' => ['transactions', 'delete'],
        'transactions.correct' => ['transactions', 'delete'],
```

- [ ] **Step 5: CancelTransactionRequest**

```php
<?php

namespace App\Http\Requests\Transaction;

/**
 * Cancel a transaction: a reason, and the full transaction form when a
 * corrected copy is entered in the same step.
 */
class CancelTransactionRequest extends StoreTransactionRequest
{
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
            'with_copy' => ['nullable', 'boolean'],
            ...($this->boolean('with_copy') ? parent::rules() : []),
        ];
    }
}
```

- [ ] **Step 6: TransactionController**

Add `use App\Http\Requests\Transaction\CancelTransactionRequest;` and `use App\Services\Finance\TransactionCanceller;`.

1. Extract the attribute preparation shared by `store()` and the copy:

```php
    /**
     * The validated form as fillable attributes: category slug from the chosen
     * category, an uploaded receipt stored privately. Form-only keys dropped.
     */
    private function attributesFrom(StoreTransactionRequest $request, PrivateFileStorage $receipts): array
    {
        $validated = Arr::except($request->validated(), ['receipt', 'reason', 'with_copy']);
        $validated['category'] = Str::slug(FinanceCategory::find($validated['finance_category_id'])->name, '_');

        if ($request->hasFile('receipt')) {
            // Receipts are private: only receiptFile() serves them, behind login.
            $stored = $receipts->store($request->file('receipt'), 'receipts');
            $validated['receipt_url'] = null;
            $validated['receipt_filename'] = $stored['path'];
        }

        return $validated;
    }
```

   In `store()`, replace the first lines up to the `if ($request->hasFile('receipt')) {...}` block with:

```php
        $validated = $this->attributesFrom($request, $receipts);
        $validated['recorded_by_user_id'] = $request->user()?->id;
```

2. Delete `destroy()` and `bulkDestroy()`. Add:

```php
    /** Cancel = archive with who/when/why; optionally record the corrected copy at once. */
    public function cancel(CancelTransactionRequest $request, Transaction $transaction, TransactionCanceller $canceller, PrivateFileStorage $receipts): RedirectResponse
    {
        $reason = (string) $request->validated('reason');

        if (! $request->boolean('with_copy')) {
            $canceller->cancel($transaction, $request->user(), $reason);

            return back()->with('success', 'flash.transaction_archived');
        }

        abort_unless($request->user()?->hasPermission('transactions', 'add'), 403);
        if ($refusal = $this->copyRefusal($transaction)) {
            return back()->with('error', $refusal);
        }

        $attributes = $this->attributesFrom($request, $receipts);

        try {
            $copy = $canceller->replace($transaction, $attributes, $request->user(), $reason);
        } catch (Throwable $e) {
            // Rejected (closed season, already cancelled): no orphan upload.
            $receipts->delete($attributes['receipt_filename'] ?? null);

            throw $e;
        }

        return redirect()->route('transactions.show', $copy)->with('success', 'flash.transaction_replaced');
    }

    /** The transaction form pre-filled from the original, saved as cancel + copy. */
    public function correct(Request $request, Transaction $transaction): Response|RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('transactions', 'add'), 403);

        $refusal = $transaction->archived ? 'flash.transaction_already_cancelled' : $this->copyRefusal($transaction);
        if ($refusal) {
            return redirect()->route('transactions.show', $transaction)->with('error', $refusal);
        }

        TransactionTitle::decorate($transaction->load(TransactionTitle::RELATIONS));

        return Inertia::render('Transactions/Correct', [
            'transaction' => $transaction,
            'reason' => (string) $request->query('reason', ''),
            ...$this->formOptions($transaction),
        ]);
    }

    /** Cancel several at once, with one reason. Closed-season rows are skipped and counted. */
    public function bulkCancel(Request $request, TransactionCanceller $canceller): RedirectResponse
    {
        $validated = $request->validate([
            // exists on the array itself: one whereIn query, not one per id.
            'ids' => ['required', 'array', 'min:1', 'max:500', 'exists:transactions,id'],
            'ids.*' => ['integer', 'distinct'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        [$count, $skipped] = $canceller->cancelMany($validated['ids'], $request->user(), $validated['reason']);
        $params = ['count' => $count, 'skipped' => $skipped];

        return back()->with(
            $count === 0 ? 'error' : 'success',
            ['key' => $skipped === 0 ? 'flash.transactions_archived' : 'flash.transactions_archived_some_skipped', 'params' => $params],
        );
    }

    /**
     * Why this transaction cannot get a general corrected copy (a flash key),
     * or null when it can. A player payment is corrected on the player page;
     * a coach payment points at this row and must not move.
     */
    private function copyRefusal(Transaction $transaction): ?string
    {
        return match (true) {
            $transaction->is_player_payment => 'flash.transaction_copy_player_page',
            CoachPayment::locksTransaction($transaction) => 'flash.transaction_copy_coach_locked',
            default => null,
        };
    }

    /**
     * Does this edit change the money? Then it cancels and replaces instead of
     * editing in place. A player payment: the amount only (its type and
     * category are fixed by the payment path).
     */
    private function changesMoney(Transaction $transaction, array $validated): bool
    {
        $amount = CoachLedger::cents($validated['amount']) !== CoachLedger::cents($transaction->amount);

        if ($transaction->is_player_payment) {
            return $amount;
        }

        return $amount
            || $validated['transaction_type'] !== $transaction->transaction_type
            || (int) $validated['finance_category_id'] !== (int) $transaction->finance_category_id;
    }
```

3. In `edit()`, add as the first lines:

```php
        if ($transaction->archived) {
            return redirect()->route('transactions.show', $transaction)->with('error', 'flash.transaction_already_cancelled');
        }
```

   Change its return type to `Response|RedirectResponse`.

4. In `update()`: add `TransactionCanceller $canceller` to the signature (last parameter). Right after `$this->assertCoachPaymentKept($transaction, $validated);`, add:

```php
        if ($transaction->archived) {
            return redirect()->route('transactions.show', $transaction)->with('error', 'flash.transaction_already_cancelled');
        }
```

   After the `$validated['category'] = ...` line, add:

```php
        // Money changed: the original is cancelled and a corrected copy recorded (spec 2026-12-16).
        if (! CoachPayment::locksTransaction($transaction) && $this->changesMoney($transaction, $validated)) {
            $reason = UiLang::get('tx.cancel_reason_edit');

            if ($transaction->is_player_payment) {
                $player = Player::findOrFail($transaction->related_entity_id);
                $created = $canceller->replacePlayerPayment($transaction, $player, Arr::only($validated, [
                    'amount', 'payment_method', 'description', 'finance_account_id', 'transaction_date',
                ]), $request->user(), $reason);
                $target = $created[0] ?? $transaction;
            } else {
                $target = $canceller->replace($transaction, $this->attributesFrom($request, $receipts), $request->user(), $reason);
            }

            return redirect()->route('transactions.show', $target)->with('success', 'flash.transaction_edit_replaced');
        }
```

   Then remove the duplicated receipt handling: this branch must run **before** the existing `if ($request->hasFile('receipt'))` block in `update()`, so it never stores the upload twice. In the player-payment branch the uploaded receipt is not used, which is acceptable. Never open the player-payment branch with a receipt stored.

- [ ] **Step 7: PlayerTransactionController**

Add `use App\Services\Finance\TransactionCanceller;` and `use App\Support\UiLang;`. Replace the whole `update()` and `destroy()` with:

```php
    /** The fields of a corrected player payment. */
    private const COPY_RULES = [
        'amount' => ['required', 'numeric', 'min:0.01'],
        'payment_method' => ['nullable', 'string', 'max:255'],
        'description' => ['nullable', 'string'],
    ];

    private function copyRules(): array
    {
        return self::COPY_RULES + [
            'finance_account_id' => ['nullable', 'integer', Rule::exists('finance_accounts', 'id')->where('is_active', true)],
        ];
    }

    /** Edit = cancel + recreate through the payment paths (reason «تعديل»). */
    public function update(Request $request, Player $player, Transaction $transaction, TransactionCanceller $canceller): RedirectResponse
    {
        $this->assertTransactionBelongsToPlayer($transaction, $player);
        $validated = $request->validate($this->copyRules());

        $canceller->replacePlayerPayment($transaction, $player, $validated, $request->user(), UiLang::get('tx.cancel_reason_edit'));

        return redirect()->route('players.show', $player)->with('success', 'flash.payment_updated');
    }

    /** Cancel a payment (never delete), with a reason; optionally record its correction. */
    public function cancel(Request $request, Player $player, Transaction $transaction, TransactionCanceller $canceller): RedirectResponse
    {
        $this->assertTransactionBelongsToPlayer($transaction, $player);
        $withCopy = $request->boolean('with_copy');
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            ...($withCopy ? $this->copyRules() : []),
        ]);

        if ($withCopy) {
            abort_unless($request->user()?->hasPermission('transactions', 'add'), 403);
            $canceller->replacePlayerPayment($transaction, $player, $validated, $request->user(), $validated['reason']);

            return redirect()->route('players.show', $player)->with('success', 'flash.payment_updated');
        }

        $canceller->cancel($transaction, $request->user(), $validated['reason']);
        app(RecalculatePlayerDebtService::class)->forPlayer($player);

        return redirect()->route('players.show', $player)->with('success', 'flash.payment_removed');
    }
```

Remove imports left unused (`PlayerSubscription` is still used by `resolvePlayerSubscription`, so keep it).

- [ ] **Step 8: Update existing tests to the new routes**

In every file listed under **Modify tests**, replace:
- `->delete(route('transactions.destroy', X))` → `->post(route('transactions.cancel', X), ['reason' => 'test'])`
- `->post(route('transactions.bulkDestroy'), ['ids' => ...])` → `->post(route('transactions.bulkCancel'), ['ids' => ..., 'reason' => 'test'])`
- `->delete(route('players.transactions.destroy', [P, X]))` → `->post(route('players.transactions.cancel', [P, X]), ['reason' => 'test'])`

Where a test asserts `assertRedirect(route('transactions.index'))` after a single cancel, change it to `assertRedirect()`: cancel now goes back. Where a test asserts the second cancel of the same row "records nothing" (`ActivityMoneyEventsTest` ~356-374), the second call now returns a validation error. Assert `->assertSessionHasErrors('reason')` and keep the "one log row" assertion. Rename test methods saying `delete` to say `cancel`.

- [ ] **Step 9: Run the focused tests and check they pass**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "TransactionCancelRoutesTest|ActivityMoneyEventsTest|ClosedSeasonLockTest|CoachLinkedRecordsLockTest|DeleteTransactionDebtTest|MultiSubscriptionPaymentTest|PlayerPaymentFlowTest|TransactionBulkDeleteAndFiscalYearDeleteTest|TransactionHistoryTest|TransactionShowTraceTest|TransactionCorrectionLinkTest|TransactionEditHistoryTest"`
Expected: PASS. A failure in `TransactionEditHistoryTest` or `TransactionCorrectionLinkTest` that edits an **amount** in place expects old behaviour. Change that test to edit a non-money field (description), or assert the new cancel-and-replace result.

- [ ] **Step 10: Commit**

```bash
git add routes/web.php config/permissions.php app/Http/Requests/Transaction/CancelTransactionRequest.php app/Http/Controllers/TransactionController.php app/Http/Controllers/PlayerTransactionController.php tests/Feature/TransactionCancelRoutesTest.php <each modified test file>
git commit -m "feat(finance): cancel with reason and optional corrected copy replaces delete"
```

---

### Task 4: No deletion through code

**Files:**
- Create: `app/Exceptions/TransactionDeletionForbidden.php`, `tests/Unit/NoTransactionDeletesTest.php`
- Modify: `app/Observers/TransactionObserver.php:71-76`, `app/Console/Commands/FixSubscriptionBilling.php:62-75`, `tests/Feature/Console/FixSubscriptionBillingTest.php`, `tests/Feature/ClosedSeasonLockTest.php:79-80`, `tests/Feature/ReceiptPrintTest.php:177`, `tests/Feature/SubscriptionBillingTest.php:173-185`, `tests/Feature/TransactionRevisionSchemaTest.php:44-52`

**Interfaces:**
- Produces: `App\Exceptions\TransactionDeletionForbidden extends \LogicException`.

- [ ] **Step 1: Write the failing tests**

`tests/Unit/NoTransactionDeletesTest.php`:

```php
<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** No app code may delete transactions rows (spec 2026-12-16): they are cancelled. */
class NoTransactionDeletesTest extends TestCase
{
    private const PATTERNS = [
        '/Transaction::[^;]*->delete\(\)/s',
        "/table\\(\\s*['\"]transactions['\"]\\s*\\)[^;]*->delete\\(\\)/s",
        '/[tT]ransactions\(\)[^;]*->delete\(\)/s',
    ];

    #[Test]
    public function no_app_file_deletes_transactions(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app'));
        $hits = [];

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            foreach (self::PATTERNS as $pattern) {
                if (preg_match($pattern, $code)) {
                    $hits[] = $file->getPathname();
                }
            }
        }

        $this->assertSame([], $hits);
    }
}
```

Add to `tests/Feature/TransactionCancellerTest.php`:

```php
    #[Test]
    public function an_eloquent_delete_is_forbidden(): void
    {
        $tx = $this->tx();

        $this->expectException(\App\Exceptions\TransactionDeletionForbidden::class);
        $tx->delete();
    }
```

- [ ] **Step 2: Run them and check they fail**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "NoTransactionDeletesTest|an_eloquent_delete_is_forbidden"`
Expected: FAIL. The scan lists `FixSubscriptionBilling.php`, `FinanceResetService.php` and `FiscalYearController.php`. Fixing the last two is Tasks 5 and 6, so the scan stays red until Task 6. Only `an_eloquent_delete_is_forbidden` must pass in this task.

- [ ] **Step 3: Exception and observer guard**

`app/Exceptions/TransactionDeletionForbidden.php`:

```php
<?php

namespace App\Exceptions;

use LogicException;

/** Transactions are cancelled, never deleted (spec 2026-12-16). */
class TransactionDeletionForbidden extends LogicException
{
    public function __construct()
    {
        parent::__construct('Transactions are never deleted: cancel them instead (TransactionCanceller).');
    }
}
```

In `TransactionObserver::deleting`, replace the body with:

```php
        throw new TransactionDeletionForbidden;
```

Add `use App\Exceptions\TransactionDeletionForbidden;`. Leave the `deleted()` hook as is, since it is harmless.

- [ ] **Step 4: FixSubscriptionBilling archives instead of deleting**

Replace step 3 of the command (the `if ($this->option('force')) { (clone $billsQuery)->delete(); ...`):

```php
        if ($this->option('force')) {
            // Never deleted (spec 2026-12-16): the bills are cancelled, which takes
            // them out of every total exactly as deleting did.
            (clone $billsQuery)->where('archived', false)->update([
                'archived' => true,
                'cancelled_at' => now(),
                'cancel_reason' => 'finance:fix-subscription-billing',
            ]);
            $this->info("Cancelled {$billCount} bill transaction(s).");
        } else {
            $this->warn("[dry-run] Would cancel {$billCount} bill transaction(s). Re-run with --force.");
        }
```

In `FixSubscriptionBillingTest`, change assertions that a bill is gone (`assertDatabaseMissing('transactions', ...)`, `Transaction::count()` drops, `assertNull(Transaction::find(...))`) into checks that the bill is archived with that reason, e.g. `$this->assertTrue($bill->fresh()->archived)`. Read each assertion; keep every other expectation.

- [ ] **Step 5: Fix the tests that deleted directly**

- `ClosedSeasonLockTest` line 79: `$this->expectException(ClosedFiscalYearException::class);` → `$this->expectException(\App\Exceptions\TransactionDeletionForbidden::class);`.
- `ReceiptPrintTest` line 177: `$transaction->delete();` → `\Illuminate\Support\Facades\DB::table('transactions')->where('id', $transaction->id)->delete();`. This simulates a row lost outside the app, so the verify page still says "deleted". Tests are not scanned.
- `SubscriptionBillingTest` `deleting_a_payment_lowers_amount_paid_and_raises_debt`: rename it to `cancelling_a_payment_lowers_amount_paid_and_raises_debt` and replace `$payment->delete();` with `$payment->update(['archived' => true]);`.
- `TransactionRevisionSchemaTest::revisions_are_deleted_with_their_transaction`: replace `$tx->delete();` with `\Illuminate\Support\Facades\DB::table('transactions')->where('id', $tx->id)->delete();`. The FK cascade is still worth proving.

- [ ] **Step 6: Run the tests and check they pass**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "TransactionCancellerTest|FixSubscriptionBillingTest|ClosedSeasonLockTest|ReceiptPrintTest|SubscriptionBillingTest|TransactionRevisionSchemaTest"`
Expected: PASS. `NoTransactionDeletesTest` still lists 2 files, which Tasks 5 and 6 fix.

- [ ] **Step 7: Commit**

```bash
git add app/Exceptions/TransactionDeletionForbidden.php app/Observers/TransactionObserver.php app/Console/Commands/FixSubscriptionBilling.php tests/Unit/NoTransactionDeletesTest.php tests/Feature/TransactionCancellerTest.php tests/Feature/Console/FixSubscriptionBillingTest.php tests/Feature/ClosedSeasonLockTest.php tests/Feature/ReceiptPrintTest.php tests/Feature/SubscriptionBillingTest.php tests/Feature/TransactionRevisionSchemaTest.php
git commit -m "feat(finance): forbid deleting a transaction in code"
```

---

### Task 5: Remove the Finance reset

**Files:**
- Delete: `app/Services/Finance/FinanceResetService.php`, `app/Http/Controllers/FinanceResetController.php`, `app/Console/Commands/ResetFinance.php`, `tests/Feature/FinanceResetTest.php`, `tests/Feature/Coaches/CoachFinanceResetTest.php`
- Modify: `routes/web.php:655` (+ its `use` line), `config/activity.php:74`, `resources/js/Pages/Finance/Settings.vue`, the controller that renders `Finance/Settings` (find it: `grep -rn "Finance/Settings" app`), `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/FinanceResetRemovedTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** "Start fresh" deleted every transaction; nothing may do that any more (spec 2026-12-16). */
class FinanceResetRemovedTest extends TestCase
{
    #[Test]
    public function the_reset_route_and_command_are_gone(): void
    {
        $this->assertFalse(Route::has('finance.reset'));
        $this->assertArrayNotHasKey('finance:reset', Artisan::all());
        $this->assertFalse(class_exists(\App\Services\Finance\FinanceResetService::class));
    }
}
```

- [ ] **Step 2: Run it and check it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter FinanceResetRemovedTest`
Expected: FAIL.

- [ ] **Step 3: Remove everything**

```bash
git rm app/Services/Finance/FinanceResetService.php app/Http/Controllers/FinanceResetController.php app/Console/Commands/ResetFinance.php tests/Feature/FinanceResetTest.php tests/Feature/Coaches/CoachFinanceResetTest.php
```

- In `routes/web.php`, delete the `finance.reset` route line and `use App\Http\Controllers\FinanceResetController;`.
- In `config/activity.php`, delete `'finance.reset' => ActivityAction::FINANCE_RESET,`. **Keep** the `ActivityAction::FINANCE_RESET` constant and the `activity.action.finance_reset` i18n key: old log rows still show that label.
- In `resources/js/Pages/Finance/Settings.vue`, delete the reset script (the `resetTyped`/`resetMismatch` refs and the function that posts to `finance.reset`, around line 96) and the danger-zone card in the template (around lines 236-251). Delete any prop used only by that card, and the matching prop in the PHP controller that renders the page.
- In `ar.json`, `fr.json` and `en.json`, delete the keys `finance_reset_button`, `finance_reset_coach_note`, `finance_reset_desc`, `finance_reset_mismatch`, `finance_reset_prompt`, `finance_reset_title` and `flash.finance_reset_done`.
- Run `grep -rn "finance.reset\|FinanceReset\|finance_reset_\|resetTyped" app routes resources/js config tests`. Expected: no hits (`activity.action.finance_reset` and `FINANCE_RESET` are allowed).

- [ ] **Step 4: Run the tests and check they pass**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "FinanceResetRemovedTest|FinanceSettings|Activity"` then `npm run i18n:check`
Expected: PASS / OK.

- [ ] **Step 5: Commit**

```bash
git add routes/web.php config/activity.php resources/js/Pages/Finance/Settings.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/FinanceResetRemovedTest.php <settings controller if changed>
git commit -m "feat(finance): remove the finance reset — transactions are never wiped"
```

(The `git rm` in Step 3 already staged the deletions.)

---

### Task 6: Fiscal-year and player permanent delete refuse when transactions exist

**Files:**
- Modify: `app/Models/FiscalYear.php:67-71`, `app/Http/Controllers/FiscalYearController.php:74-91`, `app/Http/Controllers/PlayerController.php:660-670,782-795,1240-1300`, `resources/js/i18n/{ar,fr,en}.json`
- Modify test: `tests/Feature/TransactionBulkDeleteAndFiscalYearDeleteTest.php` (fiscal-year part)
- Test: `tests/Feature/NoDeleteWithTransactionsTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\Player;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NoDeleteWithTransactionsTest extends TestCase
{
    use RefreshDatabase;

    // makePlayer(): copied from DeleteTransactionDebtTest.

    private function cancelledTx(array $extra = []): Transaction
    {
        $tx = Transaction::create([
            'amount' => 100, 'transaction_date' => '2026-03-01', 'transaction_type' => 'income',
            'category' => 'donation', 'payment_method' => 'cash', 'status' => 'Paid',
        ] + $extra);
        $tx->update(['archived' => true]);

        return $tx;
    }

    #[Test]
    public function a_season_holding_only_cancelled_rows_is_not_deleted(): void
    {
        $tx = $this->cancelledTx();
        $year = FiscalYear::where('year', $tx->fiscal_year)->firstOrFail();

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('finance.years.destroy', $year))
            ->assertSessionHas('error');

        $this->assertNotNull($year->fresh());
        $this->assertNotNull($tx->fresh());
    }

    #[Test]
    public function a_player_with_a_cancelled_payment_is_not_permanently_deleted(): void
    {
        $player = $this->makePlayer();
        $this->cancelledTx(['related_entity_type' => 'Player', 'related_entity_id' => $player->id]);

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('players.forceDelete', $player))
            ->assertSessionHas('error', 'flash.player_has_transactions');

        $this->assertNotNull(Player::find($player->id));
    }

    #[Test]
    public function bulk_permanent_delete_is_all_or_nothing(): void
    {
        $clean = $this->makePlayer();
        $paid = $this->makePlayer();
        $this->cancelledTx(['related_entity_type' => 'Player', 'related_entity_id' => $paid->id]);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('players.bulkForceDelete'), ['ids' => [$clean->id, $paid->id]])
            ->assertSessionHas('error', 'flash.player_has_transactions');

        $this->assertNotNull(Player::find($clean->id));
    }

    #[Test]
    public function a_player_without_transactions_is_still_deleted(): void
    {
        $player = $this->makePlayer();

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('players.forceDelete', $player))
            ->assertSessionHas('success');

        $this->assertNull(Player::find($player->id));
    }
}
```

Before running: `players.forceDelete` may require the player to be archived first. Check `forceDelete` and the existing tests (`grep -rn "players.forceDelete" tests | head -3`) and copy their setup, e.g. `$player->update(['archived' => true])`.

- [ ] **Step 2: Run it and check it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter NoDeleteWithTransactionsTest`
Expected: FAIL.

- [ ] **Step 3: Fiscal year**

`FiscalYear::isDeletable()`:

```php
    public function isDeletable(): bool
    {
        // Any transaction, cancelled ones included: they are never deleted (spec 2026-12-16).
        return ! $this->isClosed() && ! $this->ownTransactions()->exists();
    }
```

In `FiscalYearController::destroy`, delete the purge line and its comment. The transaction body becomes `$fiscalYear->delete();`. Update the docblock: "Remove an empty year (typically one created by mistake): open and holding no transaction at all."

i18n `flash.fiscal_year_not_empty`:
- ar: `"لا يمكن حذف السنة المالية {year}: إنها مغلقة أو تحتوي على معاملات (حتى الملغاة منها)."`
- fr: `"Impossible de supprimer l'exercice {year} : il est clôturé ou contient des transactions (même annulées)."`
- en: `"Season {year} cannot be deleted: it is closed or holds transactions (cancelled ones included)."`

In `TransactionBulkDeleteAndFiscalYearDeleteTest`, a test expecting a season with only archived rows to be deleted (and its rows purged) must now expect refusal. Change its assertions to match the new test above.

- [ ] **Step 4: Player permanent delete**

In `PlayerController`, replace `closedSeasonHolding()` and `seasonClosed()` with:

```php
    /**
     * Does any of these players have a transaction, cancelled ones included?
     * Then they cannot be permanently deleted: transactions are never deleted
     * and must keep pointing at a real player (spec 2026-12-16). Archive instead.
     *
     * @param  array<int, int>  $playerIds
     */
    private function holdsTransactions(array $playerIds): bool
    {
        return Transaction::query()
            ->where('related_entity_type', 'Player')
            ->whereIn('related_entity_id', $playerIds)
            ->exists();
    }

    private function hasTransactions(): RedirectResponse
    {
        return back()->with('error', 'flash.player_has_transactions');
    }
```

In `forceDelete()` and `bulkForceDelete()`, replace the `if ($season = $this->closedSeasonHolding(...)) { return $this->seasonClosed($season); }` blocks with `if ($this->holdsTransactions([$player->id])) { return $this->hasTransactions(); }` and `if ($this->holdsTransactions($ids)) { return $this->hasTransactions(); }`. Update the bulk comment to "All or nothing: one player with a transaction stops the batch."

In `permanentlyDelete()`, delete the whole `$payments` / `$seasons` / recompute block (no transaction can exist now). Update the docblock: "Callers check holdsTransactions() first." Remove imports left unused (`FinanceService`, `FiscalPeriod` if unused elsewhere in the file: check with grep).

Existing tests for the closed-season refusal (`grep -rn "season_closed" tests`) that used players with payments: change them to expect `flash.player_has_transactions`.

i18n `flash.player_has_transactions`:
- ar: `"لا يمكن حذف هذا اللاعب نهائياً: لديه معاملات مالية (حتى الملغاة). يمكنك أرشفته."`
- fr: `"Ce joueur ne peut pas être supprimé définitivement : il a des transactions (même annulées). Vous pouvez l'archiver."`
- en: `"This player cannot be permanently deleted: they have transactions (cancelled ones included). You can archive them."`

- [ ] **Step 5: Run the tests and check they pass**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "NoDeleteWithTransactionsTest|NoTransactionDeletesTest|TransactionBulkDeleteAndFiscalYearDeleteTest|PlayerForceDelete|PlayerDelete|FiscalYear"` then `npm run i18n:check`
Expected: PASS, including `NoTransactionDeletesTest`, which is now green.

- [ ] **Step 6: Commit**

```bash
git add app/Models/FiscalYear.php app/Http/Controllers/FiscalYearController.php app/Http/Controllers/PlayerController.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/NoDeleteWithTransactionsTest.php tests/Feature/TransactionBulkDeleteAndFiscalYearDeleteTest.php <other adjusted tests>
git commit -m "feat(finance): seasons and players holding transactions are never deleted"
```

---

### Task 7: List state filter, cancellation data, i18n

**Files:**
- Modify: `app/Http/Controllers/TransactionController.php` (`index`, `export`, `statsQuery`, `applyFilters`, `show`), `app/Services/Finance/TransactionHistory.php:128-145`, `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/TransactionStateFilterTest.php`

**Interfaces:**
- Produces: query param `state` (`active` default | `cancelled`), echoed in `filters.state`. Index rows carry `is_player_payment` (bool) and `replacements` (`[{id, replaces_transaction_id}]`). Show prop `transaction.is_player_payment`. `cancellation` gains `reason: ?string`.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TransactionStateFilterTest extends TestCase
{
    use RefreshDatabase;

    private function tx(float $amount, bool $cancelled = false): Transaction
    {
        $tx = Transaction::create([
            'title' => 'T'.$amount, 'amount' => $amount, 'transaction_date' => now()->toDateString(),
            'transaction_type' => 'income', 'category' => 'donation', 'payment_method' => 'cash', 'status' => 'Paid',
        ]);
        if ($cancelled) {
            $tx->update(['archived' => true, 'cancelled_at' => now(), 'cancel_reason' => 'Dup']);
        }

        return $tx;
    }

    #[Test]
    public function the_list_shows_active_rows_by_default_and_cancelled_on_demand(): void
    {
        $live = $this->tx(100);
        $gone = $this->tx(40, cancelled: true);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('transactions.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('transactions.data.0.id', $live->id)
                ->count('transactions.data', 1));

        $this->actingAs($admin)->get(route('transactions.index', ['state' => 'cancelled']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.state', 'cancelled')
                ->where('transactions.data.0.id', $gone->id)
                ->where('transactions.data.0.cancel_reason', 'Dup')
                ->count('transactions.data', 1));
    }

    #[Test]
    public function the_show_page_gives_the_reason(): void
    {
        $gone = $this->tx(40, cancelled: true);

        $this->actingAs(User::factory()->admin()->create())->get(route('transactions.show', $gone))
            ->assertInertia(fn (Assert $page) => $page->where('cancellation.reason', 'Dup'));
    }
}
```

- [ ] **Step 2: Run it and check it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter TransactionStateFilterTest`
Expected: FAIL.

- [ ] **Step 3: Controller**

- In `index()`, `export()` and `statsQuery()`: replace `Transaction::query()->where('archived', false)` with `Transaction::query()`. In `export()` the chain becomes `Transaction::query()->with([...])` without `->where('archived', false)`.
- At the top of `applyFilters()`, add:

```php
        // Active by default; «ملغاة» lists the cancelled ones, never mixed in.
        $query->where('archived', $request->input('state') === 'cancelled');
```

- In `index()`: in the `with([...])` list add `'replacements:id,replaces_transaction_id'`. Change the `through` callback to `fn (Transaction $transaction) => TransactionTitle::decorate($transaction)->append('is_player_payment')`. Then add `'state'` to the single-value echo: `ListFilter::echo($request, self::LIST_FILTER_SPECS, ['search', 'date_from', 'date_to', 'state'])`.
- In `show()`: after `TransactionTitle::decorate($transaction);`, add `$transaction->append('is_player_payment');`.

- [ ] **Step 4: TransactionHistory::cancellation**

```php
    public static function cancellation(Transaction $transaction, array $entries): ?array
    {
        if (! $transaction->archived) {
            return null;
        }

        $entries = collect($entries);
        $replaced = $entries->firstWhere('type', 'replaced');
        $source = $entries->last(fn (array $e) => $e['type'] === 'cancelled') ?? $replaced;

        return [
            // The log first (it knows an impersonator); else the row's own columns, else its clock.
            'at' => $source['at'] ?? $transaction->cancelled_at?->format('Y-m-d H:i') ?? $transaction->updated_at?->format('Y-m-d H:i'),
            'user' => $source['user'] ?? $transaction->cancelledBy?->fullname,
            'as_user' => $source['as_user'] ?? null,
            'reason' => $transaction->cancel_reason,
            'replaced_by' => array_column($replaced['links'] ?? [], 'id'),
        ];
    }
```

Update the `@return` docblock shape to include `reason: ?string`.

- [ ] **Step 5: i18n keys (ar / fr / en)**

Add these keys to each file (alphabetical position, flat dotted keys):

| key | ar | fr | en |
|---|---|---|---|
| `tx.cancel` | إلغاء المعاملة | Annuler la transaction | Cancel transaction |
| `tx.cancel_title` | إلغاء المعاملة | Annuler la transaction | Cancel the transaction |
| `tx.cancel_bulk_title` | إلغاء {count} معاملة | Annuler {count} transactions | Cancel {count} transactions |
| `tx.cancel_hint` | لا تُحذف المعاملة أبدًا: تبقى ظاهرة كملغاة مع السبب واسمك والتاريخ. | Une transaction n'est jamais supprimée : elle reste visible comme annulée, avec le motif, votre nom et la date. | A transaction is never deleted: it stays visible as cancelled, with the reason, your name and the date. |
| `tx.cancel_reason` | سبب الإلغاء | Motif de l'annulation | Reason for cancelling |
| `tx.cancel_reason_edit` | تعديل | Modification | Edit |
| `tx.cancel_with_copy` | إدخال المعاملة الصحيحة بدلها | Saisir la transaction corrigée à la place | Enter the corrected transaction instead |
| `tx.cancel_confirm` | إلغاء المعاملة | Annuler la transaction | Cancel transaction |
| `tx.cancel_continue` | متابعة إلى المعاملة الصحيحة | Continuer vers la transaction corrigée | Continue to the corrected transaction |
| `tx.correct_title` | تصحيح المعاملة #{id} | Corriger la transaction n°{id} | Correct transaction #{id} |
| `tx.correct_hint` | تُلغى المعاملة الأصلية وتُسجَّل هذه بدلها عند الحفظ. | La transaction d'origine est annulée et celle-ci enregistrée à sa place à l'enregistrement. | On save, the original is cancelled and this one recorded in its place. |
| `tx.correct_save` | إلغاء الأصلية وحفظ الصحيحة | Annuler l'originale et enregistrer la corrigée | Cancel the original and save the correction |
| `tx.state_active` | سارية | Actives | Active |
| `tx.state_cancelled` | ملغاة | Annulées | Cancelled |
| `tx.cancelled_badge` | ملغاة | Annulée | Cancelled |
| `tx.replaced_by` | حلّت محلها #{id} | Remplacée par n°{id} | Replaced by #{id} |
| `tx_show.cancel_reason` | السبب: {reason} | Motif : {reason} | Reason: {reason} |
| `flash.transaction_replaced` | أُلغيت المعاملة وسُجّلت المعاملة الصحيحة بدلها. | La transaction a été annulée et la transaction corrigée enregistrée. | The transaction was cancelled and the corrected one recorded. |
| `flash.transaction_edit_replaced` | تغيّر المبلغ أو النوع أو الفئة: أُلغيت الأصلية وسُجّلت هذه بدلها. | Montant, type ou catégorie modifié : l'originale a été annulée et celle-ci enregistrée à sa place. | Amount, type or category changed: the original was cancelled and this one recorded in its place. |
| `flash.transaction_already_cancelled` | هذه المعاملة ملغاة من قبل. | Cette transaction est déjà annulée. | This transaction is already cancelled. |
| `flash.transaction_copy_player_page` | تُصحَّح دفعات اللاعبين من صفحة اللاعب. | Les paiements des joueurs se corrigent depuis la page du joueur. | Player payments are corrected from the player's page. |
| `flash.transaction_copy_coach_locked` | هذه المعاملة مرتبطة بدفعة مدرب: يمكن إلغاؤها فقط. | Cette transaction est liée à un paiement d'entraîneur : elle peut seulement être annulée. | This transaction is tied to a coach payment: it can only be cancelled. |

Also check the existing `flash.transaction_archived`, `flash.transactions_archived`, `flash.transactions_archived_some_skipped`, `flash.payment_removed`, `tx.delete_*` and the roles UI label of the `delete` right for transactions (`grep -n "\"perm\.\|permission" resources/js/i18n/ar.json | grep -i delete`). Wherever the text says «حذف» / "supprim" / "delete" about transactions, reword it to cancel («إلغاء» / "annul" / "cancel"). If the right's label is shared by all modules, add a per-module override only when the grid already supports one. Otherwise leave it and note it in the final report.

Use a small node script or careful Edit calls. Keep each JSON file valid and sorted the way it already is.

- [ ] **Step 6: Run the tests and check they pass**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "TransactionStateFilterTest|TransactionsIndexTest|TransactionShowTraceTest|TransactionHistoryTest"` then `npm run i18n:check`
Expected: PASS / OK.

- [ ] **Step 7: Commit**

```bash
git add app/Http/Controllers/TransactionController.php app/Services/Finance/TransactionHistory.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/TransactionStateFilterTest.php
git commit -m "feat(finance): cancelled transactions behind a status filter, reason on the page"
```

---

### Task 8: Cancel modal, Transactions list and page

**Files:**
- Create: `resources/js/Components/Finance/CancelTransactionModal.vue`
- Modify: `resources/js/Pages/Transactions/Index.vue`, `resources/js/Pages/Transactions/Show.vue`

**Interfaces:**
- Consumes: routes from Task 3, props from Task 7.
- Produces: `<CancelTransactionModal :show :transaction :ids :finance-accounts @close />`
  - `transaction`: `{ id, is_player_payment, related_entity_id, amount, payment_method, finance_account_id, description }`
  - `ids`: array → bulk mode (reason only).
  - `financeAccounts`: when non-empty, a player-payment copy shows a caisse select.

- [ ] **Step 1: Write the modal**

```vue
<script setup>
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextInput from '@/Components/TextInput.vue';
import DangerButton from '@/Components/DangerButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { router, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan';
import { useFinanceAccountLabel } from '@/Composables/useFinanceAccountLabel';

// Cancelling replaces deleting (spec 2026-12-16): a reason, and optionally
// the corrected transaction. A player payment's copy is entered here; any
// other copy opens the full form (transactions.correct).
const props = defineProps({
    show: { type: Boolean, default: false },
    transaction: { type: Object, default: null },
    ids: { type: Array, default: null },
    financeAccounts: { type: Array, default: () => [] },
});
const emit = defineEmits(['close']);
const { t } = useI18n();
const { can } = useCan();
const { accountLabel } = useFinanceAccountLabel();

const isBulk = computed(() => Array.isArray(props.ids));
const playerPayment = computed(() => !isBulk.value && !!props.transaction?.is_player_payment);
const canCopy = computed(() => !isBulk.value && can('transactions', 'add'));

const form = useForm({ reason: '', with_copy: false, amount: '', payment_method: 'cash', finance_account_id: '', description: '' });

watch(() => props.show, (open) => {
    if (!open) return;
    form.reset();
    form.clearErrors();
    if (props.transaction) {
        form.amount = props.transaction.amount;
        form.payment_method = props.transaction.payment_method || 'cash';
        form.finance_account_id = props.transaction.finance_account_id || '';
        form.description = props.transaction.description || '';
    }
});

const close = () => emit('close');
const done = { preserveScroll: true, onSuccess: () => close() };

function submit() {
    if (isBulk.value) {
        form.transform((d) => ({ ids: props.ids, reason: d.reason })).post(route('transactions.bulkCancel'), done);
        return;
    }
    const id = props.transaction.id;
    if (playerPayment.value) {
        form.transform((d) => (d.with_copy
            ? { reason: d.reason, with_copy: true, amount: d.amount, payment_method: d.payment_method, finance_account_id: d.finance_account_id || null, description: d.description }
            : { reason: d.reason }))
            .post(route('players.transactions.cancel', [props.transaction.related_entity_id, id]), done);
        return;
    }
    if (form.with_copy) {
        // The full form, pre-filled; the cancel happens when it is saved.
        router.get(route('transactions.correct', { transaction: id, reason: form.reason }));
        return;
    }
    form.transform((d) => ({ reason: d.reason })).post(route('transactions.cancel', id), done);
}
</script>

<template>
    <Modal :show="show" max-width="md" @close="close">
        <form class="p-6" data-help="tx-cancel-modal" @submit.prevent="submit">
            <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">
                {{ isBulk ? t('tx.cancel_bulk_title', { count: ids.length }) : t('tx.cancel_title') }}
            </h3>
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('tx.cancel_hint') }}</p>

            <div class="mt-4 space-y-4">
                <div>
                    <InputLabel :value="t('tx.cancel_reason')" />
                    <textarea v-model="form.reason" rows="2" maxlength="500" required data-help="tx-cancel-reason"
                        class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700" />
                    <InputError :message="form.errors.reason" class="mt-1" />
                </div>

                <label v-if="canCopy" class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300" data-help="tx-cancel-with-copy">
                    <input v-model="form.with_copy" type="checkbox" class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-700" />
                    {{ t('tx.cancel_with_copy') }}
                </label>
                <InputError :message="form.errors.with_copy" />

                <template v-if="playerPayment && form.with_copy">
                    <div>
                        <InputLabel :value="t('amount')" />
                        <TextInput v-model="form.amount" type="number" step="0.01" min="0.01" class="mt-1 w-full" required />
                        <InputError :message="form.errors.amount" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('payment_method')" />
                        <select v-model="form.payment_method" class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700">
                            <option value="cash">{{ t('cash') }}</option>
                            <option value="ccp">{{ t('ccp') }}</option>
                            <option value="baridimob">{{ t('baridimob') }}</option>
                        </select>
                    </div>
                    <div v-if="financeAccounts.length">
                        <InputLabel :value="t('destination_register')" />
                        <select v-model="form.finance_account_id" class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700">
                            <option v-for="account in financeAccounts" :key="account.id" :value="account.id">{{ accountLabel(account) }}</option>
                        </select>
                        <InputError :message="form.errors.finance_account_id" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('description')" />
                        <textarea v-model="form.description" rows="2" class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700" />
                    </div>
                </template>
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <SecondaryButton type="button" @click="close">{{ t('back') }}</SecondaryButton>
                <DangerButton :disabled="form.processing || !form.reason.trim()" data-help="tx-cancel-confirm">
                    {{ form.with_copy && !playerPayment ? t('tx.cancel_continue') : t('tx.cancel_confirm') }}
                </DangerButton>
            </div>
        </form>
    </Modal>
</template>
```

Check: `DangerButton` takes a default slot and renders `type="submit"` the way `PrimaryButton` does (`resources/js/Components/DangerButton.vue`). If it renders `type="button"`, add `type="submit"`.

- [ ] **Step 2: Index.vue**

1. Import `CancelTransactionModal`. Replace the delete block (around lines 206-226) with:

```js
// --- Cancel (one, or the selection): never deleted, see CancelTransactionModal ---
const cancelling = ref(null);
const bulkCancelling = ref(false);
const isCancelledView = computed(() => stateFilter.value === 'cancelled');
```

   Keep `useBulkSelection` as it is. Delete `bulkDestroy`/`destroy`. After a bulk cancel succeeds the rows leave the list, so add `watch(() => props.transactions.data, () => clearSelection())` only if the selection does not already reset on reload (it resets on filter changes; check `useBulkSelection`).

2. Add the state filter: `const stateFilter = ref(props.filters?.state === 'cancelled' ? 'cancelled' : '');`. Add `state: stateFilter.value,` to the `useListFilters` params, and `stateFilter.value = '';` to `clearFilters()`. In the FilterBar, after the season `<label>`, add:

```vue
                <label class="min-w-0 flex-1 sm:w-36 sm:flex-none">
                    <span class="sr-only">{{ t('tx.state_cancelled') }}</span>
                    <select v-model="stateFilter" data-help="tx-filter-state" :class="fieldClass">
                        <option value="">{{ t('tx.state_active') }}</option>
                        <option value="cancelled">{{ t('tx.state_cancelled') }}</option>
                    </select>
                </label>
```

3. `canDelete` → rename to `canCancel` (same `can('transactions', 'delete')`), and also require `!isCancelledView.value` for the checkboxes and the bulk bar. On every row (phone list ~line 362 and table ~line 438):
   - trash button → `<IconButton v-if="canCancel && !tx.archived" icon="xcircle" :label="t('tx.cancel')" variant="danger" plain size="sm" … @click="cancelling = tx" />`. Keep the existing `data-help="tx-delete-first"` attribute renamed to `tx-cancel-first`, and `icon-only` where it was.
   - edit button: add `&& !tx.archived`.
   - row checkbox: add `v-if="canCancel && !tx.archived"`, or `!isCancelledView` where the table header checkbox lives.
   - title link: add `:class="tx.archived ? 'line-through decoration-slate-400' : ''"`. After the title, add `<Badge v-if="tx.archived" :label="t('tx.cancelled_badge')" color="rose" />`, and for each `r in tx.replacements` a `<Link :href="route('transactions.show', r.id)" class="text-xs text-primary-600 hover:underline dark:text-primary-300" dir="ltr">{{ t('tx.replaced_by', { id: r.id }) }}</Link>`.
   - Bulk bar trash button → `icon="xcircle" :label="t('tx.cancel')" data-help="tx-bulk-cancel" @click="bulkCancelling = true"`.

4. Replace the two `ConfirmModal`s at the end with:

```vue
        <CancelTransactionModal :show="!!cancelling" :transaction="cancelling" :finance-accounts="financeAccounts" @close="cancelling = null" />
        <CancelTransactionModal :show="bulkCancelling" :ids="selected" @close="bulkCancelling = false; clearSelection()" />
```

   Remove the `ConfirmModal` import if it is no longer used. Remove `tx.delete_title`, `tx.delete_message`, `tx.bulk_delete_title` and `tx.bulk_delete_message` from the three JSON files when nothing else uses them (`grep -rn "tx.delete_\|tx.bulk_delete" resources/js`).

- [ ] **Step 3: Show.vue**

- Import `CancelTransactionModal` and `ref`. Add `const cancelling = ref(false);`.
- Edit button: add `&& !transaction.archived` to its `v-if`.
- In `PageActions` after the edit button: `<IconButton v-if="can('transactions', 'delete') && !transaction.archived" icon="xcircle" :label="t('tx.cancel')" variant="danger" data-help="tx-show-cancel" @click="cancelling = true" />`
- In the cancellation banner after the actor line: `<p v-if="cancellation.reason" class="mt-1"><bdi>{{ t('tx_show.cancel_reason', { reason: cancellation.reason }) }}</bdi></p>`
- Before `</AuthenticatedLayout>`: `<CancelTransactionModal :show="cancelling" :transaction="transaction" @close="cancelling = false" />`

- [ ] **Step 4: Build and check**

Run: `npm run build` then `npm run test:js` then `npm run i18n:check`
Expected: build OK, JS tests pass, i18n OK.

- [ ] **Step 5: Commit**

```bash
git add resources/js/Components/Finance/CancelTransactionModal.vue resources/js/Pages/Transactions/Index.vue resources/js/Pages/Transactions/Show.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json
git commit -m "feat(finance): cancel modal, cancelled filter and badges on the transactions pages"
```

---

### Task 9: Correct page and player page

**Files:**
- Create: `resources/js/Pages/Transactions/Correct.vue`
- Modify: `resources/js/Pages/Transactions/Partials/TransactionForm.vue`, `resources/js/Pages/Players/Show.vue:341-358,896-902`

- [ ] **Step 1: TransactionForm gets a correct mode**

In `defineProps` add:

```js
    // Set on the Correct page: the form saves as «cancel the original + record this».
    cancelReason: { type: String, default: null },
```

Below `const isEdit = !!props.transaction;` add `const isCorrect = props.cancelReason !== null;`. In `useForm({...})` add `reason: props.cancelReason ?? '',`.

In `submit()` replace the `.post(...)` target and the `_method` spread:

```js
        ...(isEdit && !isCorrect ? { _method: 'put' } : {}),
        ...(isCorrect ? { with_copy: true } : {}),
    })).post(
        isCorrect ? route('transactions.cancel', props.transaction.id)
            : isEdit ? route('transactions.update', props.transaction.id)
                : route('transactions.store'),
        { forceFormData: true },
    );
```

At the top of the form's first card, before the title field, add:

```vue
            <div v-if="isCorrect" data-help="txf-cancel-reason">
                <InputLabel :value="t('tx.cancel_reason')" />
                <textarea v-model="form.reason" rows="2" maxlength="500" required class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700" />
                <InputError :message="form.errors.reason" class="mt-1" />
            </div>
```

Save button label: `{{ isCorrect ? t('tx.correct_save') : isEdit ? t('save_changes') : t('save') }}`.

- [ ] **Step 2: Correct.vue**

```vue
<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import TransactionForm from '@/Pages/Transactions/Partials/TransactionForm.vue';
import Icon from '@/Components/Icon.vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();
defineProps({
    transaction: { type: Object, required: true },
    reason: { type: String, default: '' },
    financeCategories: { type: Array, default: () => [] },
    financeAccounts: { type: Array, default: () => [] },
    players: { type: Array, default: () => [] },
    clubCcp: { type: Object, default: null },
    defaultFinanceAccountId: { type: Number, default: null },
    lockedAccount: { type: Object, default: null },
    suppliers: { type: Array, default: () => [] },
    boardMeetings: { type: Array, default: () => [] },
});
</script>

<template>
    <Head :title="t('tx.correct_title', { id: transaction.id })" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-2">
                <Link :href="route('transactions.show', transaction.id)" :aria-label="t('back')" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-300"><Icon name="back" class="rtl:rotate-180" /></Link>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('tx.correct_title', { id: transaction.id }) }}</h1>
            </div>
        </template>
        <p class="mx-auto mb-4 max-w-2xl rounded-xl bg-amber-50 p-3 text-sm text-amber-800 ring-1 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-500/30">{{ t('tx.correct_hint') }}</p>
        <TransactionForm :transaction="transaction" :cancel-reason="reason" :finance-categories="financeCategories" :finance-accounts="financeAccounts" :players="players" :club-ccp="clubCcp" :default-finance-account-id="defaultFinanceAccountId" :locked-account="lockedAccount" :suppliers="suppliers" :board-meetings="boardMeetings" />
    </AuthenticatedLayout>
</template>
```

- [ ] **Step 3: Player page**

In `resources/js/Pages/Players/Show.vue`:
- Import `CancelTransactionModal`.
- Replace `showRemoveModal`, `removingId`, `askRemove` and `confirmRemove` (lines ~341-358) with:

```js
// Remove = cancel with a reason (never delete); the correction may be entered at once.
const cancellingPayment = ref(null);
function askRemove(tx) {
    cancellingPayment.value = { ...tx, is_player_payment: true, related_entity_id: props.player.id };
}
```

- Replace the remove `ConfirmModal` (~lines 896-902) with:

```vue
        <CancelTransactionModal :show="!!cancellingPayment" :transaction="cancellingPayment" :finance-accounts="financeAccounts" @close="cancellingPayment = null" />
```

- Where the payments table calls `askRemove(tx)`: change the button's icon to `xcircle` and its label to `t('tx.cancel')`. Keep its `v-if` permission check.
- Remove `remove_payment_warning` from the JSON files if nothing else uses it.

- [ ] **Step 4: Build and check**

Run: `npm run build` then `npm run test:js` then `npm run i18n:check` then `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "TransactionCancelRoutesTest|PlayerPaymentFlowTest"`
Expected: all OK.

- [ ] **Step 5: Commit**

```bash
git add resources/js/Pages/Transactions/Correct.vue resources/js/Pages/Transactions/Partials/TransactionForm.vue resources/js/Pages/Players/Show.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json
git commit -m "feat(finance): correct page and player-page cancel with optional correction"
```

---

### Task 10: Browser QA

No code unless QA finds a bug (fix it in the task it belongs to, then re-run that task's tests).

- [ ] **Step 1:** Serve the worktree on its own port against a **copy** of the dev DB: copy `D:/irnb-laravel/database/database.sqlite` to the worktree, then `php artisan migrate`, `php artisan config:clear` and `php artisan serve --port=2027 --no-reload`. Copy players/branches/opponents media into the worktree storage (see memory `worktree-test-server-media`).
- [ ] **Step 2:** With Playwright (playwright-core in the scratchpad + `%LOCALAPPDATA%\ms-playwright\chromium-*\chrome-win64\chrome.exe`, wait for `networkidle` after login), at 1280 and 320 px, light and dark, check:
  1. List → cancel a general transaction without a copy. The row leaves «سارية» and shows in «ملغاة», struck through with a badge.
  2. List → cancel with "Enter the corrected transaction". The Correct page is pre-filled and shows the reason. Saving lands on the copy; its «تصحيح لـ #N» link works; the original shows the banner with the reason.
  3. Player page → cancel a subscription payment with a corrected amount. The debt updates.
  4. Bulk cancel 2 rows with one reason.
  5. Edit a general transaction's amount → lands on the copy with the flash.
  6. Finance settings: no reset card.
  7. A season holding only cancelled rows: its delete is refused with the new message.
  8. Archived player with a cancelled payment: permanent delete is refused with the new message.
- [ ] **Step 3:** Save screenshots in the scratchpad and report what passed and what failed.

---

### Task 11: Help Center (ar, fr, en)

**Files:**
- Modify: `resources/help/{ar,fr,en}/finance/cancel-transaction.md`, `resources/help/{ar,fr,en}/finance/transaction-history.md`, `resources/help/{ar,fr,en}/finance/find-export-import.md` (state filter)
- Also: every article found by `grep -rln "RESET\|reset\|نهائي\|définitiv\|permanent" resources/help` that describes the finance reset or a player's permanent delete. Remove the reset steps; add "refused when the player has transactions" to the permanent-delete article.
- Shots: `public/help-shots/{ar,fr,en}/…`, taken with `npm run help:shots -- <name> --locale=<ar|fr|en>`. Update `scripts/help-shots/shots.js` entries that used `tx-delete-first` / `tx-bulk-delete` to the new `data-help` names (`tx-cancel-first`, `tx-bulk-cancel`, `tx-cancel-modal`, `tx-filter-state`, `tx-show-cancel`, `txf-cancel-reason`).

- [ ] **Step 1:** Rewrite `ar/finance/cancel-transaction.md`. Cover:
  - why nothing is ever deleted;
  - the cancel button on the list, on the transaction page and on the player page;
  - the required reason;
  - the optional corrected transaction (player payment inline, others on the Correct page);
  - bulk cancel;
  - the closed season rule;
  - amount/type/category edits that cancel and replace;
  - finding cancelled rows with «ملغاة».

  Keep the article's front-matter format unchanged.
- [ ] **Step 2:** Write the fr and en twins with the same structure. Arabic and fr/en change in the same commit (Help test enforces the file set).
- [ ] **Step 3:** Update `transaction-history.md` (reason in the banner) and `find-export-import.md` (state filter; the export follows it) in all three languages.
- [ ] **Step 4:** Retake the affected shots in ar, fr and en.
- [ ] **Step 5:** Run `php artisan help:check` (ar, fr, en) and `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter Help`. Expected: OK / PASS.
- [ ] **Step 6:** Commit:

```bash
git add resources/help scripts/help-shots public/help-shots
git commit -m "docs(help): transactions are cancelled, never deleted"
```

---

### Task 12: Full verification and hand-off

- [ ] **Step 1:** `php artisan config:clear`, then `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`. Expected: all green. Report the count.
- [ ] **Step 2:** `npm run test:js`, `npm run i18n:check`, `npm run build`, `php artisan help:check`. Expected: all OK.
- [ ] **Step 3:** Migration dry run on a copy of the dev SQLite DB: `migrate`, `migrate:rollback --step=1`, `migrate`. Check that cancelled rows got `cancelled_at`. If the private MariaDB/PostgreSQL env is available (memory `mysql-dashboard-pipes`), repeat the run there.
- [ ] **Step 4:** Grep check: `grep -rn "transactions.destroy\|bulkDestroy\|players.transactions.destroy\|finance.reset" app routes resources/js config tests`. Expected: no hits.
- [ ] **Step 5:** Report to the owner, then wait for "merge/push": what changed, the test counts, the QA results, and the deploy steps (`php artisan migrate`, `npm run build`, `php artisan config:cache`; desktop build needed). Do not merge or push without the owner's word.
