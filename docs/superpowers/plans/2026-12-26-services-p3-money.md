# Services P3: Money — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let the club pay a service's supplier from the service page (direct expense or payment order), see what each trip's payment state is, what is owed and what was advanced, print a statement, and see the season cost by branch and category, all behind the money gate.

**Architecture:**
- One new table, `service_payments`, mirrors `coach_payments` without withholding.
- The oldest-first cover loop moves out of `CoachLedger` into a shared helper, `App\Support\LedgerCover`. `CoachLedger` keeps its behaviour and its public API, so its tests stay green unchanged.
- `App\Services\Services\ServiceLedger` uses the same helper. Owed is the sum of trip prices; counted payments cover trips oldest first (date, then id); balance = owed − counted.
- Payments are written by `App\Services\Services\ServicePayments`. A direct expense goes straight to `transactions`; a payment order goes through `PaymentOrderService`.
- Locks reuse the existing seams:
  - `Transaction::copyLockedIds` and `TransactionController::moneyLock()` / `linkRefusal()` get a `service` case;
  - `SavePaymentOrderRequest` and `PaymentOrderService::update()` keep a service order's supplier and amount;
  - `ServiceTripController` refuses to delete a covered trip or change its price.
- Reports:
  - a statement PDF through `PdfService`, RTL-aware;
  - an "owed" column and a season cost block on the Services list.
- Help Center: a `services` topic with three articles in ar, fr and en, a demo seeder and four screenshots.

**Tech Stack:** Laravel 13, PHPUnit 11 (`#[Test]`), Inertia + Vue 3.4 `<script setup>`, vue-i18n flat dotted keys, mPDF through `App\Services\Pdf\PdfService`, Playwright help shots.

Spec: `docs/superpowers/specs/2026-12-25-recurring-services-design.md`, package **P3** (decisions D6, D7, D10, D11, D12), plus its Testing and Deploy sections. P1 plan: `docs/superpowers/plans/2026-12-25-services-p1-services-trips.md`. P2 (bulk entry) lands before this plan runs.

## Global Constraints

- Work in the worktree `D:/irnb-services-p1`, on a new branch `feat/services-p3` cut from local `main` **after P2 has merged** (`git -C D:/irnb-services-p1 switch -c feat/services-p3 main`). Keep `vendor` and `node_modules` as copied folders (no junctions). Run `composer dump-autoload` after adding classes, and `npm run build` once before the first test run.
- Run `php artisan config:clear` before tests, because tests refuse a cached config.
- PHP tests: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit <path>`. Never run two test runs in parallel.
- Stage files explicitly (`git add <path>`), never `git add -A` or `git add .`.
- Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Factories exist only for `User` and `Role`. Create every other model with `Model::create([...])`, through fixture traits in `tests/Support`. A role-limited user is `User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $p])->id])`; an admin is `User::factory()->admin()->create()`.
- Never delete `transactions` rows. A cancelled (`archived`) transaction stops counting; nothing else removes money.
- Money gate: without Finance → view (`App\Support\Money::canSee`), no price, balance, paid status or payment leaves the server, in props, PDFs or exports.
- Amounts are integer cents inside and 2-decimal strings (`'1500.00'`) outside.
- Dates are `string(10)` `Y-m-d`.
- Name every FK and unique index explicitly in migrations (MySQL FK names are unique per database).
- No CDN or remote resource. The desktop app runs offline.
- vue-i18n: flat dotted keys, `t()` only (never `te()`), every key in ar, fr **and** en, in the same position in the three files. A key segment after a message must not be a String method (`link`, `search`, `small`, `sub`, `at`, `repeat`, …); no key is both a message and a prefix. `npm run i18n:check` enforces it.
- Every `flash.*` key a controller uses exists in all three catalogs (`tests/Feature/FlashTranslationTest.php`).
- New UI works at 390 px and 320 px wide (no sideways scroll; `grid-cols-1` on bare grids) and in dark mode (`dark:` classes on every coloured surface; `primary-300`, not `primary-400`, on dark).
- **P1/P2 drift:** P1 and P2 code may differ in small ways from their plans after review. Locate every edit below by the quoted anchor, never by line number. Keep anything P2 added (its "Add several trips" header button, its modal, its props). P3's `Show.vue` UI lives in its own cards (money card, payments card) and a trip-table column, so it never depends on P2's markup. Put P3's buttons inside the money card, not in the page header beside P2's.

## Owner-facing decisions taken in this plan

- **Expense category:** no default "Transport" category is created. The Pay form requires an expense category; it is prefilled from the service's `finance_category_id` (D10) and changeable. Clubs already have their own transport category (the owner's example: «مصاريف النقل»); a seeded twin would split reports.
- **Covered trips:** a trip that a counted payment covers (Paid or Partial) cannot be deleted (`flash.service_trip_paid`) and its price cannot change (validation error on `price`). Its date, link, tags and note stay editable.
- **Supplier lock:** a service that has payments keeps its supplier (validation error on `supplier_id`).
- **Invoice scan:** the upload is offered on a direct expense only. A payment order carries the invoice number and date to the expense it creates when paid. A scan for an order is attached later on that transaction's own edit form.
- **No payment slip:** only the statement PDF (D12). Coach fees have a slip per payment; services don't, unless the owner asks.
- **Season block:** titled "Services cost, season 2026/2027", by branch and by category, with an "Untagged" row for trips without that tag.
- **Help demo data:** the demo payment is a **draft** payment order, so the finance demo facts (caisse balances, season totals that other help articles quote) stay unchanged. The screenshots therefore show unpaid trips and one payment "Awaiting the payment order".

## File map

| File | Responsibility |
|------|----------------|
| `app/Support/LedgerCover.php` | Shared oldest-first cover + cents helpers |
| `app/Services/Coaches/CoachLedger.php` | Uses `LedgerCover` (behaviour unchanged) |
| `database/migrations/2026_12_26_100000_create_service_payments_table.php` | `service_payments` |
| `app/Models/ServicePayment.php` | Payment model, `state()`, `countedOn()`, `locksOrder()` |
| `app/Models/Service.php` | `payments()` relation; `isInUse()` counts payments |
| `app/Services/Services/ServiceLedger.php` | Ledger, statement, balances, `isCovered()` |
| `app/Services/Services/ServicePayments.php` | Writes the expense or the payment order |
| `app/Services/Services/ServiceSeasonCost.php` | Season cost by branch and category |
| `app/Http/Controllers/ServicePaymentController.php` | Pay endpoint |
| `app/Http/Controllers/ServicePrintController.php` | Statement PDF |
| `resources/views/pdf/service-statement.blade.php` | Statement template |
| `app/Http/Controllers/ServiceController.php` | Show money props, list owed + season, supplier lock |
| `app/Http/Controllers/ServiceTripController.php` | Covered-trip guards |
| `app/Models/Transaction.php`, `app/Http/Controllers/TransactionController.php`, `resources/js/Pages/Transactions/Partials/TransactionForm.vue` | Service expense lock |
| `app/Http/Requests/PaymentOrder/SavePaymentOrderRequest.php`, `app/Services/Finance/PaymentOrderService.php` | Service order lock |
| `app/Services/Activity/ActivityAction.php` | `SERVICE_PAID` |
| `config/permissions.php`, `routes/web.php` | Routes + overrides |
| `resources/js/Pages/Services/Show.vue`, `Partials/ServicePayModal.vue` | Money card, trip status, payments, Pay dialog |
| `resources/js/Pages/Services/Index.vue`, `Partials/SeasonCost.vue` | Owed column, season block |
| `resources/js/i18n/{ar,fr,en}.json`, `lang/{ar,fr,en}/validation.php` | Strings |
| `resources/help/{ar,fr,en}/services/*.md`, `resources/help/topics.php`, `resources/help/shots.js`, `database/seeders/HelpDemoServicesSeeder.php`, `database/seeders/HelpDemoSeeder.php`, `public/help-shots/{ar,fr,en}/svc-*` | Help Center |
| `tests/Support/ServiceMoneyFixtures.php`, `tests/Unit/LedgerCoverTest.php`, `tests/Feature/Services/Service*Test.php`, `tests/Feature/Help/HelpDemoServicesSeederTest.php` | Tests |

---

### Task 1: Shared cover helper, `service_payments`, `ServiceLedger`

**Files:**
- Create: `app/Support/LedgerCover.php`
- Modify: `app/Services/Coaches/CoachLedger.php` (constants, the cover loop in `build()`, `cents()`, `money()`)
- Create: `database/migrations/2026_12_26_100000_create_service_payments_table.php`
- Create: `app/Models/ServicePayment.php`
- Modify: `app/Models/Service.php` (`payments()`, `isInUse()`)
- Create: `app/Services/Services/ServiceLedger.php`
- Create: `tests/Support/ServiceMoneyFixtures.php`
- Test: `tests/Unit/LedgerCoverTest.php`, `tests/Feature/Services/ServiceLedgerTest.php`

**Interfaces:**
- Consumes: `App\Models\Service` (`trips()`, `supplier()`, `finance_category_id`), `App\Models\ServiceTrip` (`id`, `date`, `price` decimal:2), `App\Models\PaymentOrder` (`status`, `PAID`, `CANCELLED`, `payment_date` date cast, `reference`, `invoice_number`, `transaction()`), `App\Models\Transaction` (`archived` bool, `invoice_number`).
- Produces:
  - `App\Support\LedgerCover`: consts `PAID='paid'`, `PARTIAL='partial'`, `UNPAID='unpaid'`; `apply(array $items, int $pool): array` (each item must carry `cents`; returns each item plus `covered` (int cents) and `status` (?string), same order); `cents(mixed): int`; `money(int): string`.
  - `App\Models\ServicePayment`: consts `EXPENSE`, `PAYMENT_ORDER`, `METHODS`, `COUNTED`, `PENDING`, `VOID`; fillable `service_id, payment_date, amount, period_from, period_to, method, transaction_id, payment_order_id, note, created_by`; relations `service()`, `transaction()`, `paymentOrder()`, `createdBy()`; `state(): string`, `countedOn(): string`, static `locksOrder(PaymentOrder): bool`.
  - `Service::payments(): HasMany`.
  - `App\Services\Services\ServiceLedger`:
    - `build(Service): array` → `['trips' => list<{id:int, date, amount, covered, status}>, 'statuses' => array<int tripId, ?string>, 'payments' => list<paymentRow>, 'totals' => {owed, paid, balance}]`. A `paymentRow` is `{id, date (counted on), payment_date, amount, method, state, reference, invoice_number, transaction_id, payment_order_id, period_from, period_to, note}`.
    - static `statement(array $ledger, string $from, string $to): array` → `{opening, trips, payments, totals: {owed, paid}, closing}`.
    - static `balanceAt(array $ledger, string $date): string`.
    - `balances(iterable $serviceIds): array<int, string>`.
    - `isCovered(Service, ServiceTrip): bool`.
  - Test trait `Tests\Support\ServiceMoneyFixtures`: `userWith(array): User`, `transport(): FinanceCategory`, `cashBox(): FinanceAccount`, `supplier(string $name = 'Transport Amine'): Supplier`, `service(array $extra = []): Service`, `trip(Service, string $date, string $price = '1500'): ServiceTrip`, `serviceExpense(string $date, string $amount): Transaction`, `expensePayment(Service, string $date, string $amount): ServicePayment`, `orderPayment(Service, string $date, string $amount, string $status): ServicePayment`.

- [ ] **Step 1: Write the failing unit test for the helper**

`tests/Unit/LedgerCoverTest.php`:

```php
<?php

namespace Tests\Unit;

use App\Support\LedgerCover;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class LedgerCoverTest extends TestCase
{
    private static function statuses(array $rows): array
    {
        return array_map(fn (array $row) => $row['status'], $rows);
    }

    #[Test]
    public function a_pool_covers_the_items_in_the_order_given(): void
    {
        $rows = LedgerCover::apply([
            ['key' => 'a', 'cents' => 1000],
            ['key' => 'b', 'cents' => 1000],
            ['key' => 'c', 'cents' => 0],
            ['key' => 'd', 'cents' => 500],
        ], 1500);

        $this->assertSame(['a', 'b', 'c', 'd'], array_map(fn (array $row) => $row['key'], $rows));
        $this->assertSame([1000, 500, 0, 0], array_map(fn (array $row) => $row['covered'], $rows));
        $this->assertSame([LedgerCover::PAID, LedgerCover::PARTIAL, null, LedgerCover::UNPAID], self::statuses($rows));
    }

    #[Test]
    public function an_empty_or_negative_pool_covers_nothing(): void
    {
        $this->assertSame([LedgerCover::UNPAID], self::statuses(LedgerCover::apply([['cents' => 700]], 0)));
        $this->assertSame([0], array_map(fn (array $row) => $row['covered'], LedgerCover::apply([['cents' => 700]], -300)));
    }

    #[Test]
    public function a_pool_bigger_than_what_is_owed_pays_everything(): void
    {
        $rows = LedgerCover::apply([['cents' => 1000], ['cents' => 250]], 5000);

        $this->assertSame([LedgerCover::PAID, LedgerCover::PAID], self::statuses($rows));
        $this->assertSame([1000, 250], array_map(fn (array $row) => $row['covered'], $rows));
    }

    #[Test]
    public function cents_and_money_round_trip(): void
    {
        $this->assertSame(0, LedgerCover::cents(null));
        $this->assertSame(0, LedgerCover::cents(''));
        $this->assertSame(150000, LedgerCover::cents('1500.00'));
        $this->assertSame(1235, LedgerCover::cents('12.345'));
        $this->assertSame('1234.56', LedgerCover::money(123456));
        $this->assertSame('-0.50', LedgerCover::money(-50));
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Unit/LedgerCoverTest.php`
Expected: errors with `Class "App\Support\LedgerCover" not found`.

- [ ] **Step 3: Create the helper**

`app/Support/LedgerCover.php`:

```php
<?php

namespace App\Support;

/**
 * The oldest-first rule both money ledgers share (coach fees, services):
 * a pool of paid cents covers what is owed in the order given, so each item
 * is Paid, Partial or Unpaid. An item owing nothing (0 or less) gets no
 * status. Cents are integers inside; amounts leave as 2-decimal strings.
 */
final class LedgerCover
{
    public const PAID = 'paid';

    public const PARTIAL = 'partial';

    public const UNPAID = 'unpaid';

    /**
     * @param  list<array<string, mixed>>  $items  each with an int 'cents', already in cover order (oldest first)
     * @return list<array<string, mixed>> each item plus 'covered' (int cents) and 'status' (?string), same order
     */
    public static function apply(array $items, int $pool): array
    {
        $rows = [];
        foreach ($items as $item) {
            $cover = max(0, min($pool, $item['cents']));
            $pool -= $cover;
            $rows[] = $item + [
                'covered' => $cover,
                'status' => match (true) {
                    $item['cents'] <= 0 => null,
                    $cover === $item['cents'] => self::PAID,
                    $cover > 0 => self::PARTIAL,
                    default => self::UNPAID,
                },
            ];
        }

        return $rows;
    }

    public static function cents(mixed $amount): int
    {
        return $amount === null || $amount === '' ? 0 : (int) round(((float) $amount) * 100);
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
```

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Unit/LedgerCoverTest.php`
Expected: PASS (4 tests).

- [ ] **Step 4: Make `CoachLedger` use the helper**

In `app/Services/Coaches/CoachLedger.php`:

1. Add `use App\Support\LedgerCover;` to the imports.
2. Replace the three constants:

```php
    public const PAID = 'paid';

    public const PARTIAL = 'partial';

    public const UNPAID = 'unpaid';
```

with:

```php
    public const PAID = LedgerCover::PAID;

    public const PARTIAL = LedgerCover::PARTIAL;

    public const UNPAID = LedgerCover::UNPAID;
```

3. In `build()`, replace this block:

```php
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
```

with:

```php
        // The paid pool (deductions + counted gross) covers earned items oldest first (shared with ServiceLedger).
        $rows = [];
        $statuses = [];
        foreach (LedgerCover::apply($items, $deducted + $paidGross) as $item) {
            $statuses[$item['key']] = $item['status'];
            $rows[] = [
                'key' => $item['key'], 'type' => $item['type'], 'id' => $item['id'], 'session_id' => $item['session_id'],
                'date' => $item['date'], 'amount' => self::money($item['cents']), 'covered' => self::money($item['covered']), 'status' => $item['status'],
            ];
        }
```

4. Replace the bodies of `cents()` and `money()` (keep both public static methods: `TransactionController` and `PaymentOrderService` call them):

```php
    public static function cents(mixed $amount): int
    {
        return LedgerCover::cents($amount);
    }

    public static function money(int $cents): string
    {
        return LedgerCover::money($cents);
    }
```

- [ ] **Step 5: Prove the coach ledger did not move**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Coaches`
Expected: PASS, with **no change to any coach test file** (`git diff --stat tests/Feature/Coaches` is empty).

- [ ] **Step 6: Write the fixtures trait**

`tests/Support/ServiceMoneyFixtures.php`:

```php
<?php

namespace Tests\Support;

use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\PaymentOrder;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\ServiceTrip;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\User;

/** A supplier's bus service, its trips and its payments, for the services money tests (spec 2026-12-25, P3). */
trait ServiceMoneyFixtures
{
    private int $serviceOrderSeq = 0;

    private function userWith(array $permissions): User
    {
        return User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $permissions])->id]);
    }

    private function transport(): FinanceCategory
    {
        return FinanceCategory::where('type', 'expense')->where('code', 'TRP')->first()
            ?? FinanceCategory::create(['type' => 'expense', 'name' => 'Transport', 'code' => 'TRP', 'is_active' => true]);
    }

    private function cashBox(): FinanceAccount
    {
        return FinanceAccount::selectable()->first()
            ?? FinanceAccount::create([
                'name' => 'Caisse', 'type' => 'cash', 'opening_balance' => 0, 'current_balance' => 0,
                'currency' => 'DZD', 'is_active' => true,
            ]);
    }

    private function supplier(string $name = 'Transport Amine'): Supplier
    {
        return Supplier::firstOrCreate(['name' => $name], ['bank_name' => 'BNA', 'rib' => '00100000000000001234', 'is_active' => true]);
    }

    private function service(array $extra = []): Service
    {
        return Service::create($extra + [
            'supplier_id' => $this->supplier()->id,
            'name' => 'Bus natation',
            'default_price' => 1500,
            'finance_category_id' => $this->transport()->id,
        ]);
    }

    private function trip(Service $service, string $date, string $price = '1500'): ServiceTrip
    {
        return $service->trips()->create(['date' => $date, 'price' => $price]);
    }

    private function serviceExpense(string $date, string $amount): Transaction
    {
        return Transaction::create([
            'title' => 'Bus natation', 'amount' => $amount, 'transaction_date' => $date, 'transaction_type' => 'expense',
            'finance_category_id' => $this->transport()->id, 'category' => 'transport',
            'finance_account_id' => $this->cashBox()->id, 'payment_method' => 'cash', 'status' => 'Paid',
            'supplier_id' => $this->supplier()->id,
        ]);
    }

    private function expensePayment(Service $service, string $date, string $amount): ServicePayment
    {
        return ServicePayment::create([
            'service_id' => $service->id, 'payment_date' => $date, 'amount' => $amount,
            'method' => ServicePayment::EXPENSE, 'transaction_id' => $this->serviceExpense($date, $amount)->id,
        ]);
    }

    private function orderPayment(Service $service, string $date, string $amount, string $status): ServicePayment
    {
        $supplier = $service->supplier;
        $order = PaymentOrder::create([
            'year' => (int) substr($date, 0, 4), 'number' => ++$this->serviceOrderSeq, 'order_date' => $date,
            'subject' => 'Bus natation', 'amount' => $amount, 'status' => $status,
            'finance_category_id' => $this->transport()->id, 'finance_account_id' => $this->cashBox()->id,
            'beneficiary_type' => 'supplier', 'beneficiary_id' => $supplier->id, 'beneficiary_name' => $supplier->name,
            ...($status === PaymentOrder::PAID ? ['payment_date' => $date, 'transaction_id' => $this->serviceExpense($date, $amount)->id] : []),
        ]);

        return ServicePayment::create([
            'service_id' => $service->id, 'payment_date' => $date, 'amount' => $amount,
            'method' => ServicePayment::PAYMENT_ORDER, 'payment_order_id' => $order->id,
        ]);
    }
}
```

Never combine this trait with `CoachMoneyFixtures` in one class: both define `cashBox()` and `userWith()`.

- [ ] **Step 7: Write the failing ledger test**

`tests/Feature/Services/ServiceLedgerTest.php`:

```php
<?php

namespace Tests\Feature\Services;

use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\User;
use App\Services\Finance\TransactionCanceller;
use App\Services\Services\ServiceLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use App\Models\PaymentOrder;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ServiceMoneyFixtures;
use Tests\TestCase;

class ServiceLedgerTest extends TestCase
{
    use RefreshDatabase, ServiceMoneyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ledger(Service $service): array
    {
        return app(ServiceLedger::class)->build($service->fresh());
    }

    #[Test]
    public function payments_cover_the_oldest_trips_first(): void
    {
        $service = $this->service();
        $first = $this->trip($service, '2026-12-01');
        $second = $this->trip($service, '2026-12-03');
        $third = $this->trip($service, '2026-12-08', '1800');
        $this->expensePayment($service, '2026-12-10', '2000');

        $ledger = $this->ledger($service);

        $this->assertSame([$first->id => 'paid', $second->id => 'partial', $third->id => 'unpaid'], $ledger['statuses']);
        $this->assertSame(['1500.00', '500.00', '0.00'], array_column($ledger['trips'], 'covered'));
        $this->assertSame(['owed' => '4800.00', 'paid' => '2000.00', 'balance' => '2800.00'], $ledger['totals']);
    }

    #[Test]
    public function trips_of_the_same_day_are_covered_in_the_order_they_were_logged(): void
    {
        $service = $this->service();
        $early = $this->trip($service, '2026-12-01');
        $late = $this->trip($service, '2026-12-01');
        $this->expensePayment($service, '2026-12-02', '1500');

        $this->assertSame([$early->id => 'paid', $late->id => 'unpaid'], $this->ledger($service)['statuses']);
    }

    #[Test]
    public function paying_more_than_is_owed_leaves_an_advance(): void
    {
        $service = $this->service();
        $trip = $this->trip($service, '2026-12-01');
        $this->expensePayment($service, '2026-12-02', '2000');

        $ledger = $this->ledger($service);

        $this->assertSame('-500.00', $ledger['totals']['balance']);
        $this->assertSame('paid', $ledger['statuses'][$trip->id]);
    }

    #[Test]
    public function a_free_trip_has_no_status_and_is_never_covered(): void
    {
        $service = $this->service();
        $free = $this->trip($service, '2026-12-01', '0');
        $this->expensePayment($service, '2026-12-02', '500');

        $this->assertNull($this->ledger($service)['statuses'][$free->id]);
        $this->assertFalse(app(ServiceLedger::class)->isCovered($service, $free));
    }

    #[Test]
    public function pending_and_void_payments_are_listed_but_not_counted(): void
    {
        $service = $this->service();
        $this->trip($service, '2026-12-01', '3000');
        $pending = $this->orderPayment($service, '2026-12-02', '1000', PaymentOrder::DRAFT);
        $void = $this->expensePayment($service, '2026-12-03', '500');
        app(TransactionCanceller::class)->cancel($void->transaction, User::factory()->admin()->create(), 'Doublon');
        $counted = $this->orderPayment($service, '2026-12-04', '700', PaymentOrder::PAID);

        $ledger = $this->ledger($service);
        $states = array_column($ledger['payments'], 'state', 'id');

        $this->assertSame([
            $pending->id => ServicePayment::PENDING,
            $void->id => ServicePayment::VOID,
            $counted->id => ServicePayment::COUNTED,
        ], $states);
        $this->assertSame(['owed' => '3000.00', 'paid' => '700.00', 'balance' => '2300.00'], $ledger['totals']);
    }

    #[Test]
    public function a_statement_carries_the_balance_from_one_range_to_the_next(): void
    {
        $service = $this->service();
        $this->trip($service, '2026-11-10', '1000');
        $this->trip($service, '2026-12-02', '1000');
        $this->expensePayment($service, '2026-11-20', '500');
        $ledger = $this->ledger($service);

        $november = ServiceLedger::statement($ledger, '2026-11-01', '2026-11-30');
        $december = ServiceLedger::statement($ledger, '2026-12-01', '2026-12-31');

        $this->assertSame(['0.00', '1000.00', '500.00', '500.00'], [$november['opening'], $november['totals']['owed'], $november['totals']['paid'], $november['closing']]);
        $this->assertSame(['500.00', '1000.00', '0.00', '1500.00'], [$december['opening'], $december['totals']['owed'], $december['totals']['paid'], $december['closing']]);
        $this->assertSame(['2026-12-02'], array_column($december['trips'], 'date'));
        $this->assertSame([], $december['payments']);
    }

    #[Test]
    public function balances_agree_with_the_full_ledger(): void
    {
        $bus = $this->service();
        $this->trip($bus, '2026-12-01');
        $this->trip($bus, '2026-12-02', '1800');
        $this->expensePayment($bus, '2026-12-03', '1000');
        $this->orderPayment($bus, '2026-12-04', '300', PaymentOrder::DRAFT);
        $advance = $this->service(['name' => 'Bus foot']);
        $this->expensePayment($advance, '2026-12-05', '200');

        $balances = app(ServiceLedger::class)->balances([$bus->id, $advance->id]);

        $this->assertSame([$bus->id => '2300.00', $advance->id => '-200.00'], $balances);
        $this->assertSame($this->ledger($bus)['totals']['balance'], $balances[$bus->id]);
        $this->assertSame([], app(ServiceLedger::class)->balances([]));
    }

    #[Test]
    public function a_trip_is_covered_once_a_counted_payment_reaches_it(): void
    {
        $service = $this->service();
        $first = $this->trip($service, '2026-12-01');
        $second = $this->trip($service, '2026-12-02');
        $this->expensePayment($service, '2026-12-03', '1000');
        $ledgers = app(ServiceLedger::class);

        $this->assertTrue($ledgers->isCovered($service, $first));
        $this->assertFalse($ledgers->isCovered($service, $second));
    }
}
```

Before running, check `TransactionCanceller::cancel()`'s signature: `grep -n "public function cancel" app/Services/Finance/TransactionCanceller.php`. It is called as `cancel($transaction, $user, $reason)` in `TransactionController::cancel`. If the order differs, follow the real one.

- [ ] **Step 8: Run it to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services/ServiceLedgerTest.php`
Expected: errors with `Class "App\Models\ServicePayment" not found`.

- [ ] **Step 9: Migration**

`database/migrations/2026_12_26_100000_create_service_payments_table.php` (if P2 already uses this exact timestamp, take the next free one, e.g. `2026_12_26_100010`):

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring services P3 (spec 2026-12-25): payments to a service's supplier,
 * as coach_payments without withholding. A payment counts while its expense
 * is live, or once its payment order is paid and that expense is live.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('service_id');
            $table->string('payment_date', 10);
            $table->decimal('amount', 12, 2);
            $table->string('period_from', 10)->nullable();
            $table->string('period_to', 10)->nullable();
            $table->string('method', 16); // expense | payment_order
            $table->unsignedBigInteger('transaction_id')->nullable();
            $table->unsignedBigInteger('payment_order_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique('transaction_id', 'service_payments_transaction_unique');
            $table->unique('payment_order_id', 'service_payments_order_unique');
            $table->index(['service_id', 'payment_date'], 'service_payments_service_date_index');
            $table->foreign('service_id', 'service_payments_service_fk')->references('id')->on('services')->restrictOnDelete();
            $table->foreign('transaction_id', 'service_payments_transaction_fk')->references('id')->on('transactions')->nullOnDelete();
            $table->foreign('payment_order_id', 'service_payments_order_fk')->references('id')->on('payment_orders')->nullOnDelete();
            $table->foreign('created_by', 'service_payments_created_by_fk')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_payments');
    }
};
```

- [ ] **Step 10: The model**

`app/Models/ServicePayment.php`:

```php
<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A payment to a service's supplier (spec 2026-12-25, P3): straight as an
 * expense, or through a payment order. No withholding. It counts toward the
 * balance only while its expense is live; an order counts once it is paid.
 */
class ServicePayment extends Model
{
    use SerializesClubDates;

    public const EXPENSE = 'expense';

    public const PAYMENT_ORDER = 'payment_order';

    public const METHODS = [self::EXPENSE, self::PAYMENT_ORDER];

    public const COUNTED = 'counted';

    public const PENDING = 'pending';

    public const VOID = 'void';

    protected $fillable = [
        'service_id', 'payment_date', 'amount', 'period_from', 'period_to',
        'method', 'transaction_id', 'payment_order_id', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'service_id' => 'integer',
            'amount' => 'decimal:2',
            'transaction_id' => 'integer',
            'payment_order_id' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function paymentOrder(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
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

    /** Does a service payment go through this order? Then its amount and supplier are frozen. */
    public static function locksOrder(PaymentOrder $order): bool
    {
        return self::query()->where('payment_order_id', $order->id)->exists();
    }

    private static function live(?Transaction $transaction): bool
    {
        return $transaction !== null && ! $transaction->archived;
    }
}
```

In `app/Models/Service.php`, add this relation after `trips()`:

```php
    public function payments(): HasMany
    {
        return $this->hasMany(ServicePayment::class);
    }
```

and replace the `isInUse()` body `return $this->trips()->exists();` with:

```php
        return $this->trips()->exists() || $this->payments()->exists();
```

Update its doc comment to `/** Trips or payments point at it: deleting would lose what is owed or paid — deactivate instead. */`.

- [ ] **Step 11: The ledger**

`app/Services/Services/ServiceLedger.php`:

```php
<?php

namespace App\Services\Services;

use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\ServiceTrip;
use App\Support\LedgerCover;
use Carbon\CarbonImmutable;

/**
 * A service's money (spec 2026-12-25, P3), worked in one place so the page,
 * the statement and the list never disagree. Owed: every trip at its frozen
 * price. Counted payments (a live expense, or a paid order whose expense is
 * live) cover trips oldest first (date, then id): Paid / Partial / Unpaid.
 * Balance = owed − counted; negative is an advance. Statuses always use the
 * whole ledger as it stands today. Integer cents inside, 2-decimal strings
 * outside. Money: callers check Finance → view.
 */
final class ServiceLedger
{
    private const PAYMENT_RELATIONS = ['transaction:id,archived,invoice_number', 'paymentOrder.transaction:id,archived'];

    /** @return array{trips: list<array<string, mixed>>, statuses: array<int, ?string>, payments: list<array<string, mixed>>, totals: array{owed: string, paid: string, balance: string}} */
    public function build(Service $service): array
    {
        $trips = ServiceTrip::query()->where('service_id', $service->id)
            ->orderBy('date')->orderBy('id')->get(['id', 'date', 'price']);
        $payments = ServicePayment::query()->where('service_id', $service->id)->with(self::PAYMENT_RELATIONS)->get();

        $paymentRows = $payments->map(fn (ServicePayment $p) => self::paymentRow($p))->values()->all();
        // Listed by the day each one counts (a paid order: its payment date), then by id.
        usort($paymentRows, fn (array $a, array $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
        $paid = self::counted($paymentRows);
        $items = $trips->map(fn (ServiceTrip $t) => ['id' => $t->id, 'date' => $t->date, 'cents' => LedgerCover::cents($t->price)])->all();
        $owed = array_sum(array_column($items, 'cents'));

        $rows = [];
        $statuses = [];
        foreach (LedgerCover::apply($items, $paid) as $item) {
            $statuses[$item['id']] = $item['status'];
            $rows[] = [
                'id' => $item['id'],
                'date' => $item['date'],
                'amount' => LedgerCover::money($item['cents']),
                'covered' => LedgerCover::money($item['covered']),
                'status' => $item['status'],
            ];
        }

        return [
            'trips' => $rows,
            'statuses' => $statuses,
            'payments' => $paymentRows,
            'totals' => [
                'owed' => LedgerCover::money($owed),
                'paid' => LedgerCover::money($paid),
                'balance' => LedgerCover::money($owed - $paid),
            ],
        ];
    }

    /** The balance at the end of $date: trips and counted payments dated on or before it. */
    public static function balanceAt(array $ledger, string $date): string
    {
        $owed = 0;
        foreach ($ledger['trips'] as $trip) {
            if ($trip['date'] <= $date) {
                $owed += LedgerCover::cents($trip['amount']);
            }
        }

        return LedgerCover::money($owed - self::counted(array_filter($ledger['payments'], fn (array $p) => $p['date'] <= $date)));
    }

    /** @return array{opening: string, trips: list<array<string, mixed>>, payments: list<array<string, mixed>>, totals: array{owed: string, paid: string}, closing: string} */
    public static function statement(array $ledger, string $from, string $to): array
    {
        $in = fn (string $d) => $d >= $from && $d <= $to;
        $trips = array_values(array_filter($ledger['trips'], fn (array $t) => $in($t['date'])));
        $payments = array_values(array_filter($ledger['payments'], fn (array $p) => $in($p['date'])));

        return [
            'opening' => self::balanceAt($ledger, CarbonImmutable::parse($from)->subDay()->toDateString()),
            'trips' => $trips,
            'payments' => $payments,
            'totals' => [
                'owed' => LedgerCover::money(array_sum(array_map(fn (array $t) => LedgerCover::cents($t['amount']), $trips))),
                'paid' => LedgerCover::money(self::counted($payments)),
            ],
            'closing' => self::balanceAt($ledger, $to),
        ];
    }

    /**
     * Owed − counted for several services at once (the Services list).
     *
     * @param  iterable<int|string>  $serviceIds
     * @return array<int, string>
     */
    public function balances(iterable $serviceIds): array
    {
        $ids = collect($serviceIds)->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        $owed = ServiceTrip::query()->toBase()->whereIn('service_id', $ids)->groupBy('service_id')
            ->selectRaw('service_id, sum(price) as total')->pluck('total', 'service_id');
        $paid = [];
        foreach (ServicePayment::query()->whereIn('service_id', $ids)->with(self::PAYMENT_RELATIONS)->get() as $payment) {
            if ($payment->state() === ServicePayment::COUNTED) {
                $paid[$payment->service_id] = ($paid[$payment->service_id] ?? 0) + LedgerCover::cents($payment->amount);
            }
        }

        $balances = [];
        foreach ($ids as $id) {
            $balances[$id] = LedgerCover::money(LedgerCover::cents($owed[$id] ?? 0) - ($paid[$id] ?? 0));
        }

        return $balances;
    }

    /** Does a counted payment cover this trip, even partly? Then it is what that payment paid for. */
    public function isCovered(Service $service, ServiceTrip $trip): bool
    {
        foreach ($this->build($service)['trips'] as $row) {
            if ($row['id'] === $trip->id) {
                return LedgerCover::cents($row['covered']) > 0;
            }
        }

        return false;
    }

    /** @param iterable<array<string, mixed>> $rows */
    private static function counted(iterable $rows): int
    {
        $total = 0;
        foreach ($rows as $row) {
            if ($row['state'] === ServicePayment::COUNTED) {
                $total += LedgerCover::cents($row['amount']);
            }
        }

        return $total;
    }

    /** @return array<string, mixed> */
    private static function paymentRow(ServicePayment $p): array
    {
        $expense = $p->method === ServicePayment::EXPENSE;

        return [
            'id' => $p->id,
            'date' => $p->countedOn(),
            'payment_date' => $p->payment_date,
            'amount' => $p->amount,
            'method' => $p->method,
            'state' => $p->state(),
            'reference' => $expense ? ($p->transaction_id ? '#'.$p->transaction_id : null) : $p->paymentOrder?->reference,
            'invoice_number' => $expense ? $p->transaction?->invoice_number : $p->paymentOrder?->invoice_number,
            'transaction_id' => $p->transaction_id,
            'payment_order_id' => $p->payment_order_id,
            'period_from' => $p->period_from,
            'period_to' => $p->period_to,
            'note' => $p->note,
        ];
    }
}
```

- [ ] **Step 12: Run the tests**

Run: `composer dump-autoload && php artisan config:clear`
Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Unit/LedgerCoverTest.php tests/Feature/Services tests/Feature/Coaches tests/Unit/ModelsSerializeClubDatesTest.php`
Expected: PASS. `tests/Feature/Services` includes the P1/P2 tests, which must still pass.

- [ ] **Step 13: Commit**

```bash
git add app/Support/LedgerCover.php app/Services/Coaches/CoachLedger.php database/migrations/2026_12_26_100000_create_service_payments_table.php app/Models/ServicePayment.php app/Models/Service.php app/Services/Services/ServiceLedger.php tests/Support/ServiceMoneyFixtures.php tests/Unit/LedgerCoverTest.php tests/Feature/Services/ServiceLedgerTest.php
git commit -m "feat(services): service payments and the services ledger, sharing the oldest-first cover with coach fees

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Paying from the service page (direct expense or payment order)

**Files:**
- Create: `app/Services/Services/ServicePayments.php`
- Create: `app/Http/Controllers/ServicePaymentController.php`
- Modify: `routes/web.php` (one route before `Route::resource('services', …)`)
- Modify: `config/permissions.php` (`'overrides'`, after `'services.link-options' => ['services', 'view'],`)
- Modify: `app/Services/Activity/ActivityAction.php` (`SERVICE_PAID`)
- Modify: `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/Services/ServicePaymentTest.php`

**Interfaces:**
- Consumes: `ServicePayment`, `ServiceLedger`, `LedgerCover` (Task 1); `App\Services\Finance\PaymentOrderService::create(array $data, User $by): PaymentOrder`; `App\Services\Storage\PrivateFileStorage::store(UploadedFile, string $dir): array{path: string, …}` and `::delete(?string)`; `ActivityRecorder::record(User, string $action, ?Model $subject, array $props)`; `App\Support\UiLang::get(string $key)`.
- Produces:
  - `App\Services\Services\ServicePayments`: static `canPay(?User): bool` (Finance → view + add); static `subject(Service, ?string $from, ?string $to): string`; `pay(Service $service, array $data, ?string $receiptPath, User $by): ServicePayment`.
  - Route `services.payments.store` (POST `/services/{service}/payments`), mapped to `['finance', 'add']`.
  - The `services.statement` override `['finance', 'view']` is also registered here (its route comes in Task 5).
  - `ActivityAction::SERVICE_PAID = 'service_paid'`.
  - Flash keys `flash.service_paid`, `flash.service_payment_order_created`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Services/ServicePaymentTest.php`:

```php
<?php

namespace Tests\Feature\Services;

use App\Models\ActivityLog;
use App\Models\FinanceCategory;
use App\Models\PaymentOrder;
use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Services\ServiceLedger;
use App\Support\PermissionMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ServiceMoneyFixtures;
use Tests\TestCase;

class ServicePaymentTest extends TestCase
{
    use RefreshDatabase, ServiceMoneyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'payment_date' => '2026-12-20', 'amount' => '3000', 'method' => 'expense',
            'finance_category_id' => $this->transport()->id, 'finance_account_id' => $this->cashBox()->id,
            'payment_method' => 'cash', 'period_from' => '2026-12-01', 'period_to' => '2026-12-15',
        ], $extra);
    }

    private function balance(Service $service): string
    {
        return app(ServiceLedger::class)->build($service->fresh())['totals']['balance'];
    }

    #[Test]
    public function a_direct_expense_pays_the_supplier_with_its_invoice_and_scan(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create(['preferred_lng' => 'en']);
        $service = $this->service();
        $this->trip($service, '2026-12-01');
        $this->trip($service, '2026-12-03');

        $this->actingAs($admin)->post(route('services.payments.store', $service), $this->payload([
            'invoice_number' => 'F-2026-118', 'invoice_date' => '2026-12-19', 'note' => 'Décembre',
            'receipt' => UploadedFile::fake()->create('facture.pdf', 100, 'application/pdf'),
        ]))->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.service_paid');

        $payment = ServicePayment::sole();
        $tx = $payment->transaction;
        $this->assertSame(
            [ServicePayment::EXPENSE, '3000.00', '2026-12-01', '2026-12-15', 'Décembre', $admin->id],
            [$payment->method, $payment->amount, $payment->period_from, $payment->period_to, $payment->note, $payment->created_by],
        );
        $this->assertSame(
            ['expense', '3000.00', $service->supplier_id, $this->transport()->id, 'F-2026-118', '2026-12-19', 'Transport Amine'],
            [$tx->transaction_type, $tx->amount, (int) $tx->supplier_id, (int) $tx->finance_category_id, $tx->invoice_number, $tx->invoice_date->format('Y-m-d'), $tx->payment_holder],
        );
        $this->assertStringContainsString('Bus natation', $tx->title);
        $this->assertNotNull($tx->receipt_filename);
        Storage::disk('local')->assertExists($tx->receipt_filename);
        $this->assertSame('0.00', $this->balance($service));
        $this->assertSame(1, ActivityLog::where('action', ActivityAction::SERVICE_PAID)->count());
    }

    #[Test]
    public function the_expense_category_can_differ_from_the_service_default(): void
    {
        $fuel = FinanceCategory::create(['type' => 'expense', 'name' => 'Carburant', 'is_active' => true]);
        $service = $this->service();

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('services.payments.store', $service), $this->payload(['finance_category_id' => $fuel->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame($fuel->id, (int) ServicePayment::sole()->transaction->finance_category_id);
    }

    #[Test]
    public function a_payment_order_counts_only_once_it_is_paid(): void
    {
        $admin = User::factory()->admin()->create();
        $service = $this->service();
        $this->trip($service, '2026-12-01', '3000');

        $this->actingAs($admin)->post(route('services.payments.store', $service), $this->payload([
            'method' => 'payment_order', 'invoice_number' => 'F-7',
        ]))->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.service_payment_order_created');

        $payment = ServicePayment::sole();
        $order = $payment->paymentOrder;
        $this->assertNull($payment->transaction_id);
        $this->assertSame(
            [PaymentOrder::DRAFT, 'supplier', $service->supplier_id, '3000.00', 'F-7'],
            [$order->status, $order->beneficiary_type, (int) $order->beneficiary_id, $order->amount, $order->invoice_number],
        );
        $this->assertSame([ServicePayment::PENDING, '3000.00'], [$payment->state(), $this->balance($service)]);

        $this->actingAs($admin)->post(route('payment-orders.approve', $order))->assertSessionHas('success', 'flash.payment_order_approved');
        $this->actingAs($admin)->post(route('payment-orders.pay', $order), ['payment_date' => '2026-12-22'])
            ->assertSessionHas('success', 'flash.payment_order_paid');

        $payment->refresh();
        $this->assertSame([ServicePayment::COUNTED, '2026-12-22', '0.00'], [$payment->state(), $payment->countedOn(), $this->balance($service)]);
        $expense = $order->fresh()->transaction;
        $this->assertSame([$service->supplier_id, 'F-7'], [(int) $expense->supplier_id, $expense->invoice_number]);
    }

    #[Test]
    public function paying_needs_finance_add_and_services_view_and_an_order_needs_payment_orders_add(): void
    {
        $service = $this->service();
        $url = route('services.payments.store', $service);

        $this->actingAs($this->userWith(['services' => ['view'], 'finance' => ['view']]))->post($url, $this->payload())->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view', 'add']]))->post($url, $this->payload())->assertForbidden();
        $payer = $this->userWith(['services' => ['view'], 'finance' => ['view', 'add']]);
        $this->actingAs($payer)->post($url, $this->payload(['method' => 'payment_order']))->assertForbidden();
        $this->assertSame(0, ServicePayment::count());

        $this->actingAs($payer)->post($url, $this->payload())->assertSessionHasNoErrors();
        $this->assertSame(1, ServicePayment::count());
    }

    #[Test]
    public function the_pay_form_is_validated(): void
    {
        $admin = User::factory()->admin()->create();
        $service = $this->service();
        $url = route('services.payments.store', $service);
        $income = FinanceCategory::create(['type' => 'income', 'name' => 'Dons', 'is_active' => true]);

        $this->actingAs($admin)->post($url, $this->payload(['amount' => '0']))->assertSessionHasErrors('amount');
        $this->actingAs($admin)->post($url, $this->payload(['finance_category_id' => null]))->assertSessionHasErrors('finance_category_id');
        $this->actingAs($admin)->post($url, $this->payload(['finance_category_id' => $income->id]))->assertSessionHasErrors('finance_category_id');
        $this->actingAs($admin)->post($url, $this->payload(['finance_account_id' => null]))->assertSessionHasErrors('finance_account_id');
        $this->actingAs($admin)->post($url, $this->payload(['period_to' => '2026-11-01']))->assertSessionHasErrors('period_to');
        $this->actingAs($admin)->post($url, $this->payload(['method' => 'cheque_book']))->assertSessionHasErrors('method');

        $this->assertSame(0, ServicePayment::count());
    }

    #[Test]
    public function the_money_routes_are_finance_rights(): void
    {
        $this->assertSame(['finance', 'add'], PermissionMap::resolve('services.payments.store'));
        $this->assertSame(['finance', 'view'], PermissionMap::resolve('services.statement'));
    }
}
```

`FinanceCategory::create` may need more NOT NULL columns: check `CoachMoneyFixtures::salCategory()` and add what it uses. Don't change the behaviour under test.

- [ ] **Step 2: Run it to verify it fails**

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services/ServicePaymentTest.php`
Expected: FAIL / errors with `Route [services.payments.store] not defined`.

- [ ] **Step 3: The activity action**

In `app/Services/Activity/ActivityAction.php`:
- After `const COACH_PAID = 'coach_paid';`, add a blank line and `const SERVICE_PAID = 'service_paid';`.
- The constant appears in two lists: `ALL` and `AREAS['money']`. In each, add `self::SERVICE_PAID,` on the line right after `self::COACH_ADJUSTMENT_DELETED,`, with the same indentation as that line.

Its properties are `amount` and `method`. `ActivityReport::MONEY_KEYS` already strips `amount` for viewers without Finance → view.

- [ ] **Step 4: The payment writer**

`app/Services/Services/ServicePayments.php`:

```php
<?php

namespace App\Services\Services;

use App\Models\FinanceCategory;
use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\Finance\PaymentOrderService;
use App\Support\LedgerCover;
use App\Support\Money;
use App\Support\UiLang;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pays a service's supplier (spec 2026-12-25, P3, D6/D10/D11): straight away
 * as an expense with the supplier, the chosen category, caisse and method,
 * the invoice number/date and an optional scan; or as a draft payment order
 * the finance pages approve and pay. A closed season refuses the expense
 * (ClosedFiscalYearException from TransactionObserver) and nothing is kept.
 */
final class ServicePayments
{
    public function __construct(private readonly PaymentOrderService $orders) {}

    /** Paying a service: Finance → view and add (the routes also ask Services → view). */
    public static function canPay(?User $user): bool
    {
        return Money::canSee($user) && $user->hasPermission('finance', 'add');
    }

    /** "Service — name", with "(from to to)" when a period is given. */
    public static function subject(Service $service, ?string $from, ?string $to): string
    {
        $key = $from && $to ? 'svc.pay_subject_period' : 'svc.pay_subject';

        return Str::limit(strtr(UiLang::get($key), [
            '{name}' => $service->name,
            '{from}' => "\u{200E}".$from."\u{200E}",
            '{to}' => "\u{200E}".$to."\u{200E}",
        ]), 150, '');
    }

    /**
     * @param  array{payment_date: string, amount: mixed, method: string, finance_category_id: int|string,
     *     period_from?: ?string, period_to?: ?string, note?: ?string, finance_account_id?: int|string|null,
     *     payment_method?: ?string, invoice_number?: ?string, invoice_date?: ?string}  $data
     * @param  ?string  $receiptPath  a scan already stored by PrivateFileStorage (direct expense only)
     */
    public function pay(Service $service, array $data, ?string $receiptPath, User $by): ServicePayment
    {
        $supplier = $service->supplier()->firstOrFail();
        $category = FinanceCategory::query()->where('type', 'expense')->findOrFail($data['finance_category_id']);
        $amount = LedgerCover::money(LedgerCover::cents($data['amount']));
        $subject = self::subject($service, $data['period_from'] ?? null, $data['period_to'] ?? null);

        return DB::transaction(function () use ($service, $data, $receiptPath, $by, $supplier, $category, $amount, $subject) {
            $payment = new ServicePayment([
                'service_id' => $service->id,
                'payment_date' => $data['payment_date'],
                'amount' => $amount,
                'period_from' => $data['period_from'] ?? null,
                'period_to' => $data['period_to'] ?? null,
                'method' => $data['method'],
                'note' => $data['note'] ?? null,
                'created_by' => $by->id,
            ]);

            if ($data['method'] === ServicePayment::EXPENSE) {
                $transaction = Transaction::create([
                    'title' => $subject,
                    'amount' => $amount,
                    'transaction_date' => $data['payment_date'],
                    'transaction_type' => 'expense',
                    'finance_category_id' => $category->id,
                    'category' => Str::slug($category->name, '_'),
                    'finance_account_id' => $data['finance_account_id'],
                    'payment_method' => $data['payment_method'],
                    'payment_holder' => $supplier->name,
                    'payment_bank_name' => $supplier->bank_name,
                    'payment_account' => $supplier->rib,
                    'supplier_id' => $supplier->id,
                    'invoice_number' => $data['invoice_number'] ?? null,
                    'invoice_date' => $data['invoice_date'] ?? null,
                    // Receipts are private: only TransactionController::receiptFile() serves them.
                    'receipt_url' => null,
                    'receipt_filename' => $receiptPath,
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
                    'amount' => $amount,
                    'finance_category_id' => $category->id,
                    'finance_account_id' => $data['finance_account_id'] ?? null,
                    'payment_method' => $data['payment_method'] ?? null,
                    'beneficiary_type' => 'supplier',
                    'beneficiary_id' => $supplier->id,
                    'beneficiary_bank' => $supplier->bank_name,
                    'beneficiary_rib' => $supplier->rib,
                    // Copied onto the expense when the order is paid (PaymentOrderService::markPaid).
                    'invoice_number' => $data['invoice_number'] ?? null,
                    'invoice_date' => $data['invoice_date'] ?? null,
                    'observation' => $data['note'] ?? null,
                ], $by);
                $payment->payment_order_id = $order->id;
            }
            $payment->save();

            ActivityRecorder::record($by, ActivityAction::SERVICE_PAID, $service, [
                'amount' => (float) $payment->amount, 'method' => $payment->method,
            ]);

            return $payment;
        });
    }
}
```

- [ ] **Step 5: The controller**

`app/Http/Controllers/ServicePaymentController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\PaymentOrder;
use App\Models\Service;
use App\Models\ServicePayment;
use App\Services\Services\ServicePayments;
use App\Services\Storage\PrivateFileStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/** The service page's Pay dialog (finance → add, by override; also services → view). */
class ServicePaymentController extends Controller
{
    public function store(Request $request, Service $service, ServicePayments $payments, PrivateFileStorage $receipts): RedirectResponse
    {
        $user = $request->user();
        abort_unless(ServicePayments::canPay($user), 403);
        abort_unless($user->hasPermission('services', 'view'), 403);

        $data = $request->validate([
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999'],
            'period_from' => ['nullable', 'date_format:Y-m-d', 'required_with:period_to'],
            'period_to' => ['nullable', 'date_format:Y-m-d', 'required_with:period_from', 'after_or_equal:period_from'],
            'note' => ['nullable', 'string', 'max:500'],
            'method' => ['required', Rule::in(ServicePayment::METHODS)],
            // Prefilled from the service's default category, still changeable (D10).
            'finance_category_id' => ['required', 'integer', Rule::exists('finance_categories', 'id')->where(fn ($query) => $query->where('type', 'expense'))],
            'finance_account_id' => [
                'nullable', 'required_if:method,'.ServicePayment::EXPENSE, 'integer',
                // A closure: a plain where(…, false) is written into the rule string as '' and never matches.
                Rule::exists('finance_accounts', 'id')
                    ->where(fn ($query) => $query->where('is_active', true)->where('is_opening_fund', false)),
            ],
            'payment_method' => ['nullable', 'required_if:method,'.ServicePayment::EXPENSE, Rule::in(PaymentOrder::METHODS)],
            'invoice_number' => ['nullable', 'string', 'max:100'],
            'invoice_date' => ['nullable', 'date_format:Y-m-d'],
            'receipt' => ['nullable', 'file', 'max:10240'],
        ]);
        unset($data['receipt']);
        if ($data['method'] === ServicePayment::PAYMENT_ORDER) {
            abort_unless($user->hasPermission('payment_orders', 'add'), 403);
        }

        // The scan goes with a direct expense only; an order's expense gets it later on its own form.
        $path = $data['method'] === ServicePayment::EXPENSE && $request->hasFile('receipt')
            ? $receipts->store($request->file('receipt'), 'receipts')['path']
            : null;

        try {
            $payments->pay($service, $data, $path, $user);
        } catch (Throwable $e) {
            // Rejected (closed season, …): no orphan upload.
            $receipts->delete($path);

            throw $e;
        }

        return back()->with('success', $data['method'] === ServicePayment::EXPENSE ? 'flash.service_paid' : 'flash.service_payment_order_created');
    }
}
```

- [ ] **Step 6: Route and overrides**

In `routes/web.php`, add `use App\Http\Controllers\ServicePaymentController;` to the sorted imports. Right **before** the line `Route::resource('services', ServiceController::class)->only([...]);`, with the same indentation, add:

```php
        Route::post('/services/{service}/payments', [ServicePaymentController::class, 'store'])->name('services.payments.store');
```

In `config/permissions.php`, under `'overrides'`, right after `'services.link-options' => ['services', 'view'],`, add:

```php
        // Service money is finance (spec 2026-12-25, P3): paying needs finance → add
        // (the controller also asks services → view); the statement finance → view.
        'services.payments.store' => ['finance', 'add'],
        'services.statement' => ['finance', 'view'],
```

- [ ] **Step 7: i18n keys**

Add to `ar.json`, `fr.json` and `en.json`. Put the `svc.*` keys after the last existing `svc.*` key (the P1/P2 block), the `flash.*` keys after `flash.service_trip_deleted`, and `activity.action.service_paid` right after `activity.action.coach_paid`. Same position in the three files.

| key | ar | fr | en |
|---|---|---|---|
| `svc.pay_subject` | مصاريف الخدمة — {name} | Service — {name} | Service — {name} |
| `svc.pay_subject_period` | مصاريف الخدمة — {name} (من {from} إلى {to}) | Service — {name} (du {from} au {to}) | Service — {name} ({from} to {to}) |
| `flash.service_paid` | تم تسجيل الدفعة. | Paiement enregistré. | Payment recorded. |
| `flash.service_payment_order_created` | أُنشئ أمر بالدفع كمسودة. يُحتسب بعد دفعه. | Ordre de paiement créé en brouillon. Il compte une fois payé. | Payment order created as a draft. It counts once it is paid. |
| `activity.action.service_paid` | دفع لمورد خدمة | Service payé | Service paid |

- [ ] **Step 8: Run the tests**

Run: `composer dump-autoload && php artisan config:clear`
Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services tests/Feature/FlashTranslationTest.php tests/Unit/ActivityCoverageTest.php tests/Feature/UserActivityPagesTest.php`
Expected: PASS.

Run: `npm run i18n:check`
Expected: exit 0.

- [ ] **Step 9: Commit**

```bash
git add app/Services/Services/ServicePayments.php app/Http/Controllers/ServicePaymentController.php routes/web.php config/permissions.php app/Services/Activity/ActivityAction.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Services/ServicePaymentTest.php
git commit -m "feat(services): pay a service's supplier by direct expense (invoice + scan) or payment order

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: Locks (linked expense, service orders, covered trips, the service's supplier)

**Files:**
- Modify: `app/Models/Transaction.php` (`copyLockedIds()`)
- Modify: `app/Http/Controllers/TransactionController.php` (`moneyLock()`, `linkRefusal()`, import)
- Modify: `resources/js/Pages/Transactions/Partials/TransactionForm.vue` (`lockHint`)
- Modify: `app/Http/Requests/PaymentOrder/SavePaymentOrderRequest.php`
- Modify: `app/Services/Finance/PaymentOrderService.php` (`update()`, new `assertServicePaymentKept()`)
- Modify: `app/Http/Controllers/ServiceTripController.php` (`update()`, `destroy()`)
- Modify: `app/Http/Controllers/ServiceController.php` (`validated()`)
- Modify: `lang/{ar,fr,en}/validation.php`, `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/Services/ServiceLocksTest.php`

**Interfaces:**
- Consumes: `ServicePayment::locksOrder()`, `ServiceLedger::isCovered()`, `LedgerCover::cents()` (Task 1); route `services.payments.store` (Task 2).
- Produces:
  - `TransactionController::moneyLock()` can return `'service'`; `linkRefusal()` maps it to `flash.transaction_locked_service`.
  - `Transaction::copyLockedIds()` includes service-payment expenses.
  - Validation messages `validation.service_payment_amount_locked` and `validation.service_payment_payee_locked`.
  - Flash `flash.service_trip_paid`; UI keys `svc.price_locked_paid`, `svc.supplier_locked`, `tx.locked_by_service`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Services/ServiceLocksTest.php`:

```php
<?php

namespace Tests\Feature\Services;

use App\Models\PaymentOrder;
use App\Models\ServicePayment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Services\ServiceLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ServiceMoneyFixtures;
use Tests\TestCase;

/**
 * A service payment freezes what it paid (spec 2026-12-25, P3): its expense
 * or its order keeps its amount and supplier and is only cancelled; the trips
 * it covers are not deleted and keep their price; the service keeps its supplier.
 */
class ServiceLocksTest extends TestCase
{
    use RefreshDatabase, ServiceMoneyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-12-26 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Two trips at 1 500 and a payment of 2 000: the first is Paid, the second Partial. */
    private function paid(User $admin, string $method = 'expense'): ServicePayment
    {
        $service = $this->service();
        $this->trip($service, '2026-12-01');
        $this->trip($service, '2026-12-03');
        $this->actingAs($admin)->post(route('services.payments.store', $service), [
            'payment_date' => '2026-12-20', 'amount' => '2000', 'method' => $method,
            'finance_category_id' => $this->transport()->id, 'finance_account_id' => $this->cashBox()->id, 'payment_method' => 'cash',
        ])->assertSessionHasNoErrors();

        return ServicePayment::sole();
    }

    /** The transaction edit form as it would be sent back unchanged. */
    private function txForm(Transaction $tx, array $extra = []): array
    {
        return array_merge([
            'title' => $tx->title, 'amount' => $tx->amount, 'transaction_type' => $tx->transaction_type,
            'finance_category_id' => $tx->finance_category_id, 'finance_account_id' => $tx->finance_account_id,
            'transaction_date' => $tx->transaction_date->format('Y-m-d'), 'payment_method' => $tx->payment_method,
            'supplier_id' => $tx->supplier_id, 'related_entity_type' => null, 'related_entity_id' => null,
        ], $extra);
    }

    /** The payment order edit form as it would be sent back unchanged. */
    private function orderForm(PaymentOrder $order, array $extra = []): array
    {
        return array_merge([
            'order_date' => $order->order_date->format('Y-m-d'), 'subject' => $order->subject, 'amount' => $order->amount,
            'finance_category_id' => $order->finance_category_id, 'finance_account_id' => $order->finance_account_id,
            'payment_method' => $order->payment_method ?? 'bank', 'beneficiary_type' => $order->beneficiary_type,
            'beneficiary_id' => $order->beneficiary_id, 'beneficiary_bank' => $order->beneficiary_bank,
            'beneficiary_rib' => $order->beneficiary_rib,
        ], $extra);
    }

    #[Test]
    public function a_service_expense_is_locked_against_copies(): void
    {
        $admin = User::factory()->admin()->create();
        $tx = $this->paid($admin)->transaction;

        $this->assertArrayHasKey($tx->id, Transaction::copyLockedIds([$tx->id]));
        $this->actingAs($admin)->get(route('transactions.edit', $tx))
            ->assertInertia(fn (Assert $page) => $page->component('Transactions/Edit')->where('moneyLock', 'service'));
        $this->actingAs($admin)->get(route('transactions.correct', $tx))
            ->assertRedirect(route('transactions.show', $tx))
            ->assertSessionHas('error', 'flash.transaction_locked_service');
    }

    #[Test]
    public function a_service_expense_refuses_a_new_amount_but_saves_its_note(): void
    {
        $admin = User::factory()->admin()->create();
        $tx = $this->paid($admin)->transaction;

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->txForm($tx, ['amount' => '999']))
            ->assertSessionHas('error', 'flash.transaction_locked_service');
        $this->assertSame(['2000.00', false], [$tx->fresh()->amount, $tx->fresh()->archived]);

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->txForm($tx, ['description' => 'Facture décembre']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Facture décembre', $tx->fresh()->description);
    }

    #[Test]
    public function cancelling_the_expense_voids_the_payment_and_frees_its_trips(): void
    {
        $admin = User::factory()->admin()->create();
        $payment = $this->paid($admin);
        $service = $payment->service;

        $this->actingAs($admin)->post(route('transactions.cancel', $payment->transaction_id), ['reason' => 'Erreur de montant'])
            ->assertSessionHasNoErrors();

        $this->assertSame(ServicePayment::VOID, $payment->fresh()->state());
        $this->assertSame('3000.00', app(ServiceLedger::class)->build($service->fresh())['totals']['balance']);
        $first = $service->trips()->orderBy('date')->first();
        $this->actingAs($admin)->delete(route('services.trips.destroy', [$service, $first]))
            ->assertSessionHas('success', 'flash.service_trip_deleted');
    }

    #[Test]
    public function a_covered_trip_is_not_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $service = $this->paid($admin)->service;
        [$paid, $partial] = $service->trips()->orderBy('date')->get()->all();
        $unpaid = $this->trip($service, '2026-12-08');

        foreach ([$paid, $partial] as $trip) {
            $this->actingAs($admin)->delete(route('services.trips.destroy', [$service, $trip]))
                ->assertSessionHas('error', 'flash.service_trip_paid');
            $this->assertModelExists($trip);
        }
        $this->actingAs($admin)->delete(route('services.trips.destroy', [$service, $unpaid]))
            ->assertSessionHas('success', 'flash.service_trip_deleted');
        $this->assertModelMissing($unpaid);
    }

    #[Test]
    public function a_covered_trip_keeps_its_price_but_not_its_note(): void
    {
        $admin = User::factory()->admin()->create();
        $service = $this->paid($admin)->service;
        $paid = $service->trips()->orderBy('date')->first();
        $unpaid = $this->trip($service, '2026-12-08');

        $this->actingAs($admin)->put(route('services.trips.update', [$service, $paid]), ['date' => '2026-12-01', 'price' => '1000'])
            ->assertSessionHasErrors('price');
        $this->assertSame('1500.00', $paid->fresh()->price);

        $this->actingAs($admin)->put(route('services.trips.update', [$service, $paid]), ['date' => '2026-12-01', 'price' => '1500', 'note' => 'Aller-retour'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Aller-retour', $paid->fresh()->note);

        $this->actingAs($admin)->put(route('services.trips.update', [$service, $unpaid]), ['date' => '2026-12-08', 'price' => '1800'])
            ->assertSessionHasNoErrors();
        $this->assertSame('1800.00', $unpaid->fresh()->price);
    }

    #[Test]
    public function a_service_order_keeps_its_supplier_and_amount(): void
    {
        $admin = User::factory()->admin()->create();
        $order = $this->paid($admin, 'payment_order')->paymentOrder;
        $other = $this->supplier('Autocars Nour');
        $url = route('payment-orders.update', $order);

        $this->actingAs($admin)->put($url, $this->orderForm($order, ['amount' => '5000']))
            ->assertSessionHasErrors(['amount' => __('validation.service_payment_amount_locked')]);
        $this->actingAs($admin)->put($url, $this->orderForm($order, ['beneficiary_id' => $other->id]))
            ->assertSessionHasErrors(['beneficiary_id' => __('validation.service_payment_payee_locked')]);
        $this->actingAs($admin)->put($url, $this->orderForm($order, ['beneficiary_type' => 'user', 'beneficiary_id' => $admin->id]))
            ->assertSessionHasErrors(['beneficiary_type' => __('validation.service_payment_payee_locked')]);
        $this->actingAs($admin)->put($url, $this->orderForm($order, ['beneficiary_id' => null]))
            ->assertSessionHasErrors(['beneficiary_id' => __('validation.service_payment_payee_locked')]);
        $this->actingAs($admin)->put($url, $this->orderForm($order, ['subject' => 'Bus natation, décembre']))
            ->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(
            ['supplier', $this->supplier()->id, '2000.00', 'Bus natation, décembre'],
            [$order->beneficiary_type, (int) $order->beneficiary_id, $order->amount, $order->subject],
        );
    }

    #[Test]
    public function a_service_with_payments_keeps_its_supplier(): void
    {
        $admin = User::factory()->admin()->create();
        $service = $this->paid($admin)->service;
        $other = $this->supplier('Autocars Nour');

        $this->actingAs($admin)->put(route('services.update', $service), ['supplier_id' => $other->id, 'name' => 'Bus natation', 'default_price' => 1500])
            ->assertSessionHasErrors('supplier_id');
        $this->actingAs($admin)->put(route('services.update', $service), ['supplier_id' => $service->supplier_id, 'name' => 'Bus piscine', 'default_price' => 1500])
            ->assertSessionHasNoErrors();

        $this->assertSame(['Bus piscine', $this->supplier()->id], [$service->fresh()->name, $service->fresh()->supplier_id]);
    }
}
```

If P1's final `services.update` validation needs more fields than `supplier_id`, `name` and `default_price`, add them to the two payloads with their current values. Don't change the behaviour under test.

- [ ] **Step 2: Run it to verify it fails**

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services/ServiceLocksTest.php`
Expected: FAIL. `moneyLock` is `null`, the amount change becomes a cancel + copy, covered trips are deleted, the order takes another supplier, and the service takes another supplier.

- [ ] **Step 3: The service expense lock**

In `app/Models/Transaction.php`, in `copyLockedIds()`, after the line `->merge(CoachPayment::whereIn('transaction_id', $ids)->pluck('transaction_id'))`, add:

```php
            // A service payment's direct expense (spec 2026-12-25, P3): only cancelled, never copied.
            ->merge(ServicePayment::whereIn('transaction_id', $ids)->pluck('transaction_id'))
```

(`ServicePayment` is in the same namespace: no import.)

In `app/Http/Controllers/TransactionController.php`:
1. Add `use App\Models\ServicePayment;` to the imports (after `use App\Models\PaymentOrder;`, keep them sorted).
2. In `moneyLock()`, after the line `EquipmentItem::where('purchase_transaction_id', $transaction->id)->exists() => 'equipment',`, add:

```php
            ServicePayment::where('transaction_id', $transaction->id)->exists() => 'service',
```

3. In `linkRefusal()`, after `'equipment' => 'flash.transaction_locked_equipment',`, add:

```php
            'service' => 'flash.transaction_locked_service',
```

4. Update the doc comment of `moneyLock()` to: `/** Which module holds this expense by its id, besides a coach payment: 'payment_order', 'equipment', 'service', 'change' or null. */`

An expense paid through a service's **order** is already locked as `payment_order`. Only a direct expense gets `service`.

In `resources/js/Pages/Transactions/Partials/TransactionForm.vue`, replace:

```js
const lockHint = computed(() => ({ payment_order: 'tx.locked_by_payment_order', equipment: 'tx.locked_by_equipment', change: 'tx.locked_by_change' })[props.moneyLock] || null);
```

with:

```js
const lockHint = computed(() => ({ payment_order: 'tx.locked_by_payment_order', equipment: 'tx.locked_by_equipment', service: 'tx.locked_by_service', change: 'tx.locked_by_change' })[props.moneyLock] || null);
```

- [ ] **Step 4: The service order lock**

In `app/Http/Requests/PaymentOrder/SavePaymentOrderRequest.php`:
1. Add `use App\Models\ServicePayment;` to the imports.
2. Right after the line that defines `$coachOrder = …;`, add:

```php
        // A service's order is made by Pay on the service page, which records the service
        // payment with it: its supplier is kept, never changed here (spec 2026-12-25, P3).
        $serviceOrder = $order instanceof PaymentOrder && ServicePayment::locksOrder($order) ? $order : null;
```

3. Replace the `'beneficiary_type'` rule:

```php
            'beneficiary_type' => ['nullable', Rule::in(PaymentOrder::BENEFICIARY_TYPES), function (string $attribute, mixed $value, Closure $fail) use ($coachOrder) {
                if ($value === 'coach' && $coachOrder === null) {
                    $fail(__('validation.coach_order_from_coach_page'));
                }
                // A coach order stays a coach order: the lock message, not the form's own errors.
                if ($coachOrder !== null && $value !== 'coach') {
                    $fail(__('validation.coach_payment_payee_locked'));
                }
            }],
```

with:

```php
            'beneficiary_type' => ['nullable', Rule::in(PaymentOrder::BENEFICIARY_TYPES), function (string $attribute, mixed $value, Closure $fail) use ($coachOrder, $serviceOrder) {
                if ($value === 'coach' && $coachOrder === null) {
                    $fail(__('validation.coach_order_from_coach_page'));
                }
                // A coach order stays a coach order: the lock message, not the form's own errors.
                if ($coachOrder !== null && $value !== 'coach') {
                    $fail(__('validation.coach_payment_payee_locked'));
                }
                // A service's order stays a supplier order.
                if ($serviceOrder !== null && $value !== 'supplier') {
                    $fail(__('validation.service_payment_payee_locked'));
                }
            }],
```

4. In the `'beneficiary_id'` rule, replace:

```php
                'nullable', ...($coachOrder === null ? ['required_with:beneficiary_type'] : []), 'integer',
```

with:

```php
                'nullable', ...($coachOrder === null && $serviceOrder === null ? ['required_with:beneficiary_type'] : []), 'integer',
```

and replace its closure:

```php
                function (string $attribute, mixed $value, Closure $fail) use ($coachOrder) {
                    if ($this->input('beneficiary_type') === 'coach' && $coachOrder !== null && (int) $value !== (int) $coachOrder->beneficiary_id) {
                        $fail(__('validation.coach_payment_payee_locked'));
                    }
                },
```

with:

```php
                function (string $attribute, mixed $value, Closure $fail) use ($coachOrder, $serviceOrder) {
                    if ($this->input('beneficiary_type') === 'coach' && $coachOrder !== null && (int) $value !== (int) $coachOrder->beneficiary_id) {
                        $fail(__('validation.coach_payment_payee_locked'));
                    }
                    if ($this->input('beneficiary_type') === 'supplier' && $serviceOrder !== null && (int) $value !== (int) $serviceOrder->beneficiary_id) {
                        $fail(__('validation.service_payment_payee_locked'));
                    }
                },
```

In `app/Services/Finance/PaymentOrderService.php`:
1. Add `use App\Models\ServicePayment;` and `use App\Support\LedgerCover;` to the imports.
2. In `update()`, right after `self::assertCoachPaymentKept($order, $data);`, add `self::assertServicePaymentKept($order, $data);`.
3. Add this method right after `assertCoachPaymentKept()`:

```php
    /**
     * A service payment froze its amount when it was recorded: the order it
     * goes through keeps that amount and its supplier, also when the form
     * clears the supplier (a null never reaches the request's own lock rule).
     * Cancelling it is still allowed (the payment becomes void); then pay
     * again from the service page.
     *
     * @param  array<string, mixed>  $data
     */
    private static function assertServicePaymentKept(PaymentOrder $order, array $data): void
    {
        if (! ServicePayment::locksOrder($order)) {
            return;
        }

        $errors = [];
        if (array_key_exists('amount', $data) && LedgerCover::cents($data['amount']) !== LedgerCover::cents($order->amount)) {
            $errors['amount'] = __('validation.service_payment_amount_locked');
        }
        if (array_key_exists('beneficiary_type', $data) && $data['beneficiary_type'] !== $order->beneficiary_type) {
            $errors['beneficiary_type'] = __('validation.service_payment_payee_locked');
        } elseif (array_key_exists('beneficiary_id', $data) && (int) $data['beneficiary_id'] !== (int) $order->beneficiary_id) {
            $errors['beneficiary_id'] = __('validation.service_payment_payee_locked');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
```

In `lang/ar/validation.php`, `lang/fr/validation.php` and `lang/en/validation.php`, right after the `'coach_payment_payee_locked' => …,` line, add:

- ar:
```php
    'service_payment_amount_locked' => 'هذا المبلغ مرتبط بدفعة لمورد خدمة ولا يتغيّر. ألغِ العملية وادفع من جديد من صفحة الخدمة.',
    'service_payment_payee_locked' => 'هذا السجل مرتبط بدفعة لمورد خدمة ولا يتغيّر المستفيد. ألغِ العملية وادفع من جديد من صفحة الخدمة.',
```
- fr:
```php
    'service_payment_amount_locked' => "Un paiement de service utilise ce montant : il ne change pas. Annulez et payez à nouveau depuis la page du service.",
    'service_payment_payee_locked' => "Un paiement de service utilise cet enregistrement : le fournisseur ne change pas. Annulez et payez à nouveau depuis la page du service.",
```
- en:
```php
    'service_payment_amount_locked' => "A service payment uses this amount, so it cannot change. Cancel, then pay again from the service's page.",
    'service_payment_payee_locked' => "A service payment uses this record, so the supplier cannot change. Cancel, then pay again from the service's page.",
```

- [ ] **Step 5: Covered trips and the service's supplier**

In `app/Http/Controllers/ServiceTripController.php`:
1. Add imports `use App\Services\Services\ServiceLedger;`, `use App\Support\LedgerCover;` and `use Illuminate\Validation\ValidationException;`.
2. Replace `update()`:

```php
    public function update(Request $request, Service $service, ServiceTrip $trip): RedirectResponse
    {
        $trip->update($this->validated($request, $service, $trip));

        return back()->with('success', 'flash.service_trip_updated');
    }
```

with:

```php
    public function update(Request $request, Service $service, ServiceTrip $trip, ServiceLedger $ledgers): RedirectResponse
    {
        $data = $this->validated($request, $service, $trip);
        // A payment covers it: that payment paid this price (spec 2026-12-25, P3). Date, link, tags and note still change.
        if (array_key_exists('price', $data) && LedgerCover::cents($data['price']) !== LedgerCover::cents($trip->price) && $ledgers->isCovered($service, $trip)) {
            throw ValidationException::withMessages(['price' => UiLang::get('svc.price_locked_paid')]);
        }
        $trip->update($data);

        return back()->with('success', 'flash.service_trip_updated');
    }
```

3. Replace `destroy()`:

```php
    public function destroy(Service $service, ServiceTrip $trip): RedirectResponse
    {
        $trip->delete();

        return back()->with('success', 'flash.service_trip_deleted');
    }
```

with:

```php
    public function destroy(Service $service, ServiceTrip $trip, ServiceLedger $ledgers): RedirectResponse
    {
        // A counted payment covers it, even partly: it stays (cancel the payment first). P1 left this guard for P3.
        if ($ledgers->isCovered($service, $trip)) {
            return back()->with('error', 'flash.service_trip_paid');
        }

        $trip->delete();

        return back()->with('success', 'flash.service_trip_deleted');
    }
```

If P1/P2 already changed these methods, keep their changes and add only the guard lines and the new parameter.

In `app/Http/Controllers/ServiceController.php`:
1. Add imports `use App\Support\UiLang;` and `use Illuminate\Validation\ValidationException;`.
2. In `validated()`, right after `$data = $request->validate($rules);`, add:

```php
        // Its payments went to this supplier: the service keeps it (spec 2026-12-25, P3).
        if ($service !== null && (int) $data['supplier_id'] !== (int) $service->supplier_id && $service->payments()->exists()) {
            throw ValidationException::withMessages(['supplier_id' => UiLang::get('svc.supplier_locked')]);
        }
```

- [ ] **Step 6: i18n keys**

`svc.*` keys after the Task 2 `svc.*` keys; `flash.*` keys after `flash.service_payment_order_created`; `tx.locked_by_service` right after `tx.locked_by_equipment`. Same position in the three files.

| key | ar | fr | en |
|---|---|---|---|
| `svc.price_locked_paid` | دفعة تغطي هذه الرحلة: لا يتغيّر سعرها. | Un paiement couvre ce trajet : son prix ne change pas. | A payment covers this trip: its price can't change. |
| `svc.supplier_locked` | لهذه الخدمة دفعات: لا يتغيّر موردها. | Ce service a des paiements : son fournisseur ne change pas. | This service has payments: its supplier can't change. |
| `flash.service_trip_paid` | دفعة تغطي هذه الرحلة: لا يمكن حذفها. ألغِ الدفعة أولًا. | Un paiement couvre ce trajet : il ne peut pas être supprimé. Annulez d'abord le paiement. | A payment covers this trip: it can't be deleted. Cancel the payment first. |
| `flash.transaction_locked_service` | هذا المصروف مرتبط بدفعة لمورد خدمة: لا يتغيّر مبلغه ولا نوعه ولا فئته ولا يُصحَّح بنسخة. يمكن إلغاؤه فقط، ثم الدفع من جديد من صفحة الخدمة. | Cette dépense est liée au paiement d'un service : son montant, son type et sa catégorie ne changent pas et elle ne reçoit pas de copie corrigée. Elle peut seulement être annulée ; payez ensuite à nouveau depuis la page du service. | This expense is tied to a service payment: its amount, type and category don't change and it gets no corrected copy. It can only be cancelled; then pay again from the service's page. |
| `tx.locked_by_service` | مقفل: مرتبط بدفعة لمورد خدمة. يمكن إلغاء المعاملة فقط. | Verrouillé : lié au paiement d'un service. La transaction peut seulement être annulée. | Locked: tied to a service payment. The transaction can only be cancelled. |

- [ ] **Step 7: Run the tests**

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services tests/Feature/Coaches tests/Feature/FlashTranslationTest.php`
Expected: PASS.

Run the finance tests that touch the edited seams:
`php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "Transaction|PaymentOrder|ChangeOwed|ClosedSeason" tests/Feature`
Expected: PASS.

Run: `npm run i18n:check`
Expected: exit 0.

- [ ] **Step 8: Commit**

```bash
git add app/Models/Transaction.php app/Http/Controllers/TransactionController.php resources/js/Pages/Transactions/Partials/TransactionForm.vue app/Http/Requests/PaymentOrder/SavePaymentOrderRequest.php app/Services/Finance/PaymentOrderService.php app/Http/Controllers/ServiceTripController.php app/Http/Controllers/ServiceController.php lang/ar/validation.php lang/fr/validation.php lang/en/validation.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Services/ServiceLocksTest.php
git commit -m "feat(services): service payments lock their expense, their order, the trips they cover and the supplier

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Service page money (balance card, trip status, payments, Pay dialog)

**Files:**
- Modify: `app/Http/Controllers/ServiceController.php` (`show()`, new private `moneyProps()`)
- Modify: `resources/js/Pages/Services/Show.vue`
- Create: `resources/js/Pages/Services/Partials/ServicePayModal.vue`
- Modify: `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/Services/ServicePageMoneyTest.php`

**Interfaces:**
- Consumes: `ServiceLedger::build()` / `::statement()` (Task 1); `ServicePayments::canPay()` and route `services.payments.store` (Task 2); `ServiceLookups::expenseCategories(?int $keepId): array` of `{id, name}` (P1); `FinanceAccount::selectable()`, `FinanceAccountLabel::for()`, `PaymentOrder::METHODS`.
- Produces, on `Services/Show` **only with Finance → view**:
  - `trips.*.paid_status`: `paid` | `partial` | `unpaid` | `null`.
  - `money`: `{ totals: {owed, paid, balance}, range: {opening, payments: [...], totals: {owed, paid}, closing} }`.
  - `canPay`: bool.
  - `payOptions`: `{ accounts: [{id, label}], methods: [...], categories: [{id, name}], canPaymentOrder: bool }`, or `null` when `canPay` is false.
  - Without Finance → view, none of these keys exist.
  - `data-help` hooks `svc-money`, `svc-pay`, `svc-payments`, `svc-pay-amount`, `svc-pay-category`, `svc-pay-method`, `svc-pay-invoice`, `svc-pay-submit`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Services/ServicePageMoneyTest.php`:

```php
<?php

namespace Tests\Feature\Services;

use App\Models\PaymentOrder;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ServiceMoneyFixtures;
use Tests\TestCase;

class ServicePageMoneyTest extends TestCase
{
    use RefreshDatabase, ServiceMoneyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-12-26 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Three trips (1 500, 1 500, 1 800), a counted expense of 2 000 and a draft order of 500. */
    private function seedMoney(): Service
    {
        $service = $this->service();
        $this->trip($service, '2026-12-01');
        $this->trip($service, '2026-12-03');
        $this->trip($service, '2026-12-08', '1800');
        $this->expensePayment($service, '2026-12-10', '2000');
        $this->orderPayment($service, '2026-12-12', '500', PaymentOrder::DRAFT);

        return $service;
    }

    #[Test]
    public function a_finance_user_sees_the_balance_the_trip_statuses_and_the_payments(): void
    {
        $service = $this->seedMoney();

        $this->actingAs(User::factory()->admin()->create())->get(route('services.show', $service))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Services/Show')
                ->where('money.totals.owed', '4800.00')
                ->where('money.totals.paid', '2000.00')
                ->where('money.totals.balance', '2800.00')
                ->where('trips.0.date', '2026-12-08')
                ->where('trips.0.paid_status', 'unpaid')
                ->where('trips.1.paid_status', 'partial')
                ->where('trips.2.paid_status', 'paid')
                ->where('money.range.opening', '0.00')
                ->where('money.range.closing', '2800.00')
                ->has('money.range.payments', 2)
                ->where('money.range.payments.0.state', 'counted')
                ->where('money.range.payments.0.amount', '2000.00')
                ->where('money.range.payments.1.state', 'pending')
                ->missing('money.range.trips')
                ->where('canPay', true)
                ->where('payOptions.categories.0.name', 'Transport')
                ->where('payOptions.canPaymentOrder', true)
                ->has('payOptions.accounts', 1));
    }

    #[Test]
    public function without_finance_the_page_carries_no_money(): void
    {
        $service = $this->seedMoney();

        $this->actingAs($this->userWith(['services' => ['view', 'add', 'edit', 'delete']]))->get(route('services.show', $service))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Services/Show')
                ->has('trips', 3)
                ->missing('trips.0.price')
                ->missing('trips.0.paid_status')
                ->missing('money')
                ->missing('canPay')
                ->missing('payOptions')
                ->where('canSeeMoney', false));
    }

    #[Test]
    public function finance_view_without_add_sees_money_but_cannot_pay(): void
    {
        $service = $this->seedMoney();

        $this->actingAs($this->userWith(['services' => ['view'], 'finance' => ['view']]))->get(route('services.show', $service))
            ->assertInertia(fn (Assert $page) => $page
                ->where('money.totals.balance', '2800.00')
                ->where('canPay', false)
                ->where('payOptions', null));
    }

    #[Test]
    public function the_period_moves_the_opening_and_the_payments_listed(): void
    {
        $service = $this->seedMoney();

        $this->actingAs(User::factory()->admin()->create())->get(route('services.show', [$service, 'from' => '2026-12-11', 'to' => '2026-12-31']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('money.range.opening', '2800.00')
                ->has('money.range.payments', 1)
                ->where('money.range.payments.0.state', 'pending')
                ->where('money.range.totals.paid', '0.00'));
    }
}
```

Opening on 2026-12-10 = 4 800 − 2 000 = 2 800, because the three trips are dated before 12-11.

- [ ] **Step 2: Run it to verify it fails**

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services/ServicePageMoneyTest.php`
Expected: FAIL on `money.totals.owed` (property missing).

- [ ] **Step 3: Server props**

In `app/Http/Controllers/ServiceController.php`:
1. Add imports (keep them sorted): `use App\Models\FinanceAccount;`, `use App\Models\PaymentOrder;`, `use App\Services\Services\ServiceLedger;`, `use App\Services\Services\ServicePayments;`, `use App\Support\FinanceAccountLabel;`.
2. Change the `show()` signature from `public function show(Request $request, Service $service, ServiceLinks $links): Response` to:

```php
    public function show(Request $request, Service $service, ServiceLinks $links, ServiceLedger $ledgers): Response
```

(If P2 added parameters, keep them and append `ServiceLedger $ledgers` at the end.)

3. Right after the line `$described = $links->describe($trips);`, add:

```php
        // Statuses come from the whole ledger, whatever the filters show (Finance → view only).
        $ledger = $money ? $ledgers->build($service) : null;
```

4. In the trip row map of `show()`, replace:

```php
                ...($money ? ['price' => $trip->price] : []),
```

with:

```php
                ...($money ? ['price' => $trip->price, 'paid_status' => $ledger['statuses'][$trip->id] ?? null] : []),
```

5. In the `Inertia::render('Services/Show', [...])` array, right before `'canSeeMoney' => $money,`, add:

```php
            ...($money ? $this->moneyProps($request, $service, $ledger, $from, $to) : []),
```

6. Add this private method after `show()`:

```php
    /** The money card, the payments of the period and the Pay dialog's lists (Finance → view; paying → add). */
    private function moneyProps(Request $request, Service $service, array $ledger, string $from, string $to): array
    {
        $statement = ServiceLedger::statement($ledger, $from, $to);
        unset($statement['trips']);
        $canPay = ServicePayments::canPay($request->user());

        return [
            'money' => ['totals' => $ledger['totals'], 'range' => $statement],
            'canPay' => $canPay,
            'payOptions' => $canPay ? [
                'accounts' => FinanceAccount::selectable()
                    ->with(['branch:id,name,name_ar,name_fr,name_en', 'category:id,name,name_ar,name_fr,name_en'])->get()
                    ->map(fn (FinanceAccount $a) => ['id' => $a->id, 'label' => FinanceAccountLabel::for($a)])->values(),
                'methods' => PaymentOrder::METHODS,
                'categories' => ServiceLookups::expenseCategories($service->finance_category_id),
                'canPaymentOrder' => $request->user()->hasPermission('payment_orders', 'add'),
            ] : null,
        ];
    }
```

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services/ServicePageMoneyTest.php`
Expected: PASS (4 tests).

- [ ] **Step 4: i18n keys**

Add after the Task 3 `svc.*` keys, same position in the three files:

| key | ar | fr | en |
|---|---|---|---|
| `svc.money.balance` | المبلغ المستحق | Montant dû | Amount owed |
| `svc.money.advance` | تسبيق | Avance | Advance |
| `svc.money.owed` | مجموع الرحلات | Total des trajets | Trips total |
| `svc.money.paid` | المدفوع | Payé | Paid |
| `svc.money.period` | خلال الفترة | Sur la période | In this period |
| `svc.money.opening` | الرصيد في بداية الفترة | Solde au début | Opening balance |
| `svc.money.closing` | الرصيد في نهاية الفترة | Solde à la fin | Closing balance |
| `svc.money.payments` | الدفعات | Paiements | Payments |
| `svc.money.no_payments` | لا توجد دفعات في هذه الفترة. | Aucun paiement sur cette période. | No payments in this period. |
| `svc.money.amount` | المبلغ | Montant | Amount |
| `svc.money.method` | الدفع | Paiement | Payment |
| `svc.money.status` | الحالة | Statut | Status |
| `svc.money.invoice` | الفاتورة | Facture | Invoice |
| `svc.money.paid_status` | حالة الدفع | Paiement | Payment |
| `svc.pay_status.paid` | مدفوعة | Payé | Paid |
| `svc.pay_status.partial` | مدفوعة جزئيًا | Payé en partie | Partly paid |
| `svc.pay_status.unpaid` | غير مدفوعة | Non payé | Unpaid |
| `svc.payment_state.counted` | محتسبة | Comptabilisé | Counted |
| `svc.payment_state.pending` | في انتظار أمر الدفع | En attente de l'ordre de paiement | Awaiting the payment order |
| `svc.payment_state.void` | ملغاة | Annulé | Cancelled |
| `svc.method.expense` | مصروف مباشر | Dépense directe | Direct expense |
| `svc.method.payment_order` | أمر بالدفع | Ordre de paiement | Payment order |
| `svc.pay_form.button` | دفع | Payer | Pay |
| `svc.pay_form.title` | دفع {name} | Payer {name} | Pay {name} |
| `svc.pay_form.date` | تاريخ الدفع | Date du paiement | Payment date |
| `svc.pay_form.period` | الفترة المدفوعة | Période payée | Period paid |
| `svc.pay_form.invoice_number` | رقم الفاتورة | N° de facture | Invoice number |
| `svc.pay_form.invoice_date` | تاريخ الفاتورة | Date de la facture | Invoice date |
| `svc.pay_form.receipt` | نسخة الفاتورة (اختياري) | Scan de la facture (facultatif) | Invoice scan (optional) |
| `svc.pay_form.note` | ملاحظة | Note | Note |
| `svc.pay_form.order_hint` | يُنشأ أمر بالدفع كمسودة. لا يُحتسب إلا بعد اعتماده ودفعه في «أوامر الدفع». | Un ordre de paiement est créé en brouillon. Il ne compte qu'une fois approuvé et payé dans « Ordres de paiement ». | A draft payment order is created. It counts only once it is approved and paid in “Payment orders”. |
| `svc.pay_form.advance_hint` | المبلغ أكبر من المستحق: يبقى الفرق تسبيقًا. | Le montant dépasse ce qui est dû : le reste devient une avance. | The amount is more than is owed: the rest stays as an advance. |
| `svc.pay_form.submit` | تسجيل الدفعة | Enregistrer le paiement | Record the payment |

None of `svc.money`, `svc.pay_status`, `svc.payment_state`, `svc.method` or `svc.pay_form` is a message itself; they are prefixes only.

- [ ] **Step 5: The Pay dialog**

`resources/js/Pages/Services/Partials/ServicePayModal.vue`:

```vue
<script setup>
import { computed, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import { statusLabel } from '@/lib/statusLabels.js';

const props = defineProps({
    show: { type: Boolean, default: false },
    service: { type: Object, required: true }, // { id, name, finance_category_id }
    balance: { type: String, default: '0.00' },
    range: { type: Object, required: true }, // { from, to }
    options: { type: Object, required: true }, // { accounts: [{id, label}], methods: [], categories: [{id, name}], canPaymentOrder }
});
const emit = defineEmits(['close']);
const { t } = useI18n();
const input = 'mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm dark:border-slate-700 dark:bg-slate-900';

const today = () => new Date().toLocaleDateString('en-CA');
const blank = () => ({
    payment_date: today(),
    amount: Number(props.balance) > 0 ? props.balance : '',
    period_from: props.range.from,
    period_to: props.range.to,
    // The service's default category (D10), still changeable.
    finance_category_id: props.service.finance_category_id ?? (props.options.categories.length === 1 ? props.options.categories[0].id : ''),
    method: 'expense',
    finance_account_id: props.options.accounts.length === 1 ? props.options.accounts[0].id : '',
    payment_method: 'cash',
    invoice_number: '',
    invoice_date: '',
    receipt: null,
    note: '',
});
const form = useForm(blank());
// A new key empties the file input each time the dialog opens.
const opened = ref(0);
watch(() => props.show, (open) => {
    if (!open) return;
    opened.value += 1;
    form.defaults(blank());
    form.reset();
    form.clearErrors();
});

const expense = computed(() => form.method === 'expense');
// More than is owed is allowed: the rest stays as an advance (D6).
const overpays = computed(() => Number(form.amount || 0) > Math.max(0, Number(props.balance)));

function pick(event) {
    form.receipt = event.target.files?.[0] ?? null;
}

function submit() {
    form.transform((d) => {
        const data = { ...d };
        // The scan goes with a direct expense only.
        if (!expense.value || !d.receipt) delete data.receipt;
        if (!expense.value) {
            data.finance_account_id = d.finance_account_id || null;
            data.payment_method = d.payment_method || null;
        }
        return data;
    }).post(route('services.payments.store', props.service.id), { preserveScroll: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <Modal :show="show" max-width="xl" @close="emit('close')">
        <form class="space-y-4 p-4 sm:p-6" @submit.prevent="submit">
            <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('svc.pay_form.title', { name: service.name }) }}</h2>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label class="text-sm text-slate-700 dark:text-slate-300" data-help="svc-pay-amount">{{ t('svc.money.amount') }}
                    <input v-model="form.amount" type="number" step="0.01" min="0" dir="ltr" :class="input" />
                    <InputError :message="form.errors.amount" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('svc.pay_form.date') }}
                    <input v-model="form.payment_date" type="date" :class="input" />
                    <InputError :message="form.errors.payment_date" class="mt-1" />
                </label>
            </div>
            <p v-if="overpays" class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">{{ t('svc.pay_form.advance_hint') }}</p>

            <fieldset class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <legend class="mb-1 text-sm font-medium text-slate-700 dark:text-slate-300">{{ t('svc.pay_form.period') }}</legend>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('svc.from') }}
                    <input v-model="form.period_from" type="date" :class="input" />
                    <InputError :message="form.errors.period_from" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('svc.to') }}
                    <input v-model="form.period_to" type="date" :class="input" />
                    <InputError :message="form.errors.period_to" class="mt-1" />
                </label>
            </fieldset>

            <label class="block text-sm text-slate-700 dark:text-slate-300" data-help="svc-pay-category">{{ t('svc.finance_category') }}
                <select v-model="form.finance_category_id" :class="input">
                    <option value="">—</option>
                    <option v-for="c in options.categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>
                <InputError :message="form.errors.finance_category_id" class="mt-1" />
            </label>

            <fieldset class="space-y-2" data-help="svc-pay-method">
                <legend class="text-sm font-medium text-slate-700 dark:text-slate-300">{{ t('svc.money.method') }}</legend>
                <label class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300"><input v-model="form.method" type="radio" value="expense" /> {{ t('svc.method.expense') }}</label>
                <label v-if="options.canPaymentOrder" class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300"><input v-model="form.method" type="radio" value="payment_order" /> {{ t('svc.method.payment_order') }}</label>
                <InputError :message="form.errors.method" class="mt-1" />
            </fieldset>

            <div v-if="expense" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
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
            <p v-else class="text-xs text-slate-500 dark:text-slate-400">{{ t('svc.pay_form.order_hint') }}</p>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2" data-help="svc-pay-invoice">
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('svc.pay_form.invoice_number') }}
                    <input v-model="form.invoice_number" type="text" maxlength="100" dir="auto" :class="input" />
                    <InputError :message="form.errors.invoice_number" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('svc.pay_form.invoice_date') }}
                    <input v-model="form.invoice_date" type="date" :class="input" />
                    <InputError :message="form.errors.invoice_date" class="mt-1" />
                </label>
                <label v-if="expense" class="text-sm text-slate-700 sm:col-span-2 dark:text-slate-300">{{ t('svc.pay_form.receipt') }}
                    <input :key="opened" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" class="mt-1 block w-full min-w-0 text-sm text-slate-600 file:me-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-1.5 file:text-sm dark:text-slate-300 dark:file:bg-slate-800 dark:file:text-slate-200" @change="pick" />
                    <InputError :message="form.errors.receipt" class="mt-1" />
                </label>
            </div>

            <label class="block text-sm text-slate-700 dark:text-slate-300">{{ t('svc.pay_form.note') }}
                <input v-model="form.note" type="text" maxlength="500" :class="input" />
                <InputError :message="form.errors.note" class="mt-1" />
            </label>

            <div class="flex flex-wrap justify-end gap-2">
                <button type="button" class="rounded-lg px-4 py-2 text-sm text-slate-700 ring-1 ring-slate-300 dark:text-slate-200 dark:ring-slate-700" @click="emit('close')">{{ t('cancel') }}</button>
                <button type="submit" data-help="svc-pay-submit" :disabled="form.processing" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50">{{ t('svc.pay_form.submit') }}</button>
            </div>
        </form>
    </Modal>
</template>
```

`svc.from`, `svc.to` and `svc.finance_category` are P1 keys. `col.cash_register`, `col.payment_method` and `cancel` already exist.

- [ ] **Step 6: The service page**

Edit `resources/js/Pages/Services/Show.vue`. Keep all of P1's and P2's code.

1. Imports: add `import ServicePayModal from './Partials/ServicePayModal.vue';` next to `TripModal`. `ref`, `computed`, `Link`, `IconButton`, `PhoneCardList`, `useFormatMoney` and `useFormatDate` are already imported by P1; add any that is missing.

2. Props: add these three entries to `defineProps({...})`:

```js
    // Finance → view only; absent otherwise (spec 2026-12-25, P3).
    money: { type: Object, default: null },
    canPay: { type: Boolean, default: false },
    payOptions: { type: Object, default: null },
```

3. The filter watch: in `router.get(route('services.show', …), …, { … only: [...] })`, add `'money'` to the `only` list (it is `['trips', 'totals', 'range', 'filters']` in P1; keep whatever P2 added). The period chips and the payments then follow the date filter.

4. Script: add at the end of `<script setup>`:

```js
// Money (Finance → view only: the server sends none of it otherwise).
const paying = ref(false);
const balance = computed(() => Number(props.money?.totals.balance ?? 0));
const totalChips = computed(() => (props.money ? [['owed', props.money.totals.owed], ['paid', props.money.totals.paid]] : []));
const periodChips = computed(() => (props.money ? [
    ['opening', props.money.range.opening],
    ['owed', props.money.range.totals.owed],
    ['paid', props.money.range.totals.paid],
    ['closing', props.money.range.closing],
] : []));
// A trip a counted payment covers, even partly, keeps its row (the server refuses the delete too).
const covered = (trip) => trip.paid_status === 'paid' || trip.paid_status === 'partial';
const payStatusClass = {
    paid: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
    partial: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
    unpaid: 'bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300',
};
const paymentStateClass = {
    counted: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
    pending: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
    void: 'text-slate-500 dark:text-slate-400',
};
// The expense or the order a payment went through, when the user may open it.
const referenceHref = (p) => {
    if (p.transaction_id && can('transactions', 'view')) return route('transactions.show', p.transaction_id);
    if (p.payment_order_id && can('payment_orders', 'view')) return route('payment-orders.show', p.payment_order_id);
    return null;
};
```

5. The money card: right **after** the service info `<section :class="card" class="flex flex-wrap gap-x-8 gap-y-2 text-sm">…</section>` (the one with supplier / default price / tags), add:

```vue
            <section v-if="money" :class="card" data-help="svc-money">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="text-xs text-slate-500 dark:text-slate-400">{{ balance < 0 ? t('svc.money.advance') : t('svc.money.balance') }}</div>
                        <div class="text-2xl font-bold tabular-nums" :class="balance < 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-slate-900 dark:text-slate-100'"><bdi dir="ltr">{{ formatMoney(Math.abs(balance)) }}</bdi></div>
                    </div>
                    <!-- P3 buttons stay in this card, never in the page header (P2 owns the header buttons). -->
                    <div class="flex flex-wrap items-center gap-2">
                        <IconButton v-if="canPay && payOptions" data-help="svc-pay" icon="wallet" variant="primary" :label="t('svc.pay_form.button')" @click="paying = true" />
                    </div>
                </div>
                <div class="mt-3 flex flex-wrap gap-2 text-sm">
                    <span v-for="[key, value] in totalChips" :key="key" class="rounded-lg bg-slate-100 px-3 py-1 text-slate-700 dark:bg-slate-800 dark:text-slate-300">{{ t(`svc.money.${key}`) }}: <b class="tabular-nums"><bdi dir="ltr">{{ formatMoney(value) }}</bdi></b></span>
                </div>
                <p class="mt-3 text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('svc.money.period') }}</p>
                <div class="mt-1 flex flex-wrap gap-2 text-sm">
                    <span v-for="[key, value] in periodChips" :key="key" class="rounded-lg bg-slate-100 px-3 py-1 text-slate-700 dark:bg-slate-800 dark:text-slate-300">{{ t(`svc.money.${key}`) }}: <b class="tabular-nums"><bdi dir="ltr">{{ formatMoney(value) }}</bdi></b></span>
                </div>
            </section>
```

6. The trip list, phone cards (`<PhoneCardList v-else-if="isPhone" :items="trips">`):
- In `#meta`, after the link-state badge span, add:

```vue
                    <span v-if="canSeeMoney && item.paid_status" :class="payStatusClass[item.paid_status]" class="rounded-full px-2 py-0.5 text-xs font-semibold">{{ t(`svc.pay_status.${item.paid_status}`) }}</span>
```

- In `#actions`, change the trash button's `v-if="can('services', 'delete')"` to `v-if="can('services', 'delete') && !covered(item)"`.

7. The trip list, desktop table:
- In `<thead>`, right after the price header `<th v-if="canSeeMoney" class="px-4 py-3 text-end">{{ t('svc.price') }}</th>`, add:

```vue
                            <th v-if="canSeeMoney" class="px-4 py-3 text-start">{{ t('svc.money.paid_status') }}</th>
```

- In the row, right after the price cell `<td v-if="canSeeMoney" class="px-4 py-3 text-end tabular-nums">{{ formatMoney(trip.price) }}</td>`, add:

```vue
                            <td v-if="canSeeMoney" class="whitespace-nowrap px-4 py-3">
                                <span v-if="trip.paid_status" :class="payStatusClass[trip.paid_status]" class="rounded-full px-2 py-0.5 text-xs font-semibold">{{ t(`svc.pay_status.${trip.paid_status}`) }}</span>
                            </td>
```

- Change the row's trash button `v-if="can('services', 'delete')"` to `v-if="can('services', 'delete') && !covered(trip)"`.

8. The payments card: at the end of the page's main `<div class="mx-auto max-w-6xl space-y-4">`, after the trips list (and after anything P2 put there), add:

```vue
            <section v-if="money" :class="card" data-help="svc-payments">
                <h2 class="mb-2 font-bold text-slate-900 dark:text-slate-100">{{ t('svc.money.payments') }}</h2>
                <p v-if="!money.range.payments.length" class="text-sm text-slate-500 dark:text-slate-400">{{ t('svc.money.no_payments') }}</p>
                <PhoneCardList v-else-if="isPhone" bare class="-mx-4" :items="money.range.payments">
                    <template #title="{ item: p }"><span :class="p.state === 'void' ? 'text-slate-400 line-through' : ''">{{ formatDate(p.date) }}</span></template>
                    <template #meta="{ item: p }">
                        <span>
                            {{ t(`svc.method.${p.method}`) }}
                            <template v-if="p.reference">
                                <Link v-if="referenceHref(p)" :href="referenceHref(p)" class="ms-1 text-primary-700 hover:underline dark:text-primary-300"><bdi dir="ltr">{{ p.reference }}</bdi></Link>
                                <span v-else class="ms-1"><bdi dir="ltr">{{ p.reference }}</bdi></span>
                            </template>
                        </span>
                        <span v-if="p.invoice_number">{{ t('svc.money.invoice') }}: <bdi dir="ltr">{{ p.invoice_number }}</bdi></span>
                        <span class="rounded px-2 py-0.5" :class="paymentStateClass[p.state]">{{ t(`svc.payment_state.${p.state}`) }}</span>
                    </template>
                    <template #aside="{ item: p }"><span :class="p.state === 'void' ? 'text-slate-400 line-through' : ''">{{ formatMoney(p.amount) }}</span></template>
                </PhoneCardList>
                <div v-else class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                        <thead>
                            <tr class="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
                                <th class="py-2 text-start">{{ t('svc.trip_date') }}</th>
                                <th class="text-end">{{ t('svc.money.amount') }}</th>
                                <th class="ps-3 text-start">{{ t('svc.money.method') }}</th>
                                <th class="ps-3 text-start">{{ t('svc.money.invoice') }}</th>
                                <th class="ps-3 text-start">{{ t('svc.money.status') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="p in money.range.payments" :key="p.id" :class="p.state === 'void' ? 'text-slate-400 line-through' : ''">
                                <td class="whitespace-nowrap py-2">{{ formatDate(p.date) }}</td>
                                <td class="text-end tabular-nums">{{ formatMoney(p.amount) }}</td>
                                <td class="ps-3">
                                    {{ t(`svc.method.${p.method}`) }}
                                    <template v-if="p.reference">
                                        <Link v-if="referenceHref(p)" :href="referenceHref(p)" class="ms-1 text-primary-700 hover:underline dark:text-primary-300"><bdi dir="ltr">{{ p.reference }}</bdi></Link>
                                        <span v-else class="ms-1 text-slate-500 dark:text-slate-400"><bdi dir="ltr">{{ p.reference }}</bdi></span>
                                    </template>
                                </td>
                                <td class="ps-3"><bdi v-if="p.invoice_number" dir="ltr">{{ p.invoice_number }}</bdi><span v-else>—</span></td>
                                <td class="ps-3"><span class="rounded px-2 py-0.5 text-xs" :class="paymentStateClass[p.state]">{{ t(`svc.payment_state.${p.state}`) }}</span></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
```

9. The dialog: right after `<TripModal … />` at the bottom of the template, add:

```vue
        <ServicePayModal v-if="money && payOptions" :show="paying" :service="service" :balance="money.totals.balance" :range="range" :options="payOptions" @close="paying = false" />
```

- [ ] **Step 7: Build and run**

Run: `npm run i18n:check && npm run test:js && npm run build`
Expected: all succeed, with no Vue compile warning for `Show.vue` or `ServicePayModal.vue`.

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services`
Expected: PASS.

- [ ] **Step 8: Commit**

```bash
git add app/Http/Controllers/ServiceController.php resources/js/Pages/Services/Show.vue resources/js/Pages/Services/Partials/ServicePayModal.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Services/ServicePageMoneyTest.php
git commit -m "feat(services): money card, trip payment status, payments and the Pay dialog on the service page

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 5: Statement PDF, amount owed on the list, season cost block

**Files:**
- Create: `app/Http/Controllers/ServicePrintController.php`
- Create: `resources/views/pdf/service-statement.blade.php`
- Create: `app/Services/Services/ServiceSeasonCost.php`
- Modify: `routes/web.php` (statement route before `Route::resource('services', …)`)
- Modify: `app/Http/Controllers/ServiceController.php` (`index()`)
- Modify: `resources/js/Pages/Services/Index.vue`
- Create: `resources/js/Pages/Services/Partials/SeasonCost.vue`
- Modify: `resources/js/Pages/Services/Show.vue` (statement button in the money card)
- Modify: `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/Services/ServiceStatementTest.php`, `tests/Feature/Services/ServiceListMoneyTest.php`

**Interfaces:**
- Consumes: `ServiceLedger` (Task 1); `ServiceLinks::describe(Collection $trips): array<int, {label, state}>` (P1); `PdfService::stream(string $html, string $filename, ?bool $rtl)`; `ClubHeader::data()` (with `currency`); `BoardSignatories::names()` (`treasurer`, `president`); `PdfText::ltrIfLatin()`, `PdfText::dateRange()`; `FiscalPeriod::currentKey()`, `::start()`, `::end()`, `::label()`; the `services.statement` override (Task 2).
- Produces:
  - Route `services.statement` (GET `/services/{service}/statement?from=&to=`).
  - `App\Services\Services\ServiceSeasonCost::build(int $season): array` → `{label, from, to, trips, total, by_branch: [{id, name, trips, total}], by_category: [...]}`.
  - `Services/Index` props: `services.*.owed` and `season`, Finance → view only (`season` is `null` otherwise).
  - `data-help` hooks `svc-statement`, `svc-season`.

- [ ] **Step 1: Write the failing tests**

`tests/Feature/Services/ServiceStatementTest.php`:

```php
<?php

namespace Tests\Feature\Services;

use App\Models\Service;
use App\Models\User;
use App\Services\Pdf\PdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ServiceMoneyFixtures;
use Tests\TestCase;

class ServiceStatementTest extends TestCase
{
    use RefreshDatabase, ServiceMoneyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Trips 1 500 (Nov), 1 500 and 1 800 (Dec); paid 1 000 in November and 2 000 in December. */
    private function seedMoney(): Service
    {
        $service = $this->service();
        $this->trip($service, '2026-11-10');
        $this->trip($service, '2026-12-02');
        $this->trip($service, '2026-12-09', '1800');
        $this->expensePayment($service, '2026-11-20', '1000');
        $this->expensePayment($service, '2026-12-15', '2000');

        return $service;
    }

    /** Runs the request with PdfService mocked; returns the html, file name and direction it was given. */
    private function capture(User $user, string $url): \ArrayObject
    {
        $seen = new \ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('stream')->once()->andReturnUsing(function (string $html, string $filename, ?bool $rtl = null) use ($seen) {
                $seen['html'] = $html;
                $seen['file'] = $filename;
                $seen['rtl'] = $rtl;

                return response('pdf');
            });
        });
        $this->actingAs($user)->get($url)->assertOk();

        return $seen;
    }

    #[Test]
    public function the_statement_prints_the_periods_trips_payments_and_balances(): void
    {
        $service = $this->seedMoney();
        $seen = $this->capture(User::factory()->admin()->create(['preferred_lng' => 'en']),
            route('services.statement', [$service, 'from' => '2026-12-01', 'to' => '2026-12-31']));

        $html = $seen['html'];
        $this->assertStringContainsString('Bus natation', $html);
        $this->assertStringContainsString('Transport Amine', $html);
        $this->assertStringContainsString('2026-12-02', $html);
        $this->assertStringContainsString('2026-12-09', $html);
        $this->assertStringContainsString('2026-12-15', $html);
        $this->assertStringNotContainsString('2026-11-10', $html);
        $this->assertStringNotContainsString('2026-11-20', $html);
        $this->assertStringContainsString('500,00', $html);    // opening: 1 500 − 1 000
        $this->assertStringContainsString('3 300,00', $html);  // trips in December
        $this->assertStringContainsString('2 000,00', $html);  // paid in December
        $this->assertStringContainsString('1 800,00', $html);  // closing: 4 800 − 3 000
        $this->assertStringContainsString('Unpaid', $html);    // the 12-09 trip
        $this->assertStringContainsString('dir="ltr"', $html);
        $this->assertFalse($seen['rtl']);
        $this->assertSame("service-statement-{$service->id}-2026-12-01-2026-12-31.pdf", $seen['file']);
    }

    #[Test]
    public function the_arabic_statement_is_right_to_left(): void
    {
        $service = $this->seedMoney();
        $seen = $this->capture(User::factory()->admin()->create(['preferred_lng' => 'ar']),
            route('services.statement', [$service, 'from' => '2026-12-01', 'to' => '2026-12-31']));

        $this->assertStringContainsString('<body dir="rtl">', $seen['html']);
        $this->assertTrue($seen['rtl']);
    }

    #[Test]
    public function a_reversed_range_is_put_back_in_order(): void
    {
        $service = $this->seedMoney();
        $seen = $this->capture(User::factory()->admin()->create(['preferred_lng' => 'en']),
            route('services.statement', [$service, 'from' => '2026-12-31', 'to' => '2026-12-01']));

        $this->assertSame("service-statement-{$service->id}-2026-12-01-2026-12-31.pdf", $seen['file']);
    }

    #[Test]
    public function the_statement_needs_finance_view_and_services_view(): void
    {
        $service = $this->seedMoney();
        $url = route('services.statement', [$service, 'from' => '2026-12-01', 'to' => '2026-12-31']);

        $this->actingAs($this->userWith(['services' => ['view', 'add', 'edit', 'delete']]))->get($url)->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view']]))->get($url)->assertForbidden();
    }
}
```

The `preferred_lng` attribute is what `CoachPrintTest` uses to pick the PDF language. If the user column is named differently, follow `CoachPrintTest`.

`tests/Feature/Services/ServiceListMoneyTest.php`:

```php
<?php

namespace Tests\Feature\Services;

use App\Models\Branch;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ServiceMoneyFixtures;
use Tests\TestCase;

class ServiceListMoneyTest extends TestCase
{
    use RefreshDatabase, ServiceMoneyFixtures;

    private Branch $swim;

    private Branch $football;

    private Category $u12;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // Season 2026/2027 is the current one.
        Carbon::setTestNow('2026-12-26 10:00:00');

        $this->swim = Branch::firstOrCreate(['name' => 'Swimming']);
        $this->football = Branch::firstOrCreate(['name' => 'Football']);
        $this->u12 = Category::create(['name' => 'U12']);

        // «Bus natation»: 2 × 1 500 for Swimming U12, 1 000 paid.
        $bus = $this->service();
        foreach (['2026-12-01', '2026-12-03'] as $date) {
            $bus->trips()->create(['date' => $date, 'price' => 1500, 'branch_id' => $this->swim->id, 'category_id' => $this->u12->id]);
        }
        $this->expensePayment($bus, '2026-12-10', '1000');
        // «Bus foot»: 2 500 this season for Football (no category), 999 last season.
        $foot = $this->service(['name' => 'Bus foot']);
        $foot->trips()->create(['date' => '2026-12-05', 'price' => 2500, 'branch_id' => $this->football->id]);
        $foot->trips()->create(['date' => '2026-05-10', 'price' => 999, 'branch_id' => $this->football->id]);
        // «Bus tennis»: no trip yet, an advance of 200.
        $this->expensePayment($this->service(['name' => 'Bus tennis']), '2026-12-11', '200');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function a_finance_user_sees_what_each_service_is_owed_and_the_season_cost(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get(route('services.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Services/Index')
                ->where('services.0.name', 'Bus foot')
                ->where('services.0.owed', '3499.00')
                ->where('services.1.name', 'Bus natation')
                ->where('services.1.owed', '2000.00')
                ->where('services.2.name', 'Bus tennis')
                ->where('services.2.owed', '-200.00')
                ->where('services.2.in_use', true)
                ->where('season.trips', 3)
                ->where('season.total', '5500.00')
                ->where('season.by_branch.0.id', $this->swim->id)
                ->where('season.by_branch.0.total', '3000.00')
                ->where('season.by_branch.0.trips', 2)
                ->where('season.by_branch.1.id', $this->football->id)
                ->where('season.by_branch.1.total', '2500.00')
                ->where('season.by_category.0.id', $this->u12->id)
                ->where('season.by_category.0.total', '3000.00')
                ->where('season.by_category.1.id', null)
                ->where('season.by_category.1.name', null)
                ->where('season.by_category.1.total', '2500.00'));
    }

    #[Test]
    public function without_finance_the_list_carries_no_owed_amount_and_no_season_cost(): void
    {
        $this->actingAs($this->userWith(['services' => ['view']]))->get(route('services.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('services.0.owed')
                ->missing('services.0.season_total')
                ->where('services.2.in_use', true)
                ->where('season', null));
    }
}
```

If `Branch::firstOrCreate` or `Category::create` needs more columns, copy what `CompetitionFixtures::sportBranch()` and `AttendanceFixtures::category()` do.

- [ ] **Step 2: Run them to verify they fail**

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services/ServiceStatementTest.php tests/Feature/Services/ServiceListMoneyTest.php`
Expected: FAIL / errors with `Route [services.statement] not defined` and `Property [services.0.owed] does not exist`.

- [ ] **Step 3: The season cost**

`app/Services/Services/ServiceSeasonCost.php`:

```php
<?php

namespace App\Services\Services;

use App\Models\Branch;
use App\Models\Category;
use App\Models\ServiceTrip;
use App\Support\FiscalPeriod;
use App\Support\LedgerCover;

/**
 * What the season's trips cost, by branch and by category (spec 2026-12-25,
 * D12): the sum of trip prices dated in the season, paid or not, from the
 * trips' own tags. Money: callers check Finance → view.
 */
final class ServiceSeasonCost
{
    /** @return array{label: string, from: string, to: string, trips: int, total: string, by_branch: list<array{id: ?int, name: ?string, trips: int, total: string}>, by_category: list<array{id: ?int, name: ?string, trips: int, total: string}>} */
    public static function build(int $season): array
    {
        $from = FiscalPeriod::start($season)->toDateString();
        $to = FiscalPeriod::end($season)->toDateString();
        $branches = Branch::query()->get()->keyBy('id');
        $categories = Category::query()->get()->keyBy('id');
        $byBranch = self::grouped('branch_id', $from, $to, fn (int $id) => $branches->get($id)?->localized_name);
        $byCategory = self::grouped('category_id', $from, $to, fn (int $id) => $categories->get($id)?->localized_name);

        return [
            'label' => FiscalPeriod::label($season),
            'from' => $from,
            'to' => $to,
            'trips' => array_sum(array_column($byBranch, 'trips')),
            'total' => LedgerCover::money(array_sum(array_map(fn (array $row) => LedgerCover::cents($row['total']), $byBranch))),
            'by_branch' => $byBranch,
            'by_category' => $byCategory,
        ];
    }

    /**
     * @param  callable(int): ?string  $name
     * @return list<array{id: ?int, name: ?string, trips: int, total: string}>
     */
    private static function grouped(string $column, string $from, string $to, callable $name): array
    {
        $rows = ServiceTrip::query()->toBase()
            ->whereBetween('date', [$from, $to])
            ->groupBy($column)
            ->selectRaw("{$column} as tag, count(*) as trips, sum(price) as total")
            ->get()
            ->map(fn (object $row) => [
                'id' => $row->tag === null ? null : (int) $row->tag,
                'name' => $row->tag === null ? null : $name((int) $row->tag),
                'trips' => (int) $row->trips,
                'total' => LedgerCover::money(LedgerCover::cents($row->total)),
            ])->all();
        // Dearest first; the untagged row last.
        usort($rows, fn (array $a, array $b) => [$a['id'] === null, -LedgerCover::cents($a['total'])]
            <=> [$b['id'] === null, -LedgerCover::cents($b['total'])]);

        return $rows;
    }
}
```

`$column` is always one of the two literals passed in `build()`, never user input.

- [ ] **Step 4: The list props**

In `app/Http/Controllers/ServiceController.php`:
1. Add imports: `use App\Models\ServicePayment;` and `use App\Services\Services\ServiceSeasonCost;` (`ServiceLedger` was added in Task 4).
2. Change `public function index(Request $request): Response` to `public function index(Request $request, ServiceLedger $ledgers): Response`.
3. Replace:

```php
        $inUse = ServiceTrip::query()->distinct()->pluck('service_id')->map(fn ($id) => (int) $id)->flip();
```

with:

```php
        // Trips or payments point at it: no delete button (Service::isInUse).
        $inUse = ServiceTrip::query()->distinct()->pluck('service_id')
            ->merge(ServicePayment::query()->distinct()->pluck('service_id'))
            ->map(fn ($id) => (int) $id)->flip();
        $services = Service::query()->with('supplier:id,name')->orderBy('name')->get();
        // Owed = all trips − counted payments, whatever the season (Finance → view only).
        $owed = $money ? $ledgers->balances($services->pluck('id')) : [];
```

4. In the render array, replace the start of the `'services'` entry:

```php
            'services' => Service::query()->with('supplier:id,name')->orderBy('name')->get()
                ->map(fn (Service $service) => [
```

with:

```php
            'services' => $services
                ->map(fn (Service $service) => [
```

5. In the same map, replace:

```php
                    ...($money ? ['season_total' => self::amount($stats[$service->id]->total ?? 0)] : []),
```

with:

```php
                    ...($money ? [
                        'season_total' => self::amount($stats[$service->id]->total ?? 0),
                        'owed' => $owed[$service->id] ?? '0.00',
                    ] : []),
```

6. In the `index()` render array only, right before `'canSeeMoney' => $money,`, add:

```php
            // The season's cost by branch and by category (D12): Finance → view only.
            'season' => $money ? ServiceSeasonCost::build($season) : null,
```

- [ ] **Step 5: The statement**

`app/Http/Controllers/ServicePrintController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Models\ServiceTrip;
use App\Services\Pdf\BoardSignatories;
use App\Services\Pdf\ClubHeader;
use App\Services\Pdf\PdfService;
use App\Services\Services\ServiceLedger;
use App\Services\Services\ServiceLinks;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A service's statement for a free range (finance → view by override; services → view). */
class ServicePrintController extends Controller
{
    public function __construct(private readonly PdfService $pdf) {}

    public function statement(Request $request, Service $service, ServiceLedger $ledgers, ServiceLinks $links): Response
    {
        abort_unless($request->user()->hasPermission('services', 'view'), 403);
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
        ]);
        [$from, $to] = $data['to'] < $data['from'] ? [$data['to'], $data['from']] : [$data['from'], $data['to']];

        $service->loadMissing('supplier');
        $statement = ServiceLedger::statement($ledgers->build($service), $from, $to);
        $trips = ServiceTrip::query()->whereIn('id', array_column($statement['trips'], 'id'))
            ->with(['branch', 'category', 'group'])->get();
        $described = $links->describe($trips);
        $byId = $trips->keyBy('id');
        $locale = app()->getLocale();

        $html = view('pdf.service-statement', [
            'club' => ClubHeader::data(),
            'rtl' => $locale === 'ar',
            'service' => $service,
            'from' => $from,
            'to' => $to,
            'statement' => $statement,
            'rows' => array_map(function (array $row) use ($byId, $described) {
                $trip = $byId->get($row['id']);

                return $row + [
                    'label' => implode(' · ', array_filter([$described[$row['id']]['label'] ?? null, $trip?->note])),
                    'tags' => implode(' · ', array_filter([$trip?->branch?->localized_name, $trip?->category?->localized_name, $trip?->group?->name])),
                ];
            }, $statement['trips']),
            'signatories' => BoardSignatories::names(),
        ])->render();

        return $this->pdf->stream($html, "service-statement-{$service->id}-{$from}-{$to}.pdf", $locale === 'ar');
    }
}
```

`resources/views/pdf/service-statement.blade.php`:

```blade
@php
    $L = fn (string $key) => \App\Support\UiLang::get($key);
    $money = fn ($value) => number_format((float) $value, 2, ',', ' ').' '.$club['currency'];
    $start = $rtl ? 'right' : 'left';
    $closing = (float) $statement['closing'];
    $footer = strtr($L('att.sheet.page'), ['{page}' => '{PAGENO}', '{pages}' => '{nbpg}']);
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-size: 10px; color: #1e293b; }
        .title { font-size: 17px; font-weight: bold; color: #02a85c; margin-top: 4px; }
        .sub { font-size: 11px; color: #334155; margin-bottom: 8px; }
        .h { font-size: 11px; font-weight: bold; margin: 10px 0 3px; color: #334155; }
        table.t { width: 100%; border-collapse: collapse; }
        table.t th { background: #f1f5f9; color: #334155; font-size: 9px; padding: 3px 4px; border: 1px solid #94a3b8; text-align: {{ $start }}; }
        table.t td { padding: 3px 4px; border: 1px solid #cbd5e1; vertical-align: top; }
        td.num, th.num { text-align: {{ $rtl ? 'left' : 'right' }}; white-space: nowrap; }
        td.lbl { background: #f8fafc; font-weight: bold; color: #475569; }
        .void { text-decoration: line-through; color: #94a3b8; }
        .closing td { font-size: 12px; font-weight: bold; }
        .muted { color: #64748b; }
    </style>
</head>
<body dir="{{ $rtl ? 'rtl' : 'ltr' }}">
    <htmlpagefooter name="stmt"><div style="font-size:7px; color:#94a3b8; text-align:center;">{{ \App\Support\PdfText::dateRange($from, $to) }} — {{ $footer }}</div></htmlpagefooter>
    <sethtmlpagefooter name="stmt" value="on" />

    @include('pdf.partials.header')
    <div class="title">{{ $L('svc.statement.title') }}</div>
    <div class="sub">
        <b>{{ \App\Support\PdfText::ltrIfLatin($service->name) }}</b>
        &middot; {{ $L('svc.supplier') }}: {{ \App\Support\PdfText::ltrIfLatin($service->supplier?->name) }}
        &middot; {{ $L('svc.statement.period') }}: {{ \App\Support\PdfText::dateRange($from, $to) }}
    </div>

    <table class="t">
        <tr><td class="lbl">{{ $L('svc.money.opening') }}</td><td class="num"><bdo dir="ltr">{{ $money($statement['opening']) }}</bdo></td></tr>
    </table>

    <div class="h">{{ $L('svc.trips') }}</div>
    <table class="t">
        <thead>
            <tr>
                <th style="width:16%;">{{ $L('date') }}</th>
                <th>{{ $L('svc.statement.details') }}</th>
                <th style="width:22%;">{{ $L('svc.default_tags') }}</th>
                <th class="num" style="width:16%;">{{ $L('svc.price') }}</th>
                <th style="width:14%;">{{ $L('svc.money.paid_status') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td><bdo dir="ltr">{{ $row['date'] }}</bdo></td>
                    <td>@if ($row['label'] !== ''){{ \App\Support\PdfText::ltrIfLatin($row['label']) }}@else — @endif</td>
                    <td>@if ($row['tags'] !== ''){{ \App\Support\PdfText::ltrIfLatin($row['tags']) }}@else — @endif</td>
                    <td class="num"><bdo dir="ltr">{{ $money($row['amount']) }}</bdo></td>
                    <td>{{ $row['status'] ? $L('svc.pay_status.'.$row['status']) : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">—</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($statement['payments'] !== [])
        <div class="h">{{ $L('svc.money.payments') }}</div>
        <table class="t">
            <thead>
                <tr>
                    <th style="width:16%;">{{ $L('date') }}</th>
                    <th>{{ $L('svc.money.method') }}</th>
                    <th>{{ $L('svc.money.invoice') }}</th>
                    <th class="num" style="width:16%;">{{ $L('svc.money.amount') }}</th>
                    <th style="width:18%;">{{ $L('svc.money.status') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($statement['payments'] as $p)
                    <tr @if ($p['state'] === 'void') class="void" @endif>
                        <td><bdo dir="ltr">{{ $p['date'] }}</bdo></td>
                        <td>{{ $L('svc.method.'.$p['method']) }}@if ($p['reference']) · <bdo dir="ltr">{{ $p['reference'] }}</bdo>@endif</td>
                        <td>@if ($p['invoice_number'])<bdo dir="ltr">{{ $p['invoice_number'] }}</bdo>@else — @endif</td>
                        <td class="num"><bdo dir="ltr">{{ $money($p['amount']) }}</bdo></td>
                        <td>{{ $L('svc.payment_state.'.$p['state']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="h">&nbsp;</div>
    <table class="t">
        <tr><td class="lbl" style="width:60%;">{{ $L('svc.money.owed') }}</td><td class="num"><bdo dir="ltr">{{ $money($statement['totals']['owed']) }}</bdo></td></tr>
        <tr><td class="lbl">{{ $L('svc.money.paid') }}</td><td class="num"><bdo dir="ltr">{{ $money($statement['totals']['paid']) }}</bdo></td></tr>
        <tr class="closing">
            <td class="lbl">{{ $closing < 0 ? $L('svc.money.advance') : $L('svc.money.closing') }}</td>
            <td class="num"><bdo dir="ltr">{{ $money(abs($closing)) }}</bdo></td>
        </tr>
    </table>

    {{-- Treasurer and president: the name row is always printed (nbsp when empty) so the lines align. --}}
    <table style="width:100%; margin-top:36px; text-align:center; font-size:11px;">
        <tr>
            @foreach ([[$L('po.pdf.treasurer'), $signatories['treasurer'] ?? ''], [$L('po.pdf.president'), $signatories['president'] ?? '']] as [$label, $name])
                <td style="width:50%; vertical-align:top;">
                    <div style="font-weight:bold;">{{ $label }}</div>
                    <div style="margin-top:4px;">@if (trim((string) $name) !== ''){{ \App\Support\PdfText::ltrIfLatin($name) }}@else&nbsp;@endif</div>
                    @include('pdf.partials.sign-line')
                </td>
            @endforeach
        </tr>
    </table>
</body>
</html>
```

Check that `pdf.partials.header` and `pdf.partials.sign-line` need no variable other than `$club` / `$rtl` (`resources/views/pdf/coach-statement.blade.php` includes them the same way). `PdfService::stream()` already applies `SetDirectionality` from its `$rtl` argument (mPDF RTL lesson: `$rtl` must follow the locale).

In `routes/web.php`, add `use App\Http\Controllers\ServicePrintController;` to the sorted imports. Right before `Route::resource('services', ServiceController::class)->only([...]);` (next to the payments route), add:

```php
        Route::get('/services/{service}/statement', [ServicePrintController::class, 'statement'])->name('services.statement');
```

- [ ] **Step 6: i18n keys**

After the Task 4 `svc.*` keys, same position in the three files:

| key | ar | fr | en |
|---|---|---|---|
| `svc.statement.print` | طباعة الكشف | Imprimer le relevé | Print statement |
| `svc.statement.title` | كشف حساب الخدمة | Relevé du service | Service statement |
| `svc.statement.period` | الفترة | Période | Period |
| `svc.statement.details` | التفاصيل | Détails | Details |
| `svc.owed` | المستحق | Dû | Owed |
| `svc.season.title` | تكلفة الخدمات في موسم {season} | Coût des services, saison {season} | Services cost, season {season} |
| `svc.season.by_branch` | حسب الفرع | Par branche | By branch |
| `svc.season.by_category` | حسب الفئة | Par catégorie | By category |
| `svc.season.untagged` | بدون وسم | Sans étiquette | Untagged |
| `svc.season.total` | المجموع | Total | Total |
| `svc.season.empty` | لا توجد رحلات في هذا الموسم. | Aucun trajet cette saison. | No trips this season. |

`svc.statement` and `svc.season` are prefixes only. `svc.owed` is a message with no children.

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services tests/Unit/PdfTranslationsTest.php`
Expected: PASS.

- [ ] **Step 7: The list page and the statement button**

`resources/js/Pages/Services/Partials/SeasonCost.vue`:

```vue
<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFormatMoney } from '@/Composables/useFormatMoney';

// The season's cost by branch and by category (spec 2026-12-25, D12). Finance → view only: the page sends `season` only then.
const props = defineProps({ season: { type: Object, required: true } });
const { t } = useI18n();
const { formatMoney } = useFormatMoney();
const blocks = computed(() => [['by_branch', props.season.by_branch], ['by_category', props.season.by_category]]);
</script>

<template>
    <section data-help="svc-season" class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="font-bold text-slate-900 dark:text-slate-100">{{ t('svc.season.title', { season: season.label }) }}</h2>
            <span class="text-sm text-slate-600 dark:text-slate-300">
                {{ t('svc.trip_count') }}: <b class="tabular-nums">{{ season.trips }}</b>
                · {{ t('svc.season.total') }}: <b class="tabular-nums"><bdi dir="ltr">{{ formatMoney(season.total) }}</bdi></b>
            </span>
        </div>
        <p v-if="!season.trips" class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ t('svc.season.empty') }}</p>
        <div v-else class="mt-3 grid grid-cols-1 gap-4 md:grid-cols-2">
            <div v-for="[key, rows] in blocks" :key="key" class="min-w-0">
                <h3 class="mb-1 text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t(`svc.season.${key}`) }}</h3>
                <ul class="divide-y divide-slate-100 text-sm dark:divide-slate-800">
                    <li v-for="row in rows" :key="row.id ?? 'none'" class="flex items-center justify-between gap-3 py-1.5">
                        <span class="min-w-0 truncate" :class="row.id === null ? 'text-slate-500 dark:text-slate-400' : 'text-slate-800 dark:text-slate-200'">{{ row.name ?? t('svc.season.untagged') }}</span>
                        <span class="shrink-0 tabular-nums text-slate-700 dark:text-slate-200">
                            <span class="text-xs text-slate-500 dark:text-slate-400">{{ row.trips }} ·</span>
                            <bdi dir="ltr">{{ formatMoney(row.total) }}</bdi>
                        </span>
                    </li>
                </ul>
            </div>
        </div>
    </section>
</template>
```

`svc.trip_count` is a P1 key. Check `useFormatMoney`'s import path against `Pages/Coaches/Show.vue`.

In `resources/js/Pages/Services/Index.vue`:
1. Add `import SeasonCost from './Partials/SeasonCost.vue';` next to the `TagFields` import.
2. In `defineProps({...})`, add `season: { type: Object, default: null },`.
3. Right after the filter row `<div class="flex flex-wrap items-center gap-3">…</div>` (search, supplier select, show-inactive) and before the empty-state `<p v-if="!shown.length" …>`, add:

```vue
            <SeasonCost v-if="canSeeMoney && season" :season="season" />
```

4. Phone cards: in `#meta`, after the inactive span, add:

```vue
                    <span v-if="canSeeMoney">{{ t('svc.owed') }}: <bdi dir="ltr" class="tabular-nums">{{ formatMoney(item.owed) }}</bdi></span>
```

5. Desktop table: right after the header `<th v-if="canSeeMoney" class="px-4 py-3 text-end">{{ t('svc.season_total') }}</th>`, add:

```vue
                            <th v-if="canSeeMoney" class="px-4 py-3 text-end">{{ t('svc.owed') }}</th>
```

and right after the cell `<td v-if="canSeeMoney" class="px-4 py-3 text-end tabular-nums">{{ formatMoney(s.season_total) }}</td>`, add:

```vue
                            <td v-if="canSeeMoney" class="px-4 py-3 text-end font-semibold tabular-nums" :class="Number(s.owed) < 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-slate-900 dark:text-slate-100'" :title="Number(s.owed) < 0 ? t('svc.money.advance') : null"><bdi dir="ltr">{{ formatMoney(s.owed) }}</bdi></td>
```

In `resources/js/Pages/Services/Show.vue`, inside the money card's button group (the `<div class="flex flex-wrap items-center gap-2">` holding the Pay `IconButton` from Task 4), after the Pay button, add:

```vue
                        <IconButton data-help="svc-statement" :href="route('services.statement', { service: service.id, from: filters.from, to: filters.to })" external target="_blank" icon="print" :label="t('svc.statement.print')" />
```

`filters` is P1's reactive filter object holding `from` and `to`.

- [ ] **Step 8: Build and run**

Run: `npm run i18n:check && npm run test:js && npm run build`
Expected: all succeed.

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services tests/Feature/FlashTranslationTest.php tests/Unit/PdfTranslationsTest.php`
Expected: PASS.

- [ ] **Step 9: Commit**

```bash
git add app/Http/Controllers/ServicePrintController.php resources/views/pdf/service-statement.blade.php app/Services/Services/ServiceSeasonCost.php routes/web.php app/Http/Controllers/ServiceController.php resources/js/Pages/Services/Index.vue resources/js/Pages/Services/Partials/SeasonCost.vue resources/js/Pages/Services/Show.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Services/ServiceStatementTest.php tests/Feature/Services/ServiceListMoneyTest.php
git commit -m "feat(services): statement PDF, amount owed per service and the season cost by branch and category

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 6: Help Center (services, trips, bulk entry, paying) in ar, fr and en

**Files:**
- Create: `database/seeders/HelpDemoServicesSeeder.php`
- Modify: `database/seeders/HelpDemoSeeder.php` (call the new seeder)
- Modify: `resources/js/Pages/Services/Partials/TripModal.vue` (one `data-help` on the form)
- Create: `resources/help/{ar,fr,en}/services/add-service.md`, `record-trips.md`, `pay-service.md`
- Modify: `resources/help/topics.php`, `resources/help/shots.js`, `resources/js/i18n/{ar,fr,en}.json` (`help.topic.services`)
- Create (generated): `public/help-shots/{ar,fr,en}/svc-index*`, `svc-trip-modal*`, `svc-money*`, `svc-pay-modal*`
- Test: `tests/Feature/Help/HelpDemoServicesSeederTest.php`

**Interfaces:**
- Consumes: every earlier task; P1's `data-help="svc-add"` (Index) and `data-help="svc-add-trip"` (Show); P2's "Add several trips" button label (read it from P2's i18n keys).
- Produces: help topic `services` with articles `services/add-service`, `services/record-trips`, `services/pay-service`; shots `svc-index`, `svc-trip-modal`, `svc-money`, `svc-pay-modal`; `Database\Seeders\HelpDemoServicesSeeder` consts `SUPPLIER`, `SERVICE`, `PRICE`, `ORDER_AMOUNT`.

- [ ] **Step 1: Write the failing seeder test**

`tests/Feature/Help/HelpDemoServicesSeederTest.php`:

```php
<?php

namespace Tests\Feature\Help;

use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\Transaction;
use App\Services\Services\ServiceLedger;
use Database\Seeders\HelpDemoSeeder;
use Database\Seeders\HelpDemoServicesSeeder as Demo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HelpDemoServicesSeederTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_demo_service_matches_the_articles_and_leaves_the_finance_facts_alone(): void
    {
        $this->travelTo('2026-12-20 10:00:00');
        $this->seed(HelpDemoSeeder::class);

        $service = Service::where('name', Demo::SERVICE)->sole();
        $this->assertSame(Demo::SUPPLIER, $service->supplier->name);
        $this->assertSame(8, $service->trips()->count());

        $ledger = app(ServiceLedger::class)->build($service);
        $this->assertSame('12000.00', $ledger['totals']['balance']);
        $this->assertSame([ServicePayment::PENDING], array_column($ledger['payments'], 'state'));
        $this->assertSame((string) Demo::ORDER_AMOUNT.'.00', $ledger['payments'][0]['amount']);
        // A draft order writes no transaction: the caisse balances and season totals the finance articles quote stay as they are.
        $this->assertSame(0, Transaction::where('supplier_id', $service->supplier_id)->count());
    }
}
```

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Help/HelpDemoServicesSeederTest.php`
Expected: FAIL / errors with `Class "Database\Seeders\HelpDemoServicesSeeder" not found`.

- [ ] **Step 2: The demo seeder**

`database/seeders/HelpDemoServicesSeeder.php`:

```php
<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Services\ServicePayments;
use App\Support\Season;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Services help articles (spec 2026-12-25): «حافلة السباحة» of «نقل أمين»,
 * eight trips at 1 500 and one payment order of 6 000 left as a draft. A draft
 * writes no transaction, so the finance demo facts (caisse balances, season
 * totals) the finance articles quote stay as they are. Service id 1 (shots.js).
 */
class HelpDemoServicesSeeder extends Seeder
{
    public const SUPPLIER = 'نقل أمين';

    public const SERVICE = 'حافلة السباحة';

    public const PRICE = 1500;

    public const ORDER_AMOUNT = 6000;

    /** Days before the seed day: about two trips a week over the last four weeks. */
    private const TRIPS = [26, 23, 19, 16, 12, 9, 5, 2];

    public function run(): void
    {
        HelpDemoSeeder::assertThrowawayDatabase();

        $demo = User::where('username', HelpDemoSeeder::USERNAME)->firstOrFail();
        $swim = Branch::where('name', 'Swimming')->firstOrFail();
        $today = CarbonImmutable::today();
        $seasonStart = Season::current()->start();

        $supplier = Supplier::create([
            'name' => self::SUPPLIER, 'activity' => 'نقل المسافرين', 'phone' => '0550 12 34 56', 'is_active' => true,
        ]);
        $transport = FinanceCategory::create([
            'type' => 'expense', 'name' => 'Transport', 'name_ar' => 'مصاريف النقل', 'name_fr' => 'Transport',
            'name_en' => 'Transport', 'code' => 'TRP', 'is_active' => true,
        ]);
        $service = Service::create([
            'supplier_id' => $supplier->id,
            'name' => self::SERVICE,
            'default_price' => self::PRICE,
            'finance_category_id' => $transport->id,
            'branch_id' => $swim->id,
        ]);

        $dates = [];
        foreach (self::TRIPS as $days) {
            $date = $today->subDays($days)->max($seasonStart)->toDateString();
            $dates[] = $date;
            $service->trips()->create([
                'date' => $date, 'price' => self::PRICE, 'branch_id' => $swim->id,
                'note' => 'ذهاب وإياب', 'created_by' => $demo->id,
            ]);
        }

        app(ServicePayments::class)->pay($service, [
            'payment_date' => $today->toDateString(),
            'amount' => self::ORDER_AMOUNT,
            'period_from' => $dates[0],
            'period_to' => $dates[3],
            'method' => ServicePayment::PAYMENT_ORDER,
            'finance_category_id' => $transport->id,
            'finance_account_id' => FinanceAccount::whereNull('branch_id')->where('type', 'cash')
                ->where('is_opening_fund', false)->orderBy('id')->value('id'),
            'payment_method' => 'cash',
            'note' => null,
        ], null, $demo);
    }
}
```

The service's category tag stays empty on purpose, so the season block's "by category" shows the "Untagged" row.

In `database/seeders/HelpDemoSeeder.php`, right after `$this->call(HelpDemoSocialSeeder::class);`, add:

```php
        $this->call(HelpDemoServicesSeeder::class);
```

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Help`
Expected: PASS. The new test passes, and every other `HelpDemo*SeederTest` stays green: no caisse balance, season total or activity count of theirs moved. If one of them pins a count the draft order changes (for example a count of payment orders or of the demo user's activity entries), report it rather than editing that test.

- [ ] **Step 3: The form hook for the trip shot**

In `resources/js/Pages/Services/Partials/TripModal.vue`, change the opening form tag `<form class="space-y-4 p-6" @submit.prevent="save">` to:

```vue
        <form class="space-y-4 p-6" data-help="svc-trip-form" @submit.prevent="save">
```

(Keep any class P1/P2 put there; only add the attribute.)

- [ ] **Step 4: Topic and topic title**

In `resources/help/topics.php`, right after the `'finance' => [...]` line, add:

```php
        'services' => ['icon' => 'bus', 'module' => 'services', 'articles' => ['add-service', 'record-trips', 'pay-service']],
```

Add `help.topic.services` right after `help.topic.coaches` in the three catalogs: ar `"الخدمات"`, fr `"Services"`, en `"Services"`.

- [ ] **Step 5: Check the labels the articles quote**

The articles quote button and field labels exactly. Before writing them, check:
- P1/P3 labels: `grep -n '"svc.add"\|"svc.add_trip"\|"svc.link_kind"\|"svc.link_pick"\|"svc.price"\|"svc.default_price"\|"svc.finance_category"\|"svc.default_tags"\|"svc.active"\|"svc.link_cancelled"\|"svc.pay_form.button"\|"svc.pay_form.submit"\|"svc.statement.print"' resources/js/i18n/ar.json` (and the same in fr/en).
- **P2's bulk labels:** find P2's button and helper names (`grep -n '"svc\.bulk' resources/js/i18n/ar.json fr.json en.json`, or whatever prefix P2 used). The articles below assume «إضافة عدة رحلات» / « Ajouter plusieurs trajets » / “Add several trips”, the two helpers «من الحصص والمباريات» / « Depuis les séances et matchs » / “From sessions and matches” and «حسب أيام الأسبوع» / « Par jours de la semaine » / “By weekdays”, and its save button. Wherever P2's real label differs, use P2's real label in all three languages.

- [ ] **Step 6: The articles (ar)**

`resources/help/ar/services/add-service.md`:

```markdown
---
title: كيف أضيف خدمة نقل
summary: سجّل خدمة يدفعها النادي عن كل رحلة، مثل حافلة السباحة، مع موردها وسعرها الافتراضي.
module: services
pages: [services.index]
keywords: [خدمة, خدمات, نقل, حافلة, مورد, سعر الرحلة, تكلفة الموسم]
related: [services/record-trips, services/pay-service]
---

الخدمة يدفعها النادي لمورد عن كل رحلة. مثال: حافلة تنقل فريق السباحة مرتين في الأسبوع.

:::example
**نقل أمين** يوصل فريق السباحة بـ 1500 للرحلة. نسجّل له خدمة «حافلة السباحة».
:::

:::step افتح «الخدمات»
في القائمة، تحت «المالية»، اضغط «الخدمات». تظهر الخدمات وتكلفة الموسم حسب الفرع والفئة.
::figure svc-index ring=svc-season
:::

:::step اضغط «إضافة خدمة»
تُفتح نافذة الخدمة.
::figure svc-index ring=svc-add
:::

:::step اختر «المورد» واكتب «اسم الخدمة»
المورد يجب أن يكون مسجّلًا في قائمة الموردين.
:::

:::step حدّد السعر والفئة
اكتب «السعر الافتراضي للرحلة» واختر «فئة المصروف». يظهر الحقلان لمن له حق عرض «المالية» فقط.
:::

:::step اختر «الوسوم الافتراضية»
الفرع والفئة والفوج اختيارية. تُملأ بها كل رحلة جديدة.
:::

:::step اضغط «حفظ»
تظهر الخدمة في القائمة.
:::

:::tip
للمورد نفسه عدة خدمات: سجّل خدمة لكل حافلة أو لكل فرع.
:::

لا تُحذف خدمة لها رحلات أو دفعات. أوقف نشاطها بإلغاء «نشطة».
```

`resources/help/ar/services/record-trips.md`:

```markdown
---
title: كيف أسجّل رحلات خدمة
summary: سجّل كل رحلة قامت بها الخدمة، وحدها أو عدة رحلات دفعة واحدة، واربطها بحصة أو مباراة أو نشاط.
module: services
pages: [services.show]
keywords: [رحلة, رحلات, حافلة, نقل, حصة, مباراة, نشاط, إضافة عدة رحلات, أيام الأسبوع]
related: [services/add-service, services/pay-service]
---

كل رحلة هي ما يدين به النادي للمورد. يُحفظ سعرها يوم تسجيلها.

:::example
حافلة **نقل أمين** أوصلت فريق السباحة يوم الإثنين. نسجّل رحلة واحدة بسعر 1500.
:::

:::step افتح صفحة الخدمة
في «الخدمات»، اضغط اسم الخدمة. تظهر رحلات الموسم.
:::

:::step اضغط «إضافة رحلة»
«التاريخ» هو اليوم. غيّره إن لزم.
::figure svc-trip-modal ring=svc-trip-form
:::

:::step اربط الرحلة إن أردت
اختر «نوع الربط»: حصة تدريبية أو مباراة أو نشاط. ثم اختر من «اختر من هذا اليوم». تُملأ الوسوم منه، ويمكنك تغييرها.
:::

:::step راجع «السعر» ثم اضغط «حفظ»
السعر هو السعر الافتراضي للخدمة. غيّره لرحلة أبعد. لا يرى السعر إلا من له حق عرض «المالية».
:::

:::step سجّل عدة رحلات دفعة واحدة
اضغط «إضافة عدة رحلات». اختر «من الحصص والمباريات» أو «حسب أيام الأسبوع». راجع الجدول، ألغِ تحديد ما لا تريده، ثم احفظ.
:::

:::warning
رحلة غطّتها دفعة لا تُحذف ولا يتغيّر سعرها. ألغِ الدفعة أولًا إن كان فيها خطأ.
:::

الرحلة المرتبطة بحصة أُلغيت لاحقًا تبقى، وتظهر عليها شارة «أُلغي». الرحلات المسجّلة من قبل لا تُكرَّر.
```

`resources/help/ar/services/pay-service.md`:

```markdown
---
title: كيف أدفع لمورد خدمة
summary: ادفع من صفحة الخدمة بمصروف مباشر أو بأمر بالدفع، مع رقم الفاتورة ونسختها، واطبع كشف الحساب.
module: finance
pages: [services.show, payment-orders.show]
keywords: [دفع, خدمة, مورد, نقل, فاتورة, أمر بالدفع, مصروف مباشر, تسبيق, كشف, المستحق]
related: [services/record-trips, services/add-service]
---

تدفع من صفحة الخدمة. تغطي الدفعة أقدم الرحلات أولًا. إن دفعت أكثر من المستحق، يبقى الفرق تسبيقًا.

:::example
**حافلة السباحة** لها 8 رحلات بـ 1500، أي 12000 مستحقة. ندفع 6000 فتصير أقدم 4 رحلات «مدفوعة».
:::

:::step افتح صفحة الخدمة
يظهر «المبلغ المستحق» والدفعات. الدفع يحتاج حقَّي «عرض» و«إضافة» في «المالية»، وحق «عرض» في «الخدمات».
::figure svc-money ring=svc-pay zoom=svc-money
:::

:::step اضغط «دفع»
تُفتح نافذة الدفع. «المبلغ» مملوء بالمستحق. غيّره لتدفع جزءًا فقط.
::figure svc-pay-modal ring=svc-pay-amount zoom=svc-pay-category
:::

:::step حدّد التاريخ والفترة
«تاريخ الدفع» هو اليوم. «من» و«إلى» تأخذان فترة الصفحة.
:::

:::step اختر الفئة وطريقة الدفع
«فئة المصروف» هي فئة الخدمة، ويمكنك تغييرها. «مصروف مباشر» يسجّل المصروف فورًا: اختر «الصندوق» و«طريقة الدفع». «أمر بالدفع» ينشئ مسودة تُحتسب بعد دفعها في «أوامر الدفع».
:::

:::step أضف الفاتورة إن وُجدت
اكتب «رقم الفاتورة» و«تاريخ الفاتورة». مع المصروف المباشر، أرفق «نسخة الفاتورة (اختياري)».
::figure svc-pay-modal ring=svc-pay-invoice
:::

:::step اضغط «تسجيل الدفعة»
تظهر الدفعة في «الدفعات». تصير الرحلات «مدفوعة» أو «مدفوعة جزئيًا».
::figure svc-pay-modal ring=svc-pay-submit
:::

:::step اطبع الكشف
«طباعة الكشف» يطبع رحلات الفترة ودفعاتها والرصيد.
:::

:::warning
الموسم المغلق يرفض الدفعة، ولا يُحفظ شيء. أعد فتح الموسم ثم ادفع.
:::

إلغاء المصروف أو أمر الدفع يلغي الدفعة: تظهر «ملغاة» ويعود المبلغ إلى المستحق. تحتفظ الدفعة بمبلغها ومورّدها في المصروف وفي الأمر. لتغييرهما، ألغِ ثم ادفع من جديد.
```

- [ ] **Step 7: The articles (fr)**

`resources/help/fr/services/add-service.md`:

```markdown
---
title: Comment ajouter un service de transport
summary: Enregistrez un service que le club paie au trajet, comme le bus de natation, avec son fournisseur et son prix par défaut.
module: services
pages: [services.index]
keywords: [service, services, transport, bus, fournisseur, prix du trajet, coût de la saison]
related: [services/record-trips, services/pay-service]
---

Un service est payé par le club à un fournisseur, au trajet. Par exemple, un bus qui emmène l'équipe de natation deux fois par semaine.

:::example
**نقل أمين** transporte l'équipe de natation à 1500 le trajet. On lui crée le service « حافلة السباحة ».
:::

:::step Ouvrez « Services »
Dans le menu, sous « Finances », cliquez « Services ». La liste montre les services et le coût de la saison par branche et par catégorie.
::figure svc-index ring=svc-season
:::

:::step Cliquez « Ajouter un service »
La fenêtre du service s'ouvre.
::figure svc-index ring=svc-add
:::

:::step Choisissez le « Fournisseur » et tapez le « Nom du service »
Le fournisseur doit déjà figurer dans la liste des fournisseurs.
:::

:::step Indiquez le prix et la catégorie
Tapez le « Prix par défaut du trajet » et choisissez la « Catégorie de dépense ». Ces deux champs ne s'affichent qu'avec le droit de voir « Finances ».
:::

:::step Choisissez les « Étiquettes par défaut »
Branche, catégorie et groupe sont facultatifs. Chaque nouveau trajet les reprend.
:::

:::step Cliquez « Enregistrer »
Le service apparaît dans la liste.
:::

:::tip
Un même fournisseur peut avoir plusieurs services : créez-en un par bus ou par branche.
:::

Un service qui a des trajets ou des paiements ne se supprime pas. Désactivez-le en décochant « Actif ».
```

`resources/help/fr/services/record-trips.md`:

```markdown
---
title: Comment enregistrer les trajets d'un service
summary: Enregistrez chaque trajet du service, un par un ou plusieurs à la fois, et liez-le à une séance, un match ou une activité.
module: services
pages: [services.show]
keywords: [trajet, trajets, bus, transport, séance, match, activité, ajouter plusieurs trajets, jours de la semaine]
related: [services/add-service, services/pay-service]
---

Chaque trajet est une somme que le club doit au fournisseur. Son prix est figé le jour où il est enregistré.

:::example
Le bus de **نقل أمين** a emmené l'équipe de natation lundi. On enregistre un trajet à 1500.
:::

:::step Ouvrez la page du service
Dans « Services », cliquez le nom du service. Les trajets de la saison s'affichent.
:::

:::step Cliquez « Ajouter un trajet »
La « Date » est celle du jour. Changez-la si besoin.
::figure svc-trip-modal ring=svc-trip-form
:::

:::step Liez le trajet si vous voulez
Choisissez le « Type de lien » : séance, match ou activité. Puis choisissez dans « Choisir ce jour-là ». Les étiquettes se remplissent, et restent modifiables.
:::

:::step Vérifiez le « Prix » puis cliquez « Enregistrer »
Le prix est celui du service. Changez-le pour un trajet plus long. Seuls ceux qui voient « Finances » voient le prix.
:::

:::step Enregistrez plusieurs trajets à la fois
Cliquez « Ajouter plusieurs trajets ». Choisissez « Depuis les séances et matchs » ou « Par jours de la semaine ». Vérifiez le tableau, décochez ce que vous ne voulez pas, puis enregistrez.
:::

:::warning
Un trajet couvert par un paiement ne se supprime pas et garde son prix. Annulez d'abord le paiement s'il contient une erreur.
:::

Un trajet lié à une séance annulée plus tard reste, avec le badge « Annulé ». Les trajets déjà enregistrés ne sont jamais doublés.
```

`resources/help/fr/services/pay-service.md`:

```markdown
---
title: Comment payer le fournisseur d'un service
summary: Payez depuis la page du service, par dépense directe ou ordre de paiement, avec le numéro et le scan de la facture, et imprimez le relevé.
module: finance
pages: [services.show, payment-orders.show]
keywords: [payer, service, fournisseur, transport, facture, ordre de paiement, dépense directe, avance, relevé, montant dû]
related: [services/record-trips, services/add-service]
---

Vous payez depuis la page du service. Un paiement couvre d'abord les trajets les plus anciens. Si vous payez plus que le dû, le reste devient une avance.

:::example
**حافلة السباحة** a 8 trajets à 1500, soit 12000 dus. On paie 6000 : les 4 trajets les plus anciens passent à « Payé ».
:::

:::step Ouvrez la page du service
Le « Montant dû » et les paiements s'affichent. Payer demande les droits « Voir » et « Ajouter » sur « Finances », et « Voir » sur « Services ».
::figure svc-money ring=svc-pay zoom=svc-money
:::

:::step Cliquez « Payer »
La fenêtre de paiement s'ouvre. Le « Montant » est déjà rempli avec le dû. Changez-le pour payer une partie seulement.
::figure svc-pay-modal ring=svc-pay-amount zoom=svc-pay-category
:::

:::step Indiquez la date et la période
La « Date du paiement » est celle du jour. « Du » et « Au » reprennent la période de la page.
:::

:::step Choisissez la catégorie et le paiement
La « Catégorie de dépense » est celle du service, et reste modifiable. « Dépense directe » enregistre la dépense tout de suite : choisissez la « Caisse » et le « Mode de paiement ». « Ordre de paiement » crée un brouillon, compté une fois payé dans « Ordres de paiement ».
:::

:::step Ajoutez la facture si vous l'avez
Tapez le « N° de facture » et la « Date de la facture ». Avec une dépense directe, joignez le « Scan de la facture (facultatif) ».
::figure svc-pay-modal ring=svc-pay-invoice
:::

:::step Cliquez « Enregistrer le paiement »
Le paiement apparaît sous « Paiements ». Les trajets passent à « Payé » ou « Payé en partie ».
::figure svc-pay-modal ring=svc-pay-submit
:::

:::step Imprimez le relevé
« Imprimer le relevé » imprime les trajets de la période, ses paiements et le solde.
:::

:::warning
Une saison clôturée refuse le paiement, et rien n'est enregistré. Rouvrez la saison, puis payez.
:::

Annuler la dépense ou l'ordre de paiement annule le paiement : « Annulé » s'affiche et la somme revient dans le dû. Le paiement garde son montant et son fournisseur, sur la dépense comme sur l'ordre. Pour les changer, annulez puis payez à nouveau.
```

- [ ] **Step 8: The articles (en)**

`resources/help/en/services/add-service.md`:

```markdown
---
title: How do I add a transport service
summary: Record a service the club pays per trip, such as the swimming bus, with its supplier and default price.
module: services
pages: [services.index]
keywords: [service, services, transport, bus, supplier, price per trip, season cost]
related: [services/record-trips, services/pay-service]
---

A service is paid by the club to a supplier, per trip. For example, a bus that takes the swimming team twice a week.

:::example
**نقل أمين** drives the swimming team for 1500 a trip. We create the service “حافلة السباحة” for it.
:::

:::step Open “Services”
In the menu, under “Finance”, click “Services”. The list shows the services and the season cost by branch and by category.
::figure svc-index ring=svc-season
:::

:::step Click “Add service”
The service window opens.
::figure svc-index ring=svc-add
:::

:::step Choose the “Supplier” and type the “Service name”
The supplier must already be in the suppliers list.
:::

:::step Set the price and the category
Type the “Default price per trip” and choose the “Expense category”. Both fields show only with the right to view “Finance”.
:::

:::step Choose the “Default tags”
Branch, category and group are optional. Each new trip takes them.
:::

:::step Click “Save”
The service appears in the list.
:::

:::tip
One supplier can have several services: create one per bus or per branch.
:::

A service with trips or payments is not deleted. Untick “Active” to deactivate it.
```

`resources/help/en/services/record-trips.md`:

```markdown
---
title: How do I record a service's trips
summary: Record each trip the service made, one at a time or several at once, and link it to a session, a match or an activity.
module: services
pages: [services.show]
keywords: [trip, trips, bus, transport, session, match, activity, add several trips, weekdays]
related: [services/add-service, services/pay-service]
---

Each trip is money the club owes the supplier. Its price is frozen on the day it is recorded.

:::example
The **نقل أمين** bus took the swimming team on Monday. We record one trip at 1500.
:::

:::step Open the service's page
In “Services”, click the service's name. The season's trips show.
:::

:::step Click “Add trip”
The “Date” is today. Change it if needed.
::figure svc-trip-modal ring=svc-trip-form
:::

:::step Link the trip if you want
Choose the “Link type”: training session, match or activity. Then choose in “Pick from that day”. The tags fill in from it, and you can change them.
:::

:::step Check the “Price”, then click “Save”
The price is the service's default price. Change it for a longer trip. Only users who can view “Finance” see the price.
:::

:::step Record several trips at once
Click “Add several trips”. Choose “From sessions and matches” or “By weekdays”. Check the table, untick what you don't want, then save.
:::

:::warning
A trip a payment covers is not deleted and keeps its price. Cancel the payment first if it is wrong.
:::

A trip linked to a session that was cancelled later stays, with the “Cancelled” badge. Trips already recorded are never doubled.
```

`resources/help/en/services/pay-service.md`:

```markdown
---
title: How do I pay a service's supplier
summary: Pay from the service's page, as a direct expense or a payment order, with the invoice number and scan, and print the statement.
module: finance
pages: [services.show, payment-orders.show]
keywords: [pay, service, supplier, transport, invoice, payment order, direct expense, advance, statement, amount owed]
related: [services/record-trips, services/add-service]
---

You pay from the service's page. A payment covers the oldest trips first. If you pay more than is owed, the rest stays as an advance.

:::example
**حافلة السباحة** has 8 trips at 1500, so 12000 is owed. We pay 6000: the 4 oldest trips become “Paid”.
:::

:::step Open the service's page
The “Amount owed” and the payments show. Paying needs the “View” and “Add” permissions for “Finance”, and “View” for “Services”.
::figure svc-money ring=svc-pay zoom=svc-money
:::

:::step Click “Pay”
The payment window opens. “Amount” is already filled with what is owed. Change it to pay only a part.
::figure svc-pay-modal ring=svc-pay-amount zoom=svc-pay-category
:::

:::step Set the date and the period
“Payment date” holds today's date. “From” and “To” take the page's period.
:::

:::step Choose the category and the payment
“Expense category” is the service's own, and you can change it. “Direct expense” records the expense at once: choose the “Cash register” and the “Payment method”. “Payment order” creates a draft, which counts once it is paid in “Payment orders”.
:::

:::step Add the invoice if you have it
Type the “Invoice number” and the “Invoice date”. With a direct expense, attach the “Invoice scan (optional)”.
::figure svc-pay-modal ring=svc-pay-invoice
:::

:::step Click “Record the payment”
The payment appears under “Payments”. The trips become “Paid” or “Partly paid”.
::figure svc-pay-modal ring=svc-pay-submit
:::

:::step Print the statement
“Print statement” prints the period's trips, its payments and the balance.
:::

:::warning
A closed season refuses the payment and nothing is saved. Reopen the season, then pay.
:::

Cancelling the expense or the payment order voids the payment: “Cancelled” shows and the amount goes back into what is owed. The payment keeps its amount and its supplier, on the expense and on the order. To change them, cancel and pay again.
```

Check the French and English quotes against `fr.json` / `en.json` from Step 5 (for example P1's `svc.from` / `svc.to` in French are « Du » / « Au »). Fix any quote that differs from the catalog, in that language only.

- [ ] **Step 9: The shots**

In `resources/help/shots.js`, inside the `export default [ … ];` list, right before its closing `];` (after the `soc-export-literary-report-ready` entry), add:

```js
    // --- Services (spec 2026-12-25): «حافلة السباحة» of «نقل أمين» (HelpDemoServicesSeeder) is service 1 ---
    { name: 'svc-index', url: '/services', targets: ['svc-add', 'svc-season'] },
    {
        // The trip form as «إضافة رحلة» opens it: today, no link, the service's default tags. Never saved.
        name: 'svc-trip-modal',
        url: '/services/1',
        targets: ['svc-trip-form'],
        before: async (page) => {
            await page.locator('[data-help="svc-add-trip"]').click();
            await page.locator('[data-help="svc-trip-form"]').waitFor({ state: 'visible' });
            await page.waitForTimeout(400);
        },
    },
    // The money card (12 000 owed, «دفع», «طباعة الكشف») and the draft order awaiting payment.
    { name: 'svc-money', url: '/services/1', targets: ['svc-money', 'svc-pay', 'svc-statement', 'svc-payments'] },
    {
        // The Pay window as it opens: the balance due, «مصاريف النقل», «مصروف مباشر». Never submitted.
        name: 'svc-pay-modal',
        url: '/services/1',
        targets: ['svc-pay-amount', 'svc-pay-category', 'svc-pay-method', 'svc-pay-invoice', 'svc-pay-submit'],
        before: async (page) => {
            await page.locator('[data-help="svc-pay"]').click();
            await page.locator('[data-help="svc-pay-amount"]').waitFor({ state: 'visible' });
            await page.waitForTimeout(400);
        },
    },
```

Run, one after the other (never in parallel):

```bash
npm run build
npm run help:shots -- svc-index svc-trip-modal svc-money svc-pay-modal
npm run help:shots -- --locale=fr svc-index svc-trip-modal svc-money svc-pay-modal
npm run help:shots -- --locale=en svc-index svc-trip-modal svc-money svc-pay-modal
```

Expected: each run ends without "missing target". `public/help-shots/{ar,fr,en}/` then hold the light and dark images and the JSON box files for the four shots. If the runner wants another argument order, follow `resources/help/README.md` (`npm run help:shots -- --locale=fr <shot>`). Open one light and one dark image per locale and check that the money card, the Pay window and the season block look right.

- [ ] **Step 10: Check the help**

Run: `php artisan help:check`
Expected: no problem listed (topics, `related:`, `pages:` route names, figures with light+dark shots and valid ring/zoom targets).

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Help`
Expected: PASS (`HelpContentTest` checks the fr/en twins have the same slugs as ar).

Run: `npm run i18n:check`
Expected: exit 0.

- [ ] **Step 11: Commit**

```bash
git add database/seeders/HelpDemoServicesSeeder.php database/seeders/HelpDemoSeeder.php resources/js/Pages/Services/Partials/TripModal.vue resources/help/topics.php resources/help/shots.js resources/help/ar/services/add-service.md resources/help/ar/services/record-trips.md resources/help/ar/services/pay-service.md resources/help/fr/services/add-service.md resources/help/fr/services/record-trips.md resources/help/fr/services/pay-service.md resources/help/en/services/add-service.md resources/help/en/services/record-trips.md resources/help/en/services/pay-service.md resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Help/HelpDemoServicesSeederTest.php
git add public/help-shots/ar/svc-* public/help-shots/fr/svc-* public/help-shots/en/svc-*
git commit -m "docs(help): services topic — add a service, record trips (one or several), pay the supplier (ar, fr, en)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

(`git add` with an explicit `svc-*` glob is still explicit staging: it names only this task's shot files. Check `git status --short public/help-shots` first and stage nothing else.)

---

### Task 7: Verification (controller-run)

**Files:** none, unless a check fails.

- [ ] **Step 1: Full suite**

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`
Expected: all green. `tests/Feature/Coaches/*` must pass with no change to any coach test file (`git diff main --stat -- tests/Feature/Coaches` is empty).

- [ ] **Step 2: MariaDB**

Against the private MariaDB 10.4, the way the coach-fees and P1 runs did (env-based connection), run:
1. `php artisan migrate`;
2. `php artisan migrate:rollback --step=1`, which drops `service_payments`;
3. `php artisan migrate` again;
4. `tests/Feature/Services` and `tests/Feature/Help/HelpDemoServicesSeederTest.php`.

Expected: no FK-name clash (errno 121) and every test green. The grouped `sum(price)` queries in `ServiceLedger::balances()` and `ServiceSeasonCost` must run on MySQL, with no SQLite-only SQL.

- [ ] **Step 3: Static checks and build**

Run, one after the other: `npm run i18n:check`, `npm run test:js`, `npm run build`, `php artisan help:check`.
Expected: all exit 0, with no Vue compile warning.

- [ ] **Step 4: Browser QA**

Serve the worktree on a free port against a migrated copy of a DB (`php artisan serve --no-reload --port=…`). Check:
1. As an admin, on a service with trips, «دفع» opens the dialog. The amount holds the balance and the category the service's default.
   - Record a direct expense with an invoice number, an invoice date and a PDF scan.
   - The oldest trips become «مدفوعة» / «مدفوعة جزئيًا» and the balance drops.
   - The payment row links to the transaction, and that transaction shows the scan.
2. Pay more than is owed: the amber advance hint shows, and after saving the card reads «تسبيق».
3. Pay by payment order.
   - The payment shows «في انتظار أمر الدفع» and the balance does not move.
   - Approve and pay the order in «أوامر الدفع»: the balance drops.
   - On the order's edit form, a new amount or another supplier is refused with the service lock message.
4. On the transaction of a direct service expense:
   - the edit form shows the "Locked: tied to a service payment" hint, and amount, type and category are locked;
   - «Correct» is refused;
   - cancelling works, and the service page then shows the payment struck through as «ملغاة», with the trips no longer paid.
5. A Paid trip has no bin button. Editing its price shows the price error; its note still saves.
6. Changing the supplier of a service that has payments is refused.
7. «طباعة الكشف» opens a PDF for the page's period: trips with status, payments, opening/closing balance. Check it in ar (right to left), fr and en.
8. On the Services list, the "Owed" column and the season block show by branch and by category, with an «بدون وسم» row.
9. As a user with `services` view+add+edit+delete but no Finance:
   - no price, status column, money card, payments card, owed column or season block anywhere;
   - `/services/{id}/statement?from=…&to=…` gives 403.
10. Phone widths 390 px and 320 px:
    - the money card, the payments cards, the season block and the Pay dialog fit with no sideways scroll;
    - the file input does not overflow.
11. Dark mode: chips, status badges, the dialog and the season block are readable.
12. P2's "Add several trips" button and modal still work and sit in the header as before. P3's buttons are inside the money card.
13. The Help Center shows the «الخدمات» topic with its three articles in ar, fr and en, with figures in light and dark.

- [ ] **Step 5: Report**

Report to the owner. Deploy needs `php artisan migrate`, `php artisan config:cache` (new permission overrides) and `npm run build`, then a desktop build. Merge and push only when the owner says so.

---

## Self-review

**Spec coverage (P3 + Testing/Deploy):**
- `service_payments`, mirroring coach payments without withholding, with explicit FK names: Task 1, Step 9.
- `ServiceLedger` rules: Task 1, Step 11.
  - owed = sum of trip prices; counted = live expense or paid order;
  - oldest first by date then id; Paid / Partial / Unpaid;
  - balance = owed − counted, negative = advance; integer cents inside.
- Shared cover helper; `CoachLedger` tests unchanged: Task 1, Steps 3–5, with the Task 7 diff check.
- Direct expense: supplier, default category changeable, caisse, method, invoice number/date, scan through private receipt storage, title from name + period; Finance → add and services → view. Task 2.
- Payment order:
  - supplier beneficiary, counts only once paid, created through `PaymentOrderService`: Task 2;
  - beneficiary lock in `SavePaymentOrderRequest` and amount lock: Task 3.
- Locks:
  - `copyLockedIds` and only-cancellable: Task 3;
  - cancelling voids the payment: Tasks 1 and 3 tests;
  - trip delete guard (left by P1) and price-edit decision (refuse): Task 3.
- Service page money section (owed / paid / balance chips, per-trip chip, payments list with links, Pay button and modal): Task 4.
- Statement PDF (free range, trips with status, payments, balance, `PdfService`, RTL, ar/fr/en, `['finance','view']` override): Task 2 (override) and Task 5.
- Services list: owed per service and season block by branch and category (`FiscalPeriod`, whatever the paid state): Task 5.
- Money-gate tests:
  - props: Tasks 4 and 5;
  - PDF 403: Task 5;
  - activity `amount` stripped by the existing `MONEY_KEYS`: Task 2.
  - Services has no export, so there is no export to gate.
- Help Center (ar/fr/en articles, topics.php, help:check, shots light+dark per locale), covering services, trips, bulk entry and paying: Task 6.
- i18n flat keys in three catalogs, no String-method segments, flash keys checked: Tasks 2–6.
- Phone and dark mode: classes in Tasks 4–5; QA in Task 7.
- Full suite, MariaDB round trip, i18n:check, test:js, build, help:check, browser QA: Task 7.
- Finance reset: not applicable (removed), as the spec says.

**Placeholder scan:**
- Every code step has complete code.
- Three steps are checks against drift, not missing content:
  - P2's bulk labels (Task 6, Step 5);
  - P1/P2 anchors in `Show.vue` / `ServiceController`;
  - the `TransactionCanceller::cancel()` signature.

**Type and name consistency:**
- `LedgerCover::apply/cents/money` and `PAID/PARTIAL/UNPAID` are used the same way in Tasks 1, 3 and 5.
- `ServiceLedger` methods are the same in Tasks 1, 3, 4, 5 and 6: `build`, `statement`, `balanceAt`, `balances`, `isCovered`.
- `ServicePayments::canPay/subject/pay(Service, array, ?string, User)` is the same in Tasks 2, 4 and 6.
- `ServicePayment` constants and `state()` / `countedOn()` / `locksOrder()` are the same everywhere.
- Prop names match between controller and Vue: `money.totals.*`, `money.range.{opening,payments,totals,closing}`, `trips.*.paid_status`, `canPay`, `payOptions.{accounts,methods,categories,canPaymentOrder}`, `services.*.owed`, `season.{label,trips,total,by_branch,by_category}`.
- Each `data-help` hook used in `shots.js` is defined in the task that builds its element: `svc-money`, `svc-pay`, `svc-payments`, `svc-pay-*`, `svc-statement`, `svc-season`, `svc-trip-form`; `svc-add` and `svc-add-trip` come from P1.
