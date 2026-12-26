# Services P2: Bulk Trip Entry — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An «إضافة عدة رحلات» / "Add several trips" helper on the service page. It lists either the scope's held sessions and away/neutral matches in a period, or one row per chosen weekday. The user edits and ticks rows in a preview, then saves them all in one transaction. Rows already logged are skipped, never duplicated.

**Architecture:**
- One server class, `App\Services\Services\ServiceBulkTrips`, builds the preview rows and saves them. Preview and save use the same eligibility rules, so they always agree.
  - It reuses P1's `ServiceLinks` session/match readers, which this plan makes public and gives a `date` key.
  - Weekday dates are generated on the server too (`ServiceBulkTrips::dates()`).
- The helper is a **dedicated page**, `GET /services/{service}/bulk` (`services.bulk.create`, Inertia `Services/Bulk`), not a modal. `Modal` caps at `2xl` (672 px), and an editable table of up to 200 rows needs the full width.
  - The page validates its query string and sends the preview as the `rows` prop. "Show the list" is an Inertia partial reload (`only: ['rows', 'query']`).
  - `POST /services/{service}/bulk` (`services.bulk.store`) saves the ticked rows. It re-checks everything on the server and redirects to the service page with a counted flash.
- Money gate as P1: rows carry `price` only with Finance → view. Without it, the server ignores any sent price and uses the service's default price.

**Tech Stack:** Laravel 13, PHPUnit 11 (`#[Test]`), Inertia + Vue 3.4 `<script setup>`, vue-i18n flat dotted keys, `node --test` for JS units.

Spec: `docs/superpowers/specs/2026-12-25-recurring-services-design.md`, package **P2** (decisions D2, D4, D7, D8, D9). It builds on the P1 plan `docs/superpowers/plans/2026-12-25-services-p1-services-trips.md` and uses its exact names: `Service`, `ServiceTrip` (`LINK_TYPES`), `ServiceLinks`, `ServiceLookups::tags()`, `ServiceController::serviceProps()`, `TagFields.vue`, `tagText()`, the `svc.*` keys and the `services` permission module.

## Global Constraints

- Owner decisions D1–D12 in the spec are final. P2 implements D9: **both** helpers (from sessions/matches, and by weekdays).
- **From sessions and matches:**
  - It lists **held** training sessions only (`state = held`). Planned and cancelled sessions are left out.
  - It lists matches with `side` = `away` or `neutral` only; home matches are left out.
  - It also leaves out matches whose `status` is `cancelled` or `postponed`, because no trip happened. `scheduled` and `played` matches are listed.
  - The scope works like this:
    - A branch narrows sessions (`training_sessions.branch_id`) and matches (`teams.branch_id`).
    - A category narrows sessions (the `training_session_category` pivot, via `includingCategory`) and matches (the team's `category_team`).
    - A group narrows **sessions only**, by exact `group_id`. Matches have no group.
  - A ticked row makes one **linked** trip (`linked_type` + `linked_id`). Its date is the session's or match's own date, read on the server. Its tags are the item's, edited in the preview.
- **By weekdays:**
  - Weekdays are ISO numbers, 1 = Monday … 7 = Sunday, as in `AttendanceSettingsController`.
  - Each matching date in the period makes one **unlinked** trip with the service's default tags.
  - A date that already has an unlinked trip for this service is "already logged".
- **Already logged:**
  - A linked row is already logged when this service has a trip with the same `linked_type` + `linked_id`.
  - A weekday row is already logged when this service has a trip on that date with `linked_type` null.
  - Such rows are greyed in the preview and can't be ticked.
  - On save they are re-checked and skipped, and so are duplicates inside the request.
  - The unique index `service_trips_link_unique` is the last guard for linked rows. A clash during the save rolls the whole save back (`flash.service_trips_conflict`).
- A preview period is at most 366 days, `from` and `to` included (`ServiceBulkTrips::MAX_DAYS`).
- **Cap:** 200 rows per save (`ServiceBulkTrips::MAX_ROWS`, as `ReceiveStockRequest::MAX_NUMBERED_UNITS`). More is a validation error on `rows`.
- **Money gate:**
  - Without Finance → view (`App\Support\Money::canSee`), the page sends no `price` and no `service.default_price`, and the save ignores any `rows.*.price` and uses `services.default_price`.
  - With Finance → view, every row's price is required.
- **Rights:** both routes need `services` → `add`, set as explicit overrides in `config/permissions.php`.
- **Activity:** the save is recorded once from `config/activity.php` as `SETTING_ITEM_CREATED`, with kind `service_trips` and `count` = rows sent. An `error` flash records nothing.
- Never delete `transactions` rows. P2 writes no transactions.
- **i18n:**
  - Flat dotted keys, `svc.*` prefix, in ar, fr and en. Add keys with `node scripts/i18n-add.mjs <file.json>`.
  - Use `t()` directly, never `te()`.
  - A key segment after a message must never be a String method name (`link`, `search`, …). Every P2 key is a flat `svc.bulk_*` or `flash.service_trips_*`.
  - Every `flash.*` key a controller uses must exist in all three catalogs (`tests/Feature/FlashTranslationTest.php`).
  - Avoid Arabic plural forms: counts are written as "label: {count}".
- **Layout:**
  - On a phone (`useIsPhone()`), the preview is a `PhoneCardList` with checkboxes. On wider screens it is a table in an `overflow-x-auto` card.
  - Nothing scrolls sideways at 390 or 320 px.
  - Every new class has a dark-mode twin.
- No Help Center article in P2; P3 writes it. Add `data-help` hooks on the new controls: `svc-bulk-add`, `svc-bulk-mode`, `svc-bulk-show`, `svc-bulk-save`.
- Stage files explicitly (`git add <path>`), never `git add -A` or `.`.
- **Workspace:** keep working in the worktree `D:\irnb-services-p1`, where `vendor` and `node_modules` are already copied.
  - After P1 is merged into local `main`, create the branch from it: `git -C D:/irnb-services-p1 switch -c feat/services-p2 main`.
  - Run `php artisan config:clear` before tests, because tests refuse a cached config.
- PHP tests: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit <path>`. Never run two test runs in parallel.
- **Test data:**
  - Factories exist only for `User` and `Role`. Create every other model with `Model::create([...])`.
  - A role-limited user is `User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $p])->id])`. Admin is `User::factory()->admin()->create()`.
- Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## File map

| File | Responsibility |
|------|----------------|
| `app/Services/Services/ServiceLinks.php` (P1, modify) | `sessions()` / `games()` become public and return `date` |
| `app/Services/Services/ServiceBulkTrips.php` (create) | Preview rows (linked / weekdays), weekday dates, the save |
| `app/Http/Controllers/ServiceBulkController.php` (create) | Bulk page (query validation + preview) and the save |
| `routes/web.php` (modify) | `services.bulk.create`, `services.bulk.store` |
| `config/permissions.php` (modify) | Both routes → `['services', 'add']` |
| `config/activity.php` (modify) | Activity entry for `services.bulk.store` |
| `resources/js/lib/serviceBulk.js` (create) | Pure helpers: `isoWeekday`, `toItems`, `bulkPayload` |
| `resources/js/Pages/Services/Bulk.vue` (create) | The page: mode, period, scope / weekdays, preview, save |
| `resources/js/Pages/Services/Partials/TagFields.vue` (P1, modify) | Optional `emptyLabel` prop ("— All —" in the scope) |
| `resources/js/Pages/Services/Show.vue` (P1, modify) | "Add several trips" button |
| `resources/js/i18n/{ar,fr,en}.json` (modify) | `svc.bulk_*` + `flash.service_trips_*` |
| `tests/Unit/ServiceBulkDatesTest.php` | Weekday date generation |
| `tests/Feature/Services/ServiceBulkPreviewTest.php` | Preview contents (held only, away/neutral only, scope, already logged, money) |
| `tests/Feature/Services/ServiceBulkEntryTest.php` | Routes: rights, query, money gate, save (duplicates, cap, atomicity, activity) |
| `tests/js/serviceBulk.test.mjs` | JS helpers |

---

### Task 1: Preview rows and weekday dates (`ServiceBulkTrips`)

**Files:**
- Modify: `app/Services/Services/ServiceLinks.php` (P1: the `sessions()` and `games()` methods)
- Create: `app/Services/Services/ServiceBulkTrips.php`
- Test: `tests/Unit/ServiceBulkDatesTest.php`, `tests/Feature/Services/ServiceBulkPreviewTest.php`

**Interfaces:**
- Consumes:
  - P1 `ServiceLinks`: private `sessions(callable $scope): Collection` and `games(callable $scope): Collection` yield arrays `{type, id, label, cancelled, branch_id, category_id, group_id}`.
  - `TrainingSession::scopeIncludingCategory(Builder, int)`.
  - `Service` (`branch_id`, `category_id`, `group_id`, `default_price` cast `decimal:2`, `trips()`).
  - `ServiceTrip` (`linked_type`, `linked_id`, `date`).
- Produces:
  - `ServiceLinks::sessions(callable $scope): Collection` and `ServiceLinks::games(callable $scope): Collection`, now **public**. Each item also has `'date' => 'Y-m-d'`.
  - `App\Services\Services\ServiceBulkTrips` constants:
    - `MAX_ROWS = 200`, `MAX_DAYS = 366`, `MODES = ['linked', 'weekdays']`
    - `LINK_TYPES = ['training_session', 'game']`
    - `GAME_SIDES = ['away', 'neutral']`, `GAME_LEFT_OUT = ['cancelled', 'postponed']`
  - `preview(Service $service, array $query, bool $money): array`.
    - `$query` = `{mode: ?string, from: string, to: string, branch_id: ?int, category_id: ?int, group_id: ?int, weekdays: list<int>}`.
    - Returns a list of rows.
  - `linkedRows(Service $service, string $from, string $to, ?int $branchId, ?int $categoryId, ?int $groupId): array`.
  - `weekdayRows(Service $service, string $from, string $to, array $weekdays): array`.
  - `static dates(string $from, string $to, array $weekdays): list<string>`.
  - Row shape (array): `key` (`"training_session:12"`, `"game:7"`, `"date:2026-12-01"`), `date`, `linked_type` (?string), `linked_id` (?int), `label` (string, `''` for weekday rows), `branch_id`, `category_id`, `group_id` (?int), `logged` (bool), and `price` (string) only when `$money`.
  - Private helpers that Task 2's `save()` will use: `eligibleSessions(Builder): Builder`, `eligibleGames(Builder): Builder`, `loggedLinks(Service): array<string,true>`, `loggedDates(Service): array<string,true>`.

- [ ] **Step 1: Write the failing date test**

`tests/Unit/ServiceBulkDatesTest.php`:

```php
<?php

namespace Tests\Unit;

use App\Services\Services\ServiceBulkTrips;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ServiceBulkDatesTest extends TestCase
{
    #[Test]
    public function it_lists_the_ticked_weekdays_of_the_period_both_ends_included(): void
    {
        // 2026-12-01 is a Tuesday (ISO 2); Thursday is ISO 4.
        $this->assertSame(
            ['2026-12-01', '2026-12-03', '2026-12-08', '2026-12-10'],
            ServiceBulkTrips::dates('2026-12-01', '2026-12-10', [2, 4]),
        );
    }

    #[Test]
    public function it_crosses_months_and_years_and_reads_sunday_as_seven(): void
    {
        // 2026-12-28 and 2027-01-04 are Mondays; 2027-01-03 is a Sunday.
        $this->assertSame(['2026-12-28', '2027-01-03', '2027-01-04'], ServiceBulkTrips::dates('2026-12-28', '2027-01-05', [1, 7]));
    }

    #[Test]
    public function it_takes_string_weekdays_and_returns_nothing_without_days_or_with_an_empty_period(): void
    {
        $this->assertSame(['2026-12-01'], ServiceBulkTrips::dates('2026-12-01', '2026-12-01', ['2']));
        $this->assertSame([], ServiceBulkTrips::dates('2026-12-01', '2026-12-31', []));
        $this->assertSame([], ServiceBulkTrips::dates('2026-12-10', '2026-12-01', [1, 2, 3, 4, 5, 6, 7]));
    }

    #[Test]
    public function it_never_walks_past_the_longest_period(): void
    {
        $this->assertCount(ServiceBulkTrips::MAX_DAYS, ServiceBulkTrips::dates('2026-01-01', '2030-12-31', [1, 2, 3, 4, 5, 6, 7]));
    }
}
```

- [ ] **Step 2: Write the failing preview test**

`tests/Feature/Services/ServiceBulkPreviewTest.php`:

```php
<?php

namespace Tests\Feature\Services;

use App\Enums\GameSide;
use App\Enums\GameStatus;
use App\Enums\SessionKind;
use App\Enums\SessionState;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\TrainingGroup;
use App\Models\TrainingSession;
use App\Services\Services\ServiceBulkTrips;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class ServiceBulkPreviewTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    private Branch $swim;

    private Category $u12;

    private TrainingGroup $groupA;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->swim = Branch::create(['name' => 'Natation']);
        $this->u12 = Category::create(['name' => 'U12', 'branch_id' => $this->swim->id]);
        $this->groupA = TrainingGroup::create(['branch_id' => $this->swim->id, 'category_id' => $this->u12->id, 'name' => 'Groupe A']);
        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);
        $this->service = Service::create([
            'supplier_id' => $supplier->id, 'name' => 'Bus natation', 'default_price' => 1500,
            'branch_id' => $this->swim->id, 'category_id' => $this->u12->id,
        ]);
    }

    /** A held U12 swimming session; each test gives every session its own date (one slot per category, day and time). */
    private function session(array $extra = []): TrainingSession
    {
        return TrainingSession::create($extra + [
            'branch_id' => $this->swim->id, 'category_id' => $this->u12->id, 'date' => '2026-12-15',
            'start_time' => '18:00', 'end_time' => '19:30', 'kind' => SessionKind::Regular, 'state' => SessionState::Held,
        ]);
    }

    private function bulk(): ServiceBulkTrips
    {
        return app(ServiceBulkTrips::class);
    }

    #[Test]
    public function linked_rows_are_the_scopes_held_sessions_and_away_or_neutral_matches_in_date_order(): void
    {
        $u14 = Category::create(['name' => 'U14', 'branch_id' => $this->swim->id]);
        $held = $this->session(['date' => '2026-12-15', 'group_id' => $this->groupA->id]);
        $this->session(['date' => '2026-12-16', 'state' => SessionState::Planned]);
        $this->session(['date' => '2026-12-17', 'state' => SessionState::Cancelled]);
        $this->session(['date' => '2026-11-30']); // before the period
        $this->session(['date' => '2026-12-18', 'category_id' => $u14->id]); // another category

        $team = $this->team($this->u12, ['branch_id' => $this->swim->id]);
        $away = $this->game($team, ['date' => '2026-12-19', 'side' => GameSide::Away, 'status' => GameStatus::Played]);
        $neutral = $this->game($team, ['date' => '2026-12-20', 'side' => GameSide::Neutral]);
        $this->game($team, ['date' => '2026-12-21', 'side' => GameSide::Home]);
        $this->game($team, ['date' => '2026-12-22', 'side' => GameSide::Away, 'status' => GameStatus::Cancelled]);
        $this->game($team, ['date' => '2026-12-23', 'side' => GameSide::Away, 'status' => GameStatus::Postponed]);
        $this->game($this->team($u14, ['branch_id' => $this->swim->id]), ['date' => '2026-12-19', 'side' => GameSide::Away]);

        $rows = $this->bulk()->linkedRows($this->service, '2026-12-01', '2026-12-24', $this->swim->id, $this->u12->id, null);

        $this->assertSame(['training_session:'.$held->id, 'game:'.$away->id, 'game:'.$neutral->id], array_column($rows, 'key'));
        $this->assertSame(['2026-12-15', '2026-12-19', '2026-12-20'], array_column($rows, 'date'));
        $this->assertSame(
            ['training_session', $held->id, $this->swim->id, $this->u12->id, $this->groupA->id, false],
            [$rows[0]['linked_type'], $rows[0]['linked_id'], $rows[0]['branch_id'], $rows[0]['category_id'], $rows[0]['group_id'], $rows[0]['logged']],
        );
        $this->assertStringContainsString('Groupe A', $rows[0]['label']);
        // A match takes the team's branch and the scope's category; it has no group.
        $this->assertSame(
            ['game', $away->id, $this->swim->id, $this->u12->id, null],
            [$rows[1]['linked_type'], $rows[1]['linked_id'], $rows[1]['branch_id'], $rows[1]['category_id'], $rows[1]['group_id']],
        );
        $this->assertStringContainsString($team->name, $rows[1]['label']);
        $this->assertArrayNotHasKey('price', $rows[0]);
    }

    #[Test]
    public function the_group_narrows_sessions_but_not_matches(): void
    {
        $inGroup = $this->session(['date' => '2026-12-15', 'group_id' => $this->groupA->id]);
        $this->session(['date' => '2026-12-16']); // the whole category
        $away = $this->game($this->team($this->u12, ['branch_id' => $this->swim->id]), ['date' => '2026-12-19', 'side' => GameSide::Away]);

        $rows = $this->bulk()->linkedRows($this->service, '2026-12-01', '2026-12-24', $this->swim->id, $this->u12->id, $this->groupA->id);

        $this->assertSame(['training_session:'.$inGroup->id, 'game:'.$away->id], array_column($rows, 'key'));
    }

    #[Test]
    public function without_a_scope_every_branch_counts_and_a_branch_narrows_both_lists(): void
    {
        $foot = Branch::create(['name' => 'Football']);
        $u17 = Category::create(['name' => 'U17', 'branch_id' => $foot->id]);
        $swimSession = $this->session(['date' => '2026-12-15']);
        $footSession = $this->session(['date' => '2026-12-16', 'branch_id' => $foot->id, 'category_id' => $u17->id]);
        $footGame = $this->game($this->team($u17, ['branch_id' => $foot->id]), ['date' => '2026-12-17', 'side' => GameSide::Away]);

        $all = $this->bulk()->linkedRows($this->service, '2026-12-01', '2026-12-24', null, null, null);
        $this->assertSame(
            ['training_session:'.$swimSession->id, 'training_session:'.$footSession->id, 'game:'.$footGame->id],
            array_column($all, 'key'),
        );
        // Without a category in the scope, a one-category team still gives its category.
        $this->assertSame($u17->id, $all[2]['category_id']);

        $swimOnly = $this->bulk()->linkedRows($this->service, '2026-12-01', '2026-12-24', $this->swim->id, null, null);
        $this->assertSame(['training_session:'.$swimSession->id], array_column($swimOnly, 'key'));
    }

    #[Test]
    public function linked_rows_this_service_already_logged_are_flagged(): void
    {
        $logged = $this->session(['date' => '2026-12-15']);
        $free = $this->session(['date' => '2026-12-16']);
        $this->service->trips()->create(['date' => '2026-12-15', 'price' => 1500, 'linked_type' => 'training_session', 'linked_id' => $logged->id]);
        // Another service's trip does not count for this one.
        $other = Service::create(['supplier_id' => $this->service->supplier_id, 'name' => 'Bus 2']);
        $other->trips()->create(['date' => '2026-12-16', 'price' => 1, 'linked_type' => 'training_session', 'linked_id' => $free->id]);

        $rows = collect($this->bulk()->linkedRows($this->service, '2026-12-01', '2026-12-24', null, null, null))->keyBy('key');

        $this->assertTrue($rows['training_session:'.$logged->id]['logged']);
        $this->assertFalse($rows['training_session:'.$free->id]['logged']);
    }

    #[Test]
    public function weekday_rows_carry_the_default_tags_and_flag_dates_with_an_unlinked_trip(): void
    {
        $this->service->update(['group_id' => $this->groupA->id]);
        $this->service->trips()->create(['date' => '2026-12-08', 'price' => 1500]);
        // A linked trip on a day does not make that day logged: weekday rows are unlinked.
        $this->service->trips()->create(['date' => '2026-12-03', 'price' => 1500, 'linked_type' => 'training_session', 'linked_id' => 99]);

        $rows = $this->bulk()->weekdayRows($this->service->fresh(), '2026-12-01', '2026-12-14', [2, 4]);

        $this->assertSame(['2026-12-01', '2026-12-03', '2026-12-08', '2026-12-10'], array_column($rows, 'date'));
        $this->assertSame([false, false, true, false], array_column($rows, 'logged'));
        $this->assertSame(
            ['date:2026-12-01', null, null, '', $this->swim->id, $this->u12->id, $this->groupA->id],
            [$rows[0]['key'], $rows[0]['linked_type'], $rows[0]['linked_id'], $rows[0]['label'], $rows[0]['branch_id'], $rows[0]['category_id'], $rows[0]['group_id']],
        );
    }

    #[Test]
    public function the_preview_adds_the_default_price_only_for_money_and_lists_nothing_without_a_mode(): void
    {
        // 2026-12-07 is a Monday.
        $query = ['mode' => 'weekdays', 'from' => '2026-12-01', 'to' => '2026-12-07', 'branch_id' => null, 'category_id' => null, 'group_id' => null, 'weekdays' => [1]];

        $this->assertSame('1500.00', $this->bulk()->preview($this->service, $query, true)[0]['price']);
        $this->assertArrayNotHasKey('price', $this->bulk()->preview($this->service, $query, false)[0]);
        $this->assertSame([], $this->bulk()->preview($this->service, ['mode' => null] + $query, true));
    }
}
```

Before running, check the fixtures' real signatures: `grep -n "private function team\|private function game" -A12 tests/Support/CompetitionFixtures.php`. `team(Category|array|null $categories, array $extra)` reads `$extra['branch_id']`, and `game(Team $team, array $extra)` defaults to `side` Home, `status` Scheduled. If `Category::create` refuses a duplicate name, keep every category name in a test distinct, as above.

- [ ] **Step 3: Run both tests to verify they fail**

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Unit/ServiceBulkDatesTest.php`
Expected: FAIL / errors, because class `App\Services\Services\ServiceBulkTrips` is not found.

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services/ServiceBulkPreviewTest.php`
Expected: FAIL / errors (same reason).

- [ ] **Step 4: Open up `ServiceLinks`' readers and give them the date**

In `app/Services/Services/ServiceLinks.php` (P1):

1. Change `    private function sessions(callable $scope): Collection` to:

```php
    /**
     * Sessions the scope selects, as link items (type, id, date, label, cancelled, tags).
     * Public for bulk entry (P2), which applies its own filters.
     */
    public function sessions(callable $scope): Collection
```

2. In its `map(fn (TrainingSession $s) => [` array, right after `'id' => $s->id,`, add:

```php
                'date' => $s->date,
```

3. Change `    private function games(callable $scope): Collection` to:

```php
    /**
     * Matches the scope selects, as link items (type, id, date, label, cancelled, tags).
     * Public for bulk entry (P2), which applies its own filters.
     */
    public function games(callable $scope): Collection
```

4. In its returned array, right after `'id' => $g->id,`, add:

```php
                    'date' => $g->date,
```

`activities()` stays private and unchanged. `options()` and `describe()` do not read `date`, so P1 behaviour is unchanged. `training_sessions.date` and `games.date` are both `string(10)` `Y-m-d`.

- [ ] **Step 5: Implement `ServiceBulkTrips` (preview side)**

`app/Services/Services/ServiceBulkTrips.php`:

```php
<?php

namespace App\Services\Services;

use App\Enums\SessionState;
use App\Models\Service;
use App\Models\ServiceTrip;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Bulk trip entry (spec 2026-12-25, P2, D9). Two helpers build preview rows:
 * the scope's held sessions and away / neutral matches in a period, or one
 * unlinked row per ticked weekday. The save (Task 2) re-checks with the same
 * rules on the server, so the preview and the save always agree.
 */
final class ServiceBulkTrips
{
    /** At most this many rows per save, as for serial stock receipts. */
    public const MAX_ROWS = 200;

    /** A preview period spans at most this many days, from and to included. */
    public const MAX_DAYS = 366;

    public const MODES = ['linked', 'weekdays'];

    /** What the "from sessions and matches" helper links to; activities stay one by one. */
    public const LINK_TYPES = ['training_session', 'game'];

    /** The bus goes to these matches: home matches are left out. */
    public const GAME_SIDES = ['away', 'neutral'];

    /** A match that did not take place needs no trip. */
    public const GAME_LEFT_OUT = ['cancelled', 'postponed'];

    public function __construct(private readonly ServiceLinks $links) {}

    /**
     * @param  array{mode: ?string, from: string, to: string, branch_id: ?int, category_id: ?int, group_id: ?int, weekdays: list<int>}  $query
     * @return list<array<string, mixed>>
     */
    public function preview(Service $service, array $query, bool $money): array
    {
        $rows = match ($query['mode']) {
            'linked' => $this->linkedRows($service, $query['from'], $query['to'], $query['branch_id'], $query['category_id'], $query['group_id']),
            'weekdays' => $this->weekdayRows($service, $query['from'], $query['to'], $query['weekdays']),
            default => [],
        };

        if (! $money) {
            return $rows;
        }

        // The default price is money: only Finance → view gets it.
        return array_map(fn (array $row) => $row + ['price' => $service->default_price], $rows);
    }

    /** @return list<array<string, mixed>> held sessions, then away / neutral matches, by date */
    public function linkedRows(Service $service, string $from, string $to, ?int $branchId, ?int $categoryId, ?int $groupId): array
    {
        $sessions = $this->links->sessions(fn (Builder $q) => self::eligibleSessions($q)
            ->whereBetween('date', [$from, $to])
            ->when($branchId, fn (Builder $q, int $id) => $q->where('branch_id', $id))
            ->when($categoryId, fn (Builder $q, int $id) => $q->includingCategory($id))
            ->when($groupId, fn (Builder $q, int $id) => $q->where('group_id', $id)));

        // Matches have no group: the group narrows sessions only.
        $games = $this->links->games(fn (Builder $q) => self::eligibleGames($q)
            ->whereBetween('date', [$from, $to])
            ->when($branchId, fn (Builder $q, int $id) => $q->whereHas('team', fn (Builder $team) => $team->where('branch_id', $id)))
            ->when($categoryId, fn (Builder $q, int $id) => $q->whereHas('team.categories', fn (Builder $c) => $c->where('categories.id', $id))));

        $items = [
            ...$sessions->all(),
            // A team of several categories gets the scope's category when there is one.
            ...$games->map(fn (array $game) => $categoryId ? array_replace($game, ['category_id' => $categoryId]) : $game)->all(),
        ];
        // Stable sort: on a shared day, sessions stay before matches.
        usort($items, fn (array $a, array $b) => strcmp($a['date'], $b['date']));

        $logged = $this->loggedLinks($service);

        return array_map(fn (array $item) => [
            'key' => $item['type'].':'.$item['id'],
            'date' => $item['date'],
            'linked_type' => $item['type'],
            'linked_id' => $item['id'],
            'label' => $item['label'],
            'branch_id' => $item['branch_id'],
            'category_id' => $item['category_id'],
            'group_id' => $item['group_id'],
            'logged' => isset($logged[$item['type'].':'.$item['id']]),
        ], $items);
    }

    /** @return list<array<string, mixed>> one unlinked row per ticked weekday, with the service's default tags */
    public function weekdayRows(Service $service, string $from, string $to, array $weekdays): array
    {
        $logged = $this->loggedDates($service);

        return array_map(fn (string $date) => [
            'key' => 'date:'.$date,
            'date' => $date,
            'linked_type' => null,
            'linked_id' => null,
            'label' => '',
            'branch_id' => $service->branch_id,
            'category_id' => $service->category_id,
            'group_id' => $service->group_id,
            'logged' => isset($logged[$date]),
        ], self::dates($from, $to, $weekdays));
    }

    /**
     * The days from $from to $to (both included) whose ISO weekday
     * (1 = Monday … 7 = Sunday) is ticked. Never walks more than MAX_DAYS.
     *
     * @param  list<int|string>  $weekdays
     * @return list<string>
     */
    public static function dates(string $from, string $to, array $weekdays): array
    {
        $ticked = array_flip(array_map('intval', $weekdays));
        $dates = [];
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $from, 'UTC');

        for ($i = 0; $i < self::MAX_DAYS && $day->toDateString() <= $to; $i++, $day = $day->addDay()) {
            if (isset($ticked[$day->dayOfWeekIso])) {
                $dates[] = $day->toDateString();
            }
        }

        return $dates;
    }

    private static function eligibleSessions(Builder $query): Builder
    {
        return $query->where('state', SessionState::Held->value);
    }

    private static function eligibleGames(Builder $query): Builder
    {
        return $query->whereIn('side', self::GAME_SIDES)->whereNotIn('status', self::GAME_LEFT_OUT);
    }

    /** @return array<string, true> "type:id" of every session or match this service already logged */
    private function loggedLinks(Service $service): array
    {
        return $service->trips()->whereIn('linked_type', self::LINK_TYPES)->get(['linked_type', 'linked_id'])
            ->mapWithKeys(fn (ServiceTrip $trip) => [$trip->linked_type.':'.$trip->linked_id => true])
            ->all();
    }

    /** @return array<string, true> dates that already have an unlinked trip of this service */
    private function loggedDates(Service $service): array
    {
        return $service->trips()->whereNull('linked_type')->pluck('date')
            ->mapWithKeys(fn (string $date) => [$date => true])
            ->all();
    }
}
```

The `GameSide` / `GameStatus` values are copied as strings (`away`, `neutral`, `cancelled`, `postponed`). Check them with `grep -n "case" app/Enums/GameSide.php app/Enums/GameStatus.php`.

- [ ] **Step 6: Run the tests to verify they pass**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Unit/ServiceBulkDatesTest.php`
Expected: PASS (4 tests).

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services`
Expected: PASS. That includes P1's `ServiceLinksTest`, which must stay green with the new `date` key.

- [ ] **Step 7: Commit**

```bash
git add app/Services/Services/ServiceLinks.php app/Services/Services/ServiceBulkTrips.php tests/Unit/ServiceBulkDatesTest.php tests/Feature/Services/ServiceBulkPreviewTest.php
git commit -m "feat(services): bulk entry preview rows from held sessions, away matches or weekdays

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Bulk page endpoint and the save (rights, money gate, duplicates, cap, atomicity)

**Files:**
- Modify: `app/Services/Services/ServiceBulkTrips.php` (add `save()`)
- Create: `app/Http/Controllers/ServiceBulkController.php`
- Modify: `routes/web.php` (import + two routes in the services block)
- Modify: `config/permissions.php` (`'overrides'`, after `'services.link-options' => ['services', 'view'],`)
- Modify: `config/activity.php` (after the `$routes['institutions.quick.store'] = …;` line)
- Modify: `resources/js/i18n/{ar,fr,en}.json` (server messages + flashes)
- Test: `tests/Feature/Services/ServiceBulkEntryTest.php`

**Interfaces:**
- Consumes:
  - From Task 1: `ServiceBulkTrips::preview()`, `MAX_ROWS`, `MAX_DAYS`, `MODES`, `LINK_TYPES`, and the private `eligibleSessions()`, `eligibleGames()`, `loggedLinks()`, `loggedDates()`.
  - From P1: `ServiceController::serviceProps(Service, bool): array` and `ServiceLookups::tags(): array` (`branches`, `categories`, `groups`).
  - `Money::canSee(?User): bool` and `UiLang::get(string $key, ?string $default = null, ?string $locale = null): string`.
- Produces:
  - `ServiceBulkTrips::save(Service $service, array $rows, User $by, bool $money): array{created: int, skipped: int}`. It runs one transaction and throws `Illuminate\Database\UniqueConstraintViolationException` on a clash.
  - Route `services.bulk.create`, `GET /services/{service}/bulk`, renders Inertia `Services/Bulk` with these props:
    - `service`: `serviceProps`.
    - `query`: `{mode, from, to, branch_id, category_id, group_id, weekdays}`.
    - `rows`: the preview row list from Task 1.
    - `maxRows`: int.
    - `branches`, `categories`, `groups`.
    - `canSeeMoney`: bool.
  - Route `services.bulk.store`, `POST /services/{service}/bulk`, takes `rows[]` of `{linked_type, linked_id, date, branch_id, category_id, group_id, note, price?}`. Its outcomes:
    - success: redirect to `services.show` with flash `{key: 'flash.service_trips_added', params: {count}}` or `{key: 'flash.service_trips_added_skipped', params: {count, skipped}}`;
    - nothing added: `back()` with error `flash.service_trips_none_added`;
    - a clash: error `flash.service_trips_conflict`.
  - i18n keys: `svc.bulk_too_many` (with `{max}`), `svc.bulk_period_too_long`, `svc.bulk_weekdays_required`, and the four `flash.service_trips_*` keys.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Services/ServiceBulkEntryTest.php`:

```php
<?php

namespace Tests\Feature\Services;

use App\Enums\GameSide;
use App\Enums\SessionKind;
use App\Enums\SessionState;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServiceTrip;
use App\Models\Supplier;
use App\Models\TrainingGroup;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Support\PermissionMap;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class ServiceBulkEntryTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    private Branch $swim;

    private Category $u12;

    private TrainingGroup $groupA;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-12-25 10:00:00');
        $this->swim = Branch::create(['name' => 'Natation']);
        $this->u12 = Category::create(['name' => 'U12', 'branch_id' => $this->swim->id]);
        $this->groupA = TrainingGroup::create(['branch_id' => $this->swim->id, 'category_id' => $this->u12->id, 'name' => 'Groupe A']);
        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);
        $this->service = Service::create([
            'supplier_id' => $supplier->id, 'name' => 'Bus natation', 'default_price' => 1500,
            'branch_id' => $this->swim->id, 'category_id' => $this->u12->id,
        ]);
    }

    private function userWith(array $permissions): User
    {
        return User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $permissions])->id]);
    }

    private function session(array $extra = []): TrainingSession
    {
        return TrainingSession::create($extra + [
            'branch_id' => $this->swim->id, 'category_id' => $this->u12->id, 'date' => '2026-12-15',
            'start_time' => '18:00', 'end_time' => '19:30', 'kind' => SessionKind::Regular, 'state' => SessionState::Held,
        ]);
    }

    private function linkedRow(string $type, int $id, array $extra = []): array
    {
        return $extra + [
            'linked_type' => $type, 'linked_id' => $id, 'date' => '2026-12-01', 'price' => 1500,
            'branch_id' => $this->swim->id, 'category_id' => $this->u12->id, 'group_id' => null, 'note' => null,
        ];
    }

    private function dayRow(string $date, array $extra = []): array
    {
        return $extra + [
            'linked_type' => null, 'linked_id' => null, 'date' => $date, 'price' => 5,
            'branch_id' => $this->swim->id, 'category_id' => $this->u12->id, 'group_id' => null, 'note' => null,
        ];
    }

    private function bulkUrl(array $query = []): string
    {
        return route('services.bulk.create', ['service' => $this->service->id] + $query);
    }

    #[Test]
    public function both_bulk_routes_need_services_add(): void
    {
        $this->assertSame(['services', 'add'], PermissionMap::resolve('services.bulk.create'));
        $this->assertSame(['services', 'add'], PermissionMap::resolve('services.bulk.store'));

        $viewer = $this->userWith(['services' => ['view', 'edit']]);
        $this->actingAs($viewer)->get($this->bulkUrl())->assertForbidden();
        $this->actingAs($viewer)->post(route('services.bulk.store', $this->service), ['rows' => [$this->dayRow('2026-12-01')]])->assertForbidden();
        $this->assertSame(0, ServiceTrip::count());
    }

    #[Test]
    public function the_page_opens_on_this_month_with_the_service_tags_and_no_rows(): void
    {
        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->get($this->bulkUrl())
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Services/Bulk')
                ->where('service.name', 'Bus natation')
                ->missing('service.default_price')
                ->where('query.mode', null)
                ->where('query.from', '2026-12-01')
                ->where('query.to', '2026-12-25')
                ->where('query.branch_id', $this->swim->id)
                ->where('query.category_id', $this->u12->id)
                ->where('query.group_id', null)
                ->where('query.weekdays', [])
                ->where('rows', [])
                ->where('maxRows', 200)
                ->has('categories')
                ->where('canSeeMoney', false));
    }

    #[Test]
    public function the_preview_sends_prices_only_with_finance(): void
    {
        $this->session(['date' => '2026-12-15']);
        $query = ['mode' => 'linked', 'from' => '2026-12-01', 'to' => '2026-12-24', 'category_id' => $this->u12->id];

        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->get($this->bulkUrl($query))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows', 1)
                ->where('rows.0.linked_type', 'training_session')
                ->where('rows.0.logged', false)
                ->missing('rows.0.price')
                ->where('query.mode', 'linked')
                // A scope field left empty means "all", not the service default.
                ->where('query.branch_id', null)
                ->where('query.category_id', $this->u12->id));

        $this->actingAs($this->userWith(['services' => ['view', 'add'], 'finance' => ['view']]))->get($this->bulkUrl($query))
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.0.price', '1500.00')
                ->where('service.default_price', '1500.00')
                ->where('canSeeMoney', true));
    }

    #[Test]
    public function the_query_is_validated(): void
    {
        $user = $this->userWith(['services' => ['view', 'add']]);

        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'linked', 'from' => '2026-12-10', 'to' => '2026-12-01']))
            ->assertSessionHasErrors('to');
        // 2026-12-01 → 2027-12-02 spans 367 days.
        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'weekdays', 'from' => '2026-12-01', 'to' => '2027-12-02', 'weekdays' => [1]]))
            ->assertSessionHasErrors('to');
        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'weekdays', 'from' => '2026-12-01', 'to' => '2026-12-31']))
            ->assertSessionHasErrors('weekdays');
        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'weekdays', 'from' => '2026-12-01', 'to' => '2026-12-31', 'weekdays' => [8]]))
            ->assertSessionHasErrors('weekdays.0');
        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'nonsense', 'from' => '2026-12-01', 'to' => '2026-12-31']))
            ->assertSessionHasErrors('mode');

        // 366 days, both ends included, is allowed.
        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'weekdays', 'from' => '2026-12-01', 'to' => '2027-12-01', 'weekdays' => [1]]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('rows', 52)->where('query.weekdays', [1]));
    }

    #[Test]
    public function saving_linked_rows_makes_tagged_trips_and_skips_what_is_already_logged(): void
    {
        $user = $this->userWith(['services' => ['view', 'add'], 'finance' => ['view']]);
        $logged = $this->session(['date' => '2026-12-15']);
        $fresh = $this->session(['date' => '2026-12-16', 'group_id' => $this->groupA->id]);
        $away = $this->game($this->team($this->u12, ['branch_id' => $this->swim->id]), ['date' => '2026-12-19', 'side' => GameSide::Away]);
        $this->service->trips()->create(['date' => '2026-12-15', 'price' => 1500, 'linked_type' => 'training_session', 'linked_id' => $logged->id]);

        $this->actingAs($user)->post(route('services.bulk.store', $this->service), ['rows' => [
            $this->linkedRow('training_session', $logged->id),
            $this->linkedRow('training_session', $fresh->id, ['group_id' => $this->groupA->id, 'note' => 'Aller-retour']),
            $this->linkedRow('training_session', $fresh->id), // the same row twice
            $this->linkedRow('game', $away->id, ['price' => 2750.5]),
        ]])
            ->assertRedirect(route('services.show', $this->service))
            ->assertSessionHas('success', ['key' => 'flash.service_trips_added_skipped', 'params' => ['count' => 2, 'skipped' => 2]]);

        $trips = ServiceTrip::query()->orderBy('id')->get();
        $this->assertCount(3, $trips);
        [, $session, $game] = $trips->all();
        // The date is the linked item's own, whatever the row said.
        $this->assertSame(
            ['training_session', $fresh->id, '2026-12-16', '1500.00', $this->groupA->id, 'Aller-retour', $user->id],
            [$session->linked_type, $session->linked_id, $session->date, $session->price, $session->group_id, $session->note, $session->created_by],
        );
        $this->assertSame(['game', $away->id, '2026-12-19', '2750.50'], [$game->linked_type, $game->linked_id, $game->date, $game->price]);

        $activity = ActivityLog::where('action', ActivityAction::SETTING_ITEM_CREATED)->sole();
        $this->assertSame('service_trips', $activity->properties['kind']);
        $this->assertSame(4, $activity->properties['count']);
    }

    #[Test]
    public function weekday_rows_without_finance_take_the_default_price_and_skip_logged_dates(): void
    {
        $this->service->trips()->create(['date' => '2026-12-08', 'price' => 1500]);

        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->post(route('services.bulk.store', $this->service), ['rows' => [
            $this->dayRow('2026-12-01', ['note' => 'Piscine']),
            $this->dayRow('2026-12-08'),
            $this->dayRow('2026-12-03'),
        ]])->assertSessionHas('success', ['key' => 'flash.service_trips_added_skipped', 'params' => ['count' => 2, 'skipped' => 1]]);

        $this->assertSame(['2026-12-01', '2026-12-03', '2026-12-08'], ServiceTrip::orderBy('date')->pluck('date')->all());
        $added = ServiceTrip::whereIn('date', ['2026-12-01', '2026-12-03'])->get();
        // The sent price (5) is ignored: no Finance → view.
        $this->assertSame(['1500.00'], $added->pluck('price')->unique()->values()->all());
        $this->assertSame([null], $added->pluck('linked_type')->unique()->values()->all());
        $this->assertSame('Piscine', $added->firstWhere('date', '2026-12-01')->note);
    }

    #[Test]
    public function rows_no_longer_eligible_are_skipped_and_nothing_added_is_an_error(): void
    {
        $planned = $this->session(['date' => '2026-12-15', 'state' => SessionState::Planned]);
        $home = $this->game($this->team($this->u12, ['branch_id' => $this->swim->id]), ['date' => '2026-12-19', 'side' => GameSide::Home]);

        $this->actingAs(User::factory()->admin()->create())->post(route('services.bulk.store', $this->service), ['rows' => [
            $this->linkedRow('training_session', $planned->id),
            $this->linkedRow('game', $home->id),
            $this->linkedRow('training_session', 999_999),
        ]])->assertSessionHas('error', 'flash.service_trips_none_added');

        $this->assertSame(0, ServiceTrip::count());
        $this->assertSame(0, ActivityLog::where('action', ActivityAction::SETTING_ITEM_CREATED)->count());
    }

    #[Test]
    public function a_save_takes_at_most_200_rows(): void
    {
        $user = $this->userWith(['services' => ['view', 'add']]);
        $start = CarbonImmutable::parse('2026-01-01');
        $rows = fn (int $n) => array_map(fn (int $i) => ['date' => $start->addDays($i)->toDateString()], range(0, $n - 1));

        $this->actingAs($user)->post(route('services.bulk.store', $this->service), ['rows' => $rows(201)])
            ->assertSessionHasErrors('rows');
        $this->assertSame(0, ServiceTrip::count());

        $this->actingAs($user)->post(route('services.bulk.store', $this->service), ['rows' => $rows(200)])
            ->assertSessionHas('success', ['key' => 'flash.service_trips_added', 'params' => ['count' => 200]]);
        $this->assertSame(200, ServiceTrip::count());
    }

    #[Test]
    public function a_finance_user_gives_every_rows_price_and_a_link_needs_its_id(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('services.bulk.store', $this->service), ['rows' => [['date' => '2026-12-01']]])
            ->assertSessionHasErrors('rows.0.price');
        $this->actingAs($admin)->post(route('services.bulk.store', $this->service), ['rows' => [['date' => '2026-12-01', 'price' => 1, 'linked_type' => 'game']]])
            ->assertSessionHasErrors('rows.0.linked_id');
        $this->actingAs($admin)->post(route('services.bulk.store', $this->service), ['rows' => [['date' => '2026-12-01', 'price' => 1, 'linked_type' => 'activity', 'linked_id' => 1]]])
            ->assertSessionHasErrors('rows.0.linked_type');
        $this->assertSame(0, ServiceTrip::count());
    }

    #[Test]
    public function a_clash_while_saving_rolls_the_whole_save_back(): void
    {
        $first = $this->session(['date' => '2026-12-15']);
        $second = $this->session(['date' => '2026-12-16']);
        $creating = 0;
        ServiceTrip::creating(function (ServiceTrip $trip) use (&$creating) {
            // Someone else logs the second session between the check and the insert.
            if (++$creating === 2) {
                DB::table('service_trips')->insert([
                    'service_id' => $trip->service_id, 'date' => $trip->date, 'price' => 1,
                    'linked_type' => $trip->linked_type, 'linked_id' => $trip->linked_id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->post(route('services.bulk.store', $this->service), ['rows' => [
            $this->linkedRow('training_session', $first->id),
            $this->linkedRow('training_session', $second->id),
        ]])->assertSessionHas('error', 'flash.service_trips_conflict');

        // The first trip and the clashing row are both rolled back.
        $this->assertSame(0, ServiceTrip::count());
    }
}
```

Check the activity model and constant before running: `grep -n "class ActivityLog\|'properties'" app/Models/ActivityLog.php` and `grep -n "SETTING_ITEM_CREATED =" app/Services/Activity/ActivityAction.php`.

- [ ] **Step 2: Run it to verify it fails**

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services/ServiceBulkEntryTest.php`
Expected: FAIL / errors with `Route [services.bulk.create] not defined`.

- [ ] **Step 3: Add `save()` to `ServiceBulkTrips`**

In `app/Services/Services/ServiceBulkTrips.php`, add these imports to the `use` list:

```php
use App\Models\Game;
use App\Models\TrainingSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
```

Add this method right after `weekdayRows()`:

```php
    /**
     * Saves the ticked rows in one transaction. Every row is re-checked:
     * - a linked row needs a still-eligible session or match, and takes its date;
     * - a row already logged, or repeated in the request, is skipped.
     * The unique index service_trips_link_unique is the last guard: a clash throws
     * UniqueConstraintViolationException and nothing is saved.
     *
     * @param  list<array<string, mixed>>  $rows  validated rows (linked_type, linked_id, date, tags, note, price)
     * @return array{created: int, skipped: int}
     */
    public function save(Service $service, array $rows, User $by, bool $money): array
    {
        return DB::transaction(function () use ($service, $rows, $by, $money) {
            // Two bulk saves on one service queue up (MySQL); SQLite ignores the lock.
            Service::query()->whereKey($service->id)->lockForUpdate()->first();

            $ids = fn (string $type) => collect($rows)->where('linked_type', $type)->pluck('linked_id')
                ->map(fn ($id) => (int) $id)->unique()->values()->all();
            // The real dates of the items still eligible; the row's own date is not trusted.
            $itemDates = [
                'training_session' => self::eligibleSessions(TrainingSession::query())->whereIn('id', $ids('training_session'))->pluck('date', 'id')->all(),
                'game' => self::eligibleGames(Game::query())->whereIn('id', $ids('game'))->pluck('date', 'id')->all(),
            ];
            $takenLinks = $this->loggedLinks($service);
            $takenDates = $this->loggedDates($service);
            $created = 0;

            foreach ($rows as $row) {
                $type = $row['linked_type'] ?? null;
                if ($type !== null) {
                    $id = (int) $row['linked_id'];
                    $date = $itemDates[$type][$id] ?? null;
                    if ($date === null || isset($takenLinks["{$type}:{$id}"])) {
                        continue;
                    }
                    $takenLinks["{$type}:{$id}"] = true;
                } else {
                    $id = null;
                    $date = (string) $row['date'];
                    if (isset($takenDates[$date])) {
                        continue;
                    }
                    $takenDates[$date] = true;
                }

                $service->trips()->create([
                    'date' => $date,
                    // Money gate: without Finance → view the sent price is ignored.
                    'price' => $money ? $row['price'] : $service->default_price,
                    'linked_type' => $type,
                    'linked_id' => $id,
                    'branch_id' => $row['branch_id'] ?? null,
                    'category_id' => $row['category_id'] ?? null,
                    'group_id' => $row['group_id'] ?? null,
                    'note' => $row['note'] ?? null,
                    'created_by' => $by->id,
                ]);
                $created++;
            }

            return ['created' => $created, 'skipped' => count($rows) - $created];
        });
    }
```

- [ ] **Step 4: The controller**

`app/Http/Controllers/ServiceBulkController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Services\Services\ServiceBulkTrips;
use App\Support\Money;
use App\Support\ServiceLookups;
use App\Support\UiLang;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Add several trips" on a service (spec 2026-12-25, P2, D9). The page's
 * preview rows are built on the server; the save re-checks them in one
 * transaction. Prices are money: sent and taken only with Finance → view.
 */
class ServiceBulkController extends Controller
{
    public function create(Request $request, Service $service, ServiceBulkTrips $bulk): Response
    {
        $money = Money::canSee($request->user());
        $query = $this->query($request, $service);
        $service->load('supplier:id,name');

        return Inertia::render('Services/Bulk', [
            'service' => ServiceController::serviceProps($service, $money),
            'query' => $query,
            'rows' => $bulk->preview($service, $query, $money),
            'maxRows' => ServiceBulkTrips::MAX_ROWS,
            ...ServiceLookups::tags(),
            'canSeeMoney' => $money,
        ]);
    }

    public function store(Request $request, Service $service, ServiceBulkTrips $bulk): RedirectResponse
    {
        $money = Money::canSee($request->user());
        $rules = [
            'rows' => ['required', 'array', 'min:1', 'max:'.ServiceBulkTrips::MAX_ROWS],
            'rows.*.linked_type' => ['nullable', Rule::in(ServiceBulkTrips::LINK_TYPES)],
            'rows.*.linked_id' => ['nullable', 'required_with:rows.*.linked_type', 'integer'],
            'rows.*.date' => ['required', 'date_format:Y-m-d'],
            'rows.*.branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
            'rows.*.category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'rows.*.group_id' => ['nullable', 'integer', Rule::exists('training_groups', 'id')],
            'rows.*.note' => ['nullable', 'string', 'max:500'],
        ];
        if ($money) {
            $rules['rows.*.price'] = ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'];
        }

        $data = $request->validate($rules, [
            'rows.max' => strtr(UiLang::get('svc.bulk_too_many'), ['{max}' => (string) ServiceBulkTrips::MAX_ROWS]),
        ]);

        try {
            ['created' => $created, 'skipped' => $skipped] = $bulk->save($service, $data['rows'], $request->user(), $money);
        } catch (UniqueConstraintViolationException) {
            return back()->with('error', 'flash.service_trips_conflict');
        }

        if ($created === 0) {
            return back()->with('error', 'flash.service_trips_none_added');
        }

        return to_route('services.show', $service)->with('success', $skipped === 0
            ? ['key' => 'flash.service_trips_added', 'params' => ['count' => $created]]
            : ['key' => 'flash.service_trips_added_skipped', 'params' => ['count' => $created, 'skipped' => $skipped]]);
    }

    /**
     * The page's query. With no mode yet, the scope starts from the service's
     * default tags; once the user asks for a list, an empty scope field means "all".
     *
     * @return array{mode: ?string, from: string, to: string, branch_id: ?int, category_id: ?int, group_id: ?int, weekdays: list<int>}
     */
    private function query(Request $request, Service $service): array
    {
        $data = $request->validate([
            'mode' => ['nullable', Rule::in(ServiceBulkTrips::MODES)],
            'from' => ['required_with:mode', 'nullable', 'date_format:Y-m-d'],
            'to' => [
                'bail', 'required_with:mode', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from',
                function (string $attribute, mixed $value, Closure $fail) use ($request) {
                    $utc = new DateTimeZone('UTC');
                    $start = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->input('from'), $utc);
                    $end = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value, $utc);
                    if ($start && $end && $start->diff($end)->days >= ServiceBulkTrips::MAX_DAYS) {
                        $fail(UiLang::get('svc.bulk_period_too_long'));
                    }
                },
            ],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'group_id' => ['nullable', 'integer', Rule::exists('training_groups', 'id')],
            'weekdays' => ['exclude_unless:mode,weekdays', 'required', 'array'],
            'weekdays.*' => ['integer', 'between:1,7'],
        ], [
            'weekdays.required' => UiLang::get('svc.bulk_weekdays_required'),
        ]);

        $mode = $data['mode'] ?? null;
        $tag = fn (string $key) => $mode === null
            ? $service->{$key}
            : (isset($data[$key]) ? (int) $data[$key] : null);
        $weekdays = array_values(array_unique(array_map('intval', $data['weekdays'] ?? [])));
        sort($weekdays);

        return [
            'mode' => $mode,
            'from' => $data['from'] ?? today()->startOfMonth()->toDateString(),
            'to' => $data['to'] ?? today()->toDateString(),
            'branch_id' => $tag('branch_id'),
            'category_id' => $tag('category_id'),
            'group_id' => $tag('group_id'),
            'weekdays' => $weekdays,
        ];
    }
}
```

- [ ] **Step 5: Routes, permissions, activity**

In `routes/web.php`:

1. Add `use App\Http\Controllers\ServiceBulkController;` to the sorted imports, next to the other `Service*Controller` imports.

2. In the services block (P1), put these two lines right **before** `Route::resource('services', ServiceController::class)->only([...]);`, at the same indentation:

```php
            // Bulk trip entry (services P2): the page with its preview, and the save.
            Route::get('/services/{service}/bulk', [ServiceBulkController::class, 'create'])->name('services.bulk.create');
            Route::post('/services/{service}/bulk', [ServiceBulkController::class, 'store'])->name('services.bulk.store');
```

In `config/permissions.php`, under `'overrides'`, right after `'services.link-options' => ['services', 'view'],`, add:

```php
        // Bulk trip entry (services P2): the page and its preview exist only to add trips.
        'services.bulk.create' => ['services', 'add'],
        'services.bulk.store' => ['services', 'add'],
```

In `config/activity.php`, right after the line `$routes['institutions.quick.store'] = [ActivityAction::SETTING_ITEM_CREATED, 'kind' => 'institutions'];`, add:

```php
// Bulk trip entry (services P2): one event per save, counting the rows sent.
$routes['services.bulk.store'] = [ActivityAction::SETTING_ITEM_CREATED, 'kind' => 'service_trips', 'count' => 'rows'];
```

`activity.kind.service_trips` already exists from P1 Task 4. Check with `grep -n '"activity.kind.service_trips"' resources/js/i18n/en.json`.

- [ ] **Step 6: Server-side strings and flashes (i18n)**

Write this file outside the repo, as `/tmp/svc-p2-server-keys.json` (Git Bash):

```json
{
    "svc.bulk_too_many": {
        "ar": "{max} رحلة على الأكثر في كل حفظ: ألغِ تحديد بعض الأسطر أو قصّر الفترة.",
        "fr": "{max} trajets au plus par enregistrement : décochez des lignes ou raccourcissez la période.",
        "en": "At most {max} trips per save: untick some rows or shorten the period."
    },
    "svc.bulk_period_too_long": {
        "ar": "لا يمكن أن تتجاوز الفترة سنة واحدة.",
        "fr": "La période ne peut pas dépasser un an.",
        "en": "The period can be one year at most."
    },
    "svc.bulk_weekdays_required": {
        "ar": "اختر يومًا واحدًا على الأقل.",
        "fr": "Choisissez au moins un jour.",
        "en": "Choose at least one day."
    },
    "flash.service_trips_added": {
        "ar": "الرحلات المضافة: {count}.",
        "fr": "Trajets ajoutés : {count}.",
        "en": "Trips added: {count}."
    },
    "flash.service_trips_added_skipped": {
        "ar": "الرحلات المضافة: {count}. أسطر تُركت لأنها مسجّلة من قبل أو لم تعد متاحة: {skipped}.",
        "fr": "Trajets ajoutés : {count}. Lignes ignorées, déjà enregistrées ou plus disponibles : {skipped}.",
        "en": "Trips added: {count}. Rows skipped, already logged or no longer available: {skipped}."
    },
    "flash.service_trips_none_added": {
        "ar": "لم يُضف شيء: كل الأسطر المحددة مسجّلة من قبل أو لم تعد متاحة.",
        "fr": "Rien n'a été ajouté : chaque ligne cochée est déjà enregistrée ou n'est plus disponible.",
        "en": "Nothing was added: every ticked row is already logged or no longer available."
    },
    "flash.service_trips_conflict": {
        "ar": "سجّل مستخدم آخر بعض هذه الرحلات في الوقت نفسه، فلم يُحفظ شيء. اعرض القائمة من جديد.",
        "fr": "Quelqu'un a enregistré certains de ces trajets au même moment : rien n'a été enregistré. Affichez la liste à nouveau.",
        "en": "Someone logged some of these trips at the same time, so nothing was saved. Show the list again."
    }
}
```

Run: `node scripts/i18n-add.mjs /tmp/svc-p2-server-keys.json`
Expected: the keys are written to `resources/js/i18n/ar.json`, `en.json` and `fr.json`. Then check with `npm run i18n:check` (exit 0).

`UiLang::get()` reads these same catalogs on the server.

- [ ] **Step 7: Run the tests to verify they pass**

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services tests/Unit/ServiceBulkDatesTest.php tests/Feature/FlashTranslationTest.php tests/Unit/ActivityCoverageTest.php tests/Unit/PermissionMapTest.php`
Expected: PASS.

If `a_clash_while_saving_rolls_the_whole_save_back` fails because the exception is not a `UniqueConstraintViolationException`, print the class it got (`$this->withoutExceptionHandling()` temporarily). Do not widen the catch to `QueryException`: that would also hide real bugs. Report it instead.

- [ ] **Step 8: Commit**

```bash
git add app/Services/Services/ServiceBulkTrips.php app/Http/Controllers/ServiceBulkController.php routes/web.php config/permissions.php config/activity.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Services/ServiceBulkEntryTest.php
git commit -m "feat(services): bulk trip page and save, one transaction, duplicates skipped, 200-row cap

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: The bulk page UI (preview table, phone cards, dark mode)

**Files:**
- Create: `resources/js/lib/serviceBulk.js`, `tests/js/serviceBulk.test.mjs`
- Create: `resources/js/Pages/Services/Bulk.vue`
- Modify: `resources/js/Pages/Services/Partials/TagFields.vue` (P1: `emptyLabel` prop)
- Modify: `resources/js/Pages/Services/Show.vue` (P1: header button)
- Modify: `resources/js/i18n/{ar,fr,en}.json`

**Interfaces:**
- Consumes:
  - Task 2: page props `service`, `query`, `rows`, `maxRows`, `branches`, `categories`, `groups`, `canSeeMoney`; routes `services.bulk.create` (GET with `mode, from, to, branch_id, category_id, group_id, weekdays[]`) and `services.bulk.store` (POST `rows[]`); validation error keys `from`, `to`, `weekdays`, `rows`, `rows.N.price|note|branch_id|category_id|group_id`.
  - P1: `TagFields.vue` (models `branchId`, `categoryId`, `groupId`; props `branches`, `categories`, `groups`), `tagText(item, lookups)`, keys `svc.from`, `svc.to`, `svc.trip_date`, `svc.default_tags`, `svc.trip_note`, `svc.price`, `svc.link_type.*`, generic `select_row`.
- Produces:
  - `resources/js/lib/serviceBulk.js` exports:
    - `isoWeekday(date: 'Y-m-d'): 1..7`
    - `toItems(rows, previous = []): item[]`
    - `bulkPayload(items, canSeeMoney): row[]`
  - `TagFields.vue` gets an optional prop `emptyLabel: String` (default `''`, which means `t('svc.no_tag')`).

- [ ] **Step 1: Write the failing JS test**

`tests/js/serviceBulk.test.mjs`:

```js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { bulkPayload, isoWeekday, toItems } from '../../resources/js/lib/serviceBulk.js';

const row = (key, extra = {}) => ({
    key, date: '2026-12-01', linked_type: null, linked_id: null, label: '',
    branch_id: 1, category_id: 5, group_id: null, logged: false, ...extra,
});

test('isoWeekday reads Monday as 1 and Sunday as 7, whatever the timezone', () => {
    assert.equal(isoWeekday('2026-12-07'), 1);
    assert.equal(isoWeekday('2026-12-01'), 2);
    assert.equal(isoWeekday('2026-12-06'), 7);
});

test('toItems ticks every row not yet logged and starts with an empty note', () => {
    const items = toItems([row('date:2026-12-01', { price: '1500.00' }), row('date:2026-12-08', { logged: true })]);
    assert.deepEqual(items.map((i) => [i.key, i.ticked, i.note, i.price]), [
        ['date:2026-12-01', true, '', '1500.00'],
        ['date:2026-12-08', false, '', ''],
    ]);
});

test('toItems keeps the edits of rows that come back, and drops them once a row is logged', () => {
    const before = toItems([row('a'), row('b')]);
    Object.assign(before[0], { ticked: false, note: 'Aller', price: '900', group_id: 9 });
    Object.assign(before[1], { note: 'Retour' });

    const again = toItems([row('a', { price: '1500.00' }), row('b', { logged: true }), row('c')], before);

    assert.deepEqual([again[0].ticked, again[0].note, again[0].price, again[0].group_id], [false, 'Aller', '900', 9]);
    assert.deepEqual([again[1].ticked, again[1].note], [false, '']);
    assert.deepEqual([again[2].ticked, again[2].note], [true, '']);
});

test('bulkPayload sends ticked rows only, and a price only for Finance → view', () => {
    const items = toItems([
        row('training_session:4', { linked_type: 'training_session', linked_id: 4, price: '1500.00' }),
        row('date:2026-12-03', { date: '2026-12-03', linked_id: 77, price: '1500.00' }),
        row('date:2026-12-08', { logged: true }),
        row('date:2026-12-10'),
    ]);
    items[1].note = 'Piscine';
    items[3].ticked = false;

    assert.deepEqual(bulkPayload(items, true), [
        { linked_type: 'training_session', linked_id: 4, date: '2026-12-01', branch_id: 1, category_id: 5, group_id: null, note: null, price: '1500.00' },
        { linked_type: null, linked_id: null, date: '2026-12-03', branch_id: 1, category_id: 5, group_id: null, note: 'Piscine', price: '1500.00' },
    ]);
    assert.equal('price' in bulkPayload(items, false)[0], false);
});
```

Run: `node --test tests/js/serviceBulk.test.mjs`
Expected: FAIL (module not found).

- [ ] **Step 2: The helpers**

`resources/js/lib/serviceBulk.js`:

```js
/**
 * Bulk trip entry helpers (services P2). The server builds the preview rows;
 * these turn them into editable items and back into what the save sends.
 */

/** ISO weekday of a 'Y-m-d' date: 1 = Monday … 7 = Sunday (read in UTC, so no timezone shift). */
export function isoWeekday(date) {
    const day = new Date(`${date}T00:00:00Z`).getUTCDay();

    return day === 0 ? 7 : day;
}

/**
 * Preview rows → editable items. A row is ticked unless already logged. A row
 * that comes back after a reload keeps its edits (tick, note, price, tags),
 * unless it is now logged.
 */
export function toItems(rows, previous = []) {
    const before = new Map((previous ?? []).map((item) => [item.key, item]));

    return (rows ?? []).map((row) => {
        const fresh = { ...row, ticked: !row.logged, note: '', price: row.price ?? '' };
        const kept = before.get(row.key);
        if (!kept || row.logged) return fresh;

        return {
            ...fresh,
            ticked: kept.ticked,
            note: kept.note,
            price: kept.price,
            branch_id: kept.branch_id,
            category_id: kept.category_id,
            group_id: kept.group_id,
        };
    });
}

/** What the save sends: ticked rows not yet logged, in order; the price only for Finance → view. */
export function bulkPayload(items, canSeeMoney) {
    return (items ?? [])
        .filter((item) => item.ticked && !item.logged)
        .map((item) => ({
            linked_type: item.linked_type ?? null,
            linked_id: item.linked_type ? item.linked_id : null,
            date: item.date,
            branch_id: item.branch_id ?? null,
            category_id: item.category_id ?? null,
            group_id: item.group_id ?? null,
            note: item.note ? item.note : null,
            ...(canSeeMoney ? { price: item.price } : {}),
        }));
}
```

Run: `node --test tests/js/serviceBulk.test.mjs`
Expected: PASS (4 tests).

- [ ] **Step 3: `TagFields` empty label**

In `resources/js/Pages/Services/Partials/TagFields.vue` (P1), add this entry to `defineProps({...})`:

```js
    // The empty choice's text: "— None —" on a trip, "— All —" in a list scope.
    emptyLabel: { type: String, default: '' },
```

Then replace each of the three occurrences of

```vue
<option :value="null">{{ t('svc.no_tag') }}</option>
```

with

```vue
<option :value="null">{{ emptyLabel || t('svc.no_tag') }}</option>
```

- [ ] **Step 4: UI strings**

Write `/tmp/svc-p2-ui-keys.json`:

```json
{
    "svc.bulk_add": { "ar": "إضافة عدة رحلات", "fr": "Ajouter plusieurs trajets", "en": "Add several trips" },
    "svc.bulk_mode_linked": { "ar": "من الحصص والمباريات", "fr": "Depuis les séances et les matchs", "en": "From sessions and matches" },
    "svc.bulk_mode_weekdays": { "ar": "حسب أيام الأسبوع", "fr": "Par jours de la semaine", "en": "By weekdays" },
    "svc.bulk_hint_linked": {
        "ar": "الحصص التدريبية المنجزة ومباريات الخارج أو الأرض المحايدة في هذا النطاق. مباريات الداخل غير معنية.",
        "fr": "Les séances tenues et les matchs à l'extérieur ou sur terrain neutre de ce périmètre. Les matchs à domicile sont exclus.",
        "en": "Held training sessions and away or neutral-ground matches of this scope. Home matches are left out."
    },
    "svc.bulk_hint_weekdays": {
        "ar": "رحلة واحدة غير مرتبطة لكل يوم مطابق، بالوسوم الافتراضية للخدمة.",
        "fr": "Un trajet sans lien par jour correspondant, avec les étiquettes par défaut du service.",
        "en": "One unlinked trip per matching day, with the service's default tags."
    },
    "svc.bulk_weekdays": { "ar": "أيام الأسبوع", "fr": "Jours de la semaine", "en": "Weekdays" },
    "svc.bulk_weekdays_pick": { "ar": "اختر الأيام", "fr": "Choisir les jours", "en": "Choose the days" },
    "svc.bulk_all": { "ar": "— الكل —", "fr": "— Tous —", "en": "— All —" },
    "svc.bulk_show": { "ar": "عرض القائمة", "fr": "Afficher la liste", "en": "Show the list" },
    "svc.bulk_nothing": { "ar": "لا شيء للإضافة في هذه الفترة.", "fr": "Rien à ajouter sur cette période.", "en": "Nothing to add in this period." },
    "svc.bulk_counts": {
        "ar": "المحدد: {ticked} · المسجّل من قبل: {logged}",
        "fr": "Cochés : {ticked} · Déjà enregistrés : {logged}",
        "en": "Ticked: {ticked} · Already logged: {logged}"
    },
    "svc.bulk_tick_all": { "ar": "تحديد الكل", "fr": "Tout cocher", "en": "Tick all" },
    "svc.bulk_tick_none": { "ar": "إلغاء تحديد الكل", "fr": "Tout décocher", "en": "Untick all" },
    "svc.bulk_logged": { "ar": "مسجّلة من قبل", "fr": "Déjà enregistré", "en": "Already logged" },
    "svc.bulk_item": { "ar": "الحصة أو المباراة", "fr": "Séance ou match", "en": "Session or match" },
    "svc.bulk_edit_tags": { "ar": "تعديل الوسوم", "fr": "Modifier les étiquettes", "en": "Edit tags" },
    "svc.bulk_done": { "ar": "تم", "fr": "Terminé", "en": "Done" },
    "svc.bulk_save": {
        "ar": "حفظ الرحلات المحددة ({count})",
        "fr": "Enregistrer les trajets cochés ({count})",
        "en": "Save the ticked trips ({count})"
    }
}
```

Run: `node scripts/i18n-add.mjs /tmp/svc-p2-ui-keys.json && npm run i18n:check`
Expected: keys written; check exits 0.

Every key is flat (`svc.bulk_*`), so none is a prefix of another message, and none ends in a String method name.

- [ ] **Step 5: The page**

`resources/js/Pages/Services/Bulk.vue`:

```vue
<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import IconButton from '@/Components/IconButton.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import MultiSelectFilter from '@/Components/MultiSelectFilter.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import TagFields from './Partials/TagFields.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useIsPhone } from '@/Composables/useIsPhone';
import { useFormatDate } from '@/Composables/useFormatDate';
import { tagText } from '@/lib/serviceTags';
import { bulkPayload, isoWeekday, toItems } from '@/lib/serviceBulk';

const props = defineProps({
    service: { type: Object, required: true },
    query: { type: Object, required: true },
    rows: { type: Array, default: () => [] },
    maxRows: { type: Number, default: 200 },
    branches: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
    canSeeMoney: Boolean,
});

const { t, locale } = useI18n();
const { formatDate } = useFormatDate();
const isPhone = useIsPhone();
const page = usePage();
const card = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800';
const field = 'mt-1 block w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';
const linkBadge = 'rounded-full bg-sky-100 px-2 py-0.5 text-xs font-semibold text-sky-800 dark:bg-sky-500/15 dark:text-sky-300';
const loggedBadge = 'rounded-full bg-slate-200 px-2 py-0.5 text-xs font-semibold text-slate-700 dark:bg-slate-700 dark:text-slate-200';
const lookups = computed(() => ({ branches: props.branches, categories: props.categories, groups: props.groups }));
const errors = computed(() => page.props.errors ?? {});

// 1. What to list. The server builds the rows, so the preview and the save agree.
const MODES = ['linked', 'weekdays'];
const filters = reactive({
    mode: props.query.mode ?? 'linked',
    from: props.query.from,
    to: props.query.to,
    branch_id: props.query.branch_id ?? null,
    category_id: props.query.category_id ?? null,
    group_id: props.query.group_id ?? null,
    weekdays: [...(props.query.weekdays ?? [])],
});

// ISO weekday 1..7 → localized name (2024-01-01 is a Monday).
const weekdayName = (n) => new Date(Date.UTC(2024, 0, n)).toLocaleDateString(locale.value, { weekday: 'long', timeZone: 'UTC' });
const weekdayOptions = computed(() => [1, 2, 3, 4, 5, 6, 7].map((n) => ({ value: String(n), label: weekdayName(n) })));
const weekdayValues = computed({
    get: () => filters.weekdays.map(String),
    set: (values) => { filters.weekdays = values.map(Number); },
});

const loading = ref(false);
function showList() {
    const params = { mode: filters.mode, from: filters.from, to: filters.to };
    if (filters.mode === 'linked') {
        for (const tag of ['branch_id', 'category_id', 'group_id']) {
            if (filters[tag] != null) params[tag] = filters[tag];
        }
    } else {
        params.weekdays = filters.weekdays;
    }
    router.get(route('services.bulk.create', props.service.id), params, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['rows', 'query'],
        onStart: () => { loading.value = true; },
        onFinish: () => { loading.value = false; },
    });
}

// 2. The preview: tick, untick, edit price / tags / note.
const items = ref([]);
watch(() => props.rows, (rows) => { items.value = toItems(rows, items.value); }, { immediate: true });
// The list belongs to the mode it was asked for; switching tabs hides it until "Show the list".
const previewShown = computed(() => props.query.mode != null && props.query.mode === filters.mode);
const ticked = computed(() => items.value.filter((item) => item.ticked && !item.logged));
const tickedKeys = computed(() => ticked.value.map((item) => item.key));
const loggedCount = computed(() => items.value.filter((item) => item.logged).length);
const tooMany = computed(() => ticked.value.length > props.maxRows);

function tickAll(on) {
    for (const item of items.value) {
        if (!item.logged) item.ticked = on;
    }
}
function toggle(key) {
    const item = items.value.find((i) => i.key === key);
    if (item && !item.logged) item.ticked = !item.ticked;
}

const editingRow = ref(null);

// 3. Save: one request, one transaction on the server; errors come back as rows.N.field.
const saving = useForm({ rows: [] });
const sentKeys = ref([]);
function save() {
    sentKeys.value = tickedKeys.value;
    saving.rows = bulkPayload(items.value, props.canSeeMoney);
    saving.post(route('services.bulk.store', props.service.id), { preserveScroll: true, preserveState: true });
}
function rowError(item, name) {
    const at = sentKeys.value.indexOf(item.key);

    return at === -1 ? '' : (saving.errors[`rows.${at}.${name}`] ?? '');
}
const tagError = (item) => rowError(item, 'branch_id') || rowError(item, 'category_id') || rowError(item, 'group_id');
</script>

<template>
    <Head :title="t('svc.bulk_add')" />
    <AuthenticatedLayout>
        <template #header>
            <div class="min-w-0">
                <Link :href="route('services.show', service.id)" class="text-sm text-primary-700 hover:underline dark:text-primary-300">{{ service.name }}</Link>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('svc.bulk_add') }}</h1>
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4">
            <section :class="card" class="space-y-4">
                <div role="tablist" data-help="svc-bulk-mode" class="flex w-full rounded-lg bg-slate-100 p-1 sm:inline-flex sm:w-auto dark:bg-slate-800">
                    <button
                        v-for="m in MODES"
                        :key="m"
                        type="button"
                        role="tab"
                        :aria-selected="filters.mode === m"
                        class="flex-1 rounded-md px-3 py-1.5 text-sm font-medium sm:flex-none"
                        :class="filters.mode === m
                            ? 'bg-white text-slate-900 shadow-sm dark:bg-slate-900 dark:text-slate-100'
                            : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'"
                        @click="filters.mode = m"
                    >{{ t(`svc.bulk_mode_${m}`) }}</button>
                </div>

                <p class="text-sm text-slate-600 dark:text-slate-300">{{ t(`svc.bulk_hint_${filters.mode}`) }}</p>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <label class="block text-sm">
                        <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.from') }}</span>
                        <input v-model="filters.from" type="date" :max="filters.to || undefined" :class="field" />
                        <InputError :message="errors.from" class="mt-1" />
                    </label>
                    <label class="block text-sm">
                        <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.to') }}</span>
                        <input v-model="filters.to" type="date" :min="filters.from || undefined" :class="field" />
                        <InputError :message="errors.to" class="mt-1" />
                    </label>
                </div>

                <TagFields
                    v-if="filters.mode === 'linked'"
                    v-model:branch-id="filters.branch_id"
                    v-model:category-id="filters.category_id"
                    v-model:group-id="filters.group_id"
                    :branches="branches"
                    :categories="categories"
                    :groups="groups"
                    :empty-label="t('svc.bulk_all')"
                />

                <div v-else class="text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.bulk_weekdays') }}</span>
                    <MultiSelectFilter v-model="weekdayValues" :options="weekdayOptions" :placeholder="t('svc.bulk_weekdays_pick')" names-in-summary class="mt-1 w-full sm:w-80" />
                    <InputError :message="errors.weekdays" class="mt-1" />
                </div>

                <div class="flex justify-end">
                    <PrimaryButton type="button" data-help="svc-bulk-show" :disabled="loading" @click="showList">{{ t('svc.bulk_show') }}</PrimaryButton>
                </div>
            </section>

            <section v-if="previewShown" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <span class="text-slate-600 dark:text-slate-300">{{ t('svc.bulk_counts', { ticked: ticked.length, logged: loggedCount }) }}</span>
                    <div v-if="items.length" class="flex flex-wrap gap-2">
                        <SecondaryButton type="button" @click="tickAll(true)">{{ t('svc.bulk_tick_all') }}</SecondaryButton>
                        <SecondaryButton type="button" @click="tickAll(false)">{{ t('svc.bulk_tick_none') }}</SecondaryButton>
                    </div>
                </div>

                <p v-if="!items.length" :class="card" class="text-center text-sm text-slate-500 dark:text-slate-400">{{ t('svc.bulk_nothing') }}</p>

                <PhoneCardList
                    v-else-if="isPhone"
                    :items="items"
                    item-key="key"
                    :selected="tickedKeys"
                    :selectable="(item) => !item.logged"
                    :select-label="(item) => formatDate(item.date)"
                    @toggle="toggle"
                >
                    <template #title="{ item }">{{ formatDate(item.date) }} · {{ weekdayName(isoWeekday(item.date)) }}</template>
                    <template #meta="{ item }">
                        <span v-if="item.linked_type" :class="linkBadge">{{ t(`svc.link_type.${item.linked_type}`) }}</span>
                        <span v-if="item.label">{{ item.label }}</span>
                        <span v-if="tagText(item, lookups)">{{ tagText(item, lookups) }}</span>
                        <span v-if="item.logged" :class="loggedBadge">{{ t('svc.bulk_logged') }}</span>
                    </template>
                    <template #below="{ item }">
                        <div v-if="!item.logged && item.ticked" class="grid grid-cols-1 gap-2">
                            <template v-if="canSeeMoney">
                                <TextInput v-model="item.price" type="number" min="0" step="0.01" class="block w-full" :aria-label="t('svc.price')" :placeholder="t('svc.price')" />
                                <InputError :message="rowError(item, 'price')" />
                            </template>
                            <TextInput v-model="item.note" maxlength="500" class="block w-full" :aria-label="t('svc.trip_note')" :placeholder="t('svc.trip_note')" />
                            <InputError :message="rowError(item, 'note') || tagError(item)" />
                        </div>
                    </template>
                    <template #actions="{ item }">
                        <IconButton v-if="!item.logged" icon="pencil" :label="t('svc.bulk_edit_tags')" plain size="sm" @click="editingRow = item" />
                    </template>
                </PhoneCardList>

                <div v-else class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                    <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                        <thead class="bg-slate-50 text-xs font-semibold uppercase text-slate-500 dark:bg-slate-800/50 dark:text-slate-400">
                            <tr>
                                <th class="w-10 px-3 py-3"><span class="sr-only">{{ t('select_row') }}</span></th>
                                <th class="px-3 py-3 text-start">{{ t('svc.trip_date') }}</th>
                                <th v-if="query.mode === 'linked'" class="px-3 py-3 text-start">{{ t('svc.bulk_item') }}</th>
                                <th class="px-3 py-3 text-start">{{ t('svc.default_tags') }}</th>
                                <th class="px-3 py-3 text-start">{{ t('svc.trip_note') }}</th>
                                <th v-if="canSeeMoney" class="px-3 py-3 text-end">{{ t('svc.price') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="item in items" :key="item.key" :class="item.logged ? 'bg-slate-50 text-slate-400 dark:bg-slate-800/40 dark:text-slate-500' : ''">
                                <td class="px-3 py-2 align-top">
                                    <input
                                        v-model="item.ticked"
                                        type="checkbox"
                                        :disabled="item.logged"
                                        :aria-label="formatDate(item.date)"
                                        class="mt-1 h-4 w-4 rounded border-slate-300 text-primary-600 focus:ring-primary-500 disabled:cursor-not-allowed disabled:opacity-40 dark:border-slate-600 dark:bg-slate-800"
                                    />
                                </td>
                                <td class="whitespace-nowrap px-3 py-2 align-top">
                                    <div>{{ formatDate(item.date) }}</div>
                                    <div class="text-xs text-slate-500 dark:text-slate-400">{{ weekdayName(isoWeekday(item.date)) }}</div>
                                    <span v-if="item.logged" :class="loggedBadge" class="mt-1 inline-block">{{ t('svc.bulk_logged') }}</span>
                                </td>
                                <td v-if="query.mode === 'linked'" class="px-3 py-2 align-top">
                                    <span :class="linkBadge">{{ t(`svc.link_type.${item.linked_type}`) }}</span>
                                    <span class="ms-2">{{ item.label }}</span>
                                </td>
                                <td class="px-3 py-2 align-top">
                                    <div class="flex items-center gap-1">
                                        <span :class="item.logged ? '' : 'text-slate-600 dark:text-slate-300'">{{ tagText(item, lookups) || '—' }}</span>
                                        <IconButton v-if="!item.logged" icon="pencil" :label="t('svc.bulk_edit_tags')" plain size="sm" @click="editingRow = item" />
                                    </div>
                                    <InputError :message="tagError(item)" class="mt-1" />
                                </td>
                                <td class="px-3 py-2 align-top">
                                    <TextInput v-if="!item.logged" v-model="item.note" maxlength="500" class="block w-full min-w-40 text-sm" :aria-label="t('svc.trip_note')" />
                                    <InputError :message="rowError(item, 'note')" class="mt-1" />
                                </td>
                                <td v-if="canSeeMoney" class="px-3 py-2 text-end align-top">
                                    <TextInput v-if="!item.logged" v-model="item.price" type="number" min="0" step="0.01" class="ms-auto block w-28 text-end text-sm" :aria-label="t('svc.price')" />
                                    <InputError :message="rowError(item, 'price')" class="mt-1" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="items.length" class="flex flex-wrap items-center justify-end gap-3">
                    <p v-if="tooMany" class="text-sm font-medium text-rose-600 dark:text-rose-400">{{ t('svc.bulk_too_many', { max: maxRows }) }}</p>
                    <InputError :message="saving.errors.rows" />
                    <PrimaryButton type="button" data-help="svc-bulk-save" :disabled="!ticked.length || tooMany || saving.processing" @click="save">
                        {{ t('svc.bulk_save', { count: ticked.length }) }}
                    </PrimaryButton>
                </div>
            </section>
        </div>

        <Modal :show="editingRow !== null" max-width="lg" @close="editingRow = null">
            <div v-if="editingRow" class="space-y-4 p-6">
                <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('svc.bulk_edit_tags') }} · {{ formatDate(editingRow.date) }}</h2>
                <TagFields
                    v-model:branch-id="editingRow.branch_id"
                    v-model:category-id="editingRow.category_id"
                    v-model:group-id="editingRow.group_id"
                    :branches="branches"
                    :categories="categories"
                    :groups="groups"
                />
                <div class="flex justify-end">
                    <PrimaryButton type="button" @click="editingRow = null">{{ t('svc.bulk_done') }}</PrimaryButton>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>
```

`editingRow` holds the reactive item itself, so the modal edits that row directly; "Done" just closes it. Check the import paths against P1's `Pages/Services/Show.vue` (`useFormatDate`, `useIsPhone`, `tagText`). Use the same paths it uses.

- [ ] **Step 6: The button on the service page**

In `resources/js/Pages/Services/Show.vue` (P1), replace the header line

```vue
                <PrimaryButton v-if="can('services', 'add')" data-help="svc-add-trip" @click="openTrip()">{{ t('svc.add_trip') }}</PrimaryButton>
```

with

```vue
                <div v-if="can('services', 'add')" class="flex flex-wrap items-center gap-2">
                    <IconButton :href="route('services.bulk.create', service.id)" icon="calendar" :label="t('svc.bulk_add')" data-help="svc-bulk-add" />
                    <PrimaryButton data-help="svc-add-trip" @click="openTrip()">{{ t('svc.add_trip') }}</PrimaryButton>
                </div>
```

`IconButton` is already imported in `Show.vue`. With `href` it renders an Inertia `Link`, and the `calendar` icon exists in `Icon.vue`. If the real P1 line differs, keep its attributes and only wrap it as shown.

- [ ] **Step 7: Run the checks**

Run: `npm run i18n:check && npm run test:js && npm run build`
Expected: all succeed, with no Vue compile warnings for `Bulk.vue`, `TagFields.vue` or `Show.vue`.

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/Services tests/Feature/FlashTranslationTest.php`
Expected: PASS.

- [ ] **Step 8: Commit**

```bash
git add resources/js/lib/serviceBulk.js tests/js/serviceBulk.test.mjs resources/js/Pages/Services/Bulk.vue resources/js/Pages/Services/Partials/TagFields.vue resources/js/Pages/Services/Show.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json
git commit -m "feat(services): add several trips page with editable preview, phone cards and dark mode

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Verification (controller-run)

**Files:** none, unless a check fails.

- [ ] **Step 1: Full suite**

Run: `php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`
Expected: all green. Never run it in parallel with another test run.

- [ ] **Step 2: JS, i18n and build**

Run: `npm run i18n:check && npm run test:js && npm run build`
Expected: all succeed.

- [ ] **Step 3: MariaDB (duplicate guard)**

P2 adds no migration, so there is no up/down round trip to run. The spec still wants the bulk duplicate guard checked on MariaDB. Run `tests/Feature/Services` against the private MariaDB 10.4 the way P1 did (env-based connection), and check that `a_clash_while_saving_rolls_the_whole_save_back` and `saving_linked_rows_makes_tagged_trips_and_skips_what_is_already_logged` pass there. Expected: green, which proves MySQL error 1062 is caught as `UniqueConstraintViolationException`.

- [ ] **Step 4: Browser QA**

Serve the worktree on a free port against a migrated DB copy, with some held sessions and away/home matches this month.

1. On a service page, an admin sees the calendar icon button. Its name expands on hover and it opens «إضافة عدة رحلات». A user with `services` view only sees no button, and the URL gives 403.
2. **From sessions and matches:**
   - The branch / category are prefilled from the service's tags, and the empty choice reads "— All —".
   - "Show the list" lists only held sessions plus away and neutral matches.
   - Home, cancelled and postponed matches are missing.
   - A session already logged for this service is greyed with «مسجّلة من قبل» and can't be ticked.
3. Edit one row's price, one row's note, and one row's tags (pencil → modal → Done). Untick one row, then save. The service page shows the trips and the counted flash, and the edited values are saved.
4. **By weekdays:**
   - Pick Tuesday and Thursday for a month: the dates match the calendar and the weekday names are localised.
   - A day that already has an unlinked trip is greyed.
   - Save, then show the list again: everything is now greyed.
5. Tick more than 200 rows (e.g. all weekdays over a year). The red warning shows and Save is disabled.
6. A user with `services` view+add but no Finance → view sees no price column or inputs, and the saved trips have the default price.
7. Clear the weekdays and click "Show the list": the "choose at least one day" error shows under the field. A period over a year shows the period error.
8. **Phone widths 390 and 320 px:**
   - The mode tabs fit.
   - The preview is cards with checkboxes; price and note inputs show under ticked cards.
   - Nothing scrolls sideways.
9. Dark mode: tabs, badges, greyed rows, inputs and the tags modal are readable.
10. French and English labels show, and the Arabic page is RTL with the price inputs aligned to the end.

- [ ] **Step 5: Report**

Report to the owner. Deploy needs `php artisan config:cache` (new permission overrides) and `npm run build`; there is no migration. Merge and push only when the owner says so.

---

## Self-review

**Spec coverage (P2 section + task brief):**
- "Add several trips" button, `services` → add: Task 3 Step 6 (`can('services','add')`) and the Task 2 overrides. Tested in `both_bulk_routes_need_services_add`.
- Mode A: period + branch/category/group prefilled from the service's tags (`query()` defaults, `the_page_opens_on_this_month_with_the_service_tags_and_no_rows`).
  - Held sessions only; away + neutral matches only; cancelled/postponed left out (decided and stated in Global Constraints); scope filters. Tested in the three `ServiceBulkPreviewTest` linked tests.
  - Already-logged rows are greyed and untickable (`logged` flag; `PhoneCardList :selectable`; `:disabled` checkbox).
  - Each ticked row → one linked, tagged trip (`save()`).
- Mode B: weekdays multi-select (`MultiSelectFilter`, the same pattern as attendance Settings), server-side dates (`ServiceBulkTrips::dates()`, `ServiceBulkDatesTest`), default tags, dates already logged flagged.
- Preview: price only with Finance → view (`preview()` + `canSeeMoney`); tags (modal) and note editable; rows can be unticked.
- Save:
  - one transaction (`DB::transaction` + `lockForUpdate`);
  - duplicates skipped: re-check, in-request dedupe, unique index as the last guard with rollback (`a_clash_while_saving_rolls_the_whole_save_back`);
  - unlinked rows checked by `service_id` + `date` + `linked_type` null;
  - cap 200 (`a_save_takes_at_most_200_rows`).
- Money gate on save: `weekday_rows_without_finance_take_the_default_price_and_skip_logged_dates`, `a_finance_user_gives_every_rows_price_and_a_link_needs_its_id`.
- Permissions overrides + activity entry: Task 2 Step 5, tested by `PermissionMap::resolve` and the `ActivityLog` assertions.
- i18n in ar/fr/en via `i18n-add.mjs`, flat `svc.bulk_*`, flash keys covered by `FlashTranslationTest`.
- Phone layout + dark mode: `PhoneCardList` + `dark:` classes in `Bulk.vue`; checked in Task 4 QA.
- Verification task: Task 4. No help article (P3).

**Placeholder scan:** every code step has complete code. The "check with grep" notes are guards against drift from the P1 code, not missing content.

**Type consistency:**
- Row keys (`key`, `date`, `linked_type`, `linked_id`, `label`, `branch_id`, `category_id`, `group_id`, `logged`, `price`) are the same in `linkedRows`, `weekdayRows`, `preview`, the tests, `toItems` and `bulkPayload`.
- Route names `services.bulk.create` / `services.bulk.store` are the same in routes, config, controller, tests and Vue.
- Constants `MAX_ROWS`, `MAX_DAYS`, `MODES`, `LINK_TYPES`, `GAME_SIDES` and `GAME_LEFT_OUT` are defined in Task 1 and used in Task 2.
- `save()` returns `{created, skipped}`, which the controller destructures.
- The `ServiceLinks::sessions()` / `games()` visibility change (Task 1 Step 4) is what `linkedRows()` relies on.
