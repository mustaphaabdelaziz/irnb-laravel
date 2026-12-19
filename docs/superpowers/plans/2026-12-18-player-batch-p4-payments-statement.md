# Player batch P4 — Payments statement (several subscriptions, one ticket) — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** From the player page, tick subscriptions and print one 80 mm ticket, «كشف الدفعات», that lists each ticked subscription with its live payments, what was paid and what is left. It is not a receipt.

**Architecture:** A new GET route `players.payments-statement` (Transactions → view, set by a `config/permissions.php` override) goes to a single-action controller. The controller checks that every `subs[]` id belongs to the player (404 otherwise). It hands the obligations to a new `PaymentsStatementData` service, the statement twin of `ReceiptData`, and renders `pdf/payments-statement-ticket.blade.php` through `PdfService::streamRoll()`. The statement and the receipt ticket share the club block through a new `pdf/partials/ticket-club.blade.php` partial. They also share the branch / membership-ID rule: `ReceiptRegistration` gets `forSubscriptions()`. `ReceiptPrinter` is not touched, so nothing is logged and no code is printed. On `Players/Show.vue`, the subscriptions card gets a checkbox per row (table and phone cards) and a select-all box, all ticked on load. A print icon button opens the statement in a new tab. The tick bookkeeping is a small pure module, tested with `node --test`.

**Tech Stack:** Laravel 13, PHPUnit 11 (`#[Test]` attributes, `RefreshDatabase`), mPDF via `App\Services\Pdf\PdfService`, Blade PDF views with JSON translations in `lang/{ar,fr}.json` (English keys are the English text), Inertia + Vue 3 `<script setup>`, Ziggy `route()`, vue-i18n flat dotted keys in `resources/js/i18n/{ar,en,fr}.json`, JS unit tests via `npm run test:js` (`node --test tests/js/*.mjs`), Help Center markdown in `resources/help/{ar,fr,en}`.

**Spec:** `docs/superpowers/specs/2026-12-18-player-batch-dec-design.md` (section "P4 — Payments statement", "Owner decisions", "Cross-cutting").

## Global Constraints

- Branch `feat/player-batch-p4` in the existing worktree `D:\irnb-p1`, created from `main` **after P2 (institutions) and P3 (parents status) are merged**: `cd /d/irnb-p1 && git switch -c feat/player-batch-p4 main`. `main` is checked out in `D:\irnb-laravel`, so do not try to `git checkout main` in the worktree. `vendor/` and `node_modules/` are already copied into the worktree (no junctions). If `public/build/manifest.json` is missing, run `npm run build` once before PHP feature tests.
- Git Bash: start every command with `cd /d/irnb-p1 && ...`.
- P3 adds a `FamilySection` to `resources/js/Pages/Players/Show.vue`, so line numbers there have moved. **Anchor every Show.vue edit on the quoted text, never on line numbers.**
- Stage explicit files only (`git add <path>`). Never `git add -A` or `git add .`.
- Never run two PHPUnit processes at once. Use focused runs (`php artisan test --filter=...`). Run the full suite once, at the end: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`.
- i18n (`resources/js/i18n/*.json`): insert keys only (never rename or remove). The three locales get the same keys at the same place. `npm run i18n:check` must pass. Use `t()` in Vue, never `te()`. No key may sit under an existing message key whose next segment is a String method name (e.g. `x.link`, `x.search`).
- Backend PDF strings use `__('English text')`. Add the Arabic and French values to `lang/ar.json` and `lang/fr.json` (insert only). `lang/en.json` needs nothing: the key is the English text.
- Money gate: the statement is money. It needs Transactions → view, the same right as the per-payment ticket (`transactions.ticket`). The subscriptions card itself already shows only when `canSeeMoney`.
- No `ReceiptPrinter`, no `ReceiptPrint` row, no QR/verify code, no ORIGINAL/DUPLICATA on the statement (owner decision 2026-12-18).
- A cancelled payment is a transaction with `archived = true`, and it never counts.
- No CDN or remote resources. Dark mode: `dark:` variants on every new element, `primary-300` (not 400) for primary text on dark. The page must work at 320 px width.
- PDF (mPDF) conventions: RTL comes from `<body dir>`. Values go in the far cell with `align="{{ $end }}"`. Dates and codes go in `<bdo dir="ltr">`. Black only (thermal). `white-space: pre-wrap` is ignored.
- Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Deploy note (for the final report, not a task): `config/permissions.php` changes, so run `php artisan config:cache` at deploy. There is no migration.

---

### Task 1: Statement endpoint — route, permission, data service, 80 mm blade

**Files:**
- Create: `app/Services/Finance/PaymentsStatementData.php`
- Create: `app/Http/Controllers/PlayerPaymentsStatementController.php`
- Create: `resources/views/pdf/payments-statement-ticket.blade.php`
- Create: `resources/views/pdf/partials/ticket-club.blade.php`
- Modify: `app/Services/Finance/ReceiptRegistration.php` (whole file shown below)
- Modify: `resources/views/pdf/receipt-ticket.blade.php` (club block → partial)
- Modify: `routes/web.php` (import + one route after the player subscription routes)
- Modify: `config/permissions.php` (one override next to `transactions.ticket`)
- Modify: `lang/ar.json`, `lang/fr.json` (five keys after "Keep this receipt…")
- Test: `tests/Feature/PaymentsStatementTest.php` (new), `tests/Feature/Registrations/ReceiptRegistrationTest.php` (one test added)

**Interfaces:**
- Consumes (existing):
  - `App\Services\Pdf\PdfService::streamRoll(string $html, string $filename, ?bool $rtl = null, float $widthMm = 80): Response`
  - `App\Services\Pdf\ClubHeader::data(): array{name, logo, address, phone, email, currency}`
  - `App\Models\PlayerSubscription`: `payments(): HasMany` (Transaction by `player_subscription_id`), `isExempt(): bool`, `net_owed` (float accessor), `label`, `year`, `subscription()`.
  - `App\Models\Subscription::seasonLabel(int $endYear): string`
  - `App\Support\UiLang::get(string $key, ?string $default = null): string`
  - `App\Services\Player\RegistrationDisplay::make()->shown(Player $player, ?int $branchId): ?BranchRegistration`
- Produces:
  - Route `GET /players/{player}/payments-statement?subs[]=<player_subscription id>…`, name `players.payments-statement`, `PermissionMap::resolve('players.payments-statement') === ['transactions', 'view']`. It returns `application/pdf` (80 mm roll). It returns 404 when `subs` is empty, holds no valid integer id, or holds any id that is not one of this player's `player_subscriptions`.
  - `App\Services\Finance\ReceiptRegistration::forSubscriptions(Player $player, iterable $subscriptionIds): ?BranchRegistration`. This is the same rule as `shown()`, fed with `player_subscriptions` ids.
  - `App\Services\Finance\PaymentsStatementData::build(Player $player, Illuminate\Database\Eloquent\Collection $lines, ?User $printedBy): array`. Its keys are `club`, `player`, `branches` (?string), `memberId` (?string), `memberCategory` (?string), `date` (Y-m-d), `blocks` (list of `{label: string, season: ?string, exempt: bool, owed: float, paid: float, remaining: float, payments: list<{date: ?string, amount: float, method: string}>}`), `totalPaid` (float), `totalRemaining` (float), `printedAt` (Y-m-d H:i) and `printedBy` (?string).
  - Blade partial `pdf.partials.ticket-club`, which expects `$club` and the page's `.club` / `.small` CSS classes.

- [ ] **Step 1: Write the failing feature test**

Create `tests/Feature/PaymentsStatementTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\ReceiptPrint;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Pdf\PdfService;
use App\Services\Player\RegistrationService;
use App\Support\PermissionMap;
use App\Support\UiLang;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * P4 (spec 2026-12-18): the payments of several ticked subscriptions on one
 * 80 mm statement (كشف الدفعات). A statement, not a receipt: nothing logged,
 * no verify code, no ORIGINAL/DUPLICATA.
 */
class PaymentsStatementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['email_verified_at' => now(), 'name' => 'Cashier One']);
    }

    private function player(): Player
    {
        $player = Player::create([
            'membership_id' => '8100000001',
            'firstname' => 'Yacine', 'lastname' => 'Brahimi',
            'is_student' => true, 'outstanding_debt' => 0,
        ]);
        // Registered through the service: the first registration carries the player's ID.
        app(RegistrationService::class)->register($player, ['branch_id' => Branch::create(['name' => 'Football'])->id]);

        return $player;
    }

    private function line(Player $player, string $label, float $owed, bool $exempt = false): PlayerSubscription
    {
        return PlayerSubscription::create([
            'player_id' => $player->id, 'subscription_id' => null, 'transaction_id' => null,
            'label' => $label, 'year' => (int) now()->year, 'status_at_time' => 'student',
            'is_mandatory' => true, 'is_exempt' => $exempt, 'amount_owed' => $owed, 'amount_paid' => 0,
        ]);
    }

    private function payment(Player $player, PlayerSubscription $line, float $amount, string $date, string $method = 'cash'): Transaction
    {
        return Transaction::create([
            'amount' => $amount,
            'transaction_date' => $date,
            'transaction_type' => 'income',
            'category' => 'subscription',
            'payment_method' => $method,
            'status' => 'Paid',
            'related_entity_type' => 'Player',
            'related_entity_id' => $player->id,
            'player_subscription_id' => $line->id,
            'fiscal_year' => (int) substr($date, 0, 4),
        ]);
    }

    /** Prints the statement with mPDF swapped for a spy; returns the HTML it was given. */
    private function statementHtml(Player $player, array $ids): string
    {
        $seen = new \ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('streamRoll')->once()->andReturnUsing(function (string $html) use ($seen) {
                $seen['html'] = $html;

                return response('%PDF-spy', 200, ['Content-Type' => 'application/pdf']);
            });
        });

        $this->actingAs($this->admin)
            ->get(route('players.payments-statement', ['player' => $player, 'subs' => $ids]))
            ->assertOk();

        return $seen['html'];
    }

    #[Test]
    public function the_statement_is_a_real_80mm_pdf_and_is_not_logged_as_a_receipt(): void
    {
        $player = $this->player();
        $line = $this->line($player, 'Annual fee', 10000);
        $this->payment($player, $line, 3000, '2026-09-01');

        $response = $this->actingAs($this->admin)
            ->get(route('players.payments-statement', ['player' => $player, 'subs' => [$line->id]]));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        // 80mm = 226.77pt wide; the height follows the content.
        $this->assertMatchesRegularExpression('#/MediaBox \[0 0 226\.77\d* [\d.]+\]#', $response->getContent());
        $this->assertSame(0, ReceiptPrint::count());
    }

    #[Test]
    public function it_lists_each_ticked_subscription_with_its_live_payments_in_date_order_and_the_totals(): void
    {
        $player = $this->player();
        $annual = $this->line($player, 'Annual fee', 10000);
        $transport = $this->line($player, 'Transport fee', 4000);
        $kit = $this->line($player, 'Kit fee', 2500);
        $grant = $this->line($player, 'Scholarship line', 3000, exempt: true);

        // Recorded out of order: the statement lists them by date.
        $this->payment($player, $annual, 2000, '2026-10-01', 'cheque');
        $this->payment($player, $annual, 3000, '2026-09-01');
        $this->payment($player, $transport, 1500, '2026-09-15');
        $this->payment($player, $kit, 2500, '2026-09-20');
        // Cancelled: never a payment.
        $this->payment($player, $transport, 999, '2026-09-16')->update(['archived' => true]);

        $html = $this->statementHtml($player, [$annual->id, $transport->id, $grant->id]);

        $this->assertStringContainsString(__('Payments statement'), $html);
        $this->assertStringContainsString(__('This statement is not a receipt.'), $html);
        $this->assertStringContainsString($player->fullname, $html);
        $this->assertStringContainsString('8100000001', $html);
        $this->assertStringContainsString('Football', $html);

        // Annual: due 10,000; 3,000 then 2,000 (by date); 5,000 left.
        $this->assertStringContainsString('Annual fee', $html);
        $this->assertStringContainsString('10,000.00', $html);
        $this->assertStringContainsString('3,000.00', $html);
        $this->assertLessThan(strpos($html, '2026-10-01'), strpos($html, '2026-09-01'));
        $this->assertStringContainsString(UiLang::get('cheque', 'cheque'), $html);

        // Transport: 1,500 paid, 2,500 left; the cancelled 999 is not listed.
        $this->assertStringContainsString('Transport fee', $html);
        $this->assertStringContainsString('1,500.00', $html);
        $this->assertStringContainsString('2,500.00', $html);
        $this->assertStringNotContainsString('999.00', $html);

        // Exempt line: shown as exempt, adds nothing to what is left.
        $this->assertStringContainsString('Scholarship line', $html);
        $this->assertStringContainsString(__('Exempt'), $html);

        // Not ticked: not printed.
        $this->assertStringNotContainsString('Kit fee', $html);

        // Totals: paid 3,000 + 2,000 + 1,500 = 6,500; left 5,000 + 2,500 = 7,500.
        $this->assertStringContainsString('6,500.00', $html);
        $this->assertStringContainsString('7,500.00', $html);
        $this->assertStringContainsString('Cashier One', $html);

        // Not a receipt.
        $this->assertStringNotContainsString('<barcode', $html);
        $this->assertStringNotContainsString(__('ORIGINAL'), $html);
        $this->assertSame(0, ReceiptPrint::count());
    }

    #[Test]
    public function another_players_subscription_or_an_empty_pick_is_not_found(): void
    {
        $player = $this->player();
        $own = $this->line($player, 'Annual fee', 10000);
        $other = Player::create([
            'membership_id' => '8100000002', 'firstname' => 'Other', 'lastname' => 'Player',
            'is_student' => true, 'outstanding_debt' => 0,
        ]);
        $foreign = $this->line($other, 'Their fee', 5000);

        $get = fn (array $query) => $this->actingAs($this->admin)
            ->get(route('players.payments-statement', ['player' => $player, ...$query]));

        $get(['subs' => [$foreign->id]])->assertNotFound();
        $get(['subs' => [$own->id, $foreign->id]])->assertNotFound();
        $get([])->assertNotFound();
        $get(['subs' => ['abc']])->assertNotFound();
        $this->assertSame(0, ReceiptPrint::count());
    }

    #[Test]
    public function the_statement_needs_the_transactions_view_right(): void
    {
        // Bound before any request: the router caches the controller it builds.
        $this->mock(PdfService::class, fn (MockInterface $mock) => $mock->shouldReceive('streamRoll')->once()
            ->andReturn(response('%PDF-spy', 200, ['Content-Type' => 'application/pdf'])));

        $player = $this->player();
        $line = $this->line($player, 'Annual fee', 10000);
        $actor = fn (array $permissions) => User::factory()->create([
            'privileges' => ['user'],
            'is_active' => true,
            'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => $permissions])->id,
        ]);
        $url = route('players.payments-statement', ['player' => $player, 'subs' => [$line->id]]);

        // Players and Finance → view, no Transactions: no statement, as for a single ticket.
        $this->actingAs($actor(['players' => Role::ACTIONS, 'finance' => ['view']]))->get($url)->assertForbidden();
        $this->actingAs($actor(['transactions' => ['view']]))->get($url)->assertOk();

        $this->assertSame(['transactions', 'view'], PermissionMap::resolve('players.payments-statement'));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cd /d/irnb-p1 && php artisan test --filter=PaymentsStatementTest`
Expected: FAIL. All 4 tests error with `Route [players.payments-statement] not defined.`

- [ ] **Step 3: Give `ReceiptRegistration` a subscriptions entry point**

Replace the whole of `app/Services/Finance/ReceiptRegistration.php` with:

```php
<?php

namespace App\Services\Finance;

use App\Models\BranchRegistration;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\Transaction;
use App\Services\Player\RegistrationDisplay;
use Illuminate\Support\Collection;

/**
 * Which registration a printed receipt names: the branch of the subscription it
 * settles when that subscription has exactly one; a group uses it only if all
 * its subscription lines share it; otherwise the main registration. The
 * payments statement (PaymentsStatementData) follows the same rule.
 */
class ReceiptRegistration
{
    /** @param  Collection<int, Transaction>  $lines  every transaction on the paper */
    public function shown(Player $player, Collection $lines): ?BranchRegistration
    {
        return $this->forSubscriptions($player, $lines->pluck('player_subscription_id'));
    }

    /**
     * The same rule for a paper that lists obligations directly.
     *
     * @param  iterable<int, int|null>  $subscriptionIds  player_subscriptions ids on the paper
     */
    public function forSubscriptions(Player $player, iterable $subscriptionIds): ?BranchRegistration
    {
        return RegistrationDisplay::make()->shown($player, $this->sharedBranch(collect($subscriptionIds)));
    }

    /**
     * A line with no subscription (the donation of what was paid beyond them) has
     * no say. A line whose subscription was deleted, or spans several branches, does.
     *
     * @param  Collection<int, int|null>  $subscriptionIds
     */
    private function sharedBranch(Collection $subscriptionIds): ?int
    {
        $ids = $subscriptionIds->filter()->unique();
        if ($ids->isEmpty()) {
            return null;
        }

        $branches = PlayerSubscription::with('subscription.branches:id')->whereKey($ids->all())->get()
            ->map(function (PlayerSubscription $line) {
                $own = $line->subscription?->branches;

                return $own !== null && $own->count() === 1 ? (int) $own->first()->id : null;
            });

        return $branches->count() === $ids->count() && $branches->unique()->count() === 1 ? $branches->first() : null;
    }
}
```

- [ ] **Step 4: Create the data service**

Create `app/Services/Finance/PaymentsStatementData.php`:

```php
<?php

namespace App\Services\Finance;

use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Pdf\ClubHeader;
use App\Support\UiLang;
use Illuminate\Database\Eloquent\Collection;

/**
 * Everything the payments statement (كشف الدفعات, pdf.payments-statement-ticket)
 * shows: several of a player's subscriptions on one 80 mm ticket, each with its
 * live payments by date. Not a receipt (owner, 2026-12-18): nothing is logged
 * and no verify code is printed, so ReceiptPrinter is never called.
 */
class PaymentsStatementData
{
    public function __construct(private readonly ReceiptRegistration $registrations) {}

    /**
     * @param  Collection<int, PlayerSubscription>  $lines  the player's ticked obligations, in print order
     * @return array<string, mixed>
     */
    public function build(Player $player, Collection $lines, ?User $printedBy): array
    {
        $player->loadMissing(['category', 'registrations.branch', 'registrations.category']);
        // A cancelled payment is archived, and never counts, as everywhere else in the books.
        $lines->load(['payments' => fn ($query) => $query->where('archived', false)->orderBy('transaction_date')->orderBy('id')]);
        $lines->loadMissing('subscription:id,name,year');

        $registration = $this->registrations->forSubscriptions($player, $lines->modelKeys());
        $blocks = $lines->map(fn (PlayerSubscription $line) => $this->block($line))->values()->all();

        return [
            'club' => ClubHeader::data(),
            'player' => $player,
            'branches' => $registration?->branch?->localized_name,
            // A registration with no ID of its own shows none; the player's own only when there is no registration.
            'memberId' => $registration ? $registration->membership_id : $player->membership_id,
            'memberCategory' => ($registration ? $registration->category : $player->category)?->localized_name,
            'date' => now()->format('Y-m-d'),
            'blocks' => $blocks,
            'totalPaid' => round(array_sum(array_column($blocks, 'paid')), 2),
            'totalRemaining' => round(array_sum(array_column($blocks, 'remaining')), 2),
            'printedAt' => now()->format('Y-m-d H:i'),
            'printedBy' => $printedBy?->name,
        ];
    }

    /**
     * One subscription: what is due, each live payment, what was paid and what is left.
     *
     * @return array{label: string, season: ?string, exempt: bool, owed: float, paid: float, remaining: float, payments: list<array{date: ?string, amount: float, method: string}>}
     */
    private function block(PlayerSubscription $line): array
    {
        $paid = round((float) $line->payments->sum('amount'), 2);
        $owed = (float) $line->net_owed;
        $exempt = $line->isExempt();

        return [
            'label' => trim((string) ($line->label ?: $line->subscription?->name)) ?: __('Subscription'),
            'season' => $line->year ? Subscription::seasonLabel((int) $line->year) : null,
            'exempt' => $exempt,
            'owed' => $owed,
            'paid' => $paid,
            'remaining' => $exempt ? 0.0 : round(max(0.0, $owed - $paid), 2),
            'payments' => $line->payments->map(fn (Transaction $payment) => [
                'date' => $payment->transaction_date?->format('Y-m-d'),
                'amount' => (float) $payment->amount,
                'method' => $payment->payment_method
                    ? UiLang::get(strtolower((string) $payment->payment_method), (string) $payment->payment_method)
                    : '—',
            ])->values()->all(),
        ];
    }
}
```

- [ ] **Step 5: Create the controller**

Create `app/Http/Controllers/PlayerPaymentsStatementController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\Player;
use App\Services\Finance\PaymentsStatementData;
use App\Services\Pdf\PdfService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;

/**
 * The payments statement (كشف الدفعات): the ticked subscriptions of one player
 * and their payments on one 80 mm ticket. Transactions → view, like a single
 * ticket (config/permissions.php). Not a receipt: never logged.
 */
class PlayerPaymentsStatementController extends Controller
{
    public function __construct(
        private readonly PdfService $pdf,
        private readonly PaymentsStatementData $data,
    ) {}

    public function __invoke(Request $request, Player $player): Response
    {
        $ids = collect(Arr::wrap($request->query('subs')))
            ->map(fn ($id) => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))
            ->filter()
            ->unique()
            ->values();
        abort_if($ids->isEmpty(), 404);

        // Every id must be one of this player's obligations: one stranger and nothing prints.
        $lines = $player->playerSubscriptions()
            ->whereKey($ids->all())
            ->with('subscription:id,name,year')
            ->orderBy('year')
            ->orderBy('id')
            ->get();
        abort_if($lines->count() !== $ids->count(), 404);

        $rtl = app()->getLocale() === 'ar';
        $html = view('pdf.payments-statement-ticket', [
            ...$this->data->build($player, $lines, $request->user()),
            'rtl' => $rtl,
        ])->render();

        return $this->pdf->streamRoll($html, "payments-statement-{$player->id}.pdf", $rtl);
    }
}
```

- [ ] **Step 6: Register the route and its permission**

In `routes/web.php`, add the import between the existing two lines:

```php
use App\Http\Controllers\PlayerMergeController;
use App\Http\Controllers\PlayerPaymentsStatementController;
use App\Http\Controllers\PlayerPrintController;
```

In `routes/web.php`, right after this existing line:

```php
    Route::delete('/players/{player}/subscriptions/{playerSubscription}', [PlayerSubscriptionController::class, 'destroy'])->name('players.subscriptions.destroy');
```

add:

```php
    // Payments statement: the ticked subscriptions' payments on one 80 mm ticket. Transactions → view (config/permissions.php).
    Route::get('/players/{player}/payments-statement', PlayerPaymentsStatementController::class)->name('players.payments-statement');
```

In `config/permissions.php`, replace:

```php
        // Printing a ticket or checking a paper receipt only reads (the print log is a side record).
        'transactions.ticket' => ['transactions', 'view'],
```

with:

```php
        // Printing a ticket or checking a paper receipt only reads (the print log is a side record).
        'transactions.ticket' => ['transactions', 'view'],
        // The payments statement of ticked subscriptions is the same money as a ticket: Transactions → view,
        // never the players module (money gate, docs/superpowers/specs/2026-12-14-money-gate-design.md).
        'players.payments-statement' => ['transactions', 'view'],
```

- [ ] **Step 7: Extract the ticket club block into a partial**

Create `resources/views/pdf/partials/ticket-club.blade.php`:

```blade
{{-- The club block at the top of an 80 mm ticket (pdf.receipt-ticket, pdf.payments-statement-ticket).
     Uses the page's .club and .small styles. --}}
@if (!empty($club['logo']))
    <img src="{{ $club['logo'] }}" style="width:16mm; height:16mm;"><br>
@endif
<div class="club">{{ $club['name'] }}</div>
@if (!empty($club['address']))
    <div class="small">{{ $club['address'] }}</div>
@endif
@if (!empty($club['phone']))
    <div class="small">{{ $club['phone'] }}</div>
@endif
```

In `resources/views/pdf/receipt-ticket.blade.php`, replace:

```blade
    <div class="center">
        @if (!empty($club['logo']))
            <img src="{{ $club['logo'] }}" style="width:16mm; height:16mm;"><br>
        @endif
        <div class="club">{{ $club['name'] }}</div>
        @if (!empty($club['address']))
            <div class="small">{{ $club['address'] }}</div>
        @endif
        @if (!empty($club['phone']))
            <div class="small">{{ $club['phone'] }}</div>
        @endif
        @if ($branches)
```

with:

```blade
    <div class="center">
        @include('pdf.partials.ticket-club', ['club' => $club])
        @if ($branches)
```

- [ ] **Step 8: Create the statement blade**

Create `resources/views/pdf/payments-statement-ticket.blade.php`:

```blade
{{-- 80mm payments statement (كشف الدفعات): several subscriptions and their payments on one ticket.
     Not a receipt: no print log, no verify code, no ORIGINAL/DUPLICATA. Black only, like pdf.receipt-ticket. --}}
@php
    $money = fn ($value) => number_format((float) $value, 2).' '.$club['currency'];
    // mPDF mirrors the tables only from <body dir>; values then sit at the far end of the line.
    $end = $rtl ? 'left' : 'right';
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-size: 8.5pt; color: #000; }
        .center { text-align: center; }
        .club { font-size: 11pt; font-weight: bold; }
        .small { font-size: 7pt; }
        .branch { font-size: 8.5pt; font-weight: bold; margin-top: 1mm; }
        .title { font-size: 11pt; font-weight: bold; margin-top: 2mm; }
        .notice { border: 0.4mm solid #000; padding: 0.6mm 2mm; font-weight: bold; font-size: 8pt; }
        .rule { border-top: 0.3mm dashed #000; margin: 1.6mm 0; height: 0; }
        .rule-strong { border-top: 0.5mm solid #000; margin: 1.6mm 0; height: 0; }
        table.rows { width: 100%; border-collapse: collapse; }
        table.rows td { padding: 0.5mm 0; vertical-align: top; }
        table.rows td.value { font-weight: bold; }
        table.total td { font-size: 10pt; font-weight: bold; padding: 0.5mm 0; }
    </style>
</head>
<body dir="{{ $rtl ? 'rtl' : 'ltr' }}">
    <div class="center">
        @include('pdf.partials.ticket-club', ['club' => $club])
        @if ($branches)
            <div class="branch">{{ __('Branch') }}: {{ $branches }}</div>
        @endif

        <div class="title">{{ __('Payments statement') }}</div>
        <div style="margin-top:1mm;">
            <span class="notice">{{ __('This statement is not a receipt.') }}</span>
        </div>
    </div>

    <div class="rule-strong"></div>

    <table class="rows">
        <tr><td>{{ __('Date') }}</td><td class="value" align="{{ $end }}"><bdo dir="ltr">{{ $date }}</bdo></td></tr>
    </table>

    <div class="rule"></div>
    <table class="rows">
        <tr><td colspan="2" style="font-weight:bold; font-size:9.5pt;">{{ $player->fullname }}</td></tr>
        @if ($memberId)
            <tr><td>{{ __('Membership No.') }}</td><td class="value" align="{{ $end }}">{{ $memberId }}</td></tr>
        @endif
        @if ($memberCategory)
            <tr><td>{{ __('Category') }}</td><td class="value" align="{{ $end }}">{{ $memberCategory }}</td></tr>
        @endif
    </table>

    @foreach ($blocks as $block)
        <div class="rule"></div>
        <table class="rows">
            <tr><td colspan="2" style="font-weight:bold;">{{ $block['label'] }}</td></tr>
            @if ($block['season'])
                <tr><td>{{ __('Season') }}</td><td class="value" align="{{ $end }}">{{ $block['season'] }}</td></tr>
            @endif
            @if ($block['exempt'])
                <tr><td>{{ __('Status') }}</td><td class="value" align="{{ $end }}">{{ __('Exempt') }}</td></tr>
            @else
                <tr><td>{{ __('Amount due') }}</td><td class="value" align="{{ $end }}">{{ $money($block['owed']) }}</td></tr>
            @endif
            @forelse ($block['payments'] as $payment)
                <tr><td><bdo dir="ltr">{{ $payment['date'] }}</bdo> · {{ $payment['method'] }}</td><td align="{{ $end }}">{{ $money($payment['amount']) }}</td></tr>
            @empty
                <tr><td colspan="2" class="small">{{ __('No payments yet') }}</td></tr>
            @endforelse
            <tr><td>{{ __('Paid to date') }}</td><td class="value" align="{{ $end }}">{{ $money($block['paid']) }}</td></tr>
            @unless ($block['exempt'])
                <tr><td>{{ __('Remaining') }}</td><td class="value" align="{{ $end }}">{{ $block['remaining'] > 0 ? $money($block['remaining']) : __('Fully paid') }}</td></tr>
            @endunless
        </table>
    @endforeach

    <div class="rule-strong"></div>
    <table class="rows total">
        <tr><td>{{ __('Total paid') }}</td><td align="{{ $end }}">{{ $money($totalPaid) }}</td></tr>
        <tr><td>{{ __('Total remaining') }}</td><td align="{{ $end }}">{{ $money($totalRemaining) }}</td></tr>
    </table>
    <div class="rule-strong"></div>

    <table class="rows small">
        <tr><td>{{ __('Printed at') }}</td><td class="value" align="{{ $end }}"><bdo dir="ltr">{{ $printedAt }}</bdo></td></tr>
        <tr><td>{{ __('Printed by') }}</td><td class="value" align="{{ $end }}">{{ $printedBy ?? '—' }}</td></tr>
    </table>
</body>
</html>
```

- [ ] **Step 9: Add the PDF strings (ar, fr)**

In `lang/ar.json`, replace:

```json
    "Keep this receipt. It can be checked at the club with its code.": "احتفظ بهذا الوصل، يمكن التحقق منه في النادي بواسطة رمزه.",
```

with:

```json
    "Keep this receipt. It can be checked at the club with its code.": "احتفظ بهذا الوصل، يمكن التحقق منه في النادي بواسطة رمزه.",
    "Payments statement": "كشف الدفعات",
    "This statement is not a receipt.": "هذا الكشف ليس وصل دفع.",
    "No payments yet": "لا توجد دفعات بعد",
    "Total paid": "إجمالي المدفوع",
    "Total remaining": "إجمالي المتبقي",
```

In `lang/fr.json`, replace:

```json
    "Keep this receipt. It can be checked at the club with its code.": "Conservez ce reçu. Il peut être vérifié au club grâce à son code.",
```

with:

```json
    "Keep this receipt. It can be checked at the club with its code.": "Conservez ce reçu. Il peut être vérifié au club grâce à son code.",
    "Payments statement": "Relevé des paiements",
    "This statement is not a receipt.": "Ce relevé n'est pas un reçu.",
    "No payments yet": "Aucun paiement pour l'instant",
    "Total paid": "Total payé",
    "Total remaining": "Total restant",
```

(`lang/en.json` is unchanged: the English key is the text.)

- [ ] **Step 10: Run the statement tests**

Run: `cd /d/irnb-p1 && php artisan test --filter=PaymentsStatementTest`
Expected: PASS (4 tests).

- [ ] **Step 11: Pin the shared branch rule for the statement**

In `tests/Feature/Registrations/ReceiptRegistrationTest.php`, add these imports next to the existing ones:

```php
use App\Services\Finance\PaymentsStatementData;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
```

and add this test after `no_branch_or_two_branches_show_the_main_registration()`:

```php
    #[Test]
    public function the_payments_statement_names_the_registration_by_the_same_rule(): void
    {
        $player = $this->bothWithIds();
        $swim = $this->owed($player, [$this->swim]);
        $foot = $this->owed($player, [$this->foot]);
        $statement = fn (PlayerSubscription ...$lines) => app(PaymentsStatementData::class)
            ->build($player->fresh(), new EloquentCollection($lines), null);

        // Only swimming ticked: the swimming registration.
        $this->assertShows($statement($swim), 'Swimming', 'U15', 'SW-2020-00001');
        // Two branches ticked: the main registration.
        $this->assertShows($statement($swim, $foot), 'Football', 'Senior', $player->registrationIn($this->foot->id)->membership_id);
    }
```

- [ ] **Step 12: Run the receipt tests (no regression from the refactor and the partial)**

Run: `cd /d/irnb-p1 && php artisan test --filter='ReceiptRegistrationTest|ReceiptPrintTest|MultiSubscriptionPaymentTest|PaymentsStatementTest'`
Expected: PASS, no failures.

- [ ] **Step 13: Style**

Run: `cd /d/irnb-p1 && vendor/bin/pint app/Services/Finance/PaymentsStatementData.php app/Services/Finance/ReceiptRegistration.php app/Http/Controllers/PlayerPaymentsStatementController.php config/permissions.php tests/Feature/PaymentsStatementTest.php tests/Feature/Registrations/ReceiptRegistrationTest.php`
Expected: files fixed or `PASS`. If pint changed anything, re-run Step 12.

- [ ] **Step 14: Commit**

```bash
cd /d/irnb-p1 && git add app/Services/Finance/PaymentsStatementData.php app/Services/Finance/ReceiptRegistration.php app/Http/Controllers/PlayerPaymentsStatementController.php routes/web.php config/permissions.php resources/views/pdf/payments-statement-ticket.blade.php resources/views/pdf/partials/ticket-club.blade.php resources/views/pdf/receipt-ticket.blade.php lang/ar.json lang/fr.json tests/Feature/PaymentsStatementTest.php tests/Feature/Registrations/ReceiptRegistrationTest.php
git commit -m "feat(finance): payments statement, several subscriptions on one 80 mm ticket

GET players/{player}/payments-statement?subs[]=... prints each ticked
subscription with its live payments by date, paid and left, then the
totals. Transactions -> view; another player's subscription is a 404.
Not a receipt: no print log, no verify code. The ticket club block is now
a shared partial; ReceiptRegistration::forSubscriptions keeps the branch rule.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Player page — tick subscriptions and print the statement

**Files:**
- Create: `resources/js/lib/paymentsStatement.js`
- Create: `tests/js/paymentsStatement.test.mjs`
- Modify: `resources/js/Pages/Players/Show.vue` (script after `const subscriptions = computed(...)`, subscriptions card header, phone list, desktop table)
- Modify: `resources/js/i18n/ar.json`, `resources/js/i18n/en.json`, `resources/js/i18n/fr.json` (two keys)

**Interfaces:**
- Consumes: route `players.payments-statement` (Task 1). Called as `route('players.payments-statement', { player: <id>, subs: [<player_subscription id>, …] })`, which Ziggy turns into `?subs[0]=…&subs[1]=…`. It needs `can('transactions', 'view')`. Existing Show.vue bindings: `props.player.id`, `subscriptions` (computed list of `player_subscriptions`, each with `id`), `can`, `t`, `isPhone`, `watch`, `ref`, `computed`, `IconButton` (props `href`, `external`, `icon`, `label`, `size`; with `href` null it renders a `<button>` that accepts `disabled`), `PhoneCardList` (props `selected: Array|null`, `selectLabel: Function`; emits `toggle(key)`).
- Produces:
  - `syncTicked(ticked: number[], previousIds: number[], currentIds: number[]): number[]`. Ids still on screen keep their tick. Ids that are new come in ticked. Ids that are gone drop out.
  - `statementSubs(ticked: number[], currentIds: number[]): number[]`. The ticked ids, in the order of the rows on screen.
  - i18n keys `receipts.print_statement` and `receipts.statement_row`.
  - `data-help="player-subs-print"` on the print button, for a later help screenshot.

- [ ] **Step 1: Write the failing JS test**

Create `tests/js/paymentsStatement.test.mjs`:

```js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { statementSubs, syncTicked } from '../../resources/js/lib/paymentsStatement.js';

test('a new row comes in ticked, a gone row drops out, an untick is kept', () => {
    // 3 was unticked by the user; 1 was removed; 4 was just assigned.
    assert.deepEqual(syncTicked([1, 2], [1, 2, 3], [2, 3, 4]), [2, 4]);
});

test('the same rows again keep the choice', () => {
    assert.deepEqual(syncTicked([1], [1, 2], [1, 2]), [1]);
    assert.deepEqual(syncTicked([], [1, 2], [1, 2]), []);
});

test('the statement lists the ticked rows in screen order', () => {
    assert.deepEqual(statementSubs([3, 1], [1, 2, 3]), [1, 3]);
    assert.deepEqual(statementSubs([], [1, 2]), []);
    assert.deepEqual(statementSubs([9], [1, 2]), []);
});
```

- [ ] **Step 2: Run it to verify it fails**

Run: `cd /d/irnb-p1 && node --test tests/js/paymentsStatement.test.mjs`
Expected: FAIL with `Cannot find module` (resources/js/lib/paymentsStatement.js).

- [ ] **Step 3: Write the module**

Create `resources/js/lib/paymentsStatement.js`:

```js
/**
 * Which subscriptions go on the payments statement (player page). Every row
 * starts ticked (owner decision 2026-12-18). When the rows change (one
 * assigned, one removed), a new row comes in ticked, a removed row drops out,
 * and the user's other ticks stay as they were.
 *
 * @param {number[]} ticked       ids ticked now
 * @param {number[]} previousIds  the rows before the change
 * @param {number[]} currentIds   the rows now
 * @returns {number[]}
 */
export function syncTicked(ticked, previousIds, currentIds) {
    const before = new Set(previousIds);
    const kept = new Set(ticked);

    return currentIds.filter((id) => kept.has(id) || !before.has(id));
}

/**
 * The ids sent to the statement: the ticked rows, in the order they show.
 *
 * @param {number[]} ticked
 * @param {number[]} currentIds
 * @returns {number[]}
 */
export function statementSubs(ticked, currentIds) {
    const kept = new Set(ticked);

    return currentIds.filter((id) => kept.has(id));
}
```

- [ ] **Step 4: Run it to verify it passes**

Run: `cd /d/irnb-p1 && node --test tests/js/paymentsStatement.test.mjs`
Expected: PASS (3 tests).

- [ ] **Step 5: Add the i18n keys (same place in all three files)**

In each of `resources/js/i18n/ar.json`, `en.json` and `fr.json`, insert the `receipts.print_statement` line directly after the existing `"receipts.print_a4": …,` line. Insert the `receipts.statement_row` line directly after the existing `"receipts.printed": …,` line.

`ar.json`:

```json
    "receipts.print_statement": "طباعة الدفعات",
```
```json
    "receipts.statement_row": "ضمّه إلى كشف الدفعات",
```

`en.json`:

```json
    "receipts.print_statement": "Print payments",
```
```json
    "receipts.statement_row": "Include in the payments statement",
```

`fr.json`:

```json
    "receipts.print_statement": "Imprimer les paiements",
```
```json
    "receipts.statement_row": "Inclure dans le relevé des paiements",
```

- [ ] **Step 6: Script — tick state and the statement link**

In `resources/js/Pages/Players/Show.vue`, add the import next to the other `@/lib` imports. Replace:

```js
import { paymentMethodOptions, paymentStatusColor } from '@/lib/statusLabels';
```

with:

```js
import { paymentMethodOptions, paymentStatusColor } from '@/lib/statusLabels';
import { statementSubs, syncTicked } from '@/lib/paymentsStatement';
```

Then replace:

```js
const subscriptions = computed(() => props.player?.player_subscriptions ?? []);
```

with:

```js
const subscriptions = computed(() => props.player?.player_subscriptions ?? []);

// Payments statement (كشف الدفعات): every subscription starts ticked; one
// print button sends the ticked ones (owner decision 2026-12-18). Same right
// as a single ticket: Transactions → view.
const canPrintStatement = computed(() => can('transactions', 'view'));
const subscriptionIds = computed(() => subscriptions.value.map((sub) => sub.id));
const statementTicked = ref([...subscriptionIds.value]);
watch(subscriptionIds, (ids, previous) => {
    statementTicked.value = syncTicked(statementTicked.value, previous ?? [], ids);
});
const statementIds = computed(() => statementSubs(statementTicked.value, subscriptionIds.value));
const allStatementTicked = computed(() => subscriptionIds.value.length > 0 && statementIds.value.length === subscriptionIds.value.length);
const statementHref = computed(() => (statementIds.value.length
    ? route('players.payments-statement', { player: props.player.id, subs: statementIds.value })
    : null));
function toggleStatementAll() {
    statementTicked.value = allStatementTicked.value ? [] : [...subscriptionIds.value];
}
function toggleStatement(id) {
    statementTicked.value = statementTicked.value.includes(id)
        ? statementTicked.value.filter((ticked) => ticked !== id)
        : [...statementTicked.value, id];
}
```

- [ ] **Step 7: Card header — the print button**

In the subscriptions card header, replace:

```vue
                    <div class="flex items-center gap-2">
                        <IconButton v-if="can('subscriptions', 'edit')" icon="money" :label="t('assign_subscription')" variant="primary" size="sm" @click="showAssignSubModal = true" />
```

with:

```vue
                    <div class="flex items-center gap-2">
                        <!-- No href when nothing is ticked: a disabled button instead of a dead link. -->
                        <IconButton v-if="canPrintStatement && subscriptions.length" :href="statementHref" external target="_blank" icon="print" :label="t('receipts.print_statement')" size="sm" :disabled="!statementHref" data-help="player-subs-print" />
                        <IconButton v-if="can('subscriptions', 'edit')" icon="money" :label="t('assign_subscription')" variant="primary" size="sm" @click="showAssignSubModal = true" />
```

- [ ] **Step 8: Phone cards — a checkbox per card and a select-all row**

Replace:

```vue
                <PhoneCardList v-else-if="isPhone" bare :items="subscriptions">
```

with:

```vue
                <template v-else-if="isPhone">
                <label v-if="canPrintStatement" class="flex items-center gap-3 border-b border-slate-100 px-4 py-2 text-sm text-slate-600 dark:border-slate-800 dark:text-slate-300">
                    <input type="checkbox" :checked="allStatementTicked" @change="toggleStatementAll"
                        class="h-5 w-5 shrink-0 rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                    {{ t('select_all') }}
                </label>
                <PhoneCardList bare :items="subscriptions" :selected="canPrintStatement ? statementTicked : null" :select-label="() => t('receipts.statement_row')" @toggle="toggleStatement">
```

Then close the wrapper. Replace this (it is unique: `askRemoveSub(item)` appears only in the subscriptions phone list):

```vue
                        <IconButton icon="trash" :label="t('remove')" variant="danger" plain size="sm" icon-only @click="askRemoveSub(item)" />
                    </template>
                </PhoneCardList>
```

with:

```vue
                        <IconButton icon="trash" :label="t('remove')" variant="danger" plain size="sm" icon-only @click="askRemoveSub(item)" />
                    </template>
                </PhoneCardList>
                </template>
```

- [ ] **Step 9: Desktop table — checkbox column**

Replace:

```vue
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('subscription') }}</th>
```

with:

```vue
                                <th v-if="canPrintStatement" class="w-10 px-4 py-3">
                                    <input type="checkbox" :checked="allStatementTicked" :aria-label="t('select_all')" @change="toggleStatementAll"
                                        class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                                </th>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('subscription') }}</th>
```

Then replace:

```vue
                            <tr v-for="(sub, subIndex) in subscriptions" :key="sub.id">
                                <td class="px-4 py-3 text-sm text-slate-700 dark:text-slate-200">
```

with:

```vue
                            <tr v-for="(sub, subIndex) in subscriptions" :key="sub.id">
                                <td v-if="canPrintStatement" class="w-10 px-4 py-3">
                                    <input type="checkbox" :checked="statementTicked.includes(sub.id)" :aria-label="t('receipts.statement_row')" @change="toggleStatement(sub.id)"
                                        class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                                </td>
                                <td class="px-4 py-3 text-sm text-slate-700 dark:text-slate-200">
```

- [ ] **Step 10: Verify JS, i18n and build**

Run: `cd /d/irnb-p1 && npm run test:js && npm run i18n:check && npm run build`
Expected: all JS tests PASS, i18n check OK, build succeeds with no Vue compile error.

- [ ] **Step 11: The player page still renders**

Run: `cd /d/irnb-p1 && php artisan test --filter='PlayersMoneyGateTest|PlayerPaymentFlowTest|PaymentsStatementTest'`
Expected: PASS (these render `Players/Show` with money props).

- [ ] **Step 12: Commit**

```bash
cd /d/irnb-p1 && git add resources/js/lib/paymentsStatement.js tests/js/paymentsStatement.test.mjs resources/js/Pages/Players/Show.vue resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json
git commit -m "feat(players): tick subscriptions and print their payments on one ticket

Checkbox per subscription (table and phone cards), all ticked on load, a
select-all box, and a Print payments button (Transactions -> view) that
opens the payments statement for the ticked rows. Disabled when none is
ticked; per-payment tickets in the history are unchanged.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: Help Center — mention the statement in the receipts article (ar + fr/en)

**Files:**
- Modify: `resources/help/ar/subscriptions/receipts.md`
- Modify: `resources/help/fr/subscriptions/receipts.md`
- Modify: `resources/help/en/subscriptions/receipts.md`

**Interfaces:**
- Consumes: UI labels from Task 2: `receipts.print_statement` (ar «طباعة الدفعات», fr «Imprimer les paiements», en "Print payments") and the card title `subscriptions` (ar «الاشتراكات», fr «Abonnements», en "Subscriptions"). Also the PDF title "Payments statement" (ar «كشف الدفعات», fr «Relevé des paiements»).
- Produces: one extra `:::tip` per article and extra keywords. No new `::figure`: a figure needs light and dark screenshots in all three locales, or `help:check` fails (see the report note).

- [ ] **Step 1: Arabic**

In `resources/help/ar/subscriptions/receipts.md`, replace the keywords line:

```
keywords: [وصل, إيصال, طباعة, تذكرة, 80 مم, A4, نسخة, أصلي, رمز التحقق, QR, التحقق من وصل, وصل مزور]
```

with:

```
keywords: [وصل, إيصال, طباعة, تذكرة, 80 مم, A4, نسخة, أصلي, رمز التحقق, QR, التحقق من وصل, وصل مزور, كشف الدفعات, كل الدفعات]
```

At the very end of the file (after the last `:::` of the digits tip), add a blank line and then:

```
:::tip
تريد كل دفعات اللاعب في تذكرة واحدة؟ في صفحته، في بطاقة «الاشتراكات»، على كل اشتراك علامة. أزل العلامة عمّا لا تريده، ثم اضغط زر الطابعة «طباعة الدفعات» في أعلى البطاقة. تفتح تذكرة «كشف الدفعات» (80 مم) في نافذة جديدة: لكل اشتراك المبلغ المستحق، وكل دفعة بتاريخها، والمدفوع والمتبقي. هذا الكشف ليس وصلًا: لا رمز تحقق فيه، ولا يُحسب نسخة.
:::
```

- [ ] **Step 2: French**

In `resources/help/fr/subscriptions/receipts.md`, replace:

```
keywords: [reçu, quittance, imprimer, ticket, 80 mm, A4, duplicata, original, code de vérification, QR, vérifier un reçu, faux reçu]
```

with:

```
keywords: [reçu, quittance, imprimer, ticket, 80 mm, A4, duplicata, original, code de vérification, QR, vérifier un reçu, faux reçu, relevé des paiements, tous les paiements]
```

At the end of the file, add a blank line and then:

```
:::tip
Vous voulez tous les paiements du joueur sur un seul ticket ? Sur sa page, dans la carte « Abonnements », chaque abonnement est coché. Décochez ceux que vous ne voulez pas, puis cliquez sur le bouton imprimante « Imprimer les paiements » en haut de la carte. Le ticket « Relevé des paiements » (80 mm) s'ouvre dans une nouvelle fenêtre : pour chaque abonnement, le montant dû, chaque paiement avec sa date, le payé et le reste. Ce relevé n'est pas un reçu : il n'a pas de code de vérification et ne compte pas comme une copie.
:::
```

- [ ] **Step 3: English**

In `resources/help/en/subscriptions/receipts.md`, replace:

```
keywords: [receipt, print, ticket, 80mm, A4, duplicate, original, verification code, QR, verify receipt, fake receipt]
```

with:

```
keywords: [receipt, print, ticket, 80mm, A4, duplicate, original, verification code, QR, verify receipt, fake receipt, payments statement, all payments]
```

At the end of the file, add a blank line and then:

```
:::tip
Want all of a player's payments on one ticket? On their page, in the “Subscriptions” card, every subscription is ticked. Untick the ones you don't want, then click the printer button “Print payments” at the top of the card. The “Payments statement” ticket (80mm) opens in a new window: for each subscription, the amount due, each payment with its date, what was paid and what is left. This statement is not a receipt: it has no verification code and does not count as a copy.
:::
```

- [ ] **Step 4: Validate the help content**

Run: `cd /d/irnb-p1 && php artisan help:check && php artisan help:check --locale=fr && php artisan help:check --locale=en && php artisan test --filter=HelpContentTest`
Expected: `Help content OK — N article(s).` three times, then the tests PASS.

- [ ] **Step 5: Commit**

```bash
cd /d/irnb-p1 && git add resources/help/ar/subscriptions/receipts.md resources/help/fr/subscriptions/receipts.md resources/help/en/subscriptions/receipts.md
git commit -m "docs(help): the receipts article mentions the payments statement

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Full verification and browser check

**Files:** none changed unless a check fails.

- [ ] **Step 1: Full PHP suite**

Run: `cd /d/irnb-p1 && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`
Expected: all green (no failures, no errors).

- [ ] **Step 2: Lint**

Run: `cd /d/irnb-p1 && vendor/bin/pint --test app/Services/Finance/PaymentsStatementData.php app/Services/Finance/ReceiptRegistration.php app/Http/Controllers/PlayerPaymentsStatementController.php config/permissions.php tests/Feature/PaymentsStatementTest.php tests/Feature/Registrations/ReceiptRegistrationTest.php`
Expected: no style issues. If there are any, run the command without `--test`, re-run Task 1 Step 12, and commit as `style: pint` (with the Co-Authored-By line).

- [ ] **Step 3: Browser check (worktree server; copy players/branches media into the worktree storage first, or photos and logos 404)**

Run `php artisan config:clear` in the worktree (permissions.php changed). Start the worktree app, log in as an admin, and open a player with at least two subscriptions and a few payments, one of them cancelled:
- The subscriptions card shows a checkbox per row, all ticked, and a select-all box ticked. The print button sits in the card header.
- Untick everything: the print button is disabled. Tick one row: the button is enabled.
- Leave two rows ticked and click the button. A new tab opens the 80 mm statement. It shows the club header, «كشف الدفعات», the "not a receipt" line, the player name and membership ID, then each ticked subscription with season, amount due (or «معفى»), its payments by date with the method, paid and remaining, then the totals, printed at and printed by. The cancelled payment is absent. Check it in ar (RTL: amounts on the left) and in fr.
- The per-payment ticket in the transaction history still prints ORIGINAL/DUPLICATA with its code.
- Phone width (320 px): a select-all row above the cards, a checkbox on each card, the header buttons fit. Dark mode: the checkboxes and the select-all row are readable.
- Log in as a user without Transactions → view but with Finance → view: the card shows with no checkboxes and no print button.

- [ ] **Step 4: Report**

Tell the owner P4 is ready to merge, and list what was checked. At deploy, run `php artisan config:cache` (permissions.php changed); there is no migration. The help screenshot of the new button (`data-help="player-subs-print"`) is not taken yet. Merge, push and desktop build happen only on the owner's go.
