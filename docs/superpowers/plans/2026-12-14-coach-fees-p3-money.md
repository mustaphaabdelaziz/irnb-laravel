# Coach fees P3 — Money — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Turn a paid coach's presence into money. The coach page gets a running balance with Paid / Partial / Unpaid per session, bonuses and deductions, and a Pay dialog that records a direct expense or a draft payment order. Prints: a statement and a payment slip. The Reports center gets an all-coaches summary, and the Help Center gets coach articles.

**Architecture:** Two new tables: `coach_adjustments` (signed bonus/deduction) and `coach_payments` (gross, withholding, net, linked to an expense or a payment order). One service, `App\Services\Coaches\CoachLedger`, computes everything money for one coach: earned items, the paid pool, statuses oldest first, balance, the balance at a date, and a statement for a range. The coach page, the paid-item warning, the PDFs and the summary report all read the ledger, so they never disagree. `CoachPayments` records a payment through the existing finance code (`Transaction`, `PaymentOrderService`).

**Tech Stack:** Laravel 13, Inertia + Vue 3 (`<script setup>`), Tailwind, PHPUnit 11 (`#[Test]` attributes), SQLite (dev/desktop/tests) + MySQL (web), mPDF through `PdfService`.

**Spec:** `docs/superpowers/specs/2026-12-14-coach-fees-design.md`. Relevant sections: "coach_adjustments", "coach_payments", "Rules" (earned items, balance, status, statement, editing a paid item, Pay dialog, volunteers), "Screens → Coach page", "Prints → 1, 2, 3", "Access", "Phases → P3" and "Testing → P3".

**Builds on P2** (branch `feat/coaches-p2`, head `67c79de3`):
- `App\Models\Coach`: `is_paid`, `default_rate`, `withholding_rate`, `bank_name`, `rib`, `sessionLines()`, `isInUse()`.
- `App\Models\SessionCoach`: `training_session_id`, `coach_id`, `role`, `presence` (`CoachPresence` enum), `replaces_id`, `rate` (decimal string or null).
- `App\Services\Coaches\CoachSessions` (`inRange`, `unanswered`, `slots`, `totals`) and `App\Services\Coaches\PresenceRecorder::save(TrainingSession, array $lines, ?User, bool $editsMoney)`.
- `App\Support\CoachMoney` (`canSee`, `canEdit`), `CoachController::show`, `resources/js/Pages/Coaches/Show.vue`.
- `resources/js/Pages/Attendance/Partials/SessionCoaches.vue` (exposes `{ unsaved, save }`; `save()` returns a Promise).
- `tests/Support/CoachPresenceFixtures.php` (`coach`, `paidCoach`, `slot`, `training`, `line`, `userWith`) and `tests/Support/AttendanceFixtures.php` (`admin`, `category`).

## Global Constraints

- Worktree: `git worktree add D:\irnb-coaches-p3 -b feat/coaches-p3 feat/coaches-p2` (from the P2 branch, not main). Use `robocopy /E /MT:16` to copy `vendor` and `node_modules` from `D:\irnb-coaches-p2`, and copy `.env` too (no junctions). The `.env` must have `TWO_FACTOR_ENABLED=false`. Before tests, run `php artisan config:clear` there. Before feature tests that render pages, run `npm run build` once.
- Subagents use ABSOLUTE paths under `D:\irnb-coaches-p3` only. Never write into `D:\irnb-laravel`, `D:\irnb-coaches` or `D:\irnb-coaches-p2`.
- Write and edit files only with the Write / Edit tools, never shell heredocs or `echo >` (a heredoc ate the quotes of a Vue template in P2). After editing a `.vue` file, grep it for unquoted keys: `grep -nE "t\([a-z]" file.vue` must print nothing.
- Run one test file with `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter <Name>`. Run the whole suite with `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`. Never run test suites in parallel. Never run `artisan migrate --env=testing`.
- No SQL that only SQLite understands (the web runs MySQL). Index and foreign-key names must be ≤ 64 characters.
- Eloquent `Collection::except()` / `only()` match model primary keys, not `keyBy` keys: filter with `reject()` / `filter()` by attribute (a P2 bug deleted kept lines this way).
- Every model uses `App\Models\Concerns\SerializesClubDates`.
- Dates are `Y-m-d` strings stored in `string(…, 10)` columns (attendance convention). Money columns are `decimal(12,2)` and go to the page as 2-decimal strings (`'1500.00'`). The ledger works in integer cents internally.
- Money (prices, balances, statuses, payments, adjustments) leaves the server only when `CoachMoney::canSee($user)` (Finance → view) **and** the coach is paid. Paying and adjusting need `CoachMoney::canPay($user)` (Finance → view and add). A volunteer has no money UI at all.
- Money routes are mapped by override in `config/permissions.php`:
  - `coaches.payments.store` and `coaches.adjustments.store` → `['finance', 'add']`
  - `coaches.adjustments.destroy` → `['finance', 'delete']`
  - `coaches.statement` and `coaches.payments.slip` → `['finance', 'view']`

  Their controllers also require `coaches` → view (`abort_unless($user->hasPermission('coaches', 'view'), 403)`).
- Withholding: `withheld = round(gross × rate / 100, 2)`, `net = gross − withheld`. The expense amount is the **net**. The category is the expense category with code `SAL`.
- A payment **counts** when its expense exists and is not archived. For a `payment_order` payment, it counts when the order is `paid` and the order's expense exists and is not archived. A cancelled order or an archived expense makes the payment void (struck through, not counted). A draft or approved order is pending (shown, not counted).
- Activity: every new code goes in `ActivityAction` constants, in `ALL`, and in exactly one `AREAS` entry (`finance`), with an `activity.action.<code>` i18n key in ar/fr/en. Activity props never hold names; amounts and dates are fine.
- i18n:
  - Flat dotted keys in `resources/js/i18n/{ar,fr,en}.json`. Insert each key in alphabetical position among its neighbours and never reorder existing keys. Every new key goes in all three files.
  - Use `t()` in Vue, never `te()`.
  - A key segment must never come after an existing message, and must never be a String method name (`link`, `search`, …).
  - Arabic plurals use the existing `arPluralIndex` rule (pipe-separated forms).
  - Run `npm run i18n:check`.
- No CDN or remote resources: the desktop app runs offline.
- Stage explicit files only (`git add <paths>`). Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- A Help Center sentence changed in one language changes in its ar/fr/en twins too. Run `php artisan help:check --locale=ar`, `--locale=fr` and `--locale=en`.

---

## File map

| File | Responsibility |
|---|---|
| `database/migrations/2026_12_14_300000_create_coach_money_tables.php` (new) | `coach_adjustments`, `coach_payments`. |
| `app/Models/CoachAdjustment.php`, `app/Models/CoachPayment.php` (new) | A bonus/deduction; a payment and its state (`counted / pending / void`). |
| `app/Models/Coach.php` | `adjustments()`, `payments()`; `isInUse()` counts them. |
| `app/Support/CoachMoney.php` | `canPay()`. |
| `app/Services/Coaches/CoachLedger.php` (new) | Earned items, statuses, balance, balance at a date, statement. |
| `app/Models/PaymentOrder.php`, `app/Http/Requests/PaymentOrder/SavePaymentOrderRequest.php`, `app/Http/Controllers/PaymentOrderController.php`, `resources/js/Pages/PaymentOrders/Partials/PaymentOrderForm.vue` | Beneficiary type `coach`. |
| `app/Services/Coaches/CoachPayments.php` (new), `app/Http/Controllers/CoachPaymentController.php` (new) | Pay: direct expense or draft payment order. |
| `app/Http/Controllers/TransactionController.php`, `resources/js/Pages/Transactions/Partials/TransactionForm.vue` | Editing a coach expense keeps its coach link. |
| `app/Http/Controllers/CoachAdjustmentController.php` (new) | Add / delete a bonus or deduction. |
| `app/Services/Coaches/CoachSessions.php`, `app/Http/Controllers/CoachController.php` | `line_id` on rows; money props on the coach page. |
| `resources/js/Pages/Coaches/Show.vue`, `resources/js/Pages/Coaches/Partials/CoachPayModal.vue` (new), `resources/js/Pages/Coaches/Partials/CoachAdjustmentModal.vue` (new) | Balance card, statuses, payments, adjustments, Pay and adjustment dialogs, print buttons. |
| `app/Services/Coaches/PresenceRecorder.php`, `app/Http/Controllers/SessionCoachController.php`, `resources/js/Pages/Attendance/Partials/SessionCoaches.vue` | Paid-item warning + logged change. |
| `app/Http/Controllers/CoachPrintController.php` (new), `resources/views/pdf/coach-statement.blade.php` (new), `resources/views/pdf/coach-payment-slip.blade.php` (new) | Statement and payment slip PDFs. |
| `app/Reports/Finance/CoachFeesSummary.php` (new), `app/Reports/ReportRegistry.php` | All-coaches summary. |
| `resources/help/{ar,fr,en}/coaches/*.md` (new), `resources/help/topics.php`, `resources/help/{ar,fr,en}/attendance/take-attendance.md` | Help Center articles. |
| `routes/web.php`, `config/permissions.php`, `app/Services/Activity/ActivityAction.php` | Routes, overrides, activity codes. |
| `tests/Support/CoachMoneyFixtures.php` (new) | SAL category, a cash box, adjustments, payments for the tests. |

---

### Task 1: Money tables, models and fixtures

**Files:**
- Create: `database/migrations/2026_12_14_300000_create_coach_money_tables.php`
- Create: `app/Models/CoachAdjustment.php`
- Create: `app/Models/CoachPayment.php`
- Modify: `app/Models/Coach.php` (relations; `isInUse()`)
- Modify: `app/Support/CoachMoney.php` (`canPay`)
- Create: `tests/Support/CoachMoneyFixtures.php`
- Test: `tests/Feature/Coaches/CoachMoneyModelTest.php`

**Interfaces:**
- Produces:
  - `CoachAdjustment` (`coach_id`, `date`, `amount`, `reason`, `created_by`).
  - `CoachPayment` with constants `EXPENSE = 'expense'`, `PAYMENT_ORDER = 'payment_order'`, `COUNTED = 'counted'`, `PENDING = 'pending'`, `VOID = 'void'`, plus `state(): string`, `countedOn(): string` (the date it counts on), `transaction()` and `paymentOrder()`.
  - `Coach::adjustments()` and `Coach::payments()` (HasMany).
  - `CoachMoney::canPay(?User): bool`.
  - Fixtures trait `CoachMoneyFixtures`: `salCategory(): FinanceCategory`, `cashBox(): FinanceAccount`, `adjustment(Coach, string $date, string $amount, string $reason = 'x'): CoachAdjustment`, `expensePayment(Coach, string $date, string $gross, string $rate = '0'): CoachPayment` (creates the live expense too), `orderPayment(Coach, string $date, string $gross, string $status): CoachPayment` (creates a payment order in that status; for `paid`, also its expense).

- [ ] **Step 1: Write the failing test**

`tests/Feature/Coaches/CoachMoneyModelTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Models\CoachPayment;
use App\Models\PaymentOrder;
use App\Models\Transaction;
use App\Models\User;
use App\Support\CoachMoney;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachMoneyModelTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    #[Test]
    public function an_expense_payment_counts_while_its_expense_is_live(): void
    {
        $payment = $this->expensePayment($this->paidCoach(), '2026-11-30', '10000');
        $this->assertSame(CoachPayment::COUNTED, $payment->fresh()->state());

        Transaction::whereKey($payment->transaction_id)->update(['archived' => true]);
        $this->assertSame(CoachPayment::VOID, $payment->fresh()->state());
    }

    #[Test]
    public function an_expense_payment_whose_expense_is_gone_is_void(): void
    {
        $payment = $this->expensePayment($this->paidCoach(), '2026-11-30', '10000');
        $payment->update(['transaction_id' => null]);

        $this->assertSame(CoachPayment::VOID, $payment->fresh()->state());
    }

    #[Test]
    public function a_payment_order_payment_counts_only_once_the_order_is_paid(): void
    {
        $coach = $this->paidCoach();
        $this->assertSame(CoachPayment::PENDING, $this->orderPayment($coach, '2026-11-30', '5000', PaymentOrder::DRAFT)->state());
        $this->assertSame(CoachPayment::PENDING, $this->orderPayment($coach, '2026-11-30', '5000', PaymentOrder::APPROVED)->state());
        $this->assertSame(CoachPayment::VOID, $this->orderPayment($coach, '2026-11-30', '5000', PaymentOrder::CANCELLED)->state());

        $paid = $this->orderPayment($coach, '2026-11-30', '5000', PaymentOrder::PAID);
        $this->assertSame(CoachPayment::COUNTED, $paid->state());

        Transaction::whereKey($paid->paymentOrder->transaction_id)->update(['archived' => true]);
        $this->assertSame(CoachPayment::VOID, $paid->fresh()->state());
    }

    #[Test]
    public function a_paid_order_counts_on_its_payment_date(): void
    {
        $paid = $this->orderPayment($this->paidCoach(), '2026-11-30', '5000', PaymentOrder::PAID);
        PaymentOrder::whereKey($paid->payment_order_id)->update(['payment_date' => '2026-12-05']);

        $this->assertSame('2026-12-05', $paid->fresh()->countedOn());
        $this->assertSame('2026-11-30', $this->expensePayment($this->paidCoach(), '2026-11-30', '1')->countedOn());
    }

    #[Test]
    public function a_coach_with_an_adjustment_or_a_payment_is_in_use(): void
    {
        $a = $this->paidCoach();
        $this->adjustment($a, '2026-11-01', '500');
        $b = $this->paidCoach();
        $this->expensePayment($b, '2026-11-01', '500');

        $this->assertTrue($a->isInUse());
        $this->assertTrue($b->isInUse());
        $this->assertFalse($this->paidCoach()->isInUse());
    }

    #[Test]
    public function paying_needs_finance_view_and_add(): void
    {
        $this->assertTrue(CoachMoney::canPay($this->userWith(['finance' => ['view', 'add']])));
        $this->assertFalse(CoachMoney::canPay($this->userWith(['finance' => ['add']])));
        $this->assertFalse(CoachMoney::canPay($this->userWith(['finance' => ['view']])));
        $this->assertFalse(CoachMoney::canPay(null));
        $this->assertTrue(CoachMoney::canPay(User::factory()->admin()->create()));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachMoneyModelTest`
Expected: FAIL. Either "Trait "Tests\Support\CoachMoneyFixtures" not found" or "Class "App\Models\CoachPayment" not found".

- [ ] **Step 3: Write the migration**

`database/migrations/2026_12_14_300000_create_coach_money_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Coach fees P3: bonuses / deductions and payments of paid coaches. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coach_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coach_id')->constrained('coaches')->restrictOnDelete();
            $table->string('date', 10);
            $table->decimal('amount', 12, 2); // + bonus, − deduction
            $table->string('reason', 255);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['coach_id', 'date']);
        });

        Schema::create('coach_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coach_id')->constrained('coaches')->restrictOnDelete();
            $table->string('payment_date', 10);
            $table->decimal('gross', 12, 2);
            $table->decimal('withholding_rate', 5, 2)->default(0);
            $table->decimal('withheld', 12, 2)->default(0);
            $table->decimal('net', 12, 2);
            $table->string('period_from', 10)->nullable();
            $table->string('period_to', 10)->nullable();
            $table->string('method', 16); // expense | payment_order
            $table->foreignId('transaction_id')->nullable()->unique()->constrained('transactions')->nullOnDelete();
            $table->foreignId('payment_order_id')->nullable()->unique()->constrained('payment_orders')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['coach_id', 'payment_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coach_payments');
        Schema::dropIfExists('coach_adjustments');
    }
};
```

- [ ] **Step 4: Write the models**

`app/Models/CoachAdjustment.php`:

```php
<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A hand-entered bonus (amount > 0) or deduction (amount < 0) of a paid coach. */
class CoachAdjustment extends Model
{
    use SerializesClubDates;

    protected $fillable = ['coach_id', 'date', 'amount', 'reason', 'created_by'];

    protected function casts(): array
    {
        return ['coach_id' => 'integer', 'amount' => 'decimal:2', 'created_by' => 'integer'];
    }

    public function coach(): BelongsTo
    {
        return $this->belongsTo(Coach::class);
    }
}
```

`app/Models/CoachPayment.php`:

```php
<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A payment to a paid coach: gross, withholding and the net cash paid. Paid
 * straight as an expense, or through a payment order. It counts toward the
 * balance only while its expense is live; an order counts once it is paid.
 */
class CoachPayment extends Model
{
    use SerializesClubDates;

    public const EXPENSE = 'expense';

    public const PAYMENT_ORDER = 'payment_order';

    public const METHODS = [self::EXPENSE, self::PAYMENT_ORDER];

    public const COUNTED = 'counted';

    public const PENDING = 'pending';

    public const VOID = 'void';

    protected $fillable = [
        'coach_id', 'payment_date', 'gross', 'withholding_rate', 'withheld', 'net', 'period_from', 'period_to',
        'method', 'transaction_id', 'payment_order_id', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'coach_id' => 'integer',
            'gross' => 'decimal:2',
            'withholding_rate' => 'decimal:2',
            'withheld' => 'decimal:2',
            'net' => 'decimal:2',
            'transaction_id' => 'integer',
            'payment_order_id' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function coach(): BelongsTo
    {
        return $this->belongsTo(Coach::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function paymentOrder(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class);
    }

    /** counted | pending | void (see the class comment). */
    public function state(): string
    {
        if ($this->method === self::EXPENSE) {
            return self::live($this->transaction) ? self::COUNTED : self::VOID;
        }
        $order = $this->paymentOrder;
        if ($order === null || $order->status === PaymentOrder::CANCELLED) {
            return self::VOID;
        }
        if ($order->status !== PaymentOrder::PAID) {
            return self::PENDING;
        }

        return self::live($order->transaction) ? self::COUNTED : self::VOID;
    }

    /** The day it counts on: a paid order's payment date, else the payment's own date. */
    public function countedOn(): string
    {
        $paidOn = $this->method === self::PAYMENT_ORDER && $this->paymentOrder?->status === PaymentOrder::PAID
            ? $this->paymentOrder->payment_date?->format('Y-m-d')
            : null;

        return $paidOn ?? $this->payment_date;
    }

    private static function live(?Transaction $transaction): bool
    {
        return $transaction !== null && ! $transaction->archived;
    }
}
```

`PaymentOrder` already has `transaction()` (BelongsTo), and every column used here is fillable.

In `app/Models/Coach.php`, add these relations after `sessionLines()`:

```php
    public function adjustments(): HasMany
    {
        return $this->hasMany(CoachAdjustment::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CoachPayment::class);
    }
```

Then change `isInUse()` (and its comment) so it reads:

```php
    /** On a team (any season), a weekly slot or a session, or with money records: deactivate instead of deleting. */
    public function isInUse(): bool
    {
        return DB::table('team_coaches')->where('coach_id', $this->id)->exists()
            || DB::table('schedule_coaches')->where('coach_id', $this->id)->exists()
            || DB::table('session_coaches')->where('coach_id', $this->id)->exists()
            || DB::table('coach_adjustments')->where('coach_id', $this->id)->exists()
            || DB::table('coach_payments')->where('coach_id', $this->id)->exists();
    }
```

In `app/Support/CoachMoney.php`, add:

```php
    /** Paying a coach or adding a bonus / deduction: Finance → view and add. */
    public static function canPay(?User $user): bool
    {
        return self::canSee($user) && $user->hasPermission('finance', 'add');
    }
```

Also update the class comment so it mentions paying: `/** Coach money: seen with Finance → view, prices changed with Finance → edit, payments and adjustments with Finance → add. */`.

- [ ] **Step 5: Write the fixtures**

`tests/Support/CoachMoneyFixtures.php`:

```php
<?php

namespace Tests\Support;

use App\Models\Coach;
use App\Models\CoachAdjustment;
use App\Models\CoachPayment;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\PaymentOrder;
use App\Models\Transaction;

/** SAL category, a cash box, adjustments and payments for the coach money tests. Use with CoachPresenceFixtures. */
trait CoachMoneyFixtures
{
    private int $orderSeq = 0;

    private function salCategory(): FinanceCategory
    {
        return FinanceCategory::where('type', 'expense')->where('code', 'SAL')->first()
            ?? FinanceCategory::create(['type' => 'expense', 'name' => 'Salaries / Wages', 'code' => 'SAL', 'is_active' => true]);
    }

    private function cashBox(): FinanceAccount
    {
        return FinanceAccount::selectable()->first()
            ?? FinanceAccount::create([
                'name' => 'Caisse', 'type' => 'cash', 'opening_balance' => 0, 'current_balance' => 0,
                'currency' => 'DZD', 'is_active' => true,
            ]);
    }

    private function adjustment(Coach $coach, string $date, string $amount, string $reason = 'x'): CoachAdjustment
    {
        return CoachAdjustment::create(['coach_id' => $coach->id, 'date' => $date, 'amount' => $amount, 'reason' => $reason]);
    }

    private function expense(string $date, string $amount): Transaction
    {
        $category = $this->salCategory();

        return Transaction::create([
            'title' => 'Coach fees', 'amount' => $amount, 'transaction_date' => $date, 'transaction_type' => 'expense',
            'finance_category_id' => $category->id, 'category' => 'salaries_wages',
            'finance_account_id' => $this->cashBox()->id, 'payment_method' => 'cash', 'status' => 'Paid',
        ]);
    }

    private function expensePayment(Coach $coach, string $date, string $gross, string $rate = '0'): CoachPayment
    {
        $withheld = round((float) $gross * (float) $rate / 100, 2);
        $net = round((float) $gross - $withheld, 2);

        return CoachPayment::create([
            'coach_id' => $coach->id, 'payment_date' => $date, 'gross' => $gross, 'withholding_rate' => $rate,
            'withheld' => $withheld, 'net' => $net, 'method' => CoachPayment::EXPENSE,
            'transaction_id' => $this->expense($date, (string) $net)->id,
        ]);
    }

    private function orderPayment(Coach $coach, string $date, string $gross, string $status): CoachPayment
    {
        $order = PaymentOrder::create([
            'year' => (int) substr($date, 0, 4), 'number' => ++$this->orderSeq, 'order_date' => $date,
            'subject' => 'Coach fees', 'amount' => $gross, 'status' => $status,
            'finance_category_id' => $this->salCategory()->id, 'finance_account_id' => $this->cashBox()->id,
            'beneficiary_type' => 'coach', 'beneficiary_id' => $coach->id, 'beneficiary_name' => $coach->name,
            ...($status === PaymentOrder::PAID ? ['payment_date' => $date, 'transaction_id' => $this->expense($date, $gross)->id] : []),
        ]);

        return CoachPayment::create([
            'coach_id' => $coach->id, 'payment_date' => $date, 'gross' => $gross, 'withholding_rate' => 0,
            'withheld' => 0, 'net' => $gross, 'method' => CoachPayment::PAYMENT_ORDER, 'payment_order_id' => $order->id,
        ]);
    }
}
```

`Transaction`'s observer fills `fiscal_year` and refreshes balances itself. If it asks for another column, copy what `tests/Feature/PaymentOrderServiceTest.php` passes.

- [ ] **Step 6: Run the test and the P2 coach tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachMoneyModelTest`
Expected: PASS (6 tests).

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Coaches`
Expected: PASS (nothing in P2 broke).

- [ ] **Step 7: Commit**

```bash
git add database/migrations/2026_12_14_300000_create_coach_money_tables.php app/Models/CoachAdjustment.php app/Models/CoachPayment.php app/Models/Coach.php app/Support/CoachMoney.php tests/Support/CoachMoneyFixtures.php tests/Feature/Coaches/CoachMoneyModelTest.phpgit commit -m "feat(coaches): coach adjustments and payments tables

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---
### Task 2: CoachLedger

**Files:**
- Create: `app/Services/Coaches/CoachLedger.php`
- Test: `tests/Feature/Coaches/CoachLedgerTest.php`

**Interfaces:**
- Consumes (Task 1): `CoachPayment::state()`, `CoachPayment::countedOn()`, `CoachPayment::COUNTED`, `Coach::adjustments()`, `Coach::payments()`, and the fixtures `paidCoach`, `training`, `line`, `adjustment`, `expensePayment`, `orderPayment`.
- Produces:
  - `CoachLedger::build(Coach $coach): array`, which returns:
    - `items`: earned items, oldest first. Each is `['key' => 's{lineId}'|'a{adjustmentId}', 'type' => 'session'|'adjustment', 'id' => int, 'session_id' => ?int, 'date' => 'Y-m-d', 'amount' => '0.00', 'covered' => '0.00', 'status' => 'paid'|'partial'|'unpaid'|null]`.
    - `statuses`: `array<string, ?string>`, keyed like `items[].key`.
    - `adjustments`: every adjustment, `['id', 'date', 'amount', 'reason']`, amount signed.
    - `payments`: every payment, `['id', 'date' (the day it counts on), 'payment_date', 'gross', 'withholding_rate', 'withheld', 'net', 'method', 'state', 'reference', 'transaction_id', 'payment_order_id', 'period_from', 'period_to', 'note']`.
    - `totals`: `['earned', 'deductions', 'paid_gross', 'withheld', 'net_paid', 'balance']`, all 2-decimal strings; `deductions` is positive.
  - `CoachLedger::balanceAt(array $ledger, string $date): string`: the balance at the end of `$date`.
  - `CoachLedger::statement(array $ledger, string $from, string $to): array`, which returns `['opening', 'items', 'adjustments', 'payments', 'totals' => ['earned', 'deductions', 'paid_gross', 'withheld', 'net_paid'], 'closing']`.
  - Constants `CoachLedger::PAID`, `PARTIAL`, `UNPAID`.

Rules (spec "Rules"):
- Earned items are lines with `presence = present` on a `held` session, valued at the line's `rate`, plus positive adjustments.
- The paid pool is deductions plus counted gross payments. It covers earned items oldest first.
- An item worth 0 (a volunteer, or a price of 0) gets status `null` and earns nothing.
- Ordering: a session by date + start time; an adjustment by its date, after that day's sessions; ties by id.
- Statuses are always worked on the whole ledger, as it stands today: the paid pool includes every counted payment, even after a statement's range.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Coaches/CoachLedgerTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\Category;
use App\Models\Coach;
use App\Models\PaymentOrder;
use App\Services\Coaches\CoachLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachLedgerTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private ?Category $cat = null;

    /** One category for every session of a test (category names are unique). */
    private function cat(): Category
    {
        return $this->cat ??= $this->category();
    }

    /** A present line on a held session of that day, at that price. */
    private function earned(Coach $coach, string $date, string $rate = '1000', string $time = '18:00'): int
    {
        $session = $this->training($this->cat(), $date, ['state' => SessionState::Held, 'start_time' => $time]);

        return $this->line($session, $coach, ['presence' => 'present', 'rate' => $rate])->id;
    }

    private function ledger(Coach $coach): array
    {
        return app(CoachLedger::class)->build($coach->fresh());
    }

    #[Test]
    public function payments_cover_the_oldest_sessions_first(): void
    {
        $coach = $this->paidCoach();
        $a = $this->earned($coach, '2026-11-06');
        $b = $this->earned($coach, '2026-11-02');
        $c = $this->earned($coach, '2026-11-04');
        $this->expensePayment($coach, '2026-11-10', '1500');

        $ledger = $this->ledger($coach);

        $this->assertSame(["s{$b}", "s{$c}", "s{$a}"], array_column($ledger['items'], 'key'));
        $this->assertSame(['paid', 'partial', 'unpaid'], array_column($ledger['items'], 'status'));
        $this->assertSame(['1000.00', '500.00', '0.00'], array_column($ledger['items'], 'covered'));
        $this->assertSame('3000.00', $ledger['totals']['earned']);
        $this->assertSame('1500.00', $ledger['totals']['paid_gross']);
        $this->assertSame('1500.00', $ledger['totals']['balance']);
        $this->assertSame('partial', $ledger['statuses']["s{$c}"]);
    }

    #[Test]
    public function overpaying_leaves_an_advance(): void
    {
        $coach = $this->paidCoach();
        $this->earned($coach, '2026-11-02');
        $this->earned($coach, '2026-11-04');
        $this->expensePayment($coach, '2026-11-10', '3000');

        $ledger = $this->ledger($coach);

        $this->assertSame(['paid', 'paid'], array_column($ledger['items'], 'status'));
        $this->assertSame('-1000.00', $ledger['totals']['balance']);
    }

    #[Test]
    public function a_deduction_spends_like_a_payment_and_a_bonus_is_earned_in_date_order(): void
    {
        $coach = $this->paidCoach();
        $this->earned($coach, '2026-11-02');
        $this->earned($coach, '2026-11-06');
        $bonus = $this->adjustment($coach, '2026-11-04', '500', 'Tournament');
        $this->adjustment($coach, '2026-11-20', '-1200', 'Advance taken');

        $ledger = $this->ledger($coach);

        $this->assertSame(['session', 'adjustment', 'session'], array_column($ledger['items'], 'type'));
        $this->assertSame("a{$bonus->id}", $ledger['items'][1]['key']);
        $this->assertSame(['paid', 'partial', 'unpaid'], array_column($ledger['items'], 'status'));
        $this->assertSame('2500.00', $ledger['totals']['earned']);
        $this->assertSame('1200.00', $ledger['totals']['deductions']);
        $this->assertSame('1300.00', $ledger['totals']['balance']);
        $this->assertSame(['500.00', '-1200.00'], array_column($ledger['adjustments'], 'amount'));
    }

    #[Test]
    public function an_adjustment_comes_after_the_sessions_of_its_day(): void
    {
        $coach = $this->paidCoach();
        $bonus = $this->adjustment($coach, '2026-11-02', '300');
        $line = $this->earned($coach, '2026-11-02', '1000', '20:00');

        $this->assertSame(["s{$line}", "a{$bonus->id}"], array_column($this->ledger($coach)['items'], 'key'));
    }

    #[Test]
    public function only_present_lines_on_held_sessions_are_earned(): void
    {
        $coach = $this->paidCoach();
        $category = $this->cat();
        $this->line($this->training($category, '2026-11-02', ['state' => SessionState::Held]), $coach, ['presence' => 'absent']);
        $this->line($this->training($category, '2026-11-03', ['state' => SessionState::Cancelled]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->line($this->training($category, '2026-11-04'), $coach, ['presence' => 'present', 'rate' => '1000']); // still planned
        $zero = $this->earned($coach, '2026-11-05', '0');
        $this->earned($coach, '2026-11-06');

        $ledger = $this->ledger($coach);

        $this->assertCount(2, $ledger['items']);
        $this->assertNull($ledger['statuses']["s{$zero}"]);
        $this->assertSame('1000.00', $ledger['totals']['earned']);
    }

    #[Test]
    public function pending_and_void_payments_are_listed_but_not_counted(): void
    {
        $coach = $this->paidCoach();
        $this->earned($coach, '2026-11-02');
        $this->orderPayment($coach, '2026-11-10', '1000', PaymentOrder::APPROVED);
        $this->orderPayment($coach, '2026-11-11', '1000', PaymentOrder::CANCELLED);

        $ledger = $this->ledger($coach);

        $this->assertSame(['pending', 'void'], array_column($ledger['payments'], 'state'));
        $this->assertSame('unpaid', $ledger['items'][0]['status']);
        $this->assertSame('1000.00', $ledger['totals']['balance']);
    }

    #[Test]
    public function withholding_totals_count_only_counted_payments(): void
    {
        $coach = $this->paidCoach();
        $this->earned($coach, '2026-11-02', '3000');
        $this->expensePayment($coach, '2026-11-10', '1000', '10');
        $this->expensePayment($coach, '2026-11-12', '1000', '10');
        $this->orderPayment($coach, '2026-11-13', '1000', PaymentOrder::DRAFT);

        $totals = $this->ledger($coach)['totals'];

        $this->assertSame('2000.00', $totals['paid_gross']);
        $this->assertSame('200.00', $totals['withheld']);
        $this->assertSame('1800.00', $totals['net_paid']);
        $this->assertSame('1000.00', $totals['balance']);
    }

    #[Test]
    public function a_statement_carries_the_balance_from_one_range_to_the_next(): void
    {
        $coach = $this->paidCoach();
        $this->earned($coach, '2026-10-20');
        $this->earned($coach, '2026-11-10');
        $this->earned($coach, '2026-12-05');
        $this->expensePayment($coach, '2026-11-15', '1500', '10');
        $this->adjustment($coach, '2026-12-01', '-200');
        $ledger = $this->ledger($coach);

        $nov = CoachLedger::statement($ledger, '2026-11-01', '2026-11-30');
        $this->assertSame('1000.00', $nov['opening']);
        $this->assertCount(1, $nov['items']);
        $this->assertCount(1, $nov['payments']);
        $this->assertSame(['earned' => '1000.00', 'deductions' => '0.00', 'paid_gross' => '1500.00', 'withheld' => '150.00', 'net_paid' => '1350.00'], $nov['totals']);
        $this->assertSame('500.00', $nov['closing']);

        $dec = CoachLedger::statement($ledger, '2026-12-01', '2026-12-31');
        $this->assertSame('500.00', $dec['opening']);
        $this->assertCount(1, $dec['adjustments']);
        $this->assertSame('200.00', $dec['totals']['deductions']);
        $this->assertSame('1300.00', $dec['closing']);
        $this->assertSame($ledger['totals']['balance'], $dec['closing']);
    }

    #[Test]
    public function a_paid_order_counts_on_the_day_it_was_paid(): void
    {
        $coach = $this->paidCoach();
        $this->earned($coach, '2026-11-02');
        $payment = $this->orderPayment($coach, '2026-11-10', '1000', PaymentOrder::PAID);
        PaymentOrder::whereKey($payment->payment_order_id)->update(['payment_date' => '2026-12-03']);
        $ledger = $this->ledger($coach);

        $this->assertSame('1000.00', CoachLedger::balanceAt($ledger, '2026-11-30'));
        $this->assertSame('0.00', CoachLedger::balanceAt($ledger, '2026-12-03'));
        $this->assertSame('2026-12-03', $ledger['payments'][0]['date']);
    }
}
```

`category()` comes from `AttendanceFixtures`. It creates a new `Category` named `U15` on every call, so the test keeps one per test in `cat()`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachLedgerTest`
Expected: FAIL with `Class "App\Services\Coaches\CoachLedger" not found`.

- [ ] **Step 3: Write the service**

`app/Services/Coaches/CoachLedger.php`:

```php
<?php

namespace App\Services\Coaches;

use App\Enums\CoachPresence;
use App\Enums\SessionState;
use App\Models\Coach;
use App\Models\CoachAdjustment;
use App\Models\CoachPayment;
use App\Models\SessionCoach;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * A paid coach's money, worked in one place so the coach page, the statement,
 * the payment slip and the summary report never disagree.
 *
 * Earned: present lines on held sessions at their frozen price, plus bonuses.
 * The paid pool (deductions + counted gross payments) covers earned items
 * oldest first: Paid / Partial / Unpaid. Balance = earned − deductions −
 * counted gross; negative is an advance. Statuses always use the whole
 * ledger as it stands today. Amounts are integer cents inside and 2-decimal
 * strings outside.
 */
final class CoachLedger
{
    public const PAID = 'paid';

    public const PARTIAL = 'partial';

    public const UNPAID = 'unpaid';

    /** @return array<string, mixed> see the plan's interface block */
    public function build(Coach $coach): array
    {
        $lines = SessionCoach::query()
            ->where('coach_id', $coach->id)
            ->where('presence', CoachPresence::Present->value)
            ->whereHas('trainingSession', fn (Builder $q) => $q->where('state', SessionState::Held->value))
            ->with('trainingSession:id,date,start_time')
            ->get();
        $adjustments = $coach->adjustments()->orderBy('date')->orderBy('id')->get();
        $payments = $coach->payments()
            ->with(['transaction:id,archived', 'paymentOrder.transaction:id,archived'])
            ->orderBy('payment_date')->orderBy('id')->get();

        $items = [];
        foreach ($lines as $line) {
            $session = $line->trainingSession;
            $items[] = [
                'key' => 's'.$line->id, 'type' => 'session', 'id' => $line->id, 'session_id' => $session->id,
                'date' => $session->date, 'cents' => self::cents($line->rate),
                'sort' => $session->date.' '.$session->start_time.' 0 '.self::pad($line->id),
            ];
        }
        foreach ($adjustments as $adjustment) {
            if (self::cents($adjustment->amount) > 0) {
                $items[] = [
                    'key' => 'a'.$adjustment->id, 'type' => 'adjustment', 'id' => $adjustment->id, 'session_id' => null,
                    'date' => $adjustment->date, 'cents' => self::cents($adjustment->amount),
                    'sort' => $adjustment->date.' 99:99 1 '.self::pad($adjustment->id),
                ];
            }
        }
        usort($items, fn (array $a, array $b) => strcmp($a['sort'], $b['sort']));

        $paymentRows = $payments->map(fn (CoachPayment $p) => self::paymentRow($p))->values()->all();
        $counted = array_filter($paymentRows, fn (array $p) => $p['state'] === CoachPayment::COUNTED);
        $deducted = -array_sum(array_filter($adjustments->map(fn (CoachAdjustment $a) => self::cents($a->amount))->all(), fn (int $c) => $c < 0));
        $paidGross = self::sum($counted, 'gross');
        $earned = array_sum(array_column($items, 'cents'));

        $pool = $deducted + $paidGross;
        $rows = [];
        $statuses = [];
        foreach ($items as $item) {
            $cover = max(0, min($pool, $item['cents']));
            $pool -= $cover;
            $status = match (true) {
                $item['cents'] <= 0 => null,
                $cover === $item['cents'] => self::PAID,
                $cover > 0 => self::PARTIAL,
                default => self::UNPAID,
            };
            $statuses[$item['key']] = $status;
            $rows[] = [
                'key' => $item['key'], 'type' => $item['type'], 'id' => $item['id'], 'session_id' => $item['session_id'],
                'date' => $item['date'], 'amount' => self::money($item['cents']), 'covered' => self::money($cover), 'status' => $status,
            ];
        }

        return [
            'items' => $rows,
            'statuses' => $statuses,
            'adjustments' => $adjustments->map(fn (CoachAdjustment $a) => [
                'id' => $a->id, 'date' => $a->date, 'amount' => self::money(self::cents($a->amount)), 'reason' => $a->reason,
            ])->values()->all(),
            'payments' => $paymentRows,
            'totals' => [
                'earned' => self::money($earned),
                'deductions' => self::money($deducted),
                'paid_gross' => self::money($paidGross),
                'withheld' => self::money(self::sum($counted, 'withheld')),
                'net_paid' => self::money(self::sum($counted, 'net')),
                'balance' => self::money($earned - $deducted - $paidGross),
            ],
        ];
    }

    /** The balance at the end of $date: earned items, deductions and counted payments dated on or before it. */
    public static function balanceAt(array $ledger, string $date): string
    {
        return self::money(self::balanceWhere($ledger, fn (string $d) => $d <= $date));
    }

    /** @return array<string, mixed> opening (before $from), what happened in [$from, $to], closing (end of $to) */
    public static function statement(array $ledger, string $from, string $to): array
    {
        $in = fn (string $d) => $d >= $from && $d <= $to;
        $items = array_values(array_filter($ledger['items'], fn (array $i) => $in($i['date'])));
        $adjustments = array_values(array_filter($ledger['adjustments'], fn (array $a) => $in($a['date'])));
        $payments = array_values(array_filter($ledger['payments'], fn (array $p) => $in($p['date'])));
        $counted = array_filter($payments, fn (array $p) => $p['state'] === CoachPayment::COUNTED);
        $before = CarbonImmutable::parse($from)->subDay()->toDateString();

        return [
            'opening' => self::balanceAt($ledger, $before),
            'items' => $items,
            'adjustments' => $adjustments,
            'payments' => $payments,
            'totals' => [
                'earned' => self::money(self::sum($items, 'amount')),
                'deductions' => self::money(-array_sum(array_filter(array_map(fn (array $a) => self::cents($a['amount']), $adjustments), fn (int $c) => $c < 0))),
                'paid_gross' => self::money(self::sum($counted, 'gross')),
                'withheld' => self::money(self::sum($counted, 'withheld')),
                'net_paid' => self::money(self::sum($counted, 'net')),
            ],
            'closing' => self::balanceAt($ledger, $to),
        ];
    }

    /** @param callable(string): bool $within */
    private static function balanceWhere(array $ledger, callable $within): int
    {
        $earned = self::sum(array_filter($ledger['items'], fn (array $i) => $within($i['date'])), 'amount');
        $deducted = -array_sum(array_filter(
            array_map(fn (array $a) => $within($a['date']) ? self::cents($a['amount']) : 0, $ledger['adjustments']),
            fn (int $c) => $c < 0,
        ));
        $paid = self::sum(array_filter($ledger['payments'], fn (array $p) => $p['state'] === CoachPayment::COUNTED && $within($p['date'])), 'gross');

        return $earned - $deducted - $paid;
    }

    /** @return array<string, mixed> */
    private static function paymentRow(CoachPayment $p): array
    {
        return [
            'id' => $p->id,
            'date' => $p->countedOn(),
            'payment_date' => $p->payment_date,
            'gross' => $p->gross,
            'withholding_rate' => $p->withholding_rate,
            'withheld' => $p->withheld,
            'net' => $p->net,
            'method' => $p->method,
            'state' => $p->state(),
            'reference' => $p->method === CoachPayment::EXPENSE
                ? ($p->transaction_id ? '#'.$p->transaction_id : null)
                : $p->paymentOrder?->reference,
            'transaction_id' => $p->transaction_id,
            'payment_order_id' => $p->payment_order_id,
            'period_from' => $p->period_from,
            'period_to' => $p->period_to,
            'note' => $p->note,
        ];
    }

    /** @param iterable<array<string, mixed>> $rows */
    private static function sum(iterable $rows, string $field): int
    {
        $total = 0;
        foreach ($rows as $row) {
            $total += self::cents($row[$field]);
        }

        return $total;
    }

    public static function cents(mixed $amount): int
    {
        return $amount === null || $amount === '' ? 0 : (int) round(((float) $amount) * 100);
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private static function pad(int $id): string
    {
        return str_pad((string) $id, 10, '0', STR_PAD_LEFT);
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachLedgerTest`
Expected: PASS (9 tests).

- [ ] **Step 5: Commit**

```bash
git add app/Services/Coaches/CoachLedger.php tests/Feature/Coaches/CoachLedgerTest.php
git commit -m "feat(coaches): coach ledger with oldest-first statuses and statements

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---
### Task 3: Payment-order beneficiary type `coach`

**Files:**
- Modify: `app/Models/PaymentOrder.php` (`BENEFICIARY_TYPES`, `liveBeneficiaryName()`)
- Modify: `app/Http/Requests/PaymentOrder/SavePaymentOrderRequest.php` (table map)
- Modify: `app/Http/Controllers/PaymentOrderController.php` (`formOptions()` gets `coaches`)
- Modify: `resources/js/Pages/PaymentOrders/Partials/PaymentOrderForm.vue` (option, list, bank prefill)
- Modify: every page that passes `formOptions()` props to `PaymentOrderForm` (`resources/js/Pages/PaymentOrders/Create.vue`, `Edit.vue`: find them with `grep -rln "PaymentOrderForm" resources/js/Pages`), so they pass the `coaches` prop through.
- Modify: `resources/js/i18n/{ar,fr,en}.json` (`po.beneficiary_type.coach`)
- Test: `tests/Feature/Coaches/PaymentOrderCoachTest.php`

**Interfaces:**
- Produces: `PaymentOrder::BENEFICIARY_TYPES` gains `'coach'`. A draft's `liveBeneficiaryName()` is the coach's `name`. `formOptions()['coaches']` is `[{id, name, bank_name, rib}]`: active paid coaches, plus the current order's coach.
- `PaymentOrderService::approve()` already copies `liveBeneficiaryName()` into `beneficiary_name`. Nothing to change there.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Coaches/PaymentOrderCoachTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Models\PaymentOrder;
use App\Models\User;
use App\Services\Finance\PaymentOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class PaymentOrderCoachTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    private function payload(array $extra = []): array
    {
        return array_merge([
            'order_date' => '2026-11-25', 'subject' => 'Coach fees', 'amount' => 12000,
            'finance_category_id' => $this->salCategory()->id, 'finance_account_id' => $this->cashBox()->id,
            'payment_method' => 'bank',
        ], $extra);
    }

    #[Test]
    public function a_payment_order_can_pay_a_coach(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach('1500', ['name' => 'Karim Coach', 'bank_name' => 'BNA', 'rib' => '00100000000000009999']);

        $this->actingAs($admin)->post(route('payment-orders.store'), $this->payload([
            'beneficiary_type' => 'coach', 'beneficiary_id' => $coach->id,
        ]))->assertSessionHasNoErrors();

        $order = PaymentOrder::sole();
        $this->assertSame('Karim Coach', $order->liveBeneficiaryName());
        $this->assertSame('Karim Coach', $order->beneficiaryLabel());

        $approved = app(PaymentOrderService::class)->approve($order, $admin);
        $this->assertSame('Karim Coach', $approved->beneficiary_name);
    }

    #[Test]
    public function an_unknown_coach_is_refused(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('payment-orders.store'), $this->payload(['beneficiary_type' => 'coach', 'beneficiary_id' => 999999]))
            ->assertSessionHasErrors('beneficiary_id');
    }

    #[Test]
    public function the_form_lists_active_paid_coaches_with_bank_details(): void
    {
        $paid = $this->paidCoach('1500', ['name' => 'Paid One', 'bank_name' => 'CPA', 'rib' => '00200000000000001111']);
        $this->coach(['name' => 'Volunteer']);
        $this->paidCoach('1500', ['name' => 'Gone', 'is_active' => false]);

        $this->actingAs(User::factory()->admin()->create())->get(route('payment-orders.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('coaches', 1)
                ->where('coaches.0.id', $paid->id)
                ->where('coaches.0.bank_name', 'CPA')
                ->where('coaches.0.rib', '00200000000000001111'));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter PaymentOrderCoachTest`
Expected: FAIL. `beneficiary_type` "coach" is refused (validation error), and the page has no `coaches` prop.

- [ ] **Step 3: Implement**

In `app/Models/PaymentOrder.php`:

```php
    public const BENEFICIARY_TYPES = ['supplier', 'user', 'board_member', 'coach'];
```

In `liveBeneficiaryName()`, add this arm before `default`:

```php
            'coach' => Coach::whereKey($this->beneficiary_id)->value('name'),
```

Also add `use App\Models\Coach;` if the model is not in the same namespace. It is `App\Models`, so no import is needed.

In `SavePaymentOrderRequest::rules()`, add this arm to the `$table` match:

```php
            'coach' => 'coaches',
```

In `PaymentOrderController::formOptions(?PaymentOrder $current = null)`, add after `boardMembers`:

```php
            // Paid coaches still active, plus the coach this order already pays.
            'coaches' => Coach::query()
                ->where(fn ($q) => $q->where(fn ($q) => $q->where('is_active', true)->where('is_paid', true))
                    ->when($current?->beneficiary_type === 'coach' ? $current->beneficiary_id : null, fn ($q, $id) => $q->orWhere('id', $id)))
                ->orderBy('name')->get(['id', 'name', 'bank_name', 'rib']),
```

(import `App\Models\Coach`). Check which pages render with `formOptions()` (`grep -n "formOptions" app/Http/Controllers/PaymentOrderController.php`). Each of those pages declares the form props and passes them to `<PaymentOrderForm>`. Add `coaches: { type: Array, default: () => [] }` there and pass `:coaches="coaches"`, the same way `boardMembers` is passed.

In `PaymentOrderForm.vue`:
- Add the prop `coaches: { type: Array, default: () => [] }`, next to `boardMembers`.
- In `beneficiaryOptions`, map `coach: props.coaches`:

```js
    const list = { supplier: props.suppliers, user: props.users, board_member: props.boardMembers, coach: props.coaches }[form.beneficiary_type] || [];
```

- Replace the supplier-only bank prefill watch with one that serves both:

```js
// Picking a supplier or a coach fills the bank details once; they stay editable.
watch(() => form.beneficiary_id, (id) => {
    const list = { supplier: props.suppliers, coach: props.coaches }[form.beneficiary_type];
    const picked = list?.find((b) => String(b.id) === String(id));
    if (picked) {
        form.beneficiary_bank = picked.bank_name || '';
        form.beneficiary_rib = picked.rib || '';
    }
});
```

- Add the option after `board_member`:

```html
                        <option value="coach">{{ t('po.beneficiary_type.coach') }}</option>
```

i18n, inserted alphabetically before `po.beneficiary_type.supplier`:
- en: `"po.beneficiary_type.coach": "Coach"`
- fr: `"po.beneficiary_type.coach": "Entraîneur"`
- ar: `"po.beneficiary_type.coach": "مدرب"`

Check whether any other place lists beneficiary types for display (`grep -rn "beneficiary_type" resources/js app --include=*.vue --include=*.js --include=*.php`), for example a show page or an index filter. If one maps types to labels, add `coach` there too.

- [ ] **Step 4: Run tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter PaymentOrderCoachTest`
Expected: PASS (3 tests).

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter PaymentOrder`
Expected: PASS (the existing payment-order tests still pass).

Run: `npm run i18n:check` and then `npm run build`. Expected: both succeed.

- [ ] **Step 5: Commit**

```bash
git add app/Models/PaymentOrder.php app/Http/Requests/PaymentOrder/SavePaymentOrderRequest.php app/Http/Controllers/PaymentOrderController.php resources/js/Pages/PaymentOrders resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Coaches/PaymentOrderCoachTest.php
git commit -m "feat(payment-orders): a coach can be the beneficiary

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Pay a coach (service, route, expense link kept)

**Files:**
- Create: `app/Services/Coaches/CoachPayments.php`
- Create: `app/Http/Controllers/CoachPaymentController.php`
- Modify: `routes/web.php` (next to the other `coaches` routes, **before** `Route::resource('coaches', …)`)
- Modify: `config/permissions.php` (override `coaches.payments.store`)
- Modify: `app/Services/Activity/ActivityAction.php` (`COACH_PAID` in the constants, `ALL` and `AREAS['money']`)
- Modify: `app/Http/Controllers/TransactionController.php` (`update` keeps a non-player link)
- Modify: `resources/js/Pages/Transactions/Partials/TransactionForm.vue` (line 55: player field only for player links)
- Modify: `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/Coaches/CoachPaymentTest.php`

**Interfaces:**
- Consumes:
  - From Task 1: `CoachPayment::EXPENSE`, `PAYMENT_ORDER`, `METHODS`, and `CoachMoney::canPay`.
  - From Task 2: `CoachLedger::cents()` and `CoachLedger::money()`.
  - From Task 3: the `coach` beneficiary type.
  - Existing: `PaymentOrderService::create(array $data, User $by)`.
- Produces:
  - `CoachPayments::salaryCategory(): ?FinanceCategory` (static).
  - `CoachPayments::subject(Coach, ?string $from, ?string $to): string` (static; also used by the slip).
  - `CoachPayments::pay(Coach $coach, array $data, User $by): CoachPayment`.
  - Route `POST /coaches/{coach}/payments`, named `coaches.payments.store`.
  - Activity `ActivityAction::COACH_PAID = 'coach_paid'`.
  - Flash keys `flash.coach_paid`, `flash.coach_payment_order_created`, `flash.coach_no_salary_category`.
  - i18n `coach.pay_subject` (`… {name}`) and `coach.pay_subject_period` (`… {name} ({from}–{to})`).

Withholding is worked in integer cents and basis points, half-up: `withheld = intdiv(grossCents × rateBasisPoints + 5000, 10000)`. With floats, `round(333.33 × 15 / 100, 2)` can come out as 49.99 instead of 50.00. The integer form is exact.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Coaches/CoachPaymentTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Models\ActivityLog;
use App\Models\CoachPayment;
use App\Models\FiscalYear;
use App\Models\PaymentOrder;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Support\FiscalPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachPaymentTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'payment_date' => '2026-12-14', 'gross' => '10000', 'withholding_rate' => '10',
            'period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'note' => 'November',
            'method' => 'expense', 'finance_account_id' => $this->cashBox()->id, 'payment_method' => 'cash',
        ], $extra);
    }

    #[Test]
    public function a_direct_payment_records_the_net_as_a_salary_expense(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach('1500', ['name' => 'Karim Coach']);

        $this->actingAs($admin)->post(route('coaches.payments.store', $coach), $this->payload())
            ->assertRedirect()->assertSessionHas('success', 'flash.coach_paid');

        $payment = CoachPayment::sole();
        $this->assertSame(['10000.00', '10.00', '1000.00', '9000.00'], [$payment->gross, $payment->withholding_rate, $payment->withheld, $payment->net]);
        $this->assertSame(['2026-11-01', '2026-11-30', 'expense'], [$payment->period_from, $payment->period_to, $payment->method]);

        $tx = Transaction::findOrFail($payment->transaction_id);
        $this->assertSame('expense', $tx->transaction_type);
        $this->assertSame('9000.00', $tx->amount);
        $this->assertSame($this->salCategory()->id, $tx->finance_category_id);
        $this->assertSame('Paid', $tx->status);
        $this->assertSame(['Coach', $coach->id], [$tx->related_entity_type, (int) $tx->related_entity_id]);
        $this->assertStringContainsString('Karim Coach', $tx->title);
        $this->assertSame('2026-12-14', $tx->transaction_date->format('Y-m-d'));

        $log = ActivityLog::where('action', ActivityAction::COACH_PAID)->sole();
        $this->assertSame($coach->id, (int) $log->subject_id);
    }

    #[Test]
    public function withholding_is_rounded_half_up_to_the_cent(): void
    {
        $coach = $this->paidCoach();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('coaches.payments.store', $coach), $this->payload(['gross' => '333.33', 'withholding_rate' => '15']));
        $this->actingAs($admin)->post(route('coaches.payments.store', $coach), $this->payload(['gross' => '1234.56', 'withholding_rate' => '7.5']));

        $this->assertSame([['50.00', '283.33'], ['92.59', '1141.97']], CoachPayment::orderBy('id')->get()->map(fn ($p) => [$p->withheld, $p->net])->all());
    }

    #[Test]
    public function a_payment_order_payment_creates_a_draft_order_for_the_coach(): void
    {
        $coach = $this->paidCoach('1500', ['bank_name' => 'BNA', 'rib' => '00100000000000009999']);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.payments.store', $coach), $this->payload(['method' => 'payment_order', 'finance_account_id' => null, 'payment_method' => null]))
            ->assertSessionHas('success', 'flash.coach_payment_order_created');

        $payment = CoachPayment::sole();
        $order = PaymentOrder::findOrFail($payment->payment_order_id);
        $this->assertNull($payment->transaction_id);
        $this->assertSame(PaymentOrder::DRAFT, $order->status);
        $this->assertSame(['coach', $coach->id], [$order->beneficiary_type, (int) $order->beneficiary_id]);
        $this->assertSame(['BNA', '00100000000000009999'], [$order->beneficiary_bank, $order->beneficiary_rib]);
        $this->assertSame('9000.00', $order->amount);
        $this->assertSame($this->salCategory()->id, $order->finance_category_id);
        $this->assertSame(0, Transaction::count());
        $this->assertSame(CoachPayment::PENDING, $payment->state());
    }

    #[Test]
    public function a_closed_season_refuses_the_payment_and_records_nothing(): void
    {
        FiscalYear::firstOrCreate(['year' => FiscalPeriod::keyForDate('2026-12-14')])->update(['status' => 'closed']);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.payments.store', $this->paidCoach()), $this->payload())
            ->assertSessionHas('error', fn ($e) => is_array($e) && $e['key'] === 'flash.season_closed');

        $this->assertSame(0, CoachPayment::count());
        $this->assertSame(0, Transaction::count());
    }

    #[Test]
    public function validation_needs_a_cash_box_and_method_for_a_direct_payment(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.payments.store', $this->paidCoach()), $this->payload(['finance_account_id' => null, 'payment_method' => null, 'gross' => '0']))
            ->assertSessionHasErrors(['finance_account_id', 'payment_method', 'gross']);
    }

    #[Test]
    public function a_volunteer_cannot_be_paid(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.payments.store', $this->coach()), $this->payload())
            ->assertNotFound();
    }

    #[Test]
    public function paying_needs_finance_add_and_coaches_view(): void
    {
        $coach = $this->paidCoach();
        $this->actingAs($this->userWith(['finance' => ['view'], 'coaches' => ['view']]))
            ->post(route('coaches.payments.store', $coach), $this->payload())->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view', 'add']]))
            ->post(route('coaches.payments.store', $coach), $this->payload())->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view', 'add'], 'coaches' => ['view']]))
            ->post(route('coaches.payments.store', $coach), $this->payload(['method' => 'payment_order']))->assertForbidden();

        $this->assertSame(0, CoachPayment::count());
    }

    #[Test]
    public function a_missing_salary_category_is_reported(): void
    {
        $this->salCategory()->update(['code' => 'OLD']);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.payments.store', $this->paidCoach()), $this->payload())
            ->assertSessionHas('error', 'flash.coach_no_salary_category');
        $this->assertSame(0, CoachPayment::count());
    }

    #[Test]
    public function editing_a_coach_expense_keeps_its_coach_link(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach();
        $this->actingAs($admin)->post(route('coaches.payments.store', $coach), $this->payload());
        $tx = Transaction::sole();

        $this->actingAs($admin)->put(route('transactions.update', $tx), [
            'title' => 'Coach fees (fixed)', 'amount' => $tx->amount, 'transaction_type' => 'expense',
            'finance_category_id' => $tx->finance_category_id, 'finance_account_id' => $tx->finance_account_id,
            'transaction_date' => '2026-12-14', 'payment_method' => 'cash',
            'related_entity_type' => null, 'related_entity_id' => null,
        ])->assertSessionHasNoErrors();

        $tx->refresh();
        $this->assertSame('Coach fees (fixed)', $tx->title);
        $this->assertSame(['Coach', $coach->id], [$tx->related_entity_type, (int) $tx->related_entity_id]);
    }
}
```

The `ActivityLog` model and its column names (`action`, `subject_id`) are assumptions: check `app/Models/ActivityLog.php` and `tests/Feature/ActivityMoneyEventsTest.php`, and use the real names. If the `transactions.update` payload above misses a field that `StoreTransactionRequest` requires, add it the way other `transactions.update` tests do (`grep -rn "transactions.update" tests`).

- [ ] **Step 2: Run test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachPaymentTest`
Expected: FAIL with `Route [coaches.payments.store] not defined.`

- [ ] **Step 3: Write the service**

`app/Services/Coaches/CoachPayments.php`:

```php
<?php

namespace App\Services\Coaches;

use App\Models\Coach;
use App\Models\CoachPayment;
use App\Models\FinanceCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\Finance\PaymentOrderService;
use App\Support\UiLang;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pays a coach: straight away as a salary expense (amount = net), or as a
 * draft payment order the finance pages approve and pay. The withheld part
 * stays on the payment. A closed season refuses the expense
 * (ClosedFiscalYearException from TransactionObserver) and nothing is kept.
 */
final class CoachPayments
{
    public function __construct(private readonly PaymentOrderService $orders) {}

    public static function salaryCategory(): ?FinanceCategory
    {
        return FinanceCategory::query()->where('type', 'expense')->where('code', 'SAL')->first();
    }

    /** "Coach fees — name", with "(from–to)" when a period is given. */
    public static function subject(Coach $coach, ?string $from, ?string $to): string
    {
        $key = $from && $to ? 'coach.pay_subject_period' : 'coach.pay_subject';

        return Str::limit(strtr(UiLang::get($key), ['{name}' => $coach->name, '{from}' => (string) $from, '{to}' => (string) $to]), 150, '');
    }

    /**
     * @param  array{payment_date: string, gross: mixed, withholding_rate: mixed, method: string, period_from?: ?string,
     *     period_to?: ?string, note?: ?string, finance_account_id?: ?int, payment_method?: ?string}  $data
     */
    public function pay(Coach $coach, array $data, User $by): CoachPayment
    {
        $category = self::salaryCategory() ?? throw new \DomainException('flash.coach_no_salary_category');
        $gross = CoachLedger::cents($data['gross']);
        $basisPoints = (int) round(((float) $data['withholding_rate']) * 100);
        $withheld = intdiv($gross * $basisPoints + 5000, 10000);
        $net = $gross - $withheld;
        $subject = self::subject($coach, $data['period_from'] ?? null, $data['period_to'] ?? null);

        return DB::transaction(function () use ($coach, $data, $by, $category, $gross, $basisPoints, $withheld, $net, $subject) {
            $payment = new CoachPayment([
                'coach_id' => $coach->id,
                'payment_date' => $data['payment_date'],
                'gross' => CoachLedger::money($gross),
                'withholding_rate' => number_format($basisPoints / 100, 2, '.', ''),
                'withheld' => CoachLedger::money($withheld),
                'net' => CoachLedger::money($net),
                'period_from' => $data['period_from'] ?? null,
                'period_to' => $data['period_to'] ?? null,
                'method' => $data['method'],
                'note' => $data['note'] ?? null,
                'created_by' => $by->id,
            ]);

            if ($data['method'] === CoachPayment::EXPENSE) {
                $transaction = Transaction::create([
                    'title' => $subject,
                    'amount' => CoachLedger::money($net),
                    'transaction_date' => $data['payment_date'],
                    'transaction_type' => 'expense',
                    'finance_category_id' => $category->id,
                    'category' => Str::slug($category->name, '_'),
                    'finance_account_id' => $data['finance_account_id'],
                    'payment_method' => $data['payment_method'],
                    'payment_holder' => $coach->name,
                    'payment_bank_name' => $coach->bank_name,
                    'payment_account' => $coach->rib,
                    'related_entity_type' => 'Coach',
                    'related_entity_id' => $coach->id,
                    'description' => $data['note'] ?? null,
                    'status' => 'Paid',
                    'recorded_by_user_id' => $by->id,
                ]);
                ActivityRecorder::record($by, ActivityAction::TRANSACTION_RECORDED, $transaction, [
                    'amount' => (float) $transaction->amount, 'type' => 'expense',
                ]);
                $payment->transaction_id = $transaction->id;
            } else {
                $order = $this->orders->create([
                    'order_date' => $data['payment_date'],
                    'subject' => $subject,
                    'amount' => CoachLedger::money($net),
                    'finance_category_id' => $category->id,
                    'finance_account_id' => $data['finance_account_id'] ?? null,
                    'payment_method' => $data['payment_method'] ?? null,
                    'beneficiary_type' => 'coach',
                    'beneficiary_id' => $coach->id,
                    'beneficiary_bank' => $coach->bank_name,
                    'beneficiary_rib' => $coach->rib,
                    'observation' => $data['note'] ?? null,
                ], $by);
                $payment->payment_order_id = $order->id;
            }
            $payment->save();

            ActivityRecorder::record($by, ActivityAction::COACH_PAID, $coach, [
                'gross' => (float) $payment->gross, 'net' => (float) $payment->net, 'method' => $payment->method,
            ]);

            return $payment;
        });
    }
}
```

- [ ] **Step 4: Write the controller, route, override and activity code**

`app/Http/Controllers/CoachPaymentController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\Coach;
use App\Models\CoachPayment;
use App\Models\PaymentOrder;
use App\Services\Coaches\CoachPayments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The coach page's Pay dialog (finance → add, by override; also coaches → view). */
class CoachPaymentController extends Controller
{
    public function store(Request $request, Coach $coach, CoachPayments $payments): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermission('coaches', 'view'), 403);
        abort_unless($coach->is_paid, 404);

        $data = $request->validate([
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'gross' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'withholding_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'period_from' => ['nullable', 'date_format:Y-m-d', 'required_with:period_to'],
            'period_to' => ['nullable', 'date_format:Y-m-d', 'required_with:period_from', 'after_or_equal:period_from'],
            'note' => ['nullable', 'string', 'max:500'],
            'method' => ['required', Rule::in(CoachPayment::METHODS)],
            'finance_account_id' => [
                'nullable', 'required_if:method,'.CoachPayment::EXPENSE, 'integer',
                Rule::exists('finance_accounts', 'id')->where('is_active', true)->where('is_opening_fund', false),
            ],
            'payment_method' => ['nullable', 'required_if:method,'.CoachPayment::EXPENSE, Rule::in(PaymentOrder::METHODS)],
        ]);
        if ($data['method'] === CoachPayment::PAYMENT_ORDER) {
            abort_unless($user->hasPermission('payment_orders', 'add'), 403);
        }
        if (CoachPayments::salaryCategory() === null) {
            return back()->with('error', 'flash.coach_no_salary_category');
        }

        $payments->pay($coach, $data, $user);

        return back()->with('success', $data['method'] === CoachPayment::EXPENSE ? 'flash.coach_paid' : 'flash.coach_payment_order_created');
    }
}
```

Check the `finance_accounts` exists rule against `FinanceAccount::scopeSelectable()` (`app/Models/FinanceAccount.php:37`). If `selectable` adds more conditions, mirror them in the rule.

In `routes/web.php`, next to `coaches.legacy-names` / `coaches.presence-sheet` and before `Route::resource('coaches', …)`, add:

```php
        Route::post('/coaches/{coach}/payments', [CoachPaymentController::class, 'store'])->name('coaches.payments.store');
```

(import `App\Http\Controllers\CoachPaymentController` with the others at the top).

In `config/permissions.php` `overrides`, after `'coaches.presence-sheet'`:

```php
        // Coach money is finance: paying needs finance → add (the controller also asks coaches → view).
        'coaches.payments.store' => ['finance', 'add'],
```

In `app/Services/Activity/ActivityAction.php`:
- Add `const COACH_PAID = 'coach_paid';` next to `COACH_PRESENCE_SAVED`.
- Add `self::COACH_PAID` to `ALL`, next to `COACH_PRESENCE_SAVED`.
- Add it to `AREAS['money']`, at the end of that list.
- Do **not** add it to `QUALITY`: the payment itself is never cancelled. Its expense is, and that is logged as a transaction.

i18n (alphabetical; all three files):

| key | en | fr | ar |
|---|---|---|---|
| `activity.action.coach_paid` | Coach paid | Entraîneur payé | دفع أتعاب مدرب |
| `coach.pay_subject` | Coach fees — {name} | Honoraires d'entraîneur — {name} | أتعاب المدرب — {name} |
| `coach.pay_subject_period` | Coach fees — {name} ({from}–{to}) | Honoraires d'entraîneur — {name} ({from}–{to}) | أتعاب المدرب — {name} ({from}–{to}) |
| `flash.coach_no_salary_category` | No expense category with code SAL: add it in the finance settings. | Aucune catégorie de dépense au code SAL : ajoutez-la dans les réglages finances. | لا توجد فئة مصاريف بالرمز SAL: أضفها في إعدادات المالية. |
| `flash.coach_paid` | Payment recorded. | Paiement enregistré. | تم تسجيل الدفع. |
| `flash.coach_payment_order_created` | Payment order created as a draft: approve and pay it on the payment orders page. | Ordre de paiement créé en brouillon : validez-le et payez-le dans les ordres de paiement. | تم إنشاء أمر دفع كمسودة: صادق عليه وادفعه من صفحة أوامر الدفع. |

Check how activity labels are keyed (`grep -n "activity.action.coach_presence_saved" resources/js/i18n/en.json`) and follow the same form. `coach.pay` is already a message ("Pay"), so these keys use the `coach.pay_subject` form, not `coach.pay.subject`.

- [ ] **Step 5: Keep the coach link when a coach expense is edited**

In `TransactionController::update`, right after `$validated = $request->validated();`:

```php
        // Only player links are edited on this form: a coach payment's expense keeps its coach.
        if ($transaction->related_entity_type !== null && $transaction->related_entity_type !== 'Player') {
            unset($validated['related_entity_type'], $validated['related_entity_id']);
        }
```

In `resources/js/Pages/Transactions/Partials/TransactionForm.vue` line 55:

```js
    related_entity_id: props.transaction?.related_entity_type === 'Player' ? (props.transaction?.related_entity_id || '') : '',
```

Also look at `resources/js/Pages/Transactions/Show.vue` (or the page that shows one transaction): if it shows `related_entity_id` as a player without checking `related_entity_type === 'Player'`, add that check.

- [ ] **Step 6: Run tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachPaymentTest`
Expected: PASS (9 tests).

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "Transaction|ActivityAction|Permission"`
Expected: PASS. If a test checks that every `ActivityAction` code has a label or an area, it passes because of the i18n and `AREAS` entries.

Run: `npm run i18n:check` and `npm run build`. Expected: both succeed.

- [ ] **Step 7: Commit**

```bash
git add app/Services/Coaches/CoachPayments.php app/Http/Controllers/CoachPaymentController.php routes/web.php config/permissions.php app/Services/Activity/ActivityAction.php app/Http/Controllers/TransactionController.php resources/js/Pages/Transactions resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Coaches/CoachPaymentTest.php
git commit -m "feat(coaches): pay a coach by expense or payment order

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---
### Task 5: Bonuses and deductions

**Files:**
- Create: `app/Http/Controllers/CoachAdjustmentController.php`
- Modify: `routes/web.php`, `config/permissions.php`, `app/Services/Activity/ActivityAction.php`
- Modify: `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/Coaches/CoachAdjustmentTest.php`

**Interfaces:**
- Consumes (Task 1): `CoachAdjustment`, `Coach::adjustments()`.
- Produces:
  - `POST /coaches/{coach}/adjustments`, named `coaches.adjustments.store`. Body: `date`, `amount` (signed, not 0), `reason`.
  - `DELETE /coaches/{coach}/adjustments/{adjustment}`, named `coaches.adjustments.destroy`.
  - Activity codes `COACH_ADJUSTMENT_ADDED = 'coach_adjustment_added'` and `COACH_ADJUSTMENT_DELETED = 'coach_adjustment_deleted'`, both in area `money`.
  - Flash keys `flash.coach_adjustment_added` and `flash.coach_adjustment_deleted`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Coaches/CoachAdjustmentTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Models\ActivityLog;
use App\Models\CoachAdjustment;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachAdjustmentTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    #[Test]
    public function a_bonus_and_a_deduction_are_recorded_and_logged(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach();

        $this->actingAs($admin)->post(route('coaches.adjustments.store', $coach), ['date' => '2026-11-20', 'amount' => '500', 'reason' => 'Tournament'])
            ->assertRedirect()->assertSessionHas('success', 'flash.coach_adjustment_added');
        $this->actingAs($admin)->post(route('coaches.adjustments.store', $coach), ['date' => '2026-11-21', 'amount' => '-250.5', 'reason' => 'Late twice']);

        $this->assertSame(['500.00', '-250.50'], CoachAdjustment::orderBy('id')->pluck('amount')->all());
        $this->assertSame($admin->id, CoachAdjustment::first()->created_by);
        $this->assertSame(2, ActivityLog::where('action', ActivityAction::COACH_ADJUSTMENT_ADDED)->count());
    }

    #[Test]
    public function zero_and_missing_fields_are_refused(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.adjustments.store', $this->paidCoach()), ['date' => '20-11-2026', 'amount' => '0', 'reason' => ''])
            ->assertSessionHasErrors(['date', 'amount', 'reason']);
        $this->assertSame(0, CoachAdjustment::count());
    }

    #[Test]
    public function a_volunteer_has_no_adjustments(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.adjustments.store', $this->coach()), ['date' => '2026-11-20', 'amount' => '500', 'reason' => 'x'])
            ->assertNotFound();
    }

    #[Test]
    public function an_adjustment_is_deleted_only_through_its_own_coach(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach();
        $adjustment = $this->adjustment($coach, '2026-11-20', '500');

        $this->actingAs($admin)->delete(route('coaches.adjustments.destroy', [$this->paidCoach(), $adjustment]))->assertNotFound();
        $this->actingAs($admin)->delete(route('coaches.adjustments.destroy', [$coach, $adjustment]))
            ->assertSessionHas('success', 'flash.coach_adjustment_deleted');

        $this->assertSame(0, CoachAdjustment::count());
        $this->assertSame(1, ActivityLog::where('action', ActivityAction::COACH_ADJUSTMENT_DELETED)->count());
    }

    #[Test]
    public function rights_are_finance_add_and_delete_plus_coaches_view(): void
    {
        $coach = $this->paidCoach();
        $adjustment = $this->adjustment($coach, '2026-11-20', '500');
        $body = ['date' => '2026-11-20', 'amount' => '500', 'reason' => 'x'];

        $this->actingAs($this->userWith(['finance' => ['view'], 'coaches' => ['view']]))->post(route('coaches.adjustments.store', $coach), $body)->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view', 'add']]))->post(route('coaches.adjustments.store', $coach), $body)->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['add'], 'coaches' => ['view']]))->post(route('coaches.adjustments.store', $coach), $body)->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view', 'add'], 'coaches' => ['view']]))->delete(route('coaches.adjustments.destroy', [$coach, $adjustment]))->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view', 'delete'], 'coaches' => ['view']]))->delete(route('coaches.adjustments.destroy', [$coach, $adjustment]))->assertRedirect();

        $this->assertSame(0, CoachAdjustment::count());
    }
}
```

Use the real `ActivityLog` column names, as in Task 4.

- [ ] **Step 2: Run test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachAdjustmentTest`
Expected: FAIL with `Route [coaches.adjustments.store] not defined.`

- [ ] **Step 3: Implement**

`app/Http/Controllers/CoachAdjustmentController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\Coach;
use App\Models\CoachAdjustment;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Support\CoachMoney;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** A paid coach's bonuses (+) and deductions (−): finance → add / delete by override, and coaches → view. */
class CoachAdjustmentController extends Controller
{
    public function store(Request $request, Coach $coach): RedirectResponse
    {
        $this->guard($request, $coach);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'between:-9999999999,9999999999', function (string $attribute, mixed $value, Closure $fail) {
                if (round((float) $value, 2) == 0.0) {
                    $fail(__('validation.not_in', ['attribute' => $attribute]));
                }
            }],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $adjustment = $coach->adjustments()->create([
            'date' => $data['date'], 'amount' => round((float) $data['amount'], 2), 'reason' => trim($data['reason']),
            'created_by' => $request->user()->id,
        ]);
        ActivityRecorder::record($request->user(), ActivityAction::COACH_ADJUSTMENT_ADDED, $coach, [
            'amount' => (float) $adjustment->amount, 'date' => $adjustment->date,
        ]);

        return back()->with('success', 'flash.coach_adjustment_added');
    }

    public function destroy(Request $request, Coach $coach, CoachAdjustment $adjustment): RedirectResponse
    {
        $this->guard($request, $coach);
        abort_unless($adjustment->coach_id === $coach->id, 404);

        $adjustment->delete();
        ActivityRecorder::record($request->user(), ActivityAction::COACH_ADJUSTMENT_DELETED, $coach, [
            'amount' => (float) $adjustment->amount, 'date' => $adjustment->date,
        ]);

        return back()->with('success', 'flash.coach_adjustment_deleted');
    }

    private function guard(Request $request, Coach $coach): void
    {
        abort_unless($request->user()->hasPermission('coaches', 'view'), 403);
        // Permissions are per action: finance add or delete alone must not reach coach money.
        abort_unless(CoachMoney::canSee($request->user()), 403);
        abort_unless($coach->is_paid, 404);
    }
}
```

Routes (next to `coaches.payments.store`):

```php
        Route::post('/coaches/{coach}/adjustments', [CoachAdjustmentController::class, 'store'])->name('coaches.adjustments.store');
        Route::delete('/coaches/{coach}/adjustments/{adjustment}', [CoachAdjustmentController::class, 'destroy'])->name('coaches.adjustments.destroy');
```

Overrides (after `coaches.payments.store`):

```php
        'coaches.adjustments.store' => ['finance', 'add'],
        'coaches.adjustments.destroy' => ['finance', 'delete'],
```

Activity:
- Add both constants next to `COACH_PAID`.
- Add both to `ALL`.
- Add both to `AREAS['money']`.
- Do not add them to `QUALITY`.
- `tests/Unit/ActivityRecorderTest.php` asserts the size of `ActivityAction::ALL` (148 after Task 4): raise it to 150.

i18n (alphabetical; all three files):

| key | en | fr | ar |
|---|---|---|---|
| `activity.action.coach_adjustment_added` | Coach bonus or deduction added | Prime ou retenue d'entraîneur ajoutée | إضافة منحة أو خصم لمدرب |
| `activity.action.coach_adjustment_deleted` | Coach bonus or deduction deleted | Prime ou retenue d'entraîneur supprimée | حذف منحة أو خصم لمدرب |
| `flash.coach_adjustment_added` | Adjustment recorded. | Ajustement enregistré. | تم تسجيل التعديل. |
| `flash.coach_adjustment_deleted` | Adjustment deleted. | Ajustement supprimé. | تم حذف التعديل. |

- [ ] **Step 4: Run tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachAdjustmentTest`
Expected: PASS (5 tests).

Run: `npm run i18n:check`. Expected: OK.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/CoachAdjustmentController.php routes/web.php config/permissions.php app/Services/Activity/ActivityAction.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Coaches/CoachAdjustmentTest.php
git commit -m "feat(coaches): bonuses and deductions

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 6: Coach page money props

**Files:**
- Modify: `app/Services/Coaches/CoachSessions.php` (`line_id` on every row; public `byLineIds()`)
- Modify: `app/Http/Controllers/CoachController.php` (`show`)
- Test: `tests/Feature/Coaches/CoachPageMoneyTest.php`

**Interfaces:**
- Consumes (Task 2): `CoachLedger::build`, `CoachLedger::statement`, `CoachMoney::canPay`.
- Produces (consumed by Tasks 7 and 8):
  - Every `CoachSessions` row gets `line_id` (int, always sent).
  - `CoachSessions::byLineIds(array $ids): array<int, array>` returns rows (with `rate`) keyed by line id.
  - Coach page props when Finance view **and** the coach is paid:
    - `coach.withholding_rate` (string) and `coach.default_rate`.
    - `sessions[].status` (`paid | partial | unpaid | null`).
    - `money`, shaped as:

      ```
      {
        balance: '0.00',
        totals: { earned, deductions, paid_gross, withheld, net_paid, balance },
        range: { opening, closing, totals: { earned, deductions, paid_gross, withheld, net_paid }, adjustments: [...], payments: [...] },
      }
      ```

      `adjustments` and `payments` keep the ledger row shapes from Task 2.
    - `canPay` (bool).
    - `payOptions: { accounts: [{id, label}], methods: [...PaymentOrder::METHODS], canPaymentOrder: bool }`.
  - Otherwise none of `money`, `canPay`, `payOptions`, `status` or `withholding_rate` is in the props. `canPay` is then simply `false` in the page's prop default.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Coaches/CoachPageMoneyTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachPageMoneyTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedMoney(): \App\Models\Coach
    {
        $coach = $this->paidCoach('1000', ['withholding_rate' => '10']);
        $u15 = $this->category();
        $this->line($this->training($u15, '2026-10-20', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->line($this->training($u15, '2026-11-10', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->expensePayment($coach, '2026-11-15', '1500', '10');
        $this->adjustment($coach, '2026-11-20', '-100', 'Late');

        return $coach;
    }

    #[Test]
    public function finance_view_sees_statuses_balance_and_the_range(): void
    {
        $coach = $this->seedMoney();
        $viewer = $this->userWith(['coaches' => ['view'], 'finance' => ['view']]);

        $this->actingAs($viewer)->get(route('coaches.show', [$coach, 'from' => '2026-11-01', 'to' => '2026-11-30']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Coaches/Show')
                ->where('sessions.0.status', 'partial')
                ->has('sessions.0.line_id')
                ->where('coach.withholding_rate', '10.00')
                ->where('money.balance', '400.00')
                ->where('money.range.opening', '1000.00')
                ->where('money.range.closing', '400.00')
                ->where('money.range.totals.paid_gross', '1500.00')
                ->where('money.range.totals.deductions', '100.00')
                ->has('money.range.payments', 1)
                ->has('money.range.adjustments', 1)
                ->where('canPay', false));
    }

    #[Test]
    public function finance_add_can_pay_and_gets_the_cash_boxes(): void
    {
        $coach = $this->seedMoney();
        $box = $this->cashBox();

        $this->actingAs($this->userWith(['coaches' => ['view'], 'finance' => ['view', 'add']]))->get(route('coaches.show', $coach))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canPay', true)
                ->where('payOptions.accounts.0.id', $box->id)
                ->where('payOptions.canPaymentOrder', false)
                ->has('payOptions.methods'));
    }

    #[Test]
    public function without_finance_view_no_money_leaves_the_server(): void
    {
        $coach = $this->seedMoney();

        $this->actingAs($this->userWith(['coaches' => ['view']]))->get(route('coaches.show', $coach))
            ->assertInertia(fn (Assert $page) => $page
                ->missing('money')
                ->missing('payOptions')
                ->missing('coach.withholding_rate')
                ->missing('sessions.0.status')
                ->missing('sessions.0.rate')
                ->has('sessions.0.line_id'));
    }

    #[Test]
    public function a_volunteer_page_has_no_money_even_with_finance_view(): void
    {
        $coach = $this->coach();
        $this->line($this->training($this->category(), '2026-11-10', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '0']);

        $this->actingAs(User::factory()->admin()->create())->get(route('coaches.show', $coach))
            ->assertInertia(fn (Assert $page) => $page->missing('money')->missing('sessions.0.status'));
    }
}
```

The default range is the current season. With `Carbon::setTestNow('2026-12-14')`, that season covers October and November 2026 (it starts in September). If `Season::current()` starts in another month in this app, check that the dates above fall inside it.

- [ ] **Step 2: Run test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachPageMoneyTest`
Expected: FAIL (`sessions.0.status` / `money` missing).

- [ ] **Step 3: Implement**

In `CoachSessions::row()`, add `'line_id' => $line->id,` as the first key. Add this public method:

```php
    /** @param list<int> $ids @return array<int, array<string, mixed>> rows with price, keyed by line id */
    public function byLineIds(array $ids): array
    {
        return SessionCoach::query()->whereIn('id', $ids)
            ->with(['trainingSession.branch', 'trainingSession.category', 'trainingSession.group', 'replaces.coach:id,name'])
            ->get()->mapWithKeys(fn (SessionCoach $l) => [$l->id => $this->row($l, true)])->all();
    }
```

In `CoachController::show`, after `$rows = $sessions->inRange(...)`:

```php
        $ledgerProps = [];
        if ($money && $coach->is_paid) {
            $ledger = $ledgers->build($coach);
            $statement = CoachLedger::statement($ledger, $from, $to);
            $rows = array_map(fn (array $r) => $r + ['status' => $ledger['statuses']['s'.$r['line_id']] ?? null], $rows);
            unset($statement['items']);
            $ledgerProps = [
                'money' => ['balance' => $ledger['totals']['balance'], 'totals' => $ledger['totals'], 'range' => $statement],
                'canPay' => CoachMoney::canPay($request->user()),
                'payOptions' => [
                    'accounts' => FinanceAccount::selectable()
                        ->with(['branch:id,name,name_ar,name_fr,name_en', 'category:id,name,name_ar,name_fr,name_en'])->get()
                        ->map(fn (FinanceAccount $a) => ['id' => $a->id, 'label' => FinanceAccountLabel::for($a)])->values(),
                    'methods' => PaymentOrder::METHODS,
                    'canPaymentOrder' => $request->user()->hasPermission('payment_orders', 'add'),
                ],
            ];
        }
```

- Add `CoachLedger $ledgers` to the method's parameters.
- In the `coach` prop, change the money spread to `...($money ? ['default_rate' => $coach->default_rate, 'withholding_rate' => $coach->withholding_rate] : [])`.
- Append `...$ledgerProps` to the render array.
- `totals` stays as P2 computed it, from `$rows`.
- Imports: `App\Models\FinanceAccount`, `App\Models\PaymentOrder`, `App\Services\Coaches\CoachLedger`, `App\Support\FinanceAccountLabel`.
- Check that `FinanceAccountLabel::for` reads the `branch` / `category` relations, as `FiltersTransactions` loads them.

- [ ] **Step 4: Run tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "CoachPageMoneyTest|CoachPageTest"`
Expected: PASS (the P2 page test still passes; `line_id` is only an extra key).

- [ ] **Step 5: Commit**

```bash
git add app/Services/Coaches/CoachSessions.php app/Http/Controllers/CoachController.php tests/Feature/Coaches/CoachPageMoneyTest.php
git commit -m "feat(coaches): balance, statuses, payments and adjustments on the coach page props

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 7: Statement and payment slip PDFs

**Files:**
- Create: `app/Http/Controllers/CoachPrintController.php`
- Create: `resources/views/pdf/coach-statement.blade.php`
- Create: `resources/views/pdf/coach-payment-slip.blade.php`
- Modify: `routes/web.php`, `config/permissions.php`
- Modify: `resources/js/i18n/{ar,fr,en}.json` (the `UiLang` strings the PDFs print)
- Test: `tests/Feature/Coaches/CoachPrintTest.php`

**Interfaces:**
- Consumes:
  - From Task 2: `CoachLedger::build`, `statement`, `balanceAt`.
  - From Task 4: `CoachPayments::subject`.
  - From Task 6: `CoachSessions::byLineIds`.
  - Existing: `PdfService::stream(string $html, string $filename, bool $rtl, bool $landscape = false)`, `ClubHeader::data()`, `BoardSignatories::names()` (`president`, `treasurer`, …), `AmountInWords::format(float, string $locale)`, `PdfText::ltrIfLatin()`, and the partials `pdf.partials.header` and `pdf.partials.sign-line`.
- Produces:
  - `GET /coaches/{coach}/statement?from=&to=`, named `coaches.statement` (override `['finance', 'view']`).
  - `GET /coaches/{coach}/payments/{payment}/slip`, named `coaches.payments.slip` (override `['finance', 'view']`).
  - These i18n keys, which Task 8 also uses:
    - `coach.status.paid`, `coach.status.partial`, `coach.status.unpaid`
    - `coach.payment_state.counted`, `coach.payment_state.pending`, `coach.payment_state.void`
    - `coach.money.*`: `balance`, `advance`, `opening`, `closing`, `earned`, `deductions`, `paid_gross`, `withheld`, `net`, `net_paid`, `gross`, `withholding_rate`, `period`, `method`, `reference`, `reason`, `amount`, `status`, `adjustments`, `payments`, `sessions`, `bonus`, `deduction`
    - `coach.method.expense`, `coach.method.payment_order`
    - `coach.statement.title`, `coach.slip.title`, `coach.slip.net_words`, `coach.slip.balance_after`, `coach.sign.coach`

- [ ] **Step 1: Write the failing test**

`tests/Feature/Coaches/CoachPrintTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\User;
use App\Services\Pdf\PdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachPrintTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: \App\Models\Coach, 1: \App\Models\CoachPayment} */
    private function seedMoney(): array
    {
        $coach = $this->paidCoach('1000', ['name' => 'Karim Coach']);
        $u15 = $this->category();
        $this->line($this->training($u15, '2026-10-20', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->line($this->training($u15, '2026-11-10', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->adjustment($coach, '2026-11-20', '-100', 'Late twice');
        $payment = $this->expensePayment($coach, '2026-11-15', '1500', '10');

        return [$coach, $payment];
    }

    /** Runs the request with PdfService mocked; returns the html and file name it was given. */
    private function capture(User $user, string $url): \ArrayObject
    {
        $seen = new \ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('stream')->once()->andReturnUsing(function (string $html, string $filename) use ($seen) {
                $seen['html'] = $html;
                $seen['file'] = $filename;

                return response('pdf');
            });
        });
        $this->actingAs($user)->get($url)->assertOk();

        return $seen;
    }

    #[Test]
    public function the_statement_prints_opening_items_and_closing(): void
    {
        [$coach] = $this->seedMoney();
        $seen = $this->capture(User::factory()->admin()->create(['preferred_lng' => 'en']),
            route('coaches.statement', [$coach, 'from' => '2026-11-01', 'to' => '2026-11-30']));

        $html = $seen['html'];
        $this->assertStringContainsString('Karim Coach', $html);
        $this->assertStringContainsString('Late twice', $html);
        $this->assertStringContainsString('1,000.00', $html); // opening
        $this->assertStringContainsString('400.00', $html);   // closing
        $this->assertStringContainsString('2026-11-10', $html);
        $this->assertStringNotContainsString('2026-10-20', $html);
        $this->assertSame("coach-statement-{$coach->id}-2026-11-01-2026-11-30.pdf", $seen['file']);
    }

    #[Test]
    public function the_slip_prints_gross_withheld_net_and_words(): void
    {
        [$coach, $payment] = $this->seedMoney();
        $seen = $this->capture(User::factory()->admin()->create(['preferred_lng' => 'en']),
            route('coaches.payments.slip', [$coach, $payment]));

        $html = $seen['html'];
        foreach (['1,500.00', '150.00', '1,350.00', 'Karim Coach'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertSame("coach-payment-{$payment->id}.pdf", $seen['file']);
    }

    #[Test]
    public function a_slip_of_another_coach_is_not_found(): void
    {
        [, $payment] = $this->seedMoney();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('coaches.payments.slip', [$this->paidCoach(), $payment]))->assertNotFound();
    }

    #[Test]
    public function prints_need_finance_view_and_coaches_view(): void
    {
        [$coach, $payment] = $this->seedMoney();

        $this->actingAs($this->userWith(['coaches' => ['view']]))->get(route('coaches.statement', [$coach, 'from' => '2026-11-01', 'to' => '2026-11-30']))->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view']]))->get(route('coaches.payments.slip', [$coach, $payment]))->assertForbidden();
    }

    #[DataProvider('locales')]
    #[Test]
    public function both_pdfs_render_in_every_language(string $locale): void
    {
        [$coach, $payment] = $this->seedMoney();
        $user = User::factory()->admin()->create(['preferred_lng' => $locale]);

        $this->actingAs($user)->get(route('coaches.statement', [$coach, 'from' => '2026-10-01', 'to' => '2026-12-31']))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($user)->get(route('coaches.payments.slip', [$coach, $payment]))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public static function locales(): array
    {
        return [['ar'], ['fr'], ['en']];
    }
}
```

Check how money is formatted in other PDFs (`payment-order.blade.php` line 3 uses `number_format($v, 2, ',', ' ')` plus the currency). Use the **same** formatter here, and adjust the expected strings in the test to it (`'1 000,00'` instead of `'1,000.00'`). Pick one formatter, write it once at the top of each view, and make the assertions match it.

- [ ] **Step 2: Run test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachPrintTest`
Expected: FAIL with `Route [coaches.statement] not defined.`

- [ ] **Step 3: Write the controller**

`app/Http/Controllers/CoachPrintController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\Coach;
use App\Models\CoachPayment;
use App\Services\Coaches\CoachLedger;
use App\Services\Coaches\CoachPayments;
use App\Services\Coaches\CoachSessions;
use App\Services\Pdf\BoardSignatories;
use App\Services\Pdf\ClubHeader;
use App\Services\Pdf\PdfService;
use App\Support\AmountInWords;
use App\Support\UiLang;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A paid coach's statement for a range and the slip of one payment (finance → view by override; coaches → view). */
class CoachPrintController extends Controller
{
    public function __construct(private readonly PdfService $pdf, private readonly CoachLedger $ledgers) {}

    public function statement(Request $request, Coach $coach, CoachSessions $sessions): Response
    {
        $this->guard($request, $coach);
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
        ]);
        [$from, $to] = $data['to'] < $data['from'] ? [$data['to'], $data['from']] : [$data['from'], $data['to']];
        $ledger = $this->ledgers->build($coach);
        $statement = CoachLedger::statement($ledger, $from, $to);
        $lines = $sessions->byLineIds(array_column(array_filter($statement['items'], fn (array $i) => $i['type'] === 'session'), 'id'));
        $reasons = collect($ledger['adjustments'])->pluck('reason', 'id');
        $locale = app()->getLocale();

        $html = view('pdf.coach-statement', [
            'club' => ClubHeader::data(),
            'rtl' => $locale === 'ar',
            'coach' => $coach,
            'from' => $from,
            'to' => $to,
            'statement' => $statement,
            'rows' => array_map(fn (array $i) => $i + [
                'time' => $lines[$i['id']]['time'] ?? null,
                'label' => $i['type'] === 'session' ? ($lines[$i['id']]['where'] ?? '') : (string) $reasons->get($i['id']),
            ], $statement['items']),
            'signatories' => BoardSignatories::names(),
        ])->render();

        return $this->pdf->stream($html, "coach-statement-{$coach->id}-{$from}-{$to}.pdf", $locale === 'ar');
    }

    public function slip(Request $request, Coach $coach, CoachPayment $payment): Response
    {
        $this->guard($request, $coach);
        abort_unless($payment->coach_id === $coach->id, 404);
        $payment->load(['transaction', 'paymentOrder']);
        $ledger = $this->ledgers->build($coach);
        $row = collect($ledger['payments'])->firstWhere('id', $payment->id);
        $locale = app()->getLocale();

        $html = view('pdf.coach-payment-slip', [
            'club' => ClubHeader::data(),
            'rtl' => $locale === 'ar',
            'coach' => $coach,
            'payment' => $payment,
            'row' => $row,
            'subject' => CoachPayments::subject($coach, $payment->period_from, $payment->period_to),
            'words' => AmountInWords::format((float) $payment->net, $locale),
            'method' => $this->methodLabel($payment),
            'balanceAfter' => CoachLedger::balanceAt($ledger, $row['date']),
            'signatories' => BoardSignatories::names(),
        ])->render();

        return $this->pdf->stream($html, "coach-payment-{$payment->id}.pdf", $locale === 'ar');
    }

    private function guard(Request $request, Coach $coach): void
    {
        abort_unless($request->user()->hasPermission('coaches', 'view'), 403);
        abort_unless($coach->is_paid, 404);
    }

    /** "Direct expense · Cash" or "Payment order · 04/2026". */
    private function methodLabel(CoachPayment $payment): string
    {
        if ($payment->method === CoachPayment::PAYMENT_ORDER) {
            return UiLang::get('coach.method.payment_order').($payment->paymentOrder ? ' · '.$payment->paymentOrder->reference : '');
        }
        $method = $payment->transaction?->payment_method;
        $key = ['bank' => 'bank_transfer', 'cash' => 'cash', 'ccp' => 'ccp', 'baridimob' => 'baridimob', 'cheque' => 'cheque'][$method] ?? 'other';

        return UiLang::get('coach.method.expense').($method ? ' · '.UiLang::get($key) : '');
    }
}
```

The payment-method label map is copied from `PaymentOrderPrintController::methodKey()`. Do not copy it: make that method `public static` and call `PaymentOrderPrintController::methodKey($method)`.

Routes (next to the other coach money routes):

```php
        Route::get('/coaches/{coach}/statement', [CoachPrintController::class, 'statement'])->name('coaches.statement');
        Route::get('/coaches/{coach}/payments/{payment}/slip', [CoachPrintController::class, 'slip'])->name('coaches.payments.slip');
```

Overrides:

```php
        // Printing coach money is reading finance.
        'coaches.statement' => ['finance', 'view'],
        'coaches.payments.slip' => ['finance', 'view'],
```

- [ ] **Step 4: Write the views**

Both views follow `resources/views/pdf/coach-presence-sheet.blade.php` and `payment-order.blade.php`:
- The same `@php` head: `$L = fn (string $key) => \App\Support\UiLang::get($key);`, the `$money` formatter of `payment-order.blade.php`, and `$start = $rtl ? 'right' : 'left';`.
- `@include('pdf.partials.header')`.
- Inline CSS only.
- Latin text inside Arabic goes through `\App\Support\PdfText::ltrIfLatin()`. That covers the coach name, references, reasons and dates.

`resources/views/pdf/coach-statement.blade.php` prints, in order:
1. The title `coach.statement.title`, then the coach name, then `coach.money.period`: `{from} – {to}`.
2. A one-row table: `coach.money.opening` = `$money($statement['opening'])`.
3. Table `coach.money.sessions` with columns date (+ time), label (`where` / adjustment reason), `coach.money.amount`, `coach.money.status` (`$L('coach.status.'.$row['status'])`, or `—` when null). An adjustment row (a bonus) shows `coach.money.bonus` before its reason.
4. Table `coach.money.adjustments`, only the deductions of the range (`amount < 0`): date, reason, amount.
5. Table `coach.money.payments`: date, `coach.money.gross`, `coach.money.withheld`, `coach.money.net`, reference, state (`$L('coach.payment_state.'.$p['state'])`). Void rows get `text-decoration: line-through`.
6. Totals table: earned, deductions, paid gross, withheld, net paid (from `$statement['totals']`).
7. `coach.money.closing` = `$money($statement['closing'])`. When it is negative, label it `coach.money.advance` and print the absolute value.
8. Signatures, as a 3-column table. Each cell has a bold label, the name under it, then `@include('pdf.partials.sign-line')`. Left to right:
   - `coach.sign.coach`, with the coach's name;
   - `po.pdf.treasurer`, with `$signatories['treasurer'] ?? ''`;
   - `po.pdf.president`, with `$signatories['president'] ?? ''`.

`resources/views/pdf/coach-payment-slip.blade.php` prints:
1. The title `coach.slip.title`, then a label/value table:
   - coach name;
   - `$subject`;
   - `coach.money.period` (when set);
   - date;
   - `coach.money.gross`;
   - `coach.money.withholding_rate` (`{rate} %`);
   - `coach.money.withheld`;
   - `coach.money.net` (bold);
   - `coach.slip.net_words` = `$words`;
   - `coach.money.method` = `$method`;
   - reference = `$row['reference']`;
   - state = `$L('coach.payment_state.'.$row['state'])`;
   - `coach.slip.balance_after` = `$money($balanceAfter)` (as `coach.money.advance` when negative).
2. The same 3-column signature table.

i18n (alphabetical; all three files). Before adding, check that no existing key sits on a prefix of these: `grep -n '"coach.money"\|"coach.status"\|"coach.method"\|"coach.statement"\|"coach.slip"\|"coach.sign"\|"coach.payment_state"' resources/js/i18n/en.json` must print nothing.

| key | en | fr | ar |
|---|---|---|---|
| `coach.method.expense` | Direct expense | Dépense directe | مصروف مباشر |
| `coach.method.payment_order` | Payment order | Ordre de paiement | أمر دفع |
| `coach.money.adjustments` | Bonuses and deductions | Primes et retenues | المنح والخصومات |
| `coach.money.advance` | Advance | Avance | تسبيق |
| `coach.money.amount` | Amount | Montant | المبلغ |
| `coach.money.balance` | Balance due | Solde dû | الرصيد المستحق |
| `coach.money.bonus` | Bonus | Prime | منحة |
| `coach.money.closing` | Closing balance | Solde de clôture | الرصيد الختامي |
| `coach.money.deduction` | Deduction | Retenue | خصم |
| `coach.money.deductions` | Deductions | Retenues | الخصومات |
| `coach.money.earned` | Earned | Acquis | المستحق |
| `coach.money.gross` | Gross | Brut | الإجمالي |
| `coach.money.method` | Payment | Paiement | طريقة الدفع |
| `coach.money.net` | Net paid | Net versé | الصافي المدفوع |
| `coach.money.net_paid` | Net paid | Net versé | الصافي المدفوع |
| `coach.money.opening` | Opening balance | Solde d'ouverture | الرصيد الافتتاحي |
| `coach.money.paid_gross` | Paid (gross) | Payé (brut) | المدفوع (إجمالي) |
| `coach.money.payments` | Payments | Paiements | الدفعات |
| `coach.money.period` | Period | Période | الفترة |
| `coach.money.reason` | Reason | Motif | السبب |
| `coach.money.reference` | Reference | Référence | المرجع |
| `coach.money.sessions` | Sessions | Séances | الحصص |
| `coach.money.status` | Status | Statut | الحالة |
| `coach.money.withheld` | Withheld | Retenue à la source | المقتطع |
| `coach.money.withholding_rate` | Withholding | Taux de retenue | نسبة الاقتطاع |
| `coach.payment_state.counted` | Paid | Payé | مدفوع |
| `coach.payment_state.pending` | Awaiting the payment order | En attente de l'ordre de paiement | في انتظار أمر الدفع |
| `coach.payment_state.void` | Cancelled | Annulé | ملغى |
| `coach.sign.coach` | The coach | L'entraîneur | المدرب |
| `coach.slip.balance_after` | Balance after this payment | Solde après ce paiement | الرصيد بعد هذه الدفعة |
| `coach.slip.net_words` | Net amount in words | Net en lettres | الصافي بالحروف |
| `coach.slip.title` | Coach payment slip | Bordereau de paiement d'entraîneur | وصل دفع أتعاب مدرب |
| `coach.statement.title` | Coach statement | Relevé d'entraîneur | كشف حساب مدرب |
| `coach.status.paid` | Paid | Payé | مدفوع |
| `coach.status.partial` | Partly paid | Payé en partie | مدفوع جزئيا |
| `coach.status.unpaid` | Unpaid | Non payé | غير مدفوع |

- [ ] **Step 5: Run tests, then look at the PDFs**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "CoachPrintTest|PaymentOrderPrint"`
Expected: PASS (5 + 3 locale cases, and the payment-order print tests after the `methodKey` change).

Run: `npm run i18n:check`. Expected: OK.

Then save one statement and one slip in Arabic and one in French as files and look at them with the Read tool. Do this with a short artisan tinker script that renders the views through `PdfService` and writes the bytes into the scratchpad, or by rendering mPDF output to a file. Check:
- the Arabic is right-to-left and joined;
- Latin names are not reversed;
- the tables fit the page.

Fix the layout if needed.

- [ ] **Step 6: Commit**

```bash
git add app/Http/Controllers/CoachPrintController.php app/Http/Controllers/PaymentOrderPrintController.php resources/views/pdf/coach-statement.blade.php resources/views/pdf/coach-payment-slip.blade.php routes/web.php config/permissions.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Coaches/CoachPrintTest.php
git commit -m "feat(coaches): statement and payment slip PDFs

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---
### Task 8: Coach page money UI (balance, statuses, payments, Pay and adjustment dialogs)

**Files:**
- Create: `resources/js/Pages/Coaches/Partials/CoachPayModal.vue`
- Create: `resources/js/Pages/Coaches/Partials/CoachAdjustmentModal.vue`
- Modify: `resources/js/Pages/Coaches/Show.vue`
- Modify: `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/Coaches/CoachPageMoneyTest.php` (one render check)

**Interfaces:**
- Consumes:
  - Task 6 props: `money`, `canPay`, `payOptions`, `sessions[].status`, `coach.withholding_rate`.
  - Task 4 route: `coaches.payments.store`.
  - Task 5 routes: `coaches.adjustments.store` and `coaches.adjustments.destroy`.
  - Task 7 routes: `coaches.statement` and `coaches.payments.slip`, plus the i18n keys `coach.money.*`, `coach.status.*`, `coach.payment_state.*` and `coach.method.*`.
  - Existing: `statusLabel(t, 'payment_method', code)` from `resources/js/lib/statusLabels.js`, `Modal`, `ConfirmModal`, `InputError`, and `useCan()` (`can(module, action)`).
- Produces: UI only.

Page layout (only when the `money` prop is present):
1. Under the header: a **balance card**.
   - When `money.balance` ≥ 0, it reads `coach.money.balance` with the amount. When it is negative, it reads `coach.money.advance` with the absolute amount.
   - Next to it: the buttons **Pay** (`canPay`), **Add adjustment** (`canPay`) and **Print statement** (always; a link opening `route('coaches.statement', { coach: coach.id, from: range.from, to: range.to })` in a new tab).
2. In the existing range section, under the P2 count chips: a row of range chips — opening, earned, deductions, paid (gross), withheld, net paid, closing (from `money.range`).
3. In the sessions table: a **Status** column after the price. It shows a badge `coach.status.<status>`, or `—` when the status is null.
4. After the sessions section: a **Payments** section (`money.range.payments`).
   - Columns: date, gross, withheld, net, method (`coach.method.<method>`) with the reference, state, and slip.
   - The reference links to `route('transactions.show', p.transaction_id)` when `can('transactions', 'view')`. For an order it links to `route('payment-orders.show', p.payment_order_id)` when `can('payment_orders', 'view')`.
   - A void row is struck through (`line-through text-slate-400`). A pending row shows the badge `coach.payment_state.pending`.
   - The slip link (`route('coaches.payments.slip', [coach.id, p.id])`, new tab) is shown on rows that are not void.
5. An **Adjustments** section (`money.range.adjustments`).
   - Columns: date, amount (green when > 0, red when < 0), reason, and a delete IconButton when `can('finance', 'delete')`.
   - Delete asks first through `ConfirmModal`, then calls `router.delete(route('coaches.adjustments.destroy', [coach.id, a.id]), { preserveScroll: true })`.

- [ ] **Step 1: Add the render check**

Append to `tests/Feature/Coaches/CoachPageMoneyTest.php`:

```php
    #[Test]
    public function the_money_page_renders_for_a_finance_user(): void
    {
        $coach = $this->seedMoney();

        $this->actingAs(User::factory()->admin()->create())->get(route('coaches.show', $coach))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Coaches/Show', true)->has('money'));
    }
```

`component('Coaches/Show', true)` asserts that the page file exists. This test passes before the UI too; it guards the file name. The real check is `npm run build` plus the browser check in Task 12.

- [ ] **Step 2: Write `CoachPayModal.vue`**

```vue
<script setup>
import { computed, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import { statusLabel } from '@/lib/statusLabels.js';

const props = defineProps({
    show: { type: Boolean, default: false },
    coach: { type: Object, required: true }, // { id, name, withholding_rate }
    balance: { type: String, default: '0.00' },
    range: { type: Object, required: true }, // { from, to }
    options: { type: Object, required: true }, // { accounts: [{id, label}], methods: [], canPaymentOrder }
});
const emit = defineEmits(['close']);
const { t } = useI18n();
const input = 'mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm dark:border-slate-700 dark:bg-slate-900';

const today = () => new Date().toLocaleDateString('en-CA');
const blank = () => ({
    payment_date: today(),
    gross: Number(props.balance) > 0 ? props.balance : '',
    withholding_rate: props.coach.withholding_rate ?? '0',
    period_from: props.range.from,
    period_to: props.range.to,
    note: '',
    method: 'expense',
    finance_account_id: props.options.accounts.length === 1 ? props.options.accounts[0].id : '',
    payment_method: 'cash',
});
const form = useForm(blank());
watch(() => props.show, (open) => {
    if (!open) return;
    form.defaults(blank());
    form.reset();
    form.clearErrors();
});

// Same rule as the server (CoachPayments): integer cents, half up.
const cents = (v) => Math.round(Number(v || 0) * 100);
const withheld = computed(() => Math.floor((cents(form.gross) * Math.round(Number(form.withholding_rate || 0) * 100) + 5000) / 10000));
const net = computed(() => cents(form.gross) - withheld.value);
const fmt = (c) => (c / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

function submit() {
    form.transform((d) => (d.method === 'expense' ? d : { ...d, finance_account_id: d.finance_account_id || null, payment_method: d.payment_method || null }))
        .post(route('coaches.payments.store', props.coach.id), { preserveScroll: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <Modal :show="show" max-width="xl" @close="emit('close')">
        <form class="space-y-4 p-6" @submit.prevent="submit">
            <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('coach.pay_form.title', { name: coach.name }) }}</h2>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('coach.money.gross') }}
                    <input v-model="form.gross" type="number" step="0.01" min="0" dir="ltr" :class="input" />
                    <InputError :message="form.errors.gross" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('coach.money.withholding_rate') }} (%)
                    <input v-model="form.withholding_rate" type="number" step="0.01" min="0" max="100" dir="ltr" :class="input" />
                    <InputError :message="form.errors.withholding_rate" class="mt-1" />
                </label>
            </div>
            <p class="rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700 dark:bg-slate-800 dark:text-slate-200">
                {{ t('coach.money.withheld') }}: <b class="tabular-nums">{{ fmt(withheld) }}</b> ·
                {{ t('coach.money.net') }}: <b class="tabular-nums">{{ fmt(net) }}</b>
            </p>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('coach.pay_form.date') }}
                    <input v-model="form.payment_date" type="date" :class="input" />
                    <InputError :message="form.errors.payment_date" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('coach.page.from') }}
                    <input v-model="form.period_from" type="date" :class="input" />
                    <InputError :message="form.errors.period_from" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('coach.page.to') }}
                    <input v-model="form.period_to" type="date" :class="input" />
                    <InputError :message="form.errors.period_to" class="mt-1" />
                </label>
            </div>

            <fieldset class="space-y-2">
                <legend class="text-sm font-medium text-slate-700 dark:text-slate-300">{{ t('coach.money.method') }}</legend>
                <label class="flex items-center gap-2 text-sm"><input v-model="form.method" type="radio" value="expense" /> {{ t('coach.method.expense') }}</label>
                <label v-if="options.canPaymentOrder" class="flex items-center gap-2 text-sm"><input v-model="form.method" type="radio" value="payment_order" /> {{ t('coach.method.payment_order') }}</label>
            </fieldset>

            <div v-if="form.method === 'expense'" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('col.cash_register') }}
                    <select v-model="form.finance_account_id" :class="input">
                        <option value="">—</option>
                        <option v-for="a in options.accounts" :key="a.id" :value="a.id">{{ a.label }}</option>
                    </select>
                    <InputError :message="form.errors.finance_account_id" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('col.payment_method') }}
                    <select v-model="form.payment_method" :class="input">
                        <option v-for="m in options.methods" :key="m" :value="m">{{ statusLabel(t, 'payment_method', m) }}</option>
                    </select>
                    <InputError :message="form.errors.payment_method" class="mt-1" />
                </label>
            </div>
            <p v-else class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.pay_form.order_hint') }}</p>

            <label class="block text-sm text-slate-700 dark:text-slate-300">{{ t('coach.pay_form.note') }}
                <input v-model="form.note" type="text" maxlength="500" :class="input" />
            </label>

            <div class="flex justify-end gap-2">
                <button type="button" class="rounded-lg px-4 py-2 text-sm text-slate-700 ring-1 ring-slate-300 dark:text-slate-200 dark:ring-slate-700" @click="emit('close')">{{ t('cancel') }}</button>
                <button type="submit" :disabled="form.processing" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50">{{ t('coach.pay_form.submit') }}</button>
            </div>
        </form>
    </Modal>
</template>
```

Check the keys this file borrows: `col.cash_register`, `col.payment_method`, `cancel` and `coach.page.from`/`to` must exist (`grep -n '"cancel"\|"col.cash_register"\|"col.payment_method"' resources/js/i18n/en.json`). If one is missing, use the existing key that the Coaches `Index.vue` dialog uses for its cancel button. Check that `statusLabel(t, domain, code)` has that argument order (`resources/js/lib/statusLabels.js:35`).

- [ ] **Step 3: Write `CoachAdjustmentModal.vue`**

```vue
<script setup>
import { watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';

const props = defineProps({
    show: { type: Boolean, default: false },
    coachId: { type: Number, required: true },
});
const emit = defineEmits(['close']);
const { t } = useI18n();
const input = 'mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm dark:border-slate-700 dark:bg-slate-900';

const form = useForm({ kind: 'bonus', amount: '', date: new Date().toLocaleDateString('en-CA'), reason: '' });
watch(() => props.show, (open) => {
    if (!open) return;
    form.defaults({ kind: 'bonus', amount: '', date: new Date().toLocaleDateString('en-CA'), reason: '' });
    form.reset();
    form.clearErrors();
});

function submit() {
    form.transform((d) => ({ date: d.date, reason: d.reason, amount: d.kind === 'deduction' ? -Math.abs(Number(d.amount || 0)) : Math.abs(Number(d.amount || 0)) }))
        .post(route('coaches.adjustments.store', props.coachId), { preserveScroll: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <Modal :show="show" max-width="md" @close="emit('close')">
        <form class="space-y-4 p-6" @submit.prevent="submit">
            <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('coach.adjust.title') }}</h2>
            <div class="flex gap-4 text-sm">
                <label class="flex items-center gap-2"><input v-model="form.kind" type="radio" value="bonus" /> {{ t('coach.money.bonus') }}</label>
                <label class="flex items-center gap-2"><input v-model="form.kind" type="radio" value="deduction" /> {{ t('coach.money.deduction') }}</label>
            </div>
            <label class="block text-sm text-slate-700 dark:text-slate-300">{{ t('coach.money.amount') }}
                <input v-model="form.amount" type="number" step="0.01" min="0" dir="ltr" :class="input" />
                <InputError :message="form.errors.amount" class="mt-1" />
            </label>
            <label class="block text-sm text-slate-700 dark:text-slate-300">{{ t('att.date') }}
                <input v-model="form.date" type="date" :class="input" />
                <InputError :message="form.errors.date" class="mt-1" />
            </label>
            <label class="block text-sm text-slate-700 dark:text-slate-300">{{ t('coach.money.reason') }}
                <input v-model="form.reason" type="text" maxlength="255" :class="input" />
                <InputError :message="form.errors.reason" class="mt-1" />
            </label>
            <div class="flex justify-end gap-2">
                <button type="button" class="rounded-lg px-4 py-2 text-sm text-slate-700 ring-1 ring-slate-300 dark:text-slate-200 dark:ring-slate-700" @click="emit('close')">{{ t('cancel') }}</button>
                <button type="submit" :disabled="form.processing" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50">{{ t('coach.adjust.submit') }}</button>
            </div>
        </form>
    </Modal>
</template>
```

- [ ] **Step 4: Extend `Show.vue`**

Add these props:

```js
    money: { type: Object, default: null },
    canPay: { type: Boolean, default: false },
    payOptions: { type: Object, default: null },
```

Add these imports: `ref` (with `reactive`), `ConfirmModal`, `IconButton`, `CoachPayModal`, `CoachAdjustmentModal`. Add this state:

```js
const paying = ref(false);
const adjusting = ref(false);
const deleting = ref(null);
const destroyAdjustment = () => router.delete(route('coaches.adjustments.destroy', [props.coach.id, deleting.value]), {
    preserveScroll: true, onFinish: () => (deleting.value = null),
});
const signed = (v) => (Number(v) < 0 ? 'text-rose-700 dark:text-rose-400' : 'text-emerald-700 dark:text-emerald-400');
const abs = (v) => Math.abs(Number(v)).toFixed(2);
const statusClass = (s) => ({
    paid: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
    partial: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
    unpaid: 'bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300',
}[s] ?? '');
```

Template changes, following the layout above:
- The balance card is a `<section v-if="money" :class="card">` placed first in the content column.
- The range chips are a `<div v-if="money" ...>` under the P2 chips.
- The status column: `<th v-if="money">` / `<td v-if="money">`. Also update the empty row `colspan` to `4 + (canSeeMoney ? 1 : 0) + (money ? 1 : 0)`.
- Payments and adjustments are two sections with `v-if="money"`.
- At the end of the layout: `<CoachPayModal v-if="money && payOptions" :show="paying" :coach="coach" :balance="money.balance" :range="range" :options="payOptions" @close="paying = false" />`, then `<CoachAdjustmentModal v-if="money" :show="adjusting" :coach-id="coach.id" @close="adjusting = false" />`, then `<ConfirmModal :show="deleting !== null" :message="t('are_you_sure')" @confirm="destroyAdjustment" @cancel="deleting = null" />`.

Use the same card / table / badge classes the page already uses, light and dark (see `dark-mode-320` rules: `primary-300` on dark, never `primary-400`). On a phone (320 px) wrap the tables in `overflow-x-auto`, as the sessions table already is.

i18n (alphabetical; all three files). First check that `coach.adjust` and `coach.pay_form` are not messages already. (`coach.pay` IS a message, "Pay": that is why the dialog keys are `coach.pay_form.*`.) The Pay button reuses the existing `coach.pay` message.

| key | en | fr | ar |
|---|---|---|---|
| `coach.adjust.button` | Add adjustment | Ajouter un ajustement | إضافة تعديل |
| `coach.adjust.submit` | Save | Enregistrer | حفظ |
| `coach.adjust.title` | Bonus or deduction | Prime ou retenue | منحة أو خصم |
| `coach.money.no_adjustments` | No bonus or deduction in this period. | Aucune prime ni retenue sur cette période. | لا منح ولا خصومات في هذه الفترة. |
| `coach.money.no_payments` | No payment in this period. | Aucun paiement sur cette période. | لا دفعات في هذه الفترة. |
| `coach.pay_form.date` | Payment date | Date du paiement | تاريخ الدفع |
| `coach.pay_form.note` | Note | Note | ملاحظة |
| `coach.pay_form.order_hint` | A draft payment order is created for the net amount. Approve and pay it on the payment orders page: it counts once paid. | Un ordre de paiement brouillon est créé pour le net. Validez-le et payez-le dans les ordres de paiement : il compte une fois payé. | يُنشأ أمر دفع كمسودة بالمبلغ الصافي. صادق عليه وادفعه من صفحة أوامر الدفع: يُحتسب بعد دفعه. |
| `coach.pay_form.submit` | Record the payment | Enregistrer le paiement | تسجيل الدفع |
| `coach.pay_form.title` | Pay {name} | Payer {name} | دفع أتعاب {name} |
| `coach.slip.print` | Slip | Bordereau | الوصل |
| `coach.statement.print` | Print statement | Imprimer le relevé | طباعة الكشف |

- [ ] **Step 5: Check and build**

Run: `grep -nE "t\([a-z]" resources/js/Pages/Coaches/Show.vue resources/js/Pages/Coaches/Partials/CoachPayModal.vue resources/js/Pages/Coaches/Partials/CoachAdjustmentModal.vue`
Expected: no output.

Run: `npm run i18n:check` and then `npm run build`. Expected: both succeed.

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "CoachPage"`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add resources/js/Pages/Coaches/Show.vue resources/js/Pages/Coaches/Partials/CoachPayModal.vue resources/js/Pages/Coaches/Partials/CoachAdjustmentModal.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Coaches/CoachPageMoneyTest.php
git commit -m "feat(coaches): balance, payments, adjustments and Pay dialog on the coach page

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 9: Paid-item warning on the session page

**Files:**
- Modify: `app/Services/Coaches/PresenceRecorder.php`
- Modify: `app/Http/Controllers/SessionCoachController.php`
- Modify: `resources/js/Pages/Attendance/Partials/SessionCoaches.vue`
- Modify: `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/Coaches/SessionCoachPaidWarningTest.php`

**Interfaces:**
- Consumes: `CoachLedger::build()['statuses']` and `CoachLedger::PAID` / `PARTIAL` (Task 2).
- Produces:
  - `PresenceRecorder::save(TrainingSession $session, array $lines, ?User $user, bool $editsMoney, bool $confirmPaid = false)`.
  - Without `$confirmPaid`, it refuses with `ValidationException(['lines' => 'att.error.coach_paid_confirm'])` when the save would change a paid or partly paid line.
  - With it, the line is saved and the `COACH_PRESENCE_SAVED` props get `'paid_changed' => true`.
  - The request field `confirm_paid` (boolean).

A save **changes** a paid line when an existing line whose ledger status is `paid` or `partial`:
- is removed; or
- stops being `present`; or
- gets a different price (a price is only sent with Finance edit).

The message reveals no amount, because the attendance marker may have no Finance right.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Coaches/SessionCoachPaidWarningTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\ActivityLog;
use App\Models\SessionCoach;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class SessionCoachPaidWarningTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: \App\Models\TrainingSession, 1: \App\Models\Coach, 2: SessionCoach} */
    private function paidSession(bool $paid = true): array
    {
        $coach = $this->paidCoach('1000');
        $session = $this->training($this->category(), '2026-12-01', ['state' => SessionState::Held]);
        $line = $this->line($session, $coach, ['presence' => 'present', 'rate' => '1000']);
        if ($paid) {
            $this->expensePayment($coach, '2026-12-05', '1000');
        }

        return [$session, $coach, $line];
    }

    private function put(User $user, $session, array $lines, bool $confirm = false)
    {
        return $this->actingAs($user)->put(route('attendance.sessions.coaches', $session), ['lines' => $lines] + ($confirm ? ['confirm_paid' => true] : []));
    }

    #[Test]
    public function changing_a_paid_line_asks_first_and_changes_nothing(): void
    {
        [$session, $coach, $line] = $this->paidSession();
        $marker = $this->userWith(['attendance' => ['view', 'edit']]);

        $this->put($marker, $session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_paid_confirm']);

        $this->assertSame('present', $line->fresh()->presence->value);
    }

    #[Test]
    public function a_confirmed_change_is_saved_and_logged_as_touching_a_paid_item(): void
    {
        [$session, $coach, $line] = $this->paidSession();

        $this->put(User::factory()->admin()->create(), $session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']], true)
            ->assertSessionHasNoErrors();

        $this->assertSame('absent', $line->fresh()->presence->value);
        $log = ActivityLog::where('action', ActivityAction::COACH_PRESENCE_SAVED)->sole();
        $this->assertTrue($log->properties['paid_changed'] ?? false);
    }

    #[Test]
    public function removing_a_paid_line_asks_first(): void
    {
        [$session] = $this->paidSession();

        $this->put(User::factory()->admin()->create(), $session, [])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_paid_confirm']);
        $this->assertSame(1, SessionCoach::count());
    }

    #[Test]
    public function a_new_price_on_a_paid_line_asks_first(): void
    {
        [$session, $coach] = $this->paidSession();

        $this->put(User::factory()->admin()->create(), $session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'present', 'rate' => '1200']])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_paid_confirm']);
    }

    #[Test]
    public function unpaid_lines_and_unchanged_paid_lines_save_without_asking(): void
    {
        [$session, $coach] = $this->paidSession(false);
        $admin = User::factory()->admin()->create();

        $this->put($admin, $session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']])->assertSessionHasNoErrors();

        [$paidSession, $paidCoach] = $this->paidSession();
        $this->put($admin, $paidSession, [['coach_id' => $paidCoach->id, 'role' => 'assistant', 'presence' => 'present']])->assertSessionHasNoErrors();
    }
}
```

Use the real `ActivityLog` props column (`properties`, or whatever `app/Models/ActivityLog.php` casts to an array). Two `paidSession()` calls create two categories named `U15`. If category names are unique, create the category once in a property, as in Task 2.

- [ ] **Step 2: Run test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter SessionCoachPaidWarningTest`
Expected: FAIL (the change is saved without asking).

- [ ] **Step 3: Implement**

In `PresenceRecorder`:
- Inject `private readonly CoachLedger $ledgers` next to `CoachRates`.
- Add the `bool $confirmPaid = false` parameter.
- Right after `$this->validate(...)`:

```php
        $paidChanged = $this->changesPaidLine($existing, $byCoach, $editsMoney);
        if ($paidChanged && ! $confirmPaid) {
            throw ValidationException::withMessages(['lines' => 'att.error.coach_paid_confirm']);
        }
```

In the activity call, record `['changes' => $changes] + ($paidChanged ? ['paid_changed' => true] : [])`.

Add:

```php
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
```

In `SessionCoachController::update`, add `'confirm_paid' => ['sometimes', 'boolean']` to the rules, and pass `$request->boolean('confirm_paid')` as the fifth argument.

In `SessionCoaches.vue`:
- Import `ConfirmModal`.
- Hide this one error from the inline message: `const error = computed(() => (page.props.errors?.lines === 'att.error.coach_paid_confirm' ? null : page.props.errors?.lines));`.
- Replace `save()` with a version that asks and then resends. It still resolves or rejects once, so the page's main Save keeps working:

```js
const confirmOpen = ref(false);
let waiting = null; // { resolve, reject } while the paid-item question is open
function put(confirm) {
    return new Promise((resolve, reject) => {
        let saved = false;
        let ask = false;
        router.put(route('attendance.sessions.coaches', props.sessionId), {
            lines: rows.value.map((r) => ({
                coach_id: r.coach_id, role: r.role, presence: r.presence, replaces_coach_id: r.replaces_coach_id,
                ...(props.canEditMoney && r.rate !== '' ? { rate: r.rate } : {}),
            })),
            ...(confirm ? { confirm_paid: true } : {}),
        }, {
            preserveScroll: true,
            onStart: () => (saving.value = true),
            onSuccess: () => (saved = true),
            onError: (errors) => (ask = errors.lines === 'att.error.coach_paid_confirm'),
            onFinish: () => {
                saving.value = false;
                if (saved) resolve();
                else reject(ask ? 'ask' : new Error('coaches not saved'));
            },
        });
    });
}
// Resolves once saved; rejects on a validation error (shown in this block), a refused question, or any other failure.
function save() {
    return put(false).catch((e) => {
        if (e !== 'ask') throw e;
        return new Promise((resolve, reject) => {
            waiting = { resolve, reject };
            confirmOpen.value = true;
        });
    });
}
function confirmPaid() {
    confirmOpen.value = false;
    const w = waiting;
    waiting = null;
    put(true).then(w.resolve, w.reject);
}
function cancelPaid() {
    confirmOpen.value = false;
    waiting?.reject(new Error('cancelled'));
    waiting = null;
}
```

Add `<ConfirmModal :show="confirmOpen" :message="t('att.error.coach_paid_confirm')" :confirm-label="t('coach.paid_confirm.save')" @confirm="confirmPaid" @cancel="cancelPaid" />` at the end of the template, inside the root element. Check `ConfirmModal`'s emits (`confirm` / `cancel`) in `resources/js/Components/ConfirmModal.vue`.

i18n:

| key | en | fr | ar |
|---|---|---|---|
| `att.error.coach_paid_confirm` | This coach has already been paid for this session. Changing it changes the coach's balance. | Cette séance est déjà payée à l'entraîneur. La modifier change son solde. | هذه الحصة مدفوعة للمدرب. تعديلها يغيّر رصيده. |
| `coach.paid_confirm.save` | Save anyway | Enregistrer quand même | حفظ رغم ذلك |

`coach.paid` is an existing message (P2 "Paid" badge), so `coach.paid.confirm…` would sit under a message. That is why the key is `coach.paid_confirm.save`.

- [ ] **Step 4: Run tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "SessionCoachPaidWarningTest|SessionCoachPresenceTest"`
Expected: PASS (the P2 presence tests still pass).

Run: `grep -nE "t\([a-z]" resources/js/Pages/Attendance/Partials/SessionCoaches.vue` (no output), then `npm run i18n:check` and `npm run build`.

- [ ] **Step 5: Commit**

```bash
git add app/Services/Coaches/PresenceRecorder.php app/Http/Controllers/SessionCoachController.php resources/js/Pages/Attendance/Partials/SessionCoaches.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Coaches/SessionCoachPaidWarningTest.php
git commit -m "feat(coaches): confirm before changing a paid session line

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 10: All-coaches summary report

**Files:**
- Create: `app/Reports/Finance/CoachFeesSummary.php`
- Modify: `app/Reports/ReportRegistry.php` (add it after `OutstandingPayments::class`)
- Modify: `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/Coaches/CoachFeesSummaryTest.php`

**Interfaces:**
- Consumes (Task 2): `CoachLedger::build`, `statement`.
- Produces: the report `finance / coach_fees` (module `finance`), with filters `from`, `to` and `branch_id`.
  - Rows are paid coaches that had a session counted, a bonus, a deduction or a payment in the range, or a non-zero balance at `to`.
  - Columns: `name`, `sessions` (counted sessions in range), `earned`, `deductions`, `paid_gross`, `withheld`, `net_paid`, `balance` (at `to`).
  - Totals for the money columns.

Branch filter (default chosen here): it limits **which coaches** are listed: those with a session line in that branch in the range, or a running weekly slot there. A coach's amounts are always the coach's whole ledger, since payments are not split by branch. The report note says so.

With no dates, the current season applies (`Season::current()` start/end).

- [ ] **Step 1: Write the failing test**

`tests/Feature/Coaches/CoachFeesSummaryTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachFeesSummaryTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function each_paid_coach_gets_a_row_with_totals(): void
    {
        $u15 = $this->category();
        $karim = $this->paidCoach('1000', ['name' => 'Karim']);
        $this->line($this->training($u15, '2026-11-10', ['state' => SessionState::Held]), $karim, ['presence' => 'present', 'rate' => '1000']);
        $this->line($this->training($u15, '2026-11-12', ['state' => SessionState::Held]), $karim, ['presence' => 'present', 'rate' => '1000']);
        $this->expensePayment($karim, '2026-11-20', '1500', '10');
        $this->adjustment($karim, '2026-11-25', '-100');
        $walid = $this->paidCoach('800', ['name' => 'Walid']);
        $this->line($this->training($u15, '2026-11-11', ['state' => SessionState::Held]), $walid, ['presence' => 'present', 'rate' => '800']);
        $this->paidCoach('900', ['name' => 'Idle']);
        $this->coach(['name' => 'Volunteer']);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('reports.view', ['finance', 'coach_fees', 'from' => '2026-11-01', 'to' => '2026-11-30']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows.data', 2)
                ->where('rows.data.0.name', 'Karim')
                ->where('rows.data.0.sessions', 2)
                ->where('rows.data.0.earned', 2000)
                ->where('rows.data.0.deductions', 100)
                ->where('rows.data.0.paid_gross', 1500)
                ->where('rows.data.0.withheld', 150)
                ->where('rows.data.0.net_paid', 1350)
                ->where('rows.data.0.balance', 400)
                ->where('rows.data.1.name', 'Walid')
                ->where('rows.data.1.balance', 800)
                ->where('totals.earned', 2800)
                ->where('totals.balance', 1200));
    }

    #[Test]
    public function the_branch_filter_lists_only_that_branch_coaches(): void
    {
        $swim = Branch::create(['name' => 'Swimming', 'code' => 'SW']);
        $u15 = $this->category();
        $karim = $this->paidCoach('1000', ['name' => 'Karim']);
        $this->line($this->training($u15, '2026-11-10', ['state' => SessionState::Held, 'branch_id' => $swim->id]), $karim, ['presence' => 'present', 'rate' => '1000']);
        $walid = $this->paidCoach('800', ['name' => 'Walid']);
        $this->line($this->training($u15, '2026-11-11', ['state' => SessionState::Held]), $walid, ['presence' => 'present', 'rate' => '800']);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('reports.view', ['finance', 'coach_fees', 'from' => '2026-11-01', 'to' => '2026-11-30', 'branch_id' => $swim->id]))
            ->assertInertia(fn (Assert $page) => $page->has('rows.data', 1)->where('rows.data.0.name', 'Karim'));
    }

    #[Test]
    public function the_report_needs_finance_view(): void
    {
        $this->actingAs($this->userWith(['coaches' => ['view'], 'reports' => ['view']]))
            ->get(route('reports.view', ['finance', 'coach_fees']))->assertForbidden();
    }
}
```

Check these shapes against an existing report test before running (`grep -rln "reports.view" tests | head -3`):
- how the props name the rows (`rows.data`) and the totals (`totals`);
- whether money comes out as float or int;
- how a refused report answers (403 or a redirect);
- which fields `Branch::create` needs.

Then align the assertions to the real shapes.

- [ ] **Step 2: Run test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachFeesSummaryTest`
Expected: FAIL with 404 (unknown report).

- [ ] **Step 3: Write the report**

`app/Reports/Finance/CoachFeesSummary.php`:

```php
<?php

namespace App\Reports\Finance;

use App\Models\Branch;
use App\Models\Coach;
use App\Models\SessionCoach;
use App\Reports\Column;
use App\Reports\Filter;
use App\Reports\Report;
use App\Reports\ReportFilters;
use App\Services\Coaches\CoachLedger;
use App\Support\Season;
use App\Support\UiLang;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Every paid coach's money for a date range, from CoachLedger (same numbers
 * as the coach page and the statement). The branch filter only picks which
 * coaches are listed; amounts are always the coach's whole ledger.
 */
class CoachFeesSummary extends Report
{
    /** @var array<string, Collection<int, array<string, mixed>>> */
    private array $memo = [];

    public function __construct(private readonly CoachLedger $ledgers) {}

    public function key(): string
    {
        return 'coach_fees';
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
        return 'money';
    }

    public function filters(): array
    {
        return [
            Filter::date('from', 'reports.filter.from'),
            Filter::date('to', 'reports.filter.to'),
            Filter::select('branch_id', 'reports.filter.branch', Branch::orderBy('name')->get()
                ->map(fn (Branch $b) => ['value' => $b->id, 'label' => $b->localized_name])->all()),
        ];
    }

    public function columns(): array
    {
        return [
            new Column('name', 'att.coach'),
            new Column('sessions', 'coach.page.counted', Column::NUMBER),
            new Column('earned', 'coach.money.earned', Column::MONEY, true),
            new Column('deductions', 'coach.money.deductions', Column::MONEY, true),
            new Column('paid_gross', 'coach.money.paid_gross', Column::MONEY, true),
            new Column('withheld', 'coach.money.withheld', Column::MONEY, true),
            new Column('net_paid', 'coach.money.net_paid', Column::MONEY, true),
            new Column('balance', 'coach.money.balance', Column::MONEY, true),
        ];
    }

    public function sortable(): array
    {
        return ['name' => 'name', 'balance' => 'balance', 'earned' => 'earned'];
    }

    public function defaultSort(): array
    {
        return ['name', 'asc'];
    }

    public function landscape(): bool
    {
        return true;
    }

    public function note(ReportFilters $filters): ?string
    {
        return $filters->filled('branch_id') ? UiLang::get('reports.finance.coach_fees.branch_note') : null;
    }

    public function rows(ReportFilters $filters): Collection
    {
        return $this->memo[serialize($filters->values())] ??= $this->build($filters);
    }

    public function totals(ReportFilters $filters): array
    {
        $rows = $this->rows($filters);

        return collect(['earned', 'deductions', 'paid_gross', 'withheld', 'net_paid', 'balance'])
            ->mapWithKeys(fn (string $k) => [$k => round($rows->sum($k), 2)])->all();
    }

    public function summary(ReportFilters $filters): array
    {
        $rows = $this->rows($filters);

        return [
            ['label' => 'coach.money.earned', 'value' => round($rows->sum('earned'), 2), 'format' => 'money'],
            ['label' => 'coach.money.net_paid', 'value' => round($rows->sum('net_paid'), 2), 'format' => 'money'],
            ['label' => 'coach.money.balance', 'value' => round($rows->sum('balance'), 2), 'format' => 'money'],
        ];
    }

    /** @return array{0: string, 1: string} */
    private function range(ReportFilters $filters): array
    {
        $season = Season::current();
        $from = $filters->filled('from') ? (string) $filters->get('from') : $season->start()->toDateString();
        $to = $filters->filled('to') ? (string) $filters->get('to') : $season->end()->toDateString();

        return $to < $from ? [$to, $from] : [$from, $to];
    }

    /** @return Collection<int, array<string, mixed>> */
    private function build(ReportFilters $filters): Collection
    {
        [$from, $to] = $this->range($filters);
        $coaches = Coach::query()->where('is_paid', true)
            ->when($filters->filled('branch_id'), fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereHas('sessionLines.trainingSession', fn (Builder $s) => $s->where('branch_id', $filters->get('branch_id'))->whereBetween('date', [$from, $to]))
                ->orWhereHas('schedules', fn (Builder $s) => $s->where('branch_id', $filters->get('branch_id'))
                    ->where(fn (Builder $v) => $v->whereNull('valid_to')->orWhere('valid_to', '>=', $from)))))
            ->orderBy('name')->get();

        return $coaches->map(function (Coach $coach) use ($from, $to) {
            $statement = CoachLedger::statement($this->ledgers->build($coach), $from, $to);
            $t = $statement['totals'];
            $sessions = count(array_filter($statement['items'], fn (array $i) => $i['type'] === 'session'));
            $active = $sessions > 0 || $statement['adjustments'] !== [] || $statement['payments'] !== [] || (float) $statement['closing'] != 0.0;

            return $active ? [
                'coach_id' => $coach->id,
                'name' => $coach->name,
                'sessions' => $sessions,
                'earned' => (float) $t['earned'],
                'deductions' => (float) $t['deductions'],
                'paid_gross' => (float) $t['paid_gross'],
                'withheld' => (float) $t['withheld'],
                'net_paid' => (float) $t['net_paid'],
                'balance' => (float) $statement['closing'],
            ] : null;
        })->filter()->values();
    }
}
```

Notes:
- Read `app/Reports/Report.php` before you write the report:
  - Check whether a `Collection` report gets its sorting from `sortable()` (as `OutstandingPayments` does).
  - Check whether reports are resolved through the container, so the constructor injection works. If they are not, use `app(CoachLedger::class)` inside `build()`.
- `sessions` counts the earned session items in the range, so a price-0 line still counts. That matches the coach page's "counted".
- The `schedules` relation's table has `branch_id`. Check it with `grep -n "branch_id" database/migrations/*training_schedules*` or the attendance-branches migration.

In `app/Reports/ReportRegistry.php`, add `CoachFeesSummary::class` after `OutstandingPayments::class` (with the import).

i18n (alphabetical; all three files; follow the `reports.finance.debtors.*` keys):

| key | en | fr | ar |
|---|---|---|---|
| `reports.finance.coach_fees.branch_note` | The branch only picks the coaches listed: each amount is the coach's whole account. | La branche choisit seulement les entraîneurs listés : chaque montant est le compte entier de l'entraîneur. | الفرع يحدد المدربين المعروضين فقط: كل مبلغ هو الحساب الكامل للمدرب. |
| `reports.finance.coach_fees.description` | Each paid coach for a period: sessions counted, earned, deductions, paid (gross, withheld, net) and balance. | Chaque entraîneur payé sur une période : séances comptées, acquis, retenues, payé (brut, retenue, net) et solde. | كل مدرب مأجور خلال فترة: الحصص المحتسبة، المستحق، الخصومات، المدفوع (إجمالي، مقتطع، صافي) والرصيد. |
| `reports.finance.coach_fees.title` | Coach fees | Honoraires des entraîneurs | أتعاب المدربين |

- [ ] **Step 4: Run tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "CoachFeesSummaryTest|ReportRegistry|ReportsCenter"`
Expected: PASS. Some test may check that every registered report has i18n keys, renders and exports. It passes with the keys above. If that test needs data for every report, follow what it does for `OutstandingPayments`.

Run: `npm run i18n:check`. Expected: OK.

- [ ] **Step 5: Commit**

```bash
git add app/Reports/Finance/CoachFeesSummary.php app/Reports/ReportRegistry.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Coaches/CoachFeesSummaryTest.php
git commit -m "feat(reports): coach fees summary

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 11: Help Center — coaches topic

**Files:**
- Create: `resources/help/{ar,fr,en}/coaches/add-coach.md`
- Create: `resources/help/{ar,fr,en}/coaches/coach-presence.md`
- Create: `resources/help/{ar,fr,en}/coaches/link-old-names.md`
- Create: `resources/help/{ar,fr,en}/coaches/coach-page.md`
- Create: `resources/help/{ar,fr,en}/coaches/pay-coach.md`
- Create: `resources/help/{ar,fr,en}/coaches/presence-sheet.md`
- Modify: `resources/help/topics.php` (topic `coaches` after `attendance`)
- Modify: `resources/help/{ar,fr,en}/attendance/take-attendance.md` (the coaches step: one Save now saves the coaches too)
- Modify: `resources/js/i18n/{ar,fr,en}.json` (`help.topic.coaches`)

**Interfaces:** none (content).

Read `resources/help/README.md` first: it sets the article format, the blocks (`:::step`, `:::example`, `:::tip`, `:::warning`), the frontmatter fields, the demo-name rules (Arabic names) and the tone. Figures are optional. These articles have **no figures** (no `::figure` lines): screenshots come later with the help-shots script.

Topic entry:

```php
        'coaches' => ['icon' => 'whistle', 'module' => 'coaches', 'articles' => ['add-coach', 'coach-presence', 'coach-page', 'pay-coach', 'presence-sheet', 'link-old-names']],
```

Use the icon name the sidebar's Coaches entry uses (`grep -rn "coaches" resources/js/Layouts resources/js/lib | grep -i icon`). If help topic icons come from a fixed list, pick one from that list: `grep -rn "'flag'\|icon" app/Services/Help/*.php resources/js/Pages/Help/*.vue | head`.

Article content. Each is 4–8 steps, in the app's own words. The button and menu labels must be the exact UI strings in that language, taken from `resources/js/i18n/<locale>.json`.

| slug | frontmatter `pages` | `module` | What it teaches |
|---|---|---|---|
| `add-coach` | `[coaches.index]` | (topic) | Open Coaches. Add a coach and pick the kind: outside person (name + phone), or a player / board member / user picked from a list. Paid or volunteer. Default price per session, withholding %, bank / RIB (shown with Finance rights). Login link. Deactivate a coach who is in use instead of deleting. |
| `coach-presence` | `[attendance.settings, attendance.sessions.show]` | `attendance` | Set coaches on a weekly-plan slot (role, optional price). New sessions copy them. On the session page, mark each coach Present / Absent / Replaced by. Present on a past planned session makes it held. A replacement earns its own price (0 for a volunteer). The page's Save saves the coaches too. |
| `coach-page` | `[coaches.show]` | (topic) | Assignments, the date range, the sessions table, "past sessions with no answer". With Finance view: the status per session (Paid / Partly paid / Unpaid), the balance (or advance), payments and adjustments of the range. |
| `pay-coach` | `[coaches.show, payment-orders.show]` | `finance` | Pay: the amount is prefilled with the balance, the withholding % with the coach's; the net is shown. A direct expense needs a cash box and a payment method. A payment order is created as a draft and counts only once paid. Bonus / deduction. Payments cover the oldest sessions first, and overpaying leaves an advance. Cancelling the expense or the order voids the payment. Print the statement and the slip. Changing a paid session asks first. Use `:::warning` for the closed-season refusal. |
| `presence-sheet` | `[coaches.index]` | (topic) | The monthly presence sheet: month + branch; codes P / A / R / —; no money. |
| `link-old-names` | `[coaches.legacy-names.index]` | (topic) | The one-time tool: each old typed name with its session count and dates → pick a coach or skip. Linking adds present lines on held sessions (price 0 unless one is typed). |

Check every route name in `pages` against `php artisan route:list --name=coaches` and `--name=attendance`. `help:check` fails on unknown pages.

In each language's `attendance/take-attendance.md`, find the step that tells the reader to save the coaches block first and then press Save. Rewrite it: one Save on the page now saves the coaches' answers too. Make the same change in ar, fr and en.

i18n `help.topic.coaches`: en `Coaches`, fr `Entraîneurs`, ar `المدربون`.

- [ ] **Step 1: Write the 18 articles and the topic entry.**

- [ ] **Step 2: Check them**

Run: `php artisan help:check --locale=ar`, `php artisan help:check --locale=fr` and `php artisan help:check --locale=en`.
Expected: no errors. Fix any unknown page, missing twin or broken `related` link it reports.

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter Help`
Expected: PASS.

Run: `npm run i18n:check`. Expected: OK.

- [ ] **Step 3: Commit**

```bash
git add resources/help/topics.php resources/help/ar/coaches resources/help/fr/coaches resources/help/en/coaches resources/help/ar/attendance/take-attendance.md resources/help/fr/attendance/take-attendance.md resources/help/en/attendance/take-attendance.md resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json
git commit -m "docs(help): coaches topic — add, presence, page, pay, sheet, old names

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 12: Final verification

**Files:** none new (fixes only, if something fails).

- [ ] **Step 1: Full suite**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit` (about 8 minutes; nothing else may run in parallel).
Expected: OK, with about 4033 + the P3 tests.

- [ ] **Step 2: Front end**

Run: `npm run i18n:check` and `npm run build`. Expected: both succeed.

- [ ] **Step 3: MariaDB**

Use the recipe in `D:\irnb-coaches\.superpowers\sdd\mariadb-report.md`:
- XAMPP binaries, `--no-defaults`, a private datadir under the scratchpad, port 3399.
- Env: `DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3399 DB_DATABASE=irnb_test DB_USERNAME=root DB_PASSWORD= TWO_FACTOR_ENABLED=false`.

With that env, run `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Coaches` and the `PaymentOrder` and `Transaction` filters. Then run `php artisan migrate:fresh` followed by `php artisan migrate:rollback --step=1` and `php artisan migrate` on the MariaDB database. Stop your own mysqld by PID afterwards.
Expected: all green, and the migration round trip has no error.

- [ ] **Step 4: Browser check**

Copy the worktree DB first, so the real DB is never touched. Run `php artisan migrate` on the copy and serve it (`php artisan serve --no-reload --port=8013`, with `DB_DATABASE` pointing at the copy).

As an admin:
1. Open a paid coach.
2. Mark two past sessions present.
3. Pay part of the balance by direct expense, and check the statuses: Paid / Partly paid.
4. Add a deduction.
5. Pay by payment order: it is pending. Approve and pay it on its page: it counts.
6. Archive the first expense on Transactions: that payment is void and the balance goes back up.
7. Print the statement and the slip in Arabic and in French.
8. Open the Coach fees report.
9. Change a paid session's coach answer: it asks first.

As a user with coaches view but no Finance right: the coach page shows no money.

Check each page in light and dark mode and at 320 px wide.

- [ ] **Step 5: Record**

Write down in `.superpowers/sdd/progress.md` what was checked, the test counts, and anything left for the owner.
