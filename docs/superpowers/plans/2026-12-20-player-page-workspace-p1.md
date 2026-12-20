# Player page workspace — Phase 1 (layout) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Turn `/players/{id}` into a sticky player panel + an Overview tab (to-do + tiles) + focused tabs (money, attendance, documents, studies, equipment, profile), with the tab kept in `?tab=`.

**Architecture:** The server adds one `overview` prop (new `App\Services\Player\PlayerOverview`) and names a tab in every redirect/link to the player page (new `App\Support\PlayerTab`). The page keeps today's blocks and moves them, unchanged, into tab panels. New pieces are small single-purpose components: `PlayerPanel`, `PlayerTabBar`, `OverviewTab`, `ProfileDetails`, `EquipmentSection`, plus a pure JS module `lib/playerTabs.js`. Switching tabs is a client-side `router.replace` (Inertia 2.3), no server visit.

**Tech Stack:** Laravel 13, Inertia 2 (`inertiajs/inertia-laravel` ^2.0, `@inertiajs/vue3` 2.3.18), Vue 3 `<script setup>`, Tailwind (dark mode `class`), vue-i18n flat dotted keys, PHPUnit 12, `node --test` for JS libs, Playwright for browser QA and Help Center shots.

**Spec:** `docs/superpowers/specs/2026-12-20-player-page-workspace-design.md` (P1 row of its Phases table). Mockup: `docs/superpowers/specs/2026-12-20-player-page-mockup.html`.

## Global Constraints

- Tab keys and order, exactly: `overview`, `money`, `attendance`, `documents`, `studies`, `equipment`, `profile`. Default `overview`; `overview` is never written in the URL.
- Visibility: `money` = the page's existing `canSeeMoney`; `attendance` = attendance → view **or** games → view; `documents` = `documents` prop not null; `studies` = `player.is_student`; `equipment` = the player has equipment rentals **or** `handouts` prop not null; `overview` and `profile` always.
- The money gate is unchanged: nothing about debt, change or payments appears in `overview` without `canSeeMoney` (docs/superpowers/specs/2026-12-14-money-gate-design.md).
- Panel layouts: computer two columns from Tailwind `xl` (1280 px); below `xl` the panel is a compact header. Phone = below `md` (`useIsPhone`).
- Tab bar: `sticky top-16` below `xl` (the app top bar is `min-h-16`), static at `xl`. No swipe between tabs.
- No CDN / remote resource (desktop runs offline).
- i18n: flat dotted keys in `resources/js/i18n/{ar,fr,en}.json`, inserted (never reorder existing lines); a key segment after an existing message must not be a String method name; `npm run i18n:check` must pass.
- Help Center: every ar change has its fr and en twin; demo data stays Arabic in all languages.
- Git: stage explicit files only (the working tree has unrelated untracked files: `.claude/`, `HANDOFF.md`, `_bmad/`, `*.accdb`, `ASIRAM.png`, `ASIREM-summary…`, `brag-output/`, a PDF). Never push without the owner's explicit OK.
- PHP tests: `php artisan config:clear` first, then `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit …`, then `php artisan config:cache` at the end. Never run two PHPUnit runs at once.
- Every new Vue/JS comment names the spec (`spec 2026-12-20`) where it explains a choice.

---

## File structure

| File | Status | Responsibility |
|---|---|---|
| `app/Support/PlayerTab.php` | create | Tab key constants + `url($player, $tab)` |
| `app/Services/Player/PlayerOverview.php` | create | The `overview` prop: to-do, tiles, badges, per permission |
| `app/Http/Controllers/PlayerController.php` | modify | Send `overview`; reuse money props and the documents checklist |
| `app/Http/Controllers/PlayerTransactionController.php`, `PlayerChangeController.php` | modify | Redirect to `?tab=money` |
| `app/Services/Secretariat/MailSources.php` | modify | Absence-letter link opens `?tab=attendance` |
| `resources/js/lib/playerTabs.js` | create | Pure tab logic: visibility, resolve, URL, keyboard, badges, to-do messages |
| `tests/js/playerTabs.test.mjs` | create | Node tests for the above |
| `resources/js/Pages/Players/Partials/PlayerTabBar.vue` | create | ARIA tab bar with badges, sticky + fade on small screens |
| `resources/js/Pages/Players/Partials/PlayerPanel.vue` | create | Identity, debt, actions, alerts, key facts (3 layouts) |
| `resources/js/Pages/Players/Partials/OverviewTab.vue` | create | «يحتاج انتباهك» + tiles |
| `resources/js/Pages/Players/Partials/ProfileDetails.vue` | create | Personal info list, registrations, emergency + medical (moved from Show.vue) |
| `resources/js/Pages/Players/Partials/EquipmentSection.vue` | create | Equipment card (moved from Show.vue) |
| `resources/js/Pages/Players/Show.vue` | modify | Panel + tab bar + tab panels; modals stay |
| 23 Vue pages linking to the player page | modify | Pass `tab` in `route('players.show', …)` |
| `resources/js/i18n/{ar,fr,en}.json` | modify | `player_page.*` keys |
| `resources/help/{ar,fr,en}/…` (13 articles), `resources/help/shots.js`, `public/help-shots/**` | modify | Help Center text, shot URLs/anchors, retaken shots |
| `tests/Feature/Players/PlayerTabRedirectTest.php`, `PlayerOverviewTest.php`, `PlayerPageDeepLinksTest.php` | create | Feature tests |

---

### Task 1: `PlayerTab` helper and redirects that keep the tab

**Files:**
- Create: `app/Support/PlayerTab.php`
- Modify: `app/Http/Controllers/PlayerTransactionController.php` (lines 120, 152, 172, 178, 188), `app/Http/Controllers/PlayerChangeController.php` (lines 32, 55), `app/Services/Secretariat/MailSources.php` (line 161)
- Modify tests that assert the old redirect: `tests/Feature/ActivityMoneyEventsTest.php:373`, `tests/Feature/ChangeOwed/ChangeApplyTest.php:47`, `tests/Feature/ChangeOwed/ChangeGiveBackTest.php:56`, `tests/Feature/ClosedSeasonLockTest.php:95`, `tests/Feature/MoneyGate/PlayersMoneyGateTest.php:233`, `tests/Feature/SubscriptionBillingTest.php:225`, `tests/Feature/TransactionCancelRoutesTest.php:238`
- Test: `tests/Feature/Players/PlayerTabRedirectTest.php`

**Interfaces:**
- Produces: `App\Support\PlayerTab` with constants `OVERVIEW='overview'`, `MONEY='money'`, `ATTENDANCE='attendance'`, `DOCUMENTS='documents'`, `STUDIES='studies'`, `EQUIPMENT='equipment'`, `PROFILE='profile'`, `ALL` (list in that order), and `public static function url(Player|int $player, string $tab = self::OVERVIEW): string`.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\Players;

use App\Services\Finance\PlayerChangeLedger;
use App\Support\PlayerTab;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

/** Spec 2026-12-20 §4: a money action on the player page brings the user back to the money tab. */
class PlayerTabRedirectTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    #[Test]
    public function the_overview_url_carries_no_tab_and_the_others_do(): void
    {
        $this->assertSame(route('players.show', 7), PlayerTab::url(7));
        $this->assertSame(route('players.show', ['player' => 7, 'tab' => 'money']), PlayerTab::url(7, PlayerTab::MONEY));
        $this->assertSame(['overview', 'money', 'attendance', 'documents', 'studies', 'equipment', 'profile'], PlayerTab::ALL);
    }

    #[Test]
    public function a_payment_returns_to_the_money_tab(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);

        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500])
            ->assertRedirect(PlayerTab::url($player, PlayerTab::MONEY));
    }

    #[Test]
    public function giving_change_back_returns_to_the_money_tab(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500])->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('players.change.give-back', $player), ['amount' => 100])
            ->assertRedirect(PlayerTab::url($player, PlayerTab::MONEY));
        $this->assertSame(400.0, (float) app(PlayerChangeLedger::class)->summary($player)['total']);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Players/PlayerTabRedirectTest.php`
Expected: FAIL — `Class "App\Support\PlayerTab" not found`.

- [ ] **Step 3: Create `app/Support/PlayerTab.php`**

```php
<?php

namespace App\Support;

use App\Models\Player;

/**
 * The player page's tabs (spec 2026-12-20 §2): the key a link or a redirect
 * puts in ?tab= so the page opens where the user was working. The overview is
 * the default and is never written in the URL.
 */
final class PlayerTab
{
    public const OVERVIEW = 'overview';

    public const MONEY = 'money';

    public const ATTENDANCE = 'attendance';

    public const DOCUMENTS = 'documents';

    public const STUDIES = 'studies';

    public const EQUIPMENT = 'equipment';

    public const PROFILE = 'profile';

    /** Display order of the tab bar. */
    public const ALL = [self::OVERVIEW, self::MONEY, self::ATTENDANCE, self::DOCUMENTS, self::STUDIES, self::EQUIPMENT, self::PROFILE];

    /** The player page's URL, opened on $tab. */
    public static function url(Player|int $player, string $tab = self::OVERVIEW): string
    {
        $id = $player instanceof Player ? $player->getKey() : $player;

        return $tab === self::OVERVIEW
            ? route('players.show', $id)
            : route('players.show', ['player' => $id, 'tab' => $tab]);
    }
}
```

- [ ] **Step 4: Point the money redirects at the money tab**

In `app/Http/Controllers/PlayerTransactionController.php` add `use App\Support\PlayerTab;` and replace each of the five `redirect()->route('players.show', $player)` (lines 120, 152, 172, 178, 188) with `redirect()->to(PlayerTab::url($player, PlayerTab::MONEY))`, keeping each `->with(...)` exactly as it is. Example (line 120):

```php
        return redirect()->to(PlayerTab::url($player, PlayerTab::MONEY))
            ->with('success', 'flash.payment_recorded');
```

Same in `app/Http/Controllers/PlayerChangeController.php` (lines 32 and 55), with `use App\Support\PlayerTab;`:

```php
        return redirect()->to(PlayerTab::url($player, PlayerTab::MONEY))->with('success', 'flash.change_given_back');
```

```php
        return redirect()->to(PlayerTab::url($player, PlayerTab::MONEY))->with('success', 'flash.change_applied');
```

Do **not** change `PlayerController` (store/update → overview) or `PlayerMergeController` (→ overview).

- [ ] **Step 5: The absence letter opens the attendance tab**

In `app/Services/Secretariat/MailSources.php` line 161, add `use App\Support\PlayerTab;` and change:

```php
            MailEntry::SOURCE_ABSENCE_LETTER => PlayerTab::url($id, PlayerTab::ATTENDANCE),
```

- [ ] **Step 6: Run the new test**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Players/PlayerTabRedirectTest.php`
Expected: PASS (3 tests).

- [ ] **Step 7: Update the seven old assertions**

In each file below, replace `->assertRedirect(route('players.show', $player))` with `->assertRedirect(PlayerTab::url($player, PlayerTab::MONEY))` and add `use App\Support\PlayerTab;` to the file's imports:
`tests/Feature/ActivityMoneyEventsTest.php:373`, `tests/Feature/ChangeOwed/ChangeApplyTest.php:47`, `tests/Feature/ChangeOwed/ChangeGiveBackTest.php:56`, `tests/Feature/ClosedSeasonLockTest.php:95`, `tests/Feature/MoneyGate/PlayersMoneyGateTest.php:233`, `tests/Feature/SubscriptionBillingTest.php:225`, `tests/Feature/TransactionCancelRoutesTest.php:238`.
Leave `tests/Feature/PlayerMergePageTest.php` as is (merge returns to the overview).

Then run: `grep -rn "SOURCE_ABSENCE_LETTER\|absence_letter" tests | head` and update any test that compares the absence-letter link to `route('players.show', …)` in the same way with `PlayerTab::ATTENDANCE`.

- [ ] **Step 8: Run the touched tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "PlayerTabRedirect|ActivityMoneyEvents|ChangeApply|ChangeGiveBack|ClosedSeasonLock|PlayersMoneyGate|SubscriptionBilling|TransactionCancelRoutes|PlayerMergePage|MailSource|MailRegister"`
Expected: OK, 0 failures.

- [ ] **Step 9: Pint and commit**

```bash
vendor/bin/pint app/Support/PlayerTab.php app/Http/Controllers/PlayerTransactionController.php app/Http/Controllers/PlayerChangeController.php app/Services/Secretariat/MailSources.php tests/Feature/Players/PlayerTabRedirectTest.php
git add app/Support/PlayerTab.php app/Http/Controllers/PlayerTransactionController.php app/Http/Controllers/PlayerChangeController.php app/Services/Secretariat/MailSources.php tests/Feature/Players/PlayerTabRedirectTest.php tests/Feature/ActivityMoneyEventsTest.php tests/Feature/ChangeOwed/ChangeApplyTest.php tests/Feature/ChangeOwed/ChangeGiveBackTest.php tests/Feature/ClosedSeasonLockTest.php tests/Feature/MoneyGate/PlayersMoneyGateTest.php tests/Feature/SubscriptionBillingTest.php tests/Feature/TransactionCancelRoutesTest.php
git commit -m "feat(players): money actions return to the player page's money tab"
```
(Add any absence-letter test file changed in Step 7 to `git add`. End the message with the attribution lines the session requires.)

---

### Task 2: `PlayerOverview` service and the `overview` prop

**Files:**
- Create: `app/Services/Player/PlayerOverview.php`
- Modify: `app/Http/Controllers/PlayerController.php` (method `show`, lines 234–331)
- Test: `tests/Feature/Players/PlayerOverviewTest.php`

**Interfaces:**
- Consumes: `PlayerTab` constants (Task 1); `AttendanceStats::players(string $from, string $to, ?int $categoryId, int $playerId, ?int $branchId)` and `AttendanceStats::emptyRow(int $playerId)`; `AtRisk::forPlayer(int $playerId, string $from, string $to, array $row, ?int $branchId)['at_risk']`; `MatchStats::players(int $season, null, null, int $playerId)` rows with `appearances`, `goals`; `Season::current()->startYear`; `DocumentChecklist::forPlayer()` result (top level = main registration: `items[]` with `type.name`, `state`, `counts_missing`; `missing_count`); the controller's money props (`totalDebt`, `changeOwed.total`, `transactions` newest first).
- Produces: Inertia prop `overview` =
  ```
  {
    todo: list<
      {type:'debt', tab:'money', tone:'red', amount:float, name:?string, since:?string(Y-m-d)}
      | {type:'change', tab:'money', tone:'red', amount:float}
      | {type:'documents', tab:'documents', tone:'amber', count:int, names:list<string> (≤3)}
      | {type:'equipment', tab:'equipment', tone:'slate', count:int, overdue:int}
      | {type:'attendance', tab:'attendance', tone:'amber', rate:?float}
      | {type:'injury', tab:'attendance', tone:'amber', since:string, body_part:?string}
    >,  // in this order
    tiles: { debt?: {amount:float, last_payment:?string}, attendance?: {rate:?float, at_risk:bool},
             documents?: {received:int, required:int}, matches?: {appearances:int, goals:int} },
    badges: { money?: float, attendance?: {rate:?float, at_risk:bool}, documents?: int, equipment?: int }
  }
  ```
  `tiles`/`badges` are JSON objects (`(object)` when empty).

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\Players;

use App\Models\DocumentType;
use App\Models\EquipmentCatalog;
use App\Models\EquipmentItem;
use App\Models\InjuryNote;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

/** Spec 2026-12-20 §3: the overview's to-do, tiles and badges, each behind its own right. */
class PlayerOverviewTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    #[Test]
    public function a_debt_is_the_first_to_do_line_with_its_oldest_unpaid_obligation(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $this->changeDebt($player, 'Old season', 1500, 2024);
        $this->changeDebt($player, 'New season', 2000, 2025);

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo.0.type', 'debt')
                ->where('overview.todo.0.tab', 'money')
                ->where('overview.todo.0.amount', fn ($v) => (float) $v === 3500.0)
                ->where('overview.todo.0.name', 'Old season')
                ->where('overview.todo.0.since', fn ($v) => is_string($v) && strlen($v) === 10)
                ->where('overview.tiles.debt.amount', fn ($v) => (float) $v === 3500.0)
                ->where('overview.tiles.debt.last_payment', null)
                ->where('overview.badges.money', fn ($v) => (float) $v === 3500.0));
    }

    #[Test]
    public function change_owed_to_the_player_is_a_money_line(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500])->assertSessionHasNoErrors();

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo.0.type', 'change')
                ->where('overview.todo.0.amount', fn ($v) => (float) $v === 500.0)
                ->where('overview.tiles.debt.last_payment', fn ($v) => is_string($v)));
    }

    #[Test]
    public function without_money_rights_the_overview_holds_no_money(): void
    {
        $player = $this->changePlayer();
        $this->changeDebt($player, 'Season', 2000);
        $viewer = User::factory()->create([
            'privileges' => ['user'], 'is_active' => true, 'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => ['players' => ['view']]])->id,
        ]);

        $this->actingAs($viewer)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', [])
                ->missing('overview.tiles.debt')
                ->missing('overview.tiles.attendance')
                ->missing('overview.tiles.documents')
                ->missing('overview.tiles.matches')
                ->missing('overview.badges.money'));
    }

    #[Test]
    public function missing_required_documents_are_listed_by_name(): void
    {
        DocumentType::create(['code' => 'ovx_doc', 'name' => 'Overview Doc', 'validity' => 'none', 'is_required' => true, 'is_active' => true, 'sort_order' => 1]);
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->contains(fn ($line) => $line['type'] === 'documents'
                    && $line['tab'] === 'documents'
                    && $line['count'] >= 1
                    && count($line['names']) <= 3))
                ->where('overview.badges.documents', fn ($v) => $v >= 1)
                ->where('overview.tiles.documents.required', fn ($v) => $v >= 1));
    }

    #[Test]
    public function equipment_not_returned_and_an_open_injury_are_listed(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $catalog = EquipmentCatalog::create(['name' => 'Training shirt', 'category' => 'Kit']);
        $item = EquipmentItem::create(['catalog_id' => $catalog->id, 'purchase_date' => '2026-01-01', 'quantity' => 1]);
        $player->equipmentRentals()->create(['equipment_item_id' => $item->id, 'type' => 'rental', 'quantity' => 1, 'checkout_date' => now()->subDays(3)]);
        InjuryNote::create(['player_id' => $player->id, 'start_date' => now()->subDays(5)->toDateString(), 'body_part' => 'Knee']);

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->contains(fn ($l) => $l['type'] === 'equipment' && $l['count'] === 1)
                    && collect($todo)->contains(fn ($l) => $l['type'] === 'injury' && $l['body_part'] === 'Knee' && $l['tab'] === 'attendance'))
                ->where('overview.badges.equipment', 1));
    }

    #[Test]
    public function a_player_with_nothing_to_do_has_an_empty_list_and_neutral_tiles(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->whereIn('type', ['debt', 'change', 'equipment', 'attendance', 'injury'])->isEmpty())
                ->where('overview.tiles.attendance.at_risk', false)
                ->where('overview.tiles.matches.appearances', 0));
    }
}
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Players/PlayerOverviewTest.php`
Expected: FAIL — property `overview` missing.

- [ ] **Step 3: Create `app/Services/Player/PlayerOverview.php`**

```php
<?php

namespace App\Services\Player;

use App\Models\EquipmentRental;
use App\Models\InjuryNote;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Attendance\AtRisk;
use App\Services\Attendance\AttendanceStats;
use App\Services\Competitions\MatchStats;
use App\Services\Player\DocumentChecklist;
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
    /** The attendance window of the tile, the badge and the alert line. */
    public const ATTENDANCE_DAYS = 30;

    /** Missing document names spelled out on the to-do line. */
    public const DOCUMENT_NAMES = 3;

    public function __construct(
        private readonly AttendanceStats $stats,
        private readonly AtRisk $risk,
        private readonly MatchStats $matches,
    ) {}

    /**
     * @param  array<string, mixed>|null  $money  the page's money props (totalDebt, changeOwed, transactions); null without money access
     * @param  array<string, mixed>|null  $documents  DocumentChecklist::forPlayer(); null without documents → view
     * @return array{todo: list<array<string, mixed>>, tiles: object, badges: object}
     */
    public function build(Player $player, ?User $user, ?array $money, ?array $documents, ?int $branchId, ?CarbonInterface $today = null): array
    {
        $today = CarbonImmutable::parse($today ?? CarbonImmutable::today())->startOfDay();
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

        if ($documents !== null) {
            $items = collect($documents['items'] ?? []);
            $missing = $items->filter(fn (array $item) => $item['counts_missing']);
            $required = $items->filter(fn (array $item) => $item['state'] !== DocumentChecklist::NOT_REQUIRED)->count();
            if ($missing->isNotEmpty()) {
                $todo[] = [
                    'type' => 'documents', 'tab' => PlayerTab::DOCUMENTS, 'tone' => 'amber',
                    'count' => $missing->count(),
                    'names' => $missing->take(self::DOCUMENT_NAMES)->map(fn (array $item) => $item['type']['name'])->values()->all(),
                ];
            }
            $tiles['documents'] = ['received' => max(0, $required - $missing->count()), 'required' => $required];
            $badges['documents'] = $missing->count();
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

        if ($user?->hasPermission('attendance', 'view')) {
            $from = $today->subDays(self::ATTENDANCE_DAYS - 1)->toDateString();
            $to = $today->toDateString();
            $row = $this->stats->players($from, $to, null, $player->id, $branchId)[$player->id] ?? $this->stats->emptyRow($player->id);
            $atRisk = (bool) $this->risk->forPlayer($player->id, $from, $to, $row, $branchId)['at_risk'];
            $rate = $row['score_pct'] === null ? null : (float) $row['score_pct'];
            if ($atRisk) {
                $todo[] = ['type' => 'attendance', 'tab' => PlayerTab::ATTENDANCE, 'tone' => 'amber', 'rate' => $rate];
            }
            $injury = InjuryNote::query()->where('player_id', $player->id)->whereNull('returned_on')->orderByDesc('start_date')->first();
            if ($injury !== null) {
                $todo[] = ['type' => 'injury', 'tab' => PlayerTab::ATTENDANCE, 'tone' => 'amber', 'since' => (string) $injury->start_date, 'body_part' => $injury->body_part];
            }
            $tiles['attendance'] = ['rate' => $rate, 'at_risk' => $atRisk];
            $badges['attendance'] = ['rate' => $rate, 'at_risk' => $atRisk];
        }

        if ($user?->hasPermission('games', 'view')) {
            $rows = collect($this->matches->players(Season::current()->startYear, null, null, $player->id));
            $tiles['matches'] = ['appearances' => (int) $rows->sum('appearances'), 'goals' => (int) $rows->sum('goals')];
        }

        return ['todo' => self::ordered($todo), 'tiles' => (object) $tiles, 'badges' => (object) $badges];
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
            if ($transaction->transaction_type === 'income') {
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
```

Note: if `App\Models\EquipmentRental` names its return column differently from `return_date`, use the column `Show.vue` reads today (`r.return_date`). `is_overdue` is appended by the controller before this runs (Step 4 calls `build()` after that line).

- [ ] **Step 4: Wire it into `PlayerController::show`**

In `app/Http/Controllers/PlayerController.php`, add `use App\Services\Player\PlayerOverview;` and change the end of `show()` (from `return Inertia::render('Players/Show', [` on line 293) so the money props, the checklist and the main branch are computed once and shared:

```php
        $moneyProps = $money ? $this->moneyProps($player, $user) : null;
        $documents = $user?->hasPermission('documents', 'view') ? DocumentChecklist::forPlayer($player) : null;
        $mainBranchId = RegistrationDisplay::make()->main($player)?->branch_id;

        return Inertia::render('Players/Show', [
            'player' => $player,
            // The choices of a hand-typed history line, inactive ones included: the past may use them.
            'playerStatuses' => PlayerStatus::orderBy('sort_order')->get(),
            // The tab the page opens on, and the ID it shows first.
            'mainBranchId' => $mainBranchId,
            // The training group of each branch card today, by branch id ({} when none).
            'playerGroups' => (object) $this->groupsByBranch($player),
            // The money block (debt, subscriptions, payments): absent without Finance → view.
            'canSeeMoney' => $money,
            ...($moneyProps ?? []),
            // The Overview tab: to-do, tiles and tab badges, each behind its right (spec 2026-12-20 §3).
            'overview' => app(PlayerOverview::class)->build($player, $user, $moneyProps, $documents, $mainBranchId),
            'certificateThresholds' => CertificateThresholds::all(),
            // Default school year for a new grade: the club's season, not the browser's clock.
            'currentSchoolYear' => Season::current()->startYear,
            // The school-year forms' institution picker: slim, and only where the
            // academic section shows (students).
            'institutions' => $player->is_student ? Institution::options() : [],
            // Owner decision: documents have their own permission. Without
            // documents/view the checklist is not even sent to the page.
            'documents' => $documents,
            // Free items (uniform, gift): their own right; absent without handouts → view.
            'handouts' => $request->user()?->hasPermission('handouts', 'view')
                ? app(HandoutRoster::class)->forPlayer($player)
                : null,
            // The attendance card fetches its own data (attendance.players.show);
            // the page only carries the status names and colours it draws with.
            'attendanceCodes' => $request->user()?->hasPermission('attendance', 'view')
                ? app(AttendanceStatusCatalog::class)->codes()
                : null,
        ]);
```

- [ ] **Step 5: Run the overview tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Players/PlayerOverviewTest.php`
Expected: PASS (6 tests). If `a_player_with_nothing_to_do…` fails on documents, that is expected seed data (default document types): the assertion already ignores `documents`.

- [ ] **Step 6: Run every player-page test**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "Player|MoneyGate|ChangeOwed|Attendance|Document"`
Expected: OK. A failure in a money-gate test means `overview` leaks money: fix the service, never the test.

- [ ] **Step 7: Pint and commit**

```bash
vendor/bin/pint app/Services/Player/PlayerOverview.php app/Http/Controllers/PlayerController.php tests/Feature/Players/PlayerOverviewTest.php
git add app/Services/Player/PlayerOverview.php app/Http/Controllers/PlayerController.php tests/Feature/Players/PlayerOverviewTest.php
git commit -m "feat(players): overview prop with to-do, tiles and tab badges"
```

---

### Task 3: `lib/playerTabs.js` (pure tab logic)

**Files:**
- Create: `resources/js/lib/playerTabs.js`
- Test: `tests/js/playerTabs.test.mjs`

**Interfaces:**
- Produces (ES module exports):
  - `TAB_KEYS: string[]` = `['overview','money','attendance','documents','studies','equipment','profile']`; `DEFAULT_TAB = 'overview'`
  - `visibleTabs({ money, attendance, games, documents, student, equipment }): string[]`
  - `resolveTab(requested: unknown, visible: string[]): string`
  - `tabFromUrl(url: string|undefined): string|null`
  - `urlWithTab(url: string, tab: string): string`
  - `nextTabIndex(current: number, key: string, count: number, rtl?: boolean): number|null`
  - `tabBadges(badges: object): { [tab]: { value: number, kind: 'money'|'percent'|'count', tone: 'red'|'amber'|'green'|'slate' } }`
  - `todoMessage(item: object): { key: string, params: object } | null`
  - `percent(rate: number|null): string`

- [ ] **Step 1: Write the failing tests**

```js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    TAB_KEYS, DEFAULT_TAB, visibleTabs, resolveTab, tabFromUrl, urlWithTab, nextTabIndex, tabBadges, todoMessage, percent,
} from '../../resources/js/lib/playerTabs.js';

test('tabs keep the spec order and the overview is the default', () => {
    assert.deepEqual(TAB_KEYS, ['overview', 'money', 'attendance', 'documents', 'studies', 'equipment', 'profile']);
    assert.equal(DEFAULT_TAB, 'overview');
});

test('a viewer only sees the tabs their rights and the player allow', () => {
    assert.deepEqual(visibleTabs({}), ['overview', 'profile']);
    assert.deepEqual(visibleTabs({ money: true, attendance: true, documents: true, student: true, equipment: true }), TAB_KEYS);
    assert.deepEqual(visibleTabs({ games: true }), ['overview', 'attendance', 'profile']);
});

test('an unknown or hidden tab falls back to the overview', () => {
    const visible = ['overview', 'documents', 'profile'];
    assert.equal(resolveTab('documents', visible), 'documents');
    assert.equal(resolveTab('money', visible), 'overview');
    assert.equal(resolveTab('nope', visible), 'overview');
    assert.equal(resolveTab(null, visible), 'overview');
});

test('the tab is read from ?tab= and written back without losing other values', () => {
    assert.equal(tabFromUrl('/players/12?tab=money'), 'money');
    assert.equal(tabFromUrl('/players/12?attendance_branch=2&tab=attendance#card'), 'attendance');
    assert.equal(tabFromUrl('/players/12'), null);
    assert.equal(tabFromUrl(undefined), null);
    assert.equal(urlWithTab('/players/12', 'money'), '/players/12?tab=money');
    assert.equal(urlWithTab('/players/12?tab=money', 'overview'), '/players/12');
    assert.equal(urlWithTab('/players/12?attendance_branch=2', 'documents'), '/players/12?attendance_branch=2&tab=documents');
    assert.equal(urlWithTab('/players/12?tab=money#x', 'profile'), '/players/12?tab=profile#x');
});

test('arrow keys move along the bar and wrap; right-to-left flips the arrows', () => {
    assert.equal(nextTabIndex(0, 'ArrowRight', 4), 1);
    assert.equal(nextTabIndex(3, 'ArrowRight', 4), 0);
    assert.equal(nextTabIndex(0, 'ArrowLeft', 4), 3);
    assert.equal(nextTabIndex(0, 'ArrowLeft', 4, true), 1);
    assert.equal(nextTabIndex(2, 'Home', 4), 0);
    assert.equal(nextTabIndex(1, 'End', 4), 3);
    assert.equal(nextTabIndex(1, 'Enter', 4), null);
    assert.equal(nextTabIndex(0, 'ArrowRight', 0), null);
});

test('badges show only what calls for a look', () => {
    assert.deepEqual(tabBadges({}), {});
    assert.deepEqual(tabBadges({ money: 0, documents: 0, equipment: 0 }), {});
    assert.deepEqual(tabBadges({ money: 3000 }), { money: { value: 3000, kind: 'money', tone: 'red' } });
    assert.deepEqual(tabBadges({ attendance: { rate: 92.4, at_risk: false } }).attendance, { value: 92.4, kind: 'percent', tone: 'green' });
    assert.equal(tabBadges({ attendance: { rate: 40, at_risk: true } }).attendance.tone, 'amber');
    assert.equal(tabBadges({ attendance: { rate: null, at_risk: false } }).attendance, undefined);
    assert.deepEqual(tabBadges({ documents: 2, equipment: 1 }), {
        documents: { value: 2, kind: 'count', tone: 'amber' },
        equipment: { value: 1, kind: 'count', tone: 'slate' },
    });
});

test('each to-do line picks its message', () => {
    assert.deepEqual(todoMessage({ type: 'debt', amount: 10, name: 'Season', since: '2026-10-01' }), { key: 'player_page.todo.debt', params: { amount: 10, name: 'Season', since: '2026-10-01' } });
    assert.equal(todoMessage({ type: 'debt', amount: 10, name: null, since: null }).key, 'player_page.todo.debt_plain');
    assert.equal(todoMessage({ type: 'change', amount: 5 }).key, 'player_page.todo.change');
    assert.deepEqual(todoMessage({ type: 'documents', count: 2, names: ['A', 'B'] }), { key: 'player_page.todo.documents', params: { count: 2, names: ['A', 'B'] } });
    assert.equal(todoMessage({ type: 'equipment', count: 2, overdue: 0 }).key, 'player_page.todo.equipment');
    assert.equal(todoMessage({ type: 'equipment', count: 2, overdue: 1 }).key, 'player_page.todo.equipment_overdue');
    assert.equal(todoMessage({ type: 'attendance', rate: 40 }).key, 'player_page.todo.attendance');
    assert.equal(todoMessage({ type: 'attendance', rate: null }).key, 'player_page.todo.attendance_streak');
    assert.equal(todoMessage({ type: 'injury', since: '2026-12-01', body_part: null }).key, 'player_page.todo.injury');
    assert.equal(todoMessage({ type: 'injury', since: '2026-12-01', body_part: 'Knee' }).key, 'player_page.todo.injury_part');
    assert.equal(todoMessage({ type: 'other' }), null);
});

test('a rate reads as a whole percent', () => {
    assert.equal(percent(92.4), '92%');
    assert.equal(percent(0), '0%');
    assert.equal(percent(null), '—');
});
```

- [ ] **Step 2: Run to verify failure**

Run: `node --test tests/js/playerTabs.test.mjs`
Expected: FAIL — `Cannot find module '…/resources/js/lib/playerTabs.js'`.

- [ ] **Step 3: Create `resources/js/lib/playerTabs.js`**

```js
// The player page's tabs (spec docs/superpowers/specs/2026-12-20-player-page-workspace-design.md §2–§4).
// Pure functions only: the page and its parts import them, node tests cover them.

export const TAB_KEYS = ['overview', 'money', 'attendance', 'documents', 'studies', 'equipment', 'profile'];
export const DEFAULT_TAB = 'overview';

/** The tabs this viewer sees, in bar order. */
export function visibleTabs({ money = false, attendance = false, games = false, documents = false, student = false, equipment = false } = {}) {
    const shown = { overview: true, money, attendance: attendance || games, documents, studies: student, equipment, profile: true };

    return TAB_KEYS.filter((key) => shown[key]);
}

/** The tab to open: the requested one when this viewer sees it, else the overview. */
export function resolveTab(requested, visible) {
    return typeof requested === 'string' && visible.includes(requested) ? requested : DEFAULT_TAB;
}

/** ?tab= of a URL (path and query, or absolute), or null. */
export function tabFromUrl(url) {
    if (typeof url !== 'string') return null;
    const query = url.split('#')[0].split('?')[1] ?? '';

    return new URLSearchParams(query).get('tab') || null;
}

/** The same URL opened on another tab; the overview drops ?tab=. Other query values and the hash stay. */
export function urlWithTab(url, tab) {
    const [beforeHash, ...hashParts] = url.split('#');
    const [path, query = ''] = beforeHash.split('?');
    const params = new URLSearchParams(query);
    if (tab === DEFAULT_TAB) params.delete('tab');
    else params.set('tab', tab);
    const search = params.toString();

    return `${path}${search ? `?${search}` : ''}${hashParts.length ? `#${hashParts.join('#')}` : ''}`;
}

/** WAI-ARIA tabs keyboard: the index to focus after `key`, or null to let the key through. In RTL the arrows flip. */
export function nextTabIndex(current, key, count, rtl = false) {
    if (count <= 0) return null;
    const forward = rtl ? 'ArrowLeft' : 'ArrowRight';
    const back = rtl ? 'ArrowRight' : 'ArrowLeft';
    if (key === forward) return (current + 1) % count;
    if (key === back) return (current - 1 + count) % count;
    if (key === 'Home') return 0;
    if (key === 'End') return count - 1;

    return null;
}

/** The tab badges worth a look (spec §2 table); the page formats `value` by `kind`. */
export function tabBadges(badges = {}) {
    const out = {};
    if (badges.money > 0) out.money = { value: badges.money, kind: 'money', tone: 'red' };
    if (badges.attendance && badges.attendance.rate !== null && badges.attendance.rate !== undefined) {
        out.attendance = { value: badges.attendance.rate, kind: 'percent', tone: badges.attendance.at_risk ? 'amber' : 'green' };
    }
    if (badges.documents > 0) out.documents = { value: badges.documents, kind: 'count', tone: 'amber' };
    if (badges.equipment > 0) out.equipment = { value: badges.equipment, kind: 'count', tone: 'slate' };

    return out;
}

/** The i18n key and raw parameters of one «يحتاج انتباهك» line; the page formats amounts, dates and lists. */
export function todoMessage(item) {
    switch (item.type) {
        case 'debt':
            return item.name && item.since
                ? { key: 'player_page.todo.debt', params: { amount: item.amount, name: item.name, since: item.since } }
                : { key: 'player_page.todo.debt_plain', params: { amount: item.amount } };
        case 'change':
            return { key: 'player_page.todo.change', params: { amount: item.amount } };
        case 'documents':
            return { key: 'player_page.todo.documents', params: { count: item.count, names: item.names } };
        case 'equipment':
            return item.overdue > 0
                ? { key: 'player_page.todo.equipment_overdue', params: { count: item.count, overdue: item.overdue } }
                : { key: 'player_page.todo.equipment', params: { count: item.count } };
        case 'attendance':
            return item.rate === null || item.rate === undefined
                ? { key: 'player_page.todo.attendance_streak', params: {} }
                : { key: 'player_page.todo.attendance', params: { rate: item.rate } };
        case 'injury':
            return item.body_part
                ? { key: 'player_page.todo.injury_part', params: { since: item.since, part: item.body_part } }
                : { key: 'player_page.todo.injury', params: { since: item.since } };
        default:
            return null;
    }
}

/** A rate (0–100) as a whole percent, or a dash. */
export function percent(rate) {
    return rate === null || rate === undefined ? '—' : `${Math.round(rate)}%`;
}
```

- [ ] **Step 4: Run the tests**

Run: `node --test tests/js/playerTabs.test.mjs`
Expected: PASS (8 tests). Then `npm run test:js` — all pass.

- [ ] **Step 5: Commit**

```bash
git add resources/js/lib/playerTabs.js tests/js/playerTabs.test.mjs
git commit -m "feat(players): pure tab logic for the player page"
```

---

### Task 4: i18n keys

**Files:**
- Modify: `resources/js/i18n/ar.json`, `fr.json`, `en.json`

**Interfaces:**
- Produces keys used by Tasks 5–7: `player_page.tabs_label`, `player_page.tab.{overview,money,attendance,documents,studies,equipment,profile}`, `player_page.todo_title`, `player_page.todo.{debt,debt_plain,change,documents,equipment,equipment_overdue,attendance,attendance_streak,injury,injury_part}`, `player_page.tile.{debt,last_payment,no_payment,attendance,documents,matches,goals}`, `player_page.missing_documents_chip`.

- [ ] **Step 1: Check the prefix is free**

Run: `grep -n '"player_page' resources/js/i18n/ar.json`
Expected: no output (no existing `player_page` message, so no String-method collision).

- [ ] **Step 2: Insert the keys** with this script (save to the session scratchpad as `addPlayerPageKeys.mjs`, run with `node <path> resources/js/i18n`). It inserts after the first line whose key sorts after `player_page` alphabetically, never reorders, and refuses duplicates:

```js
import fs from 'node:fs';
const dir = process.argv[2];
const V = {
  ar: {
    'player_page.tabs_label': 'أقسام اللاعب',
    'player_page.tab.overview': 'نظرة عامة', 'player_page.tab.money': 'المالية', 'player_page.tab.attendance': 'الحضور',
    'player_page.tab.documents': 'الوثائق', 'player_page.tab.studies': 'الدراسة', 'player_page.tab.equipment': 'المعدات', 'player_page.tab.profile': 'الملف الشخصي',
    'player_page.todo_title': 'يحتاج انتباهك',
    'player_page.todo.debt': 'دين {amount} — «{name}» غير مدفوع منذ {since}', 'player_page.todo.debt_plain': 'دين {amount}',
    'player_page.todo.change': 'باقٍ مستحق للاعب: {amount}',
    'player_page.todo.documents': 'وثائق ناقصة ({count}): {names}',
    'player_page.todo.equipment': 'معدات لم تُرجَع: {count}', 'player_page.todo.equipment_overdue': 'معدات لم تُرجَع: {count}، منها {overdue} متأخرة',
    'player_page.todo.attendance': 'تنبيه الحضور: {rate} في آخر 30 يومًا', 'player_page.todo.attendance_streak': 'تنبيه الحضور: غيابات متتالية بدون عذر',
    'player_page.todo.injury': 'مصاب منذ {since}', 'player_page.todo.injury_part': 'مصاب ({part}) منذ {since}',
    'player_page.tile.debt': 'الدين', 'player_page.tile.last_payment': 'آخر دفعة {date}', 'player_page.tile.no_payment': 'لا دفعات بعد',
    'player_page.tile.attendance': 'الحضور (30 يومًا)', 'player_page.tile.documents': 'الوثائق', 'player_page.tile.matches': 'المباريات هذا الموسم', 'player_page.tile.goals': 'الأهداف: {count}',
    'player_page.missing_documents_chip': 'وثائق ناقصة: {count}',
  },
  fr: {
    'player_page.tabs_label': 'Sections du joueur',
    'player_page.tab.overview': 'Vue d\'ensemble', 'player_page.tab.money': 'Paiements', 'player_page.tab.attendance': 'Présence',
    'player_page.tab.documents': 'Documents', 'player_page.tab.studies': 'Études', 'player_page.tab.equipment': 'Équipement', 'player_page.tab.profile': 'Profil',
    'player_page.todo_title': 'À traiter',
    'player_page.todo.debt': 'Dette de {amount} — « {name} » impayé depuis le {since}', 'player_page.todo.debt_plain': 'Dette de {amount}',
    'player_page.todo.change': 'Monnaie due au joueur : {amount}',
    'player_page.todo.documents': 'Documents manquants ({count}) : {names}',
    'player_page.todo.equipment': 'Équipement non rendu : {count}', 'player_page.todo.equipment_overdue': 'Équipement non rendu : {count}, dont {overdue} en retard',
    'player_page.todo.attendance': 'Alerte de présence : {rate} sur les 30 derniers jours', 'player_page.todo.attendance_streak': 'Alerte de présence : absences injustifiées d\'affilée',
    'player_page.todo.injury': 'Blessé depuis le {since}', 'player_page.todo.injury_part': 'Blessé ({part}) depuis le {since}',
    'player_page.tile.debt': 'Dette', 'player_page.tile.last_payment': 'Dernier paiement le {date}', 'player_page.tile.no_payment': 'Aucun paiement',
    'player_page.tile.attendance': 'Présence (30 jours)', 'player_page.tile.documents': 'Documents', 'player_page.tile.matches': 'Matchs cette saison', 'player_page.tile.goals': 'Buts : {count}',
    'player_page.missing_documents_chip': 'Documents manquants : {count}',
  },
  en: {
    'player_page.tabs_label': 'Player sections',
    'player_page.tab.overview': 'Overview', 'player_page.tab.money': 'Payments', 'player_page.tab.attendance': 'Attendance',
    'player_page.tab.documents': 'Documents', 'player_page.tab.studies': 'Studies', 'player_page.tab.equipment': 'Equipment', 'player_page.tab.profile': 'Profile',
    'player_page.todo_title': 'Needs attention',
    'player_page.todo.debt': '{amount} owed — “{name}” unpaid since {since}', 'player_page.todo.debt_plain': '{amount} owed',
    'player_page.todo.change': 'Change owed to the player: {amount}',
    'player_page.todo.documents': 'Missing documents ({count}): {names}',
    'player_page.todo.equipment': 'Equipment not returned: {count}', 'player_page.todo.equipment_overdue': 'Equipment not returned: {count}, {overdue} overdue',
    'player_page.todo.attendance': 'Attendance alert: {rate} over the last 30 days', 'player_page.todo.attendance_streak': 'Attendance alert: unexcused absences in a row',
    'player_page.todo.injury': 'Injured since {since}', 'player_page.todo.injury_part': 'Injured ({part}) since {since}',
    'player_page.tile.debt': 'Debt', 'player_page.tile.last_payment': 'Last payment {date}', 'player_page.tile.no_payment': 'No payment yet',
    'player_page.tile.attendance': 'Attendance (30 days)', 'player_page.tile.documents': 'Documents', 'player_page.tile.matches': 'Matches this season', 'player_page.tile.goals': 'Goals: {count}',
    'player_page.missing_documents_chip': 'Missing documents: {count}',
  },
};
for (const [lang, vals] of Object.entries(V)) {
  const p = `${dir}/${lang}.json`;
  const src = fs.readFileSync(p, 'utf8');
  for (const k of Object.keys(vals)) if (src.includes(`"${k}":`)) throw new Error(`exists ${k}`);
  const lines = src.split('\n');
  let at = lines.findIndex((l) => { const m = l.match(/^\s+"([^"]+)":/); return m && m[1] > 'player_page'; });
  if (at < 0) at = lines.length - 2;
  lines.splice(at, 0, ...Object.entries(vals).map(([k, v]) => `    ${JSON.stringify(k)}: ${JSON.stringify(v)},`));
  const out = lines.join('\n');
  JSON.parse(out);
  fs.writeFileSync(p, out);
  console.log(lang, 'ok');
}
```

- [ ] **Step 3: Verify**

Run: `npm run i18n:check`
Expected: exit 0, "every message compiles in ar/fr/en". (The new keys are unused until Task 6; the checker only validates keys used in templates.)

- [ ] **Step 4: Commit**

```bash
git add resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json
git commit -m "feat(players): i18n for the player page tabs and overview"
```

---

### Task 5: `PlayerTabBar`, `PlayerPanel`, `OverviewTab` components

**Files:**
- Create: `resources/js/Pages/Players/Partials/PlayerTabBar.vue`, `PlayerPanel.vue`, `OverviewTab.vue`

**Interfaces:**
- Consumes: `nextTabIndex`, `todoMessage`, `percent` (Task 3); i18n keys (Task 4); existing `BranchSwitch` (`branches`, `branchId`, emits `switch`), `IconButton`, `MenuButton` (`icon`, `label`, `items`), `WhatsAppLink` (`phone`), `formatPhone` (`@/lib/phone`), `useFormatMoney().formatMoney`, `useCurrency().currencyLabel`, `useFormatDate().formatDate`, `useCan().can`.
- Produces:
  - `PlayerTabBar` props `tabs: {key,label,badge?:{text,tone}}[]`, `modelValue: string`, `label: string`; emits `update:modelValue(key)`. Renders `role="tablist"`; each tab `id="player-tab-<key>"`, `aria-controls="player-panel-<key>"`, `data-help="player-tab-<key>"`; root `data-help="player-tabs-bar"`.
  - `PlayerPanel` props `player`, `membershipId`, `branches`, `branchId`, `canSeeMoney`, `totalDebt`, `menuItems`, `missingDocuments`; emits `switch-branch(id)`, `pay()`. Anchors: `player-panel`, `player-header`, `player-tabs` (BranchSwitch), `player-actions`, `player-debt`, `player-add-payment`, `player-edit`, `player-more`.
  - `OverviewTab` props `overview`, `tabLabels: {[key]: string}`; emits `open(key)`. Anchors: `player-todo`, `player-tiles`.

- [ ] **Step 1: Create `PlayerTabBar.vue`**

```vue
<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { nextTabIndex } from '@/lib/playerTabs';

// The player page's tab bar (spec 2026-12-20 §2): WAI-ARIA tabs with badges.
// Below xl it sticks under the app's top bar and scrolls sideways, with a fade
// on the edge where more tabs hide; at xl it sits still above the content.
const props = defineProps({
    tabs: { type: Array, required: true }, // [{ key, label, badge?: { text, tone } }]
    modelValue: { type: String, required: true },
    label: { type: String, required: true },
});
const emit = defineEmits(['update:modelValue']);

const list = ref(null);
const more = ref(false);
const TONE = {
    red: 'bg-rose-50 text-rose-700 dark:bg-rose-500/10 dark:text-rose-300',
    amber: 'bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-300',
    green: 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300',
    slate: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300',
};

function measure() {
    const el = list.value;
    if (!el) return;
    more.value = el.scrollWidth - el.clientWidth - Math.abs(el.scrollLeft) > 4;
}

function buttons() {
    return list.value ? [...list.value.querySelectorAll('[role="tab"]')] : [];
}

async function select(key, focus = false) {
    if (key !== props.modelValue) emit('update:modelValue', key);
    await nextTick();
    const button = buttons().find((b) => b.dataset.key === key);
    button?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    if (focus) button?.focus();
}

function onKey(event) {
    const index = props.tabs.findIndex((tab) => tab.key === props.modelValue);
    const rtl = document.documentElement.dir === 'rtl';
    const next = nextTabIndex(index, event.key, props.tabs.length, rtl);
    if (next === null) return;
    event.preventDefault();
    select(props.tabs[next].key, true);
}

watch(() => props.modelValue, () => nextTick(measure));
onMounted(() => {
    measure();
    window.addEventListener('resize', measure);
});
onBeforeUnmount(() => window.removeEventListener('resize', measure));
</script>

<template>
    <div data-help="player-tabs-bar" class="sticky top-16 z-20 rounded-2xl bg-white/95 p-1 shadow-sm ring-1 ring-slate-200 backdrop-blur dark:bg-slate-900/95 dark:ring-slate-800 xl:static">
        <div class="relative">
            <div ref="list" role="tablist" :aria-label="label" class="flex gap-1 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" @keydown="onKey" @scroll.passive="measure">
                <button
                    v-for="tab in tabs"
                    :id="`player-tab-${tab.key}`"
                    :key="tab.key"
                    type="button"
                    role="tab"
                    :data-key="tab.key"
                    :data-help="`player-tab-${tab.key}`"
                    :aria-selected="tab.key === modelValue ? 'true' : 'false'"
                    :aria-controls="`player-panel-${tab.key}`"
                    :tabindex="tab.key === modelValue ? 0 : -1"
                    class="inline-flex min-h-10 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-xl px-3 text-sm transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                    :class="tab.key === modelValue
                        ? 'bg-primary-50 font-semibold text-primary-700 dark:bg-primary-500/10 dark:text-primary-300'
                        : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800'"
                    @click="select(tab.key)"
                >
                    {{ tab.label }}
                    <span v-if="tab.badge" class="rounded-full px-1.5 text-[11px] font-semibold tabular-nums" :class="TONE[tab.badge.tone] ?? TONE.slate">{{ tab.badge.text }}</span>
                </button>
            </div>
            <!-- More tabs hidden at the end side (left in Arabic): a fade says "scroll". -->
            <div v-if="more" aria-hidden="true" class="pointer-events-none absolute inset-y-0 end-0 w-8 from-white dark:from-slate-900 ltr:bg-gradient-to-l rtl:bg-gradient-to-r" />
        </div>
    </div>
</template>
```

- [ ] **Step 2: Create `PlayerPanel.vue`**

```vue
<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import BranchSwitch from '@/Components/Attendance/BranchSwitch.vue';
import IconButton from '@/Components/IconButton.vue';
import MenuButton from '@/Components/MenuButton.vue';
import WhatsAppLink from '@/Components/WhatsAppLink.vue';
import { formatPhone } from '@/lib/phone';
import { useCan } from '@/Composables/useCan';
import { useCurrency } from '@/Composables/useCurrency';
import { useFormatDate } from '@/Composables/useFormatDate';
import { useFormatMoney } from '@/Composables/useFormatMoney';

// The player panel (spec 2026-12-20 §1). Computer (xl): a column that stays put
// while the workspace scrolls. Below xl: a compact header (identity + chips on one
// side, debt and actions on the other); the facts and the medical box live in the
// Overview and Profile tabs there, and the medical alert becomes a chip.
const props = defineProps({
    player: { type: Object, required: true },
    membershipId: { type: String, default: '' },
    branches: { type: Array, default: () => [] },
    branchId: { type: Number, default: null },
    canSeeMoney: { type: Boolean, default: false },
    totalDebt: { type: Number, default: 0 },
    menuItems: { type: Array, default: () => [] },
    missingDocuments: { type: Number, default: 0 },
});
const emit = defineEmits(['switch-branch', 'pay']);

const { t } = useI18n();
const { can } = useCan();
const { currencyLabel } = useCurrency();
const { formatDate } = useFormatDate();
const { formatMoney } = useFormatMoney();

const name = computed(() => props.player.fullname || `${props.player.firstname} ${props.player.lastname}`);
const registration = computed(() => (props.player.registrations ?? []).find((r) => r.branch_id === props.branchId) ?? null);
const statusName = computed(() => registration.value?.status?.localized_name || registration.value?.status?.name
    || props.player.status?.localized_name || props.player.status?.name || null);
const placeName = computed(() => [
    registration.value?.branch?.localized_name || registration.value?.branch?.name,
    registration.value?.category?.localized_name || registration.value?.category?.name || props.player.category?.localized_name || props.player.category?.name,
].filter(Boolean).join(' · '));
const contact = computed(() => props.player.emergency_contacts?.[0] ?? null);
const medical = computed(() => props.player.health_medical_conditions || null);
const blood = computed(() => props.player.health_blood_group_rhesus || null);
const CHIP = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium';
</script>

<template>
    <aside data-help="player-panel" class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800 sm:p-5 md:grid md:grid-cols-[minmax(0,1fr)_auto] md:items-center md:gap-x-6 xl:sticky xl:top-20 xl:block">
        <div class="min-w-0">
            <div class="flex items-center gap-3" data-help="player-header">
                <img v-if="player.picture_url" :src="player.picture_url" :alt="name" class="h-12 w-12 shrink-0 rounded-xl object-cover ring-1 ring-slate-200 dark:ring-slate-700 xl:h-16 xl:w-16" />
                <div v-else class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-primary-50 text-xl font-bold text-primary-600 ring-1 ring-primary-100 dark:bg-primary-500/10 dark:text-primary-300 dark:ring-primary-500/20 xl:h-16 xl:w-16 xl:text-2xl">
                    {{ name.charAt(0).toUpperCase() }}
                </div>
                <div class="min-w-0">
                    <p class="break-words text-base font-bold text-slate-900 dark:text-slate-100 xl:text-lg">{{ name }}</p>
                    <p class="text-sm text-slate-500 dark:text-slate-400">
                        <span class="font-mono">{{ membershipId || '—' }}</span>
                        <template v-if="player.age != null"> · {{ t('age_years', { age: player.age }) }}</template>
                    </p>
                </div>
            </div>
            <div class="mt-3 flex flex-wrap items-center gap-1.5">
                <span v-if="statusName" :class="[CHIP, 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300']">{{ statusName }}</span>
                <span v-if="placeName" :class="[CHIP, 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300']">{{ placeName }}</span>
                <span v-if="medical" :class="[CHIP, 'bg-amber-50 text-amber-800 dark:bg-amber-500/10 dark:text-amber-300 xl:hidden']">⚠ {{ t('medical_notes') }}</span>
                <span v-if="missingDocuments" :class="[CHIP, 'bg-amber-50 text-amber-800 dark:bg-amber-500/10 dark:text-amber-300 xl:hidden']">{{ t('player_page.missing_documents_chip', { count: missingDocuments }) }}</span>
            </div>
            <BranchSwitch class="mt-3" :branches="branches" :branch-id="branchId" data-help="player-tabs" @switch="emit('switch-branch', $event)" />
        </div>

        <div class="mt-4 flex items-stretch gap-2 md:mt-0 xl:mt-4 xl:block xl:space-y-3" data-help="player-actions">
            <div v-if="canSeeMoney" data-help="player-debt" class="flex min-w-0 flex-1 flex-col justify-center rounded-xl px-3 py-2 xl:py-3"
                 :class="totalDebt > 0 ? 'bg-rose-50 dark:bg-rose-500/10' : 'bg-emerald-50 dark:bg-emerald-500/10'">
                <span class="text-xs text-slate-500 dark:text-slate-400">{{ t('outstanding_debt') }}</span>
                <span class="text-base font-bold tabular-nums xl:text-xl" :class="totalDebt > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300'">
                    {{ formatMoney(totalDebt) }} <span class="text-xs font-normal text-slate-500 dark:text-slate-400">{{ currencyLabel }}</span>
                </span>
            </div>
            <div class="flex shrink-0 items-center gap-2">
                <IconButton v-if="canSeeMoney && can('transactions', 'add')" icon="money" :label="t('add_payment')" variant="primary" data-help="player-add-payment" @click="emit('pay')" />
                <IconButton :href="route('players.edit', player.id)" icon="pencil" :label="t('edit_player')" data-help="player-edit" />
                <MenuButton icon="more" :label="t('more_actions')" :items="menuItems" data-help="player-more" />
            </div>
        </div>

        <div v-if="medical || blood" class="mt-4 hidden rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-300 xl:block">
            <p v-if="medical" class="font-semibold">⚠ {{ medical }}</p>
            <p v-if="blood">{{ t('blood_group') }}: <span dir="ltr">{{ blood }}</span></p>
        </div>
        <dl class="mt-4 hidden space-y-2 text-sm xl:block">
            <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">{{ t('birthdate') }}</dt>
                <dd class="text-end font-medium text-slate-800 dark:text-slate-200">{{ formatDate(player.birthdate) || '—' }}</dd>
            </div>
            <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">{{ t('phone') }}</dt>
                <dd class="flex items-center justify-end gap-1.5 font-medium text-slate-800 dark:text-slate-200">
                    <WhatsAppLink :phone="player.phones?.[0]" />
                    <span v-if="player.phones?.[0]" dir="ltr" class="font-mono">{{ formatPhone(player.phones[0]) }}</span>
                    <template v-else>—</template>
                </dd>
            </div>
            <div v-if="contact" class="flex justify-between gap-3">
                <dt class="truncate text-slate-500 dark:text-slate-400">{{ contact.relationship || contact.name }}</dt>
                <dd class="flex items-center justify-end gap-1.5 font-medium text-slate-800 dark:text-slate-200">
                    <WhatsAppLink :phone="(contact.phones || [])[0]" />
                    <span dir="ltr" class="font-mono">{{ formatPhone((contact.phones || [])[0]) }}</span>
                </dd>
            </div>
            <div v-if="player.is_student" class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">{{ t('job') }}</dt>
                <dd class="text-end font-medium text-slate-800 dark:text-slate-200">{{ t('student') }}</dd>
            </div>
        </dl>
    </aside>
</template>
```

- [ ] **Step 3: Create `OverviewTab.vue`**

```vue
<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFormatDate } from '@/Composables/useFormatDate';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { percent, todoMessage } from '@/lib/playerTabs';

// The Overview tab (spec 2026-12-20 §3): what needs doing, each line opening its
// tab, then up to four tiles. Everything comes from the server's `overview` prop,
// already filtered by the viewer's rights.
const props = defineProps({
    overview: { type: Object, required: true },
    tabLabels: { type: Object, required: true }, // { [tabKey]: label }
});
const emit = defineEmits(['open']);

const { t, locale } = useI18n();
const { formatDate } = useFormatDate();
const { formatMoney } = useFormatMoney();

const TONE = {
    red: 'bg-rose-50 dark:bg-rose-500/10',
    amber: 'bg-amber-50 dark:bg-amber-500/10',
    slate: 'bg-slate-100 dark:bg-slate-800',
};
const DOT = { red: 'bg-rose-500', amber: 'bg-amber-500', slate: 'bg-slate-400' };

function format(params) {
    const out = { ...params };
    if ('amount' in out) out.amount = formatMoney(out.amount);
    if ('since' in out) out.since = formatDate(out.since);
    if ('rate' in out) out.rate = percent(out.rate);
    if (Array.isArray(out.names)) out.names = out.names.join(locale.value === 'ar' ? '، ' : ', ');
    return out;
}

const lines = computed(() => (props.overview.todo ?? []).map((item, index) => {
    const message = todoMessage(item);
    return message ? { id: `${item.type}-${index}`, item, text: t(message.key, format(message.params)) } : null;
}).filter(Boolean));

const tiles = computed(() => props.overview.tiles ?? {});
const tileCount = computed(() => Object.keys(tiles.value).length);
const docsShare = computed(() => {
    const d = tiles.value.documents;
    return d && d.required > 0 ? Math.round((d.received / d.required) * 100) : 100;
});
const TILE = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800';
</script>

<template>
    <div class="space-y-4">
        <section v-if="lines.length" data-help="player-todo" class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800 sm:p-5">
            <h2 class="mb-3 text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('player_page.todo_title') }}</h2>
            <ul class="space-y-2">
                <li v-for="line in lines" :key="line.id" class="flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm" :class="TONE[line.item.tone] ?? TONE.slate">
                    <span class="h-2 w-2 shrink-0 rounded-full" :class="DOT[line.item.tone] ?? DOT.slate" aria-hidden="true" />
                    <span class="min-w-0 flex-1 text-slate-800 dark:text-slate-200">{{ line.text }}</span>
                    <button type="button" class="shrink-0 font-semibold text-primary-700 hover:underline dark:text-primary-300" @click="emit('open', line.item.tab)">
                        {{ tabLabels[line.item.tab] }}
                    </button>
                </li>
            </ul>
        </section>

        <div v-if="tileCount" data-help="player-tiles" class="grid grid-cols-2 gap-3" :class="tileCount >= 4 ? 'xl:grid-cols-4' : (tileCount === 3 ? 'xl:grid-cols-3' : '')">
            <div v-if="tiles.debt" :class="TILE">
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('player_page.tile.debt') }}</p>
                <p class="mt-1 text-xl font-bold tabular-nums" :class="tiles.debt.amount > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300'">{{ formatMoney(tiles.debt.amount) }}</p>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ tiles.debt.last_payment ? t('player_page.tile.last_payment', { date: formatDate(tiles.debt.last_payment) }) : t('player_page.tile.no_payment') }}</p>
            </div>
            <div v-if="tiles.attendance" :class="TILE">
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('player_page.tile.attendance') }}</p>
                <p class="mt-1 text-xl font-bold tabular-nums" :class="tiles.attendance.at_risk ? 'text-amber-700 dark:text-amber-300' : 'text-emerald-700 dark:text-emerald-300'">{{ percent(tiles.attendance.rate) }}</p>
                <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800"><div class="h-full rounded-full bg-primary-600" :style="{ width: `${Math.round(tiles.attendance.rate ?? 0)}%` }" /></div>
            </div>
            <div v-if="tiles.documents" :class="TILE">
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('player_page.tile.documents') }}</p>
                <p class="mt-1 text-xl font-bold tabular-nums text-slate-900 dark:text-slate-100" dir="ltr">{{ tiles.documents.received }} / {{ tiles.documents.required }}</p>
                <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800"><div class="h-full rounded-full" :class="docsShare === 100 ? 'bg-primary-600' : 'bg-amber-500'" :style="{ width: `${docsShare}%` }" /></div>
            </div>
            <div v-if="tiles.matches" :class="TILE">
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('player_page.tile.matches') }}</p>
                <p class="mt-1 text-xl font-bold tabular-nums text-slate-900 dark:text-slate-100">{{ tiles.matches.appearances }}</p>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('player_page.tile.goals', { count: tiles.matches.goals }) }}</p>
            </div>
        </div>
    </div>
</template>
```

- [ ] **Step 4: Build to catch template errors**

Run: `npm run build`
Expected: `✓ built in …` (the components are not used yet; Vite still compiles them only once imported — this step mainly catches syntax errors after Task 6. If the build passes without importing them, continue.)

- [ ] **Step 5: Commit**

```bash
git add resources/js/Pages/Players/Partials/PlayerTabBar.vue resources/js/Pages/Players/Partials/PlayerPanel.vue resources/js/Pages/Players/Partials/OverviewTab.vue
git commit -m "feat(players): player panel, tab bar and overview components"
```

---

### Task 6: Move the blocks into tabs (`Show.vue`, `ProfileDetails`, `EquipmentSection`)

**Files:**
- Create: `resources/js/Pages/Players/Partials/ProfileDetails.vue`, `resources/js/Pages/Players/Partials/EquipmentSection.vue`
- Modify: `resources/js/Pages/Players/Show.vue`

**Interfaces:**
- Consumes: Tasks 3–5; `overview` prop (Task 2).
- Produces: panels `id="player-panel-<key>" role="tabpanel" aria-labelledby="player-tab-<key>"`; existing `data-help` anchors kept on the same elements (`player-subscriptions-card`, `player-subs-print`, `player-sub-edit`, `player-add-previous-debt`, `player-history`, `player-history-ticket`, `player-history-edit`, `player-registrations`).

- [ ] **Step 1: Create `EquipmentSection.vue`** — move `Show.vue` lines 137–145 (`equipmentRentals`, `equipmentGroups`) and the template block of lines 785–807 (`<!-- Equipment: work assignments … -->` through its closing `</div>`) unchanged into it:

```vue
<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Badge from '@/Components/Badge.vue';
import RentalTypeBadge from '@/Components/RentalTypeBadge.vue';
import { useFormatDate } from '@/Composables/useFormatDate';

// The player's equipment (moved unchanged from Show.vue for the Equipment tab, spec 2026-12-20 §2).
const props = defineProps({ rentals: { type: Array, default: () => [] } });
const { t } = useI18n();
const { formatDate } = useFormatDate();

// Assignments (work kit) and rentals are listed apart so a loan is never mistaken for kit given to work with.
const equipmentRentals = computed(() => [...props.rentals]
    .sort((a, b) => String(b.checkout_date).localeCompare(String(a.checkout_date))));
const equipmentGroups = computed(() => [
    { key: 'assigned', label: t('equipment.assignments_tab'), rows: equipmentRentals.value.filter((r) => !r.return_date && r.type === 'assignment') },
    { key: 'rented', label: t('equipment.rentals_tab'), rows: equipmentRentals.value.filter((r) => !r.return_date && r.type !== 'assignment') },
    { key: 'returned', label: t('equipment.past_items'), rows: equipmentRentals.value.filter((r) => r.return_date) },
].filter((group) => group.rows.length));
</script>

<template>
    <!-- paste Show.vue lines 786–807 here unchanged (the card <div> and its content) -->
</template>
```

The template body is the existing card verbatim (from `<div class="overflow-hidden rounded-2xl …">` to its closing `</div>`). Note: `formatDate` now comes from `useFormatDate` (locale-aware) instead of the page's `toLocaleDateString` helper; the dates read the same.

- [ ] **Step 2: Create `ProfileDetails.vue`** — the personal info list, registrations, emergency contacts and medical notes (today inside the info card, `Show.vue` lines 523–575), plus `FamilySection`:

```vue
<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import PlayerFieldRow from '@/Components/PlayerFieldRow.vue';
import WhatsAppLink from '@/Components/WhatsAppLink.vue';
import { formatPhone } from '@/lib/phone';
import RegistrationsSection from '@/Pages/Players/Partials/RegistrationsSection.vue';
import FamilySection from '@/Pages/Players/Partials/FamilySection.vue';

// The Profile tab (spec 2026-12-20 §2): the full personal details, moved unchanged
// from the old «المعلومات الأساسية» card, the branch registrations and the family.
const props = defineProps({
    player: { type: Object, required: true },
    membershipId: { type: String, default: '' },
    playerGroups: { type: [Object, Array], default: () => ({}) },
    playerStatuses: { type: Array, default: () => [] },
    formatDate: { type: Function, required: true },
    formatPlainDate: { type: Function, required: true },
});
const { t } = useI18n();

// Only translate a known value; an unexpected gender string is shown as-is.
const genderLabel = computed(() => {
    const g = (props.player?.gender || '').toLowerCase();
    return ['male', 'female'].includes(g) ? t(g) : props.player?.gender;
});
</script>

<template>
    <div class="space-y-6">
        <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
            <h2 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('basic_info') }}</h2>
            <!-- paste Show.vue lines 523–575 unchanged: the <dl class="mt-5 grid …"> with every PlayerFieldRow,
                 the <RegistrationsSection data-help="player-registrations" …/> line, and the emergency/medical <div>.
                 In the pasted block replace `shownMembershipId` with `membershipId`. -->
        </div>
        <FamilySection :player="player" />
    </div>
</template>
```

The pasted block already uses `formatDate`, `formatPlainDate`, `genderLabel`, `playerGroups`, `playerStatuses`, `formatPhone`, `WhatsAppLink`, `PlayerFieldRow` — all provided above.

- [ ] **Step 3: Rewrite the top of `Show.vue`'s script**

Add imports and remove the ones that moved out:

```js
import PlayerPanel from '@/Pages/Players/Partials/PlayerPanel.vue';
import PlayerTabBar from '@/Pages/Players/Partials/PlayerTabBar.vue';
import OverviewTab from '@/Pages/Players/Partials/OverviewTab.vue';
import ProfileDetails from '@/Pages/Players/Partials/ProfileDetails.vue';
import EquipmentSection from '@/Pages/Players/Partials/EquipmentSection.vue';
import { visibleTabs, resolveTab, tabFromUrl, urlWithTab, tabBadges, percent } from '@/lib/playerTabs';
import { usePage } from '@inertiajs/vue3';
```

Remove these imports if nothing else in the file uses them after Step 4 (check with a search): `RentalTypeBadge`, `PlayerFieldRow`, `formatPhone`, `WhatsAppLink`, `RegistrationsSection`, `FamilySection`. Remove the `genderLabel`, `equipmentRentals` and `equipmentGroups` computeds (moved).

Add the prop and the tab state after `defineProps` (keep every existing prop):

```js
    // The Overview tab's to-do, tiles and tab badges (spec 2026-12-20 §3).
    overview: { type: Object, default: () => ({ todo: [], tiles: {}, badges: {} }) },
```

```js
// Tabs (spec 2026-12-20 §2, §4): which ones this viewer sees, the open one in ?tab=.
const page = usePage();
const tabKeys = computed(() => visibleTabs({
    money: props.canSeeMoney,
    attendance: can('attendance', 'view'),
    games: can('games', 'view'),
    documents: !!props.documents,
    student: !!props.player.is_student,
    equipment: (props.player.equipment_rentals?.length ?? 0) > 0 || props.handouts !== null,
}));
const activeTab = ref(resolveTab(tabFromUrl(page.url), tabKeys.value));
watch(() => page.url, (url) => { activeTab.value = resolveTab(tabFromUrl(url), tabKeys.value); });
function openTab(key) {
    activeTab.value = resolveTab(key, tabKeys.value);
    // Client-side visit: the URL follows the tab, no server request, no new history entry.
    router.replace({ url: urlWithTab(page.url, activeTab.value), preserveState: true, preserveScroll: true });
}
const tabLabels = computed(() => Object.fromEntries(tabKeys.value.map((key) => [key, t(`player_page.tab.${key}`)])));
const badges = computed(() => tabBadges(props.overview?.badges ?? {}));
function badgeText(badge) {
    if (badge.kind === 'money') return formatMoney(badge.value);
    if (badge.kind === 'percent') return percent(badge.value);
    return String(badge.value);
}
const tabItems = computed(() => tabKeys.value.map((key) => ({
    key,
    label: tabLabels.value[key],
    badge: badges.value[key] ? { text: badgeText(badges.value[key]), tone: badges.value[key].tone } : null,
})));
// «⋯» in the panel: member card (asks the branch when active in several) and delete.
const panelMenu = computed(() => [
    cardRegistrations.value.length > 1
        ? { key: 'card', icon: 'idcard', label: `${t('member_card')}…`, onClick: () => { showCardPicker.value = true; } }
        : { key: 'card', icon: 'idcard', label: t('member_card'), href: cardHref(cardRegistrations.value[0]?.branch_id), target: '_blank' },
    { key: 'delete', icon: 'trash', label: t('delete'), onClick: () => { showDeleteModal.value = true; } },
]);
```

`showDeleteModal` and `showCardPicker` are declared later in the file today; move `const showDeleteModal = ref(false);` (line 185) and `const showCardPicker = ref(false);` (line 92) above this block so the computed can reference them (they are used only after mount, but keeping declarations first avoids a temporal-dead-zone error in `setup`).

- [ ] **Step 4: Replace the template body**

Replace everything between `<div class="space-y-6">` (line 495) and its closing `</div>` (line 808) with the layout below. Every block marked "unchanged" is cut from its current place and pasted as is.

```vue
        <div class="grid grid-cols-1 gap-6 xl:grid-cols-[17.5rem_minmax(0,1fr)] xl:items-start">
            <PlayerPanel
                :player="player"
                :membership-id="shownMembershipId"
                :branches="registrationTabs"
                :branch-id="shownBranchId"
                :can-see-money="canSeeMoney"
                :total-debt="totalDebt"
                :menu-items="panelMenu"
                :missing-documents="overview?.badges?.documents ?? 0"
                @switch-branch="documentBranchId = $event"
                @pay="showPaymentModal = true"
            />

            <div class="min-w-0 space-y-4">
                <PlayerTabBar :tabs="tabItems" :model-value="activeTab" :label="t('player_page.tabs_label')" @update:model-value="openTab" />

                <div v-if="activeTab === 'overview'" id="player-panel-overview" role="tabpanel" aria-labelledby="player-tab-overview" tabindex="0" class="focus:outline-none">
                    <OverviewTab :overview="overview" :tab-labels="tabLabels" @open="openTab" />
                </div>

                <div v-else-if="activeTab === 'money'" id="player-panel-money" role="tabpanel" aria-labelledby="player-tab-money" tabindex="0" class="space-y-6 focus:outline-none">
                    <!-- unchanged: <ChangeOwedCard v-if="canSeeMoney && changeOwed" …/> (old lines 589–596) -->
                    <!-- unchanged: the Subscriptions card (old lines 630–725) -->
                    <!-- unchanged: the Transaction history card (old lines 727–783) -->
                </div>

                <div v-else-if="activeTab === 'attendance'" id="player-panel-attendance" role="tabpanel" aria-labelledby="player-tab-attendance" tabindex="0" class="space-y-6 focus:outline-none">
                    <AttendanceSection v-if="can('attendance', 'view')" :player="player" />
                    <MatchesSection v-if="can('games', 'view')" :player="player" />
                </div>

                <div v-else-if="activeTab === 'documents'" id="player-panel-documents" role="tabpanel" aria-labelledby="player-tab-documents" tabindex="0" class="focus:outline-none">
                    <!-- unchanged: the Documents block (old lines 619–628: BranchSwitch + keyed PlayerDocumentsCard) -->
                </div>

                <div v-else-if="activeTab === 'studies'" id="player-panel-studies" role="tabpanel" aria-labelledby="player-tab-studies" tabindex="0" class="focus:outline-none">
                    <AcademicSection :player="player" :branch-id="shownBranchId" :certificate-thresholds="certificateThresholds" :current-school-year="currentSchoolYear" :institutions="institutions" />
                </div>

                <div v-else-if="activeTab === 'equipment'" id="player-panel-equipment" role="tabpanel" aria-labelledby="player-tab-equipment" tabindex="0" class="space-y-6 focus:outline-none">
                    <EquipmentSection :rentals="player.equipment_rentals ?? []" />
                    <HandoutsSection v-if="handouts" :player="player" :handouts="handouts" />
                </div>

                <div v-else id="player-panel-profile" role="tabpanel" aria-labelledby="player-tab-profile" tabindex="0" class="focus:outline-none">
                    <ProfileDetails :player="player" :membership-id="shownMembershipId" :player-groups="playerGroups" :player-statuses="playerStatuses" :format-date="formatDate" :format-plain-date="formatPlainDate" />
                </div>
            </div>
        </div>
```

What disappears from the old body, on purpose:
- the «المعلومات الأساسية» identity header (photo, name, ID) and the `BranchSwitch` in that card → now in `PlayerPanel`;
- the debt card and its «إضافة دفعة» button → panel (`data-help="player-debt"`, `player-add-payment` move with them); the money tab has no second debt card, because the panel shows the debt on every tab;
- the actions card (edit, member card, delete) → panel pencil + «⋯» menu (`data-help="player-actions"` is on the panel's action row);
- `FamilySection` → inside `ProfileDetails`.
The modals after the body (card picker, payment, edit payment, cancel, subscription edit/remove, assign, manual debt, delete) stay exactly where they are.

- [ ] **Step 5: Build and fix**

Run: `npm run build`
Expected: `✓ built`. Fix any "is not defined" by checking the imports of Step 3.

Run: `npm run i18n:check && npm run test:js`
Expected: both pass.

- [ ] **Step 6: Smoke-check the page in a browser**

Start the demo server (see Task 9, Step 1) and open `/players/1`, `/players/1?tab=money`, `/players/1?tab=nope` (→ overview), click each tab (URL changes, no full reload), press ← / → on the focused tab bar. Fix anything broken before committing.

- [ ] **Step 7: Run the player PHP tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "Player|MoneyGate|ChangeOwed|Academic|Handout|Attendance"`
Expected: OK. (Source-text tests that grep `Show.vue` for a block that moved must be pointed at the new partial file, not weakened.)

- [ ] **Step 8: Commit**

```bash
git add resources/js/Pages/Players/Show.vue resources/js/Pages/Players/Partials/ProfileDetails.vue resources/js/Pages/Players/Partials/EquipmentSection.vue
git commit -m "feat(players): player page as panel + overview + tabs"
```
(Add any test file changed in Step 7.)

---

### Task 7: Deep links open the right tab

**Files:**
- Modify (each `route('players.show', …)` call listed): 
  - `attendance`: `Pages/Attendance/Alerts.vue:47`, `Pages/Attendance/Injuries.vue:43`, `Pages/Attendance/Partials/StatsPlayerTable.vue:58`, `Pages/Attendance/Partials/StatsRanking.vue:16`, `Pages/Attendance/Ranking.vue:46`, `Pages/Dashboard/Partials/AttendanceCard.vue:73`, `Pages/Games/Stats.vue:62`, `Pages/Games/Stats.vue:82`, `Components/Competitions/StatsLeaders.vue:27`
  - `money`: `Pages/Subscriptions/ManualDebts.vue:91,132`, `Pages/Subscriptions/Show.vue:370,407,425`, `Pages/Transactions/Index.vue:360,418,433`, `Pages/Transactions/Partials/TransactionForm.vue:286`, `Pages/Transactions/Show.vue:110,192`
  - `equipment`: `Pages/Equipment/History.vue:140`, `Pages/Equipment/Out.vue:71,112`, `Pages/Handouts/Show.vue:231,269`
  - `profile`: `Pages/Players/CategoryMoves.vue:128,161,194`, `Pages/Players/JoinDates.vue:109`
  - unchanged (overview): `Pages/Activities/Show.vue`, `Pages/Players/Duplicates.vue`, `Pages/Players/Edit.vue`, `Pages/Players/Index.vue`, `Pages/Players/MergeDuplicates.vue`, `Pages/Players/Partials/PlayerForm.vue`
  (all paths under `resources/js/`)
- Test: `tests/Feature/Players/PlayerPageDeepLinksTest.php`

**Interfaces:**
- Consumes: `?tab=` keys (Global Constraints).

- [ ] **Step 1: Write the failing test** (source-text, the pattern of `tests/Feature/AttendanceSheetLinksTest.php`)

```php
<?php

namespace Tests\Feature\Players;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Spec 2026-12-20 §4: links into the player page open the tab of their context. */
class PlayerPageDeepLinksTest extends TestCase
{
    public static function links(): array
    {
        return [
            ['Pages/Attendance/Alerts.vue', 'attendance'],
            ['Pages/Attendance/Injuries.vue', 'attendance'],
            ['Pages/Attendance/Partials/StatsPlayerTable.vue', 'attendance'],
            ['Pages/Attendance/Partials/StatsRanking.vue', 'attendance'],
            ['Pages/Attendance/Ranking.vue', 'attendance'],
            ['Pages/Dashboard/Partials/AttendanceCard.vue', 'attendance'],
            ['Pages/Games/Stats.vue', 'attendance'],
            ['Components/Competitions/StatsLeaders.vue', 'attendance'],
            ['Pages/Subscriptions/ManualDebts.vue', 'money'],
            ['Pages/Subscriptions/Show.vue', 'money'],
            ['Pages/Transactions/Index.vue', 'money'],
            ['Pages/Transactions/Partials/TransactionForm.vue', 'money'],
            ['Pages/Transactions/Show.vue', 'money'],
            ['Pages/Equipment/History.vue', 'equipment'],
            ['Pages/Equipment/Out.vue', 'equipment'],
            ['Pages/Handouts/Show.vue', 'equipment'],
            ['Pages/Players/CategoryMoves.vue', 'profile'],
            ['Pages/Players/JoinDates.vue', 'profile'],
        ];
    }

    #[Test]
    #[DataProvider('links')]
    public function every_player_link_of_the_page_names_its_tab(string $file, string $tab): void
    {
        $source = (string) file_get_contents(resource_path("js/{$file}"));
        preg_match_all("/route\\('players\\.show',[^)]*\\)/", $source, $calls);

        $this->assertNotEmpty($calls[0], "{$file} has no player link");
        foreach ($calls[0] as $call) {
            $this->assertStringContainsString("tab: '{$tab}'", $call, "{$file}: {$call}");
        }
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Players/PlayerPageDeepLinksTest.php`
Expected: FAIL on every row ("does not contain tab: '…'").

- [ ] **Step 3: Add the tab to each call**

Two shapes exist. A bare id becomes an object:

```js
route('players.show', r.player_id)
// becomes
route('players.show', { player: r.player_id, tab: 'attendance' })
```

An object gains the key, right after `player`:

```js
route('players.show', { player: row.player_id, ...(props.branchId ? { attendance_branch: props.branchId } : {}) })
// becomes
route('players.show', { player: row.player_id, tab: 'attendance', ...(props.branchId ? { attendance_branch: props.branchId } : {}) })
```

Apply to every call in the files of the Files list, with the tab of its group. Leave the "unchanged (overview)" files alone.

- [ ] **Step 4: Run the test and the build**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Players/PlayerPageDeepLinksTest.php` → PASS (18).
Run: `npm run build` → `✓ built`.

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/Players/PlayerPageDeepLinksTest.php resources/js/Pages/Attendance/Alerts.vue resources/js/Pages/Attendance/Injuries.vue resources/js/Pages/Attendance/Partials/StatsPlayerTable.vue resources/js/Pages/Attendance/Partials/StatsRanking.vue resources/js/Pages/Attendance/Ranking.vue resources/js/Pages/Dashboard/Partials/AttendanceCard.vue resources/js/Pages/Games/Stats.vue resources/js/Components/Competitions/StatsLeaders.vue resources/js/Pages/Subscriptions/ManualDebts.vue resources/js/Pages/Subscriptions/Show.vue resources/js/Pages/Transactions/Index.vue resources/js/Pages/Transactions/Partials/TransactionForm.vue resources/js/Pages/Transactions/Show.vue resources/js/Pages/Equipment/History.vue resources/js/Pages/Equipment/Out.vue resources/js/Pages/Handouts/Show.vue resources/js/Pages/Players/CategoryMoves.vue resources/js/Pages/Players/JoinDates.vue
git commit -m "feat(players): links into the player page open the tab of their context"
```

---

### Task 8: Help Center (articles, shots)

**Files:**
- Modify: `resources/help/{ar,fr,en}/players/player-page.md` (rewritten), and in ar/fr/en: `players/documents.md`, `players/edit-player.md`, `players/branch-registrations.md`, `players/status-history.md`, `subscriptions/take-payment.md`, `subscriptions/fix-payment.md`, `subscriptions/previous-debt.md`, `subscriptions/receipts.md`, `finance/transaction-history.md`, `attendance/alerts-injuries.md`, `attendance/training-groups.md`, `competitions/statistics.md`
- Modify: `resources/help/shots.js`; retaken files under `public/help-shots/{ar,fr,en}/`

**Interfaces:**
- Consumes: anchors from Task 5/6 (`player-panel`, `player-header`, `player-tabs`, `player-actions`, `player-debt`, `player-add-payment`, `player-edit`, `player-more`, `player-tabs-bar`, `player-tab-<key>`, `player-todo`, `player-tiles`) and the kept anchors.

- [ ] **Step 1: Point each player-page shot at its tab** in `resources/help/shots.js` (change only `url`):

| Shot | New `url` |
|---|---|
| `player-show` | `/players/1?tab=profile` |
| `player-show-2` | `/players/2` (unchanged) |
| `player-show-2-cards` | `/players/2?tab=profile` |
| `player-documents`, `player-documents-receive`, `player-documents-photo` | `/players/1?tab=documents` |
| `player-status-history` | `/players/1?tab=profile` |
| `payment-button`, `payment-modal`, `payment-modal-bottom`, `debt-pay-button`, `debt-pay-modal` | unchanged (`/players/8`, `/players/6`: the panel button) |
| `fix-history`, `fix-edit-modal` | `/players/3?tab=money` |
| `fix-sub-card`, `fix-sub-modal` | `/players/5?tab=money` |
| `debt-button`, `debt-modal`, `debt-card` | `/players/6?tab=money` |
| `receipt-ticket-button`, `receipt-tx-show`, `fin-tx-history`, `receipt-verify-code`, `receipt-verify-result` | `/players/1?tab=money` |
| `att-injury-details` | `/players/4?attendance_branch=2&tab=attendance` |
| `comp-statistics-player` | `/players/3?tab=attendance` |

Also check each shot's `before` helper (e.g. `openAhmedTransaction`, `openAhmedTransactionScrolled`, `ahmedReceiptCode`): any `page.goto('/players/…')` inside a helper gets the same `?tab=` as its shot.

Add one new shot right after `player-show`:

```js
    {
        // The Overview tab: «يحتاج انتباهك» (this demo player owes money) and the tiles, under the tab bar.
        name: 'player-overview',
        url: '/players/8',
        targets: ['player-todo', 'player-tiles', 'player-tabs-bar'],
    },
```

- [ ] **Step 2: Rewrite `players/player-page.md`** — ar:

```markdown
---
title: كيف أقرأ صفحة اللاعب
summary: تعرّف على صفحة اللاعب: بطاقته الثابتة، و«نظرة عامة»، والأقسام.
pages: [players.show]
keywords: [صفحة اللاعب, ملف اللاعب, رقم العضوية, بطاقة العضوية, الفروع, نظرة عامة, يحتاج انتباهك, الأقسام]
related: [players/find-player, players/edit-player, players/documents]
---

تفتح صفحة اللاعب عندما تضغط على اسمه في صفحة «اللاعبون».

:::example
نقرأ صفحة **أحمد بن علي**، لاعب كرة القدم في فئة «أقل من 14 سنة».
:::

:::step انظر إلى بطاقة اللاعب
في الحاسوب، البطاقة على يمين الصفحة وتبقى ظاهرة عندما تنزل. في اللوحي والهاتف، هي أعلى الصفحة. فيها صورة اللاعب واسمه الكامل ورقم عضويته وعمره، ثم حالته وفئته. إن لم تكن له صورة، يظهر أول حرف من اسمه.
::figure player-show ring=player-header
:::

:::step تعرّف على الأزرار
تحت الاسم «الدين المستحق» وزر «إضافة دفعة»، إن كانت لك صلاحية المالية. بجانبه القلم لتعديل اللاعب، والزر «⋯» لطباعة «بطاقة العضوية» أو لحذف اللاعب. لاعب له معاملات، حتى الملغاة، لا يُحذف نهائيًا أبدًا. ضع الفأرة على زر ليظهر اسمه.
::figure player-show ring=player-actions zoom=player-edit
:::

:::step اقرأ «نظرة عامة»
هذا القسم يفتح أولًا. في أعلاه «يحتاج انتباهك»: دين، وثائق ناقصة، معدات لم تُرجَع، تنبيه حضور أو إصابة. في آخر كل سطر اسم القسم: اضغطه ليفتح. تحته أرقام سريعة: الدين، الحضور في آخر 30 يومًا، الوثائق، المباريات.
::figure player-overview ring=player-todo,player-tiles
:::

:::step افتح قسمًا
فوق المحتوى شريط الأقسام: «المالية»، «الحضور»، «الوثائق»، «الدراسة»، «المعدات»، «الملف الشخصي». الرقم بجانب القسم يقول أين تنظر: مبلغ الدين، نسبة الحضور، عدد الوثائق الناقصة. في الهاتف، اسحب الشريط جانبًا لترى بقية الأقسام.
::figure player-overview ring=player-tabs-bar
:::

:::step انظر إلى مربع الفرع
اضغط «الملف الشخصي». فيه مربع لكل فرع يلعب فيه اللاعب، فيه «تاريخ الانضمام» و«الفئة» و«حالة العضوية»، ورقم العضوية في هذا الفرع.
::figure player-show ring=player-registrations
:::

:::step بدّل بين الفرعين
هذه الخطوة للاعب المسجّل في فرعين، مثل ياسين بوزيد. يظهر اسما الفرعين في بطاقة اللاعب. اضغط على اسم فرع: يظهر رقم عضويته ووثائقه في هذا الفرع.
::figure player-show-2 ring=player-tabs
:::

:::tip
بطاقة «الوضعية العائلية» في «الملف الشخصي». تعرض حالة الأب والأم والوالدين. إن كان أحد الوالدين متوفى، تظهر بجانب عنوانها علامة «يتيم». لم تُملأ بعد؟ اضغط «املأ الوضعية العائلية».
:::

:::tip
لا ترى قسمًا يراه زميلك؟ يظهر كل قسم لمن له صلاحيته فقط. اطلبها من مسؤول النادي.
:::
```

fr (`resources/help/fr/players/player-page.md`):

```markdown
---
title: Comment lire la page d'un joueur
summary: Découvrez la page d'un joueur : sa carte fixe, la « Vue d'ensemble » et les sections.
pages: [players.show]
keywords: [page du joueur, fiche du joueur, profil, numéro d'adhésion, carte de membre, sections, vue d'ensemble, à traiter]
related: [players/find-player, players/edit-player, players/documents]
---

La page d'un joueur s'ouvre quand vous cliquez sur son nom dans la page « Joueurs ».

:::example
Nous lisons la page de **أحمد بن علي**, joueur de football dans la catégorie « أقل من 14 سنة ».
:::

:::step Regardez la carte du joueur
Sur ordinateur, la carte est sur le côté de la page et reste visible quand vous descendez. Sur tablette et téléphone, elle est en haut de la page. Elle montre la photo, le nom complet, le numéro d'adhésion et l'âge, puis le statut et la catégorie. Sans photo, la première lettre du nom s'affiche.
::figure player-show ring=player-header
:::

:::step Repérez les boutons
Sous le nom : « Dette en cours » et le bouton « Ajouter un paiement », si vous avez le droit Finances. À côté, le crayon pour modifier le joueur, et le bouton « ⋯ » pour imprimer la « Carte de membre » ou supprimer le joueur. Un joueur qui a des transactions, même annulées, n'est jamais supprimé définitivement. Passez la souris sur un bouton pour voir son nom.
::figure player-show ring=player-actions zoom=player-edit
:::

:::step Lisez la « Vue d'ensemble »
Cette section s'ouvre en premier. En haut, « À traiter » : dette, documents manquants, équipement non rendu, alerte de présence ou blessure. Chaque ligne finit par le nom d'une section : cliquez-le pour l'ouvrir. Dessous, quelques chiffres : dette, présence des 30 derniers jours, documents, matchs.
::figure player-overview ring=player-todo,player-tiles
:::

:::step Ouvrez une section
Au-dessus du contenu, la barre des sections : « Paiements », « Présence », « Documents », « Études », « Équipement », « Profil ». Le nombre à côté d'une section dit où regarder : montant dû, taux de présence, documents manquants. Sur téléphone, faites glisser la barre sur le côté pour voir les autres sections.
::figure player-overview ring=player-tabs-bar
:::

:::step Regardez le bloc de la branche
Cliquez « Profil ». Vous y trouvez un bloc par branche où le joueur pratique, avec « Date d'adhésion », « Catégorie », « Statut d'adhésion » et le numéro d'adhésion dans cette branche.
::figure player-show ring=player-registrations
:::

:::step Passez d'une branche à l'autre
Cette étape concerne un joueur inscrit dans deux branches, comme ياسين بوزيد. Les deux noms de branche apparaissent dans la carte du joueur. Cliquez sur un nom : son numéro d'adhésion et ses documents dans cette branche s'affichent.
::figure player-show-2 ring=player-tabs
:::

:::tip
Le bloc « Situation familiale » est dans « Profil ». Il montre la situation du père, de la mère et des parents. Si l'un des parents est décédé, la mention « Orphelin » s'affiche à côté du titre. Pas encore rempli ? Cliquez « Remplir la situation familiale ».
:::

:::tip
Vous ne voyez pas une section que votre collègue voit ? Chaque section n'apparaît qu'à qui en a le droit. Demandez-le au responsable du club.
:::
```

en (`resources/help/en/players/player-page.md`):

```markdown
---
title: How to read a player's page
summary: Learn the player's page: the fixed player card, the "Overview" and the sections.
pages: [players.show]
keywords: [player page, player profile, membership number, member card, branches, overview, needs attention, sections]
related: [players/find-player, players/edit-player, players/documents]
---

A player's page opens when you click their name on the "Players" page.

:::example
We read the page of **أحمد بن علي**, a football player in the "أقل من 14 سنة" category.
:::

:::step Look at the player card
On a computer, the card is at the side of the page and stays visible as you scroll. On a tablet or phone, it sits at the top. It shows the photo, full name, membership number and age, then the status and category. Without a photo, the first letter of the name shows.
::figure player-show ring=player-header
:::

:::step Learn the buttons
Under the name: "Outstanding debt" and the "Add Payment" button, if you have the Finance right. Next to it, the pencil to edit the player, and the "⋯" button to print the "Member Card" or delete the player. A player with transactions, even cancelled ones, is never deleted for good. Hover over a button to see its name.
::figure player-show ring=player-actions zoom=player-edit
:::

:::step Read the "Overview"
This section opens first. At the top, "Needs attention": debt, missing documents, equipment not returned, an attendance alert or an injury. Each line ends with a section name: click it to open that section. Below are a few numbers: debt, attendance over the last 30 days, documents, matches.
::figure player-overview ring=player-todo,player-tiles
:::

:::step Open a section
Above the content is the section bar: "Payments", "Attendance", "Documents", "Studies", "Equipment", "Profile". The number next to a section tells you where to look: amount owed, attendance rate, missing documents. On a phone, slide the bar sideways to see the other sections.
::figure player-overview ring=player-tabs-bar
:::

:::step Look at the branch box
Click "Profile". There is one box per branch the player plays in, with "Join date", "Category", "Membership status" and the membership number in that branch.
::figure player-show ring=player-registrations
:::

:::step Switch between the two branches
This step is for a player registered in two branches, such as ياسين بوزيد. Both branch names show in the player card. Click a name: the membership number and documents in that branch show.
::figure player-show-2 ring=player-tabs
:::

:::tip
The "Family situation" card is in "Profile". It shows the status of the father, the mother and the parents. If a parent has died, an "Orphan" mark shows next to its title. Not filled in yet? Click "Fill in the family situation".
:::

:::tip
Don't see a section a colleague sees? Each section shows only to people with its right. Ask the club administrator.
:::
```

Before saving fr/en, check every quoted UI label against `resources/js/i18n/fr.json` / `en.json` (e.g. `outstanding_debt`, `add_payment`, `member_card`, `basic_info`, the family-section button) and use the exact app wording.

- [ ] **Step 3: Update the other 12 articles (ar, then the fr and en twins)**

In each article below, every instruction to scroll to a block of the player page becomes "open the tab". Rule: replace the scroll sentence ("انزل إلى بطاقة «X»… أدر عجلة الفأرة…" / "faites défiler…" / "scroll down…") with one sentence that names the tab and the block. Keep the rest of each step. Lines found with `grep -nE "انزل|أدر عجلة|بطاقة «" resources/help/ar/<file>`:

| Article | Line(s) (ar) | New ar sentence (fr/en: same meaning, app wording) |
|---|---|---|
| `players/documents.md` | 9, step title 15, 16 | title: «افتح «الوثائق»»; text: «في صفحة أحمد، اضغط قسم «الوثائق».» |
| `players/edit-player.md` | 21 | «الزر في بطاقة اللاعب: القلم بجانب «إضافة دفعة». اضغط عليه.» |
| `players/status-history.md` | the step that shows the history on the player page | «في صفحة اللاعب، اضغط «الملف الشخصي»: سجل الحالات في مربع الفرع.» |
| `players/branch-registrations.md` | the step that checks the result on the player page | «في صفحة اللاعب، اضغط «الملف الشخصي» لترى مربع «السباحة».» |
| `subscriptions/take-payment.md` | 46 | «في قسم «المالية»، في «سجل المعاملات»، يظهر سطران…» (rest unchanged) |
| `subscriptions/fix-payment.md` | 17, 32 | «افتح صفحة أمين من «اللاعبون»، ثم اضغط قسم «المالية».» / same for إسلام |
| `subscriptions/previous-debt.md` | 17, 27 | «افتح صفحة أيوب، واضغط قسم «المالية»: بطاقة «الاشتراكات» فيه.» |
| `subscriptions/receipts.md` | 17, 65 | «افتح صفحة أحمد، واضغط قسم «المالية»: «سجل المعاملات» فيه.» / «في قسم «المالية»، في بطاقة «الاشتراكات»…» |
| `finance/transaction-history.md` | the step reaching the payment from the player page | «في صفحة اللاعب، اضغط قسم «المالية».» |
| `attendance/alerts-injuries.md` | 48 | «قسم «الإصابات» في أسفل بطاقة «الحضور»، في قسم «الحضور» من صفحة اللاعب.» |
| `attendance/training-groups.md` | 42 (only if it reads the player page) | «افتح صفحة سارة، واضغط «تعديل اللاعب».» (unchanged if it does not scroll) |
| `competitions/statistics.md` | step title 45, 46, 51 | title: «افتح قسم «الحضور» في صفحة لاعب»; «انزل إلى قسم «المباريات»» → «اضغط قسم «الحضور»: «المباريات» تحت الحضور.»; 51: «ترى هناك «المباريات» في قسم «الحضور».» |

Then the fr and en twins of each article: find the same steps (same `::figure` names) and apply the same change in the article's language, using the tab names from Task 4 (`Paiements` / `Payments`, `Présence` / `Attendance`, `Documents`, `Profil` / `Profile`).

- [ ] **Step 4: Validate the content**

Run: `php artisan help:check && php artisan help:check --locale=fr && php artisan help:check --locale=en`
Expected before retaking: may report `rings unknown target "player-todo"` etc. (shots not retaken yet) — nothing else.

- [ ] **Step 5: Retake the shots** (build first: the shots use `public/build`)

```bash
npm run build
N="player-show player-overview player-show-2 player-show-2-cards player-documents player-documents-receive player-documents-photo player-status-history payment-button payment-modal payment-modal-bottom fix-history fix-edit-modal fix-sub-card fix-sub-modal debt-button debt-modal debt-card debt-pay-button debt-pay-modal receipt-ticket-button receipt-tx-show fin-tx-history receipt-verify-code receipt-verify-result att-injury-details comp-statistics-player"
for l in ar fr en; do npm run help:shots -- --locale=$l $N; done
```
Run it in the background (it takes several minutes). Expected: a `✓ light …` and `✓ dark …` line per shot and language. A `✗` names the missing anchor or a stale `before` step: fix that shot and rerun only it.

- [ ] **Step 6: Re-validate**

Run: `php artisan help:check && php artisan help:check --locale=fr && php artisan help:check --locale=en`
Expected: `Help content OK` three times. Then `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter Help` → OK.

Look at `public/help-shots/ar/light/player-overview.webp` and `public/help-shots/ar/light/player-show.webp` (convert with `sharp` to PNG to view): the rings sit on the to-do box, the tiles, the tab bar and the panel.

- [ ] **Step 7: Commit**

```bash
git add resources/help/shots.js resources/help/ar resources/help/fr resources/help/en public/help-shots
git commit -m "docs(help): player page tabs in the Help Center, shots retaken"
```

---

### Task 9: Verification and browser QA

**Files:**
- Create (scratchpad, not committed): `playerpage-qa.mjs`

- [ ] **Step 1: Start the demo server**

```bash
source "<scratchpad>/env.sh" && php artisan migrate --force && php artisan serve --no-reload --port=2099
```
(in the background), then wait for HTTP 200:
```bash
for i in $(seq 1 30); do c=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:2099/login); [ "$c" = 200 ] && break; sleep 1; done; echo $c
```
Login: `demo` / `demo-help-2026`.

- [ ] **Step 2: Write and run the Playwright check** (`playerpage-qa.mjs` in the scratchpad)

```js
import { chromium } from 'file:///d:/irnb-laravel/node_modules/playwright/index.mjs';
const base = 'http://127.0.0.1:2099';
const S = process.argv[2];
const browser = await chromium.launch();
async function login(ctx) {
  const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(e.message));
  await page.goto(`${base}/login`); await page.fill('#username', 'demo'); await page.fill('#password', 'demo-help-2026');
  await Promise.all([page.waitForURL((u) => !u.pathname.startsWith('/login')), page.press('#password', 'Enter')]);
  await page.goto(`${base}/lang/ar`);
  return { page, errors };
}
for (const [name, viewport] of [['desktop', { width: 1440, height: 900 }], ['tablet', { width: 820, height: 1180 }], ['phone', { width: 390, height: 844 }]]) {
  for (const theme of ['light', 'dark']) {
    const ctx = await browser.newContext({ viewport, isMobile: name === 'phone', hasTouch: name === 'phone' });
    await ctx.addInitScript((t) => localStorage.setItem('theme', t), theme);
    const { page, errors } = await login(ctx);
    await page.goto(`${base}/players/8`, { waitUntil: 'networkidle' });
    const tabs = await page.locator('[role="tab"]').allInnerTexts();
    console.log(name, theme, 'tabs', tabs.map((x) => x.replace(/\s+/g, ' ')));
    console.log(name, theme, 'todo', await page.locator('[data-help="player-todo"] li').count());
    await page.screenshot({ path: `${S}/pp-${name}-${theme}.png` });
    await page.locator('[data-help="player-tab-money"]').click();
    await page.waitForTimeout(300);
    console.log(name, theme, 'url after money', page.url().replace(base, ''));
    await page.locator('[data-help="player-tab-money"]').focus();
    await page.keyboard.press('ArrowLeft'); // RTL: next tab
    console.log(name, theme, 'arrow ->', await page.evaluate(() => document.activeElement?.dataset.key));
    await page.goto(`${base}/players/8?tab=nope`, { waitUntil: 'networkidle' });
    console.log(name, theme, 'bad tab ->', await page.locator('[role="tab"][aria-selected="true"]').getAttribute('data-key'));
    await page.goto(`${base}/players/8?tab=documents`, { waitUntil: 'networkidle' });
    console.log(name, theme, 'deep link ->', await page.locator('[role="tab"][aria-selected="true"]').getAttribute('data-key'));
    console.log(name, theme, 'errors', errors);
    await ctx.close();
  }
}
await browser.close();
```

Run: `node <scratchpad>/playerpage-qa.mjs <scratchpad>`
Expected for each size and theme: 6–7 tabs; `todo` ≥ 1; `url after money` = `/players/8?tab=money`; `arrow ->` = `attendance`; `bad tab ->` = `overview`; `deep link ->` = `documents`; `errors []`. Look at the six screenshots: panel as a right column on desktop, compact header on tablet/phone, tab bar readable in dark mode.

- [ ] **Step 3: A payment returns to the money tab** (manual, in the browser at 1440 px): open `/players/8?tab=money`, «إضافة دفعة», pay a small amount, save → the page reloads on `?tab=money` with the success message.

- [ ] **Step 4: Stop the server**

PowerShell: `Get-NetTCPConnection -LocalPort 2099 -State Listen | ForEach-Object { Stop-Process -Id $_.OwningProcess -Force }`

- [ ] **Step 5: Full checks**

```bash
php artisan config:clear
php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit
php artisan config:cache
npm run test:js
npm run i18n:check
npm run build
```
Expected: PHPUnit `OK`, JS all pass, i18n exit 0, build `✓`.

- [ ] **Step 6: Report** to the owner what was verified (sizes, themes, tests), with screenshots, and ask before pushing or tagging. Update the memory file `player-page-workspace.md` with the commit range and "P1 done, local".
