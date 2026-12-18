# Category Age Moves Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Categories get an optional age band; a review page proposes moving players whose age no longer fits, the owner confirms; every category change leaves a dated history line.

**Architecture:** Proposals are computed live (`CategoryPlacement`) from `categories.min_age/max_age`, the season start year and each player's birth year; nothing is stored. Applying runs inside a `CategoryHistory::during()` context so the existing `BranchRegistration` `updated` hook writes a `review` line dated at season start and closes training groups from that date; every other writer gets a `manual` line dated today.

**Tech Stack:** Laravel 13, PHPUnit feature tests, Inertia + Vue 3 `<script setup>`, Tailwind, vue-i18n flat dotted keys (ar/fr/en JSON), `node --test` for `resources/js/lib/navigation.js`.

**Spec:** `docs/superpowers/specs/2026-12-18-category-age-moves-design.md`

## Global Constraints

- Age = `season start year − birth year` (birth year only). `Season` from `app/Support/Season.php`; next season = `Season::forStartYear(Season::current()->startYear + 1)`.
- Both bounds null = **no rule** (never a target, its players never proposed). `max_age` null = open top. Bounds 0–99, `min_age ≤ max_age`.
- Overlap between categories of one branch is **allowed**; 2+ fitting → "choose" row, not ticked.
- Move date for review moves = `Season::start()` of the chosen season; hand moves = today.
- History origins: `review`, `manual`. Creating a registration writes no line.
- Access: **Players → edit** for page, apply and lock (overrides in `config/permissions.php`). No new right.
- Money and team rosters are never read or written by this feature.
- Existing categories start with no rule. No data migration guesses bands.
- i18n: flat dotted keys in `resources/js/i18n/{ar,fr,en}.json`, use `t()` directly, no key segment named like a String method (`link`, `search`…); run `npm run i18n:check`.
- Offline only: no CDN or remote assets.
- Tests: no parallel runs; full suite = `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`.
- Git: work on branch `feat/category-age-moves` in a worktree; stage explicit files only (the main working tree holds unrelated untracked files).

## File map

| File | Responsibility |
|---|---|
| `database/migrations/2026_12_18_100000_add_category_age_moves.php` | min/max age, `category_locked`, `registration_category_changes` |
| `app/Models/RegistrationCategoryChange.php` | one history line |
| `app/Services/Player/CategoryHistory.php` | context (origin/date), record line, attach lines for the player page |
| `app/Services/Player/CategoryPlacement.php` | the age rule and the review rows |
| `app/Http/Controllers/PlayerCategoryMoveController.php` | index, apply, lock |
| `app/Http/Requests/ApplyCategoryMovesRequest.php` | apply input |
| `resources/js/Pages/Players/CategoryMoves.vue` | review page |
| `resources/js/lib/categoryBand.js` | band label + born-years hint (pure, node-tested) |
| Modified: `BranchRegistration.php`, `Category.php`, `CategoryController.php`, `MemberCategoriesPanel.vue`, `PlayerMerger.php`, `PlayerController.php`, `RegistrationsSection.vue`, `HandleInertiaRequests.php`, `useNavigation.js`, `lib/navigation.js`, `Players/Index.vue`, `routes/web.php`, `config/permissions.php`, `AppServiceProvider.php`, i18n JSON, help files |

---

### Task 0: Worktree

- [ ] **Step 1: Create the worktree and branch**

```bash
cd /d/irnb-laravel
git worktree add ../irnb-category-moves -b feat/category-age-moves main
cd ../irnb-category-moves
cp -r ../irnb-laravel/vendor ./vendor
cp ../irnb-laravel/.env ./.env
npm ci && npm run build
```

Expected: worktree at `D:\irnb-category-moves` on `feat/category-age-moves`. (Copy vendor, never junction it; a fresh worktree needs `npm run build` before feature tests that render Inertia pages.)

- [ ] **Step 2: Sanity run**

Run: `php artisan test --filter=StatusHistoryRecordTest`
Expected: PASS.

---

### Task 1: Schema + history model

**Files:**
- Create: `database/migrations/2026_12_18_100000_add_category_age_moves.php`
- Create: `app/Models/RegistrationCategoryChange.php`
- Modify: `app/Models/Category.php` (fillable, casts)
- Modify: `app/Models/BranchRegistration.php` (cast, relation)
- Test: `tests/Feature/CategoryMoves/CategoryMovesSchemaTest.php`

**Interfaces:**
- Produces: columns `categories.min_age`, `categories.max_age` (nullable int); `branch_player.category_locked` (bool, default false); table `registration_category_changes(id, branch_registration_id, from_category_id, to_category_id, changed_on, user_id, origin, timestamps)`.
- Produces: `RegistrationCategoryChange::ORIGIN_REVIEW = 'review'`, `ORIGIN_MANUAL = 'manual'`; `BranchRegistration::categoryChanges(): HasMany` (newest first).

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\BranchRegistration;
use App\Models\Category;
use App\Models\RegistrationCategoryChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RegistrationFixtures;
use Tests\TestCase;

class CategoryMovesSchemaTest extends TestCase
{
    use RefreshDatabase;
    use RegistrationFixtures;

    #[Test]
    public function a_category_keeps_an_optional_age_band(): void
    {
        $this->twoSportClub();
        $cadet = Category::create(['name' => 'Cadet', 'branch_id' => $this->foot->id, 'min_age' => 15, 'max_age' => 16]);

        $this->assertSame(15, $cadet->fresh()->min_age);
        $this->assertSame(16, $cadet->fresh()->max_age);
        $this->assertNull($this->senior->fresh()->min_age);
    }

    #[Test]
    public function a_registration_starts_unlocked_and_has_no_category_lines(): void
    {
        $this->twoSportClub();
        $registration = $this->bothActive()->registrations()->where('branch_id', $this->foot->id)->firstOrFail();

        $this->assertFalse($registration->fresh()->category_locked);
        $this->assertCount(0, $registration->categoryChanges);
    }

    #[Test]
    public function a_line_belongs_to_its_registration_and_goes_with_it(): void
    {
        $this->twoSportClub();
        $registration = $this->bothActive()->registrations()->where('branch_id', $this->foot->id)->firstOrFail();
        RegistrationCategoryChange::create([
            'branch_registration_id' => $registration->id,
            'from_category_id' => $this->senior->id,
            'to_category_id' => $this->senior->id,
            'changed_on' => '2026-09-01',
            'origin' => RegistrationCategoryChange::ORIGIN_REVIEW,
        ]);

        $this->assertCount(1, $registration->fresh()->categoryChanges);
        BranchRegistration::whereKey($registration->id)->delete();
        $this->assertSame(0, RegistrationCategoryChange::count());
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=CategoryMovesSchemaTest`
Expected: FAIL (`no such column: min_age` / class `RegistrationCategoryChange` not found).

- [ ] **Step 3: Write the migration**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Category age moves (spec 2026-12-18): an optional age band per category, a lock
 * per registration, and one history line per category change. Constraint names are
 * explicit, as in the other registration migrations (MySQL names are global).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('categories', 'min_age')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->unsignedSmallInteger('min_age')->nullable();
                $table->unsignedSmallInteger('max_age')->nullable();
            });
        }

        if (! Schema::hasColumn('branch_player', 'category_locked')) {
            Schema::table('branch_player', function (Blueprint $table) {
                $table->boolean('category_locked')->default(false);
            });
        }

        if (! Schema::hasTable('registration_category_changes')) {
            Schema::create('registration_category_changes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('branch_registration_id');
                $table->unsignedBigInteger('from_category_id')->nullable();
                $table->unsignedBigInteger('to_category_id')->nullable();
                $table->date('changed_on');
                $table->unsignedBigInteger('user_id')->nullable();
                // review | manual
                $table->string('origin', 20);
                $table->timestamps();

                $table->foreign('branch_registration_id', 'reg_cat_reg_fk')->references('id')->on('branch_player')->cascadeOnDelete();
                $table->foreign('from_category_id', 'reg_cat_from_fk')->references('id')->on('categories')->nullOnDelete();
                $table->foreign('to_category_id', 'reg_cat_to_fk')->references('id')->on('categories')->nullOnDelete();
                $table->foreign('user_id', 'reg_cat_user_fk')->references('id')->on('users')->nullOnDelete();
                $table->index(['branch_registration_id', 'changed_on'], 'reg_cat_reg_date_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_category_changes');
        if (Schema::hasColumn('branch_player', 'category_locked')) {
            Schema::table('branch_player', fn (Blueprint $table) => $table->dropColumn('category_locked'));
        }
        if (Schema::hasColumn('categories', 'min_age')) {
            Schema::table('categories', fn (Blueprint $table) => $table->dropColumn(['min_age', 'max_age']));
        }
    }
};
```

- [ ] **Step 4: Write the model**

`app/Models/RegistrationCategoryChange.php`:

```php
<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One category change of a branch registration. The registration keeps the current
 * category; these lines are its past. Writes go through App\Services\Player\CategoryHistory.
 */
class RegistrationCategoryChange extends Model
{
    use SerializesClubDates;

    /** Applied from the «تغيير الفئات» review page, dated at season start. */
    public const ORIGIN_REVIEW = 'review';

    /** Any other writer (player form, bulk edit), dated the day of the change. */
    public const ORIGIN_MANUAL = 'manual';

    protected $fillable = [
        'branch_registration_id',
        'from_category_id',
        'to_category_id',
        'changed_on',
        'user_id',
        'origin',
    ];

    protected function casts(): array
    {
        return [
            'changed_on' => 'date:Y-m-d',
            'branch_registration_id' => 'integer',
            'from_category_id' => 'integer',
            'to_category_id' => 'integer',
            'user_id' => 'integer',
        ];
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(BranchRegistration::class, 'branch_registration_id');
    }

    public function fromCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'from_category_id');
    }

    public function toCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'to_category_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
```

- [ ] **Step 5: Update `Category` and `BranchRegistration`**

`app/Models/Category.php`: add `'min_age', 'max_age'` to `$fillable`; change `casts()` to:

```php
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'min_age' => 'integer', 'max_age' => 'integer'];
    }
```

`app/Models/BranchRegistration.php`: add `'category_locked' => 'boolean',` to `casts()`; add after `statusChanges()`:

```php
    /** The registration's past categories, newest first. */
    public function categoryChanges(): HasMany
    {
        return $this->hasMany(RegistrationCategoryChange::class, 'branch_registration_id')
            ->orderByDesc('changed_on')
            ->orderByDesc('id');
    }
```

- [ ] **Step 6: Run tests**

Run: `php artisan test --filter=CategoryMovesSchemaTest`
Expected: PASS (3 tests).

- [ ] **Step 7: Commit**

```bash
git add database/migrations/2026_12_18_100000_add_category_age_moves.php app/Models/RegistrationCategoryChange.php app/Models/Category.php app/Models/BranchRegistration.php tests/Feature/CategoryMoves/CategoryMovesSchemaTest.php
git commit -m "feat(categories): age band columns, category lock, category history table"
```

---

### Task 2: Category history on every category change

**Files:**
- Create: `app/Services/Player/CategoryHistory.php`
- Modify: `app/Models/BranchRegistration.php:89-95` (the `updated` hook that closes training groups)
- Modify: `app/Providers/AppServiceProvider.php` (singleton)
- Modify: `app/Services/Player/Merge/PlayerMerger.php:145` (move lines on registration clash)
- Test: `tests/Feature/CategoryMoves/CategoryHistoryTest.php`

**Interfaces:**
- Consumes: `RegistrationCategoryChange` (Task 1), `GroupMembership::closeInBranch(int $playerId, ?int $branchId, string $from)`.
- Produces:
  - `CategoryHistory::during(string $origin, string $on, callable $fn): mixed` — runs `$fn` with that origin/date for every category change saved inside.
  - `CategoryHistory::moveDate(): string` (`Y-m-d`; context date or today).
  - `CategoryHistory::record(BranchRegistration $registration, ?int $from, ?int $to, string $on): RegistrationCategoryChange`.
  - `CategoryHistory::attachTo(Collection $registrations): void` — sets attribute `category_history` (array of `{id, from_category, to_category, changed_on, origin, user}`, newest first; `from_category`/`to_category` = `{id, localized_name}|null`).

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\BranchRegistration;
use App\Models\Category;
use App\Models\Player;
use App\Models\RegistrationCategoryChange;
use App\Models\TrainingGroup;
use App\Models\TrainingGroupMember;
use App\Models\User;
use App\Services\Player\CategoryHistory;
use App\Services\Player\RegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RegistrationFixtures;
use Tests\TestCase;

class CategoryHistoryTest extends TestCase
{
    use RefreshDatabase;
    use RegistrationFixtures;

    private Category $junior;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-05 10:00:00');
        $this->twoSportClub();
        $this->junior = Category::create(['name' => 'Junior', 'branch_id' => $this->foot->id]);
    }

    private function football(Player $player): BranchRegistration
    {
        return $player->registrations()->where('branch_id', $this->foot->id)->firstOrFail();
    }

    #[Test]
    public function a_hand_move_writes_a_manual_line_dated_today_by_the_user(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $player = $this->bothActive();

        app(RegistrationService::class)->setField($player, 'category_id', $this->junior->id);

        $line = RegistrationCategoryChange::sole();
        $this->assertSame($this->senior->id, $line->from_category_id);
        $this->assertSame($this->junior->id, $line->to_category_id);
        $this->assertSame('2026-10-05', $line->changed_on->toDateString());
        $this->assertSame(RegistrationCategoryChange::ORIGIN_MANUAL, $line->origin);
        $this->assertSame($user->id, $line->user_id);
    }

    #[Test]
    public function a_move_inside_a_review_context_carries_its_origin_and_date(): void
    {
        $registration = $this->football($this->bothActive());

        app(CategoryHistory::class)->during(RegistrationCategoryChange::ORIGIN_REVIEW, '2026-09-01', function () use ($registration) {
            $registration->category_id = $this->junior->id;
            $registration->save();
        });

        $line = RegistrationCategoryChange::sole();
        $this->assertSame('review', $line->origin);
        $this->assertSame('2026-09-01', $line->changed_on->toDateString());
        $this->assertSame(now()->toDateString(), app(CategoryHistory::class)->moveDate(), 'the context ends with the callback');
    }

    #[Test]
    public function the_training_group_ends_the_day_before_the_move_date(): void
    {
        $player = $this->bothActive();
        $registration = $this->football($player);
        $group = TrainingGroup::create(['branch_id' => $this->foot->id, 'category_id' => $this->senior->id, 'name' => 'A']);
        $member = TrainingGroupMember::create(['training_group_id' => $group->id, 'player_id' => $player->id, 'from_date' => '2025-09-01', 'to_date' => null]);

        app(CategoryHistory::class)->during(RegistrationCategoryChange::ORIGIN_REVIEW, '2026-09-01', function () use ($registration) {
            $registration->category_id = $this->junior->id;
            $registration->save();
        });

        $this->assertSame('2026-08-31', (string) $member->fresh()->to_date);
    }

    #[Test]
    public function creating_a_registration_or_saving_without_a_category_change_writes_nothing(): void
    {
        $registration = $this->football($this->bothActive());
        $registration->licence_number = 'L-1';
        $registration->save();

        $this->assertSame(0, RegistrationCategoryChange::count());
    }

    #[Test]
    public function the_player_page_gets_lines_newest_first_with_names(): void
    {
        $player = $this->bothActive();
        $registration = $this->football($player);
        $history = app(CategoryHistory::class);
        $history->record($registration, $this->senior->id, $this->junior->id, '2025-09-01');
        $history->record($registration, $this->junior->id, $this->senior->id, '2026-09-01');

        $registrations = $player->registrations()->get();
        $history->attachTo($registrations);
        $lines = $registrations->firstWhere('branch_id', $this->foot->id)->category_history;

        $this->assertSame(['2026-09-01', '2025-09-01'], array_column($lines, 'changed_on'));
        $this->assertSame('Junior', $lines[0]['from_category']['localized_name']);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=CategoryHistoryTest`
Expected: FAIL (class `CategoryHistory` not found).

- [ ] **Step 3: Write the service**

`app/Services/Player/CategoryHistory.php`:

```php
<?php

namespace App\Services\Player;

use App\Models\BranchRegistration;
use App\Models\RegistrationCategoryChange;
use Illuminate\Support\Collection;

/**
 * The past categories of a branch registration: one dated line per change, written by
 * the registration's `updated` hook for every writer. A review apply wraps its saves in
 * during() so its lines carry the season start and the `review` origin.
 *
 * Bound as a singleton (AppServiceProvider): the context must survive between
 * the caller and the model hook.
 */
class CategoryHistory
{
    /** @var array{origin: string, on: string}|null */
    private ?array $context = null;

    public function during(string $origin, string $on, callable $fn): mixed
    {
        $previous = $this->context;
        $this->context = ['origin' => $origin, 'on' => substr($on, 0, 10)];

        try {
            return $fn();
        } finally {
            $this->context = $previous;
        }
    }

    public function moveDate(): string
    {
        return $this->context['on'] ?? now()->toDateString();
    }

    public function record(BranchRegistration $registration, ?int $from, ?int $to, string $on): RegistrationCategoryChange
    {
        return RegistrationCategoryChange::create([
            'branch_registration_id' => $registration->id,
            'from_category_id' => $from,
            'to_category_id' => $to,
            'changed_on' => substr($on, 0, 10),
            'user_id' => auth()->id(),
            'origin' => $this->context['origin'] ?? RegistrationCategoryChange::ORIGIN_MANUAL,
        ]);
    }

    /** @param  Collection<int, BranchRegistration>  $registrations */
    public function attachTo(Collection $registrations): void
    {
        $lines = RegistrationCategoryChange::query()
            ->whereIn('branch_registration_id', $registrations->modelKeys())
            ->with(['fromCategory', 'toCategory', 'user:id,name,firstname,lastname'])
            ->orderByDesc('changed_on')
            ->orderByDesc('id')
            ->get()
            ->groupBy('branch_registration_id');

        $category = fn ($c) => $c === null ? null : ['id' => $c->id, 'localized_name' => $c->localized_name];

        $registrations->each(fn (BranchRegistration $registration) => $registration->setAttribute(
            'category_history',
            ($lines[$registration->id] ?? collect())->map(fn (RegistrationCategoryChange $line) => [
                'id' => $line->id,
                'from_category' => $category($line->fromCategory),
                'to_category' => $category($line->toCategory),
                'changed_on' => $line->changed_on->toDateString(),
                'origin' => $line->origin,
                'user' => $line->user?->fullname,
            ])->values()->all(),
        ));
    }
}
```

Check `User` has a `fullname` accessor (`StatusHistory::present` uses `$line->user?->fullname`); keep the same.

- [ ] **Step 4: Bind singleton**

In `app/Providers/AppServiceProvider.php` `register()` add:

```php
        // Holds the review-apply context between the caller and BranchRegistration's hook.
        $this->app->singleton(\App\Services\Player\CategoryHistory::class);
```

(Use an import at the top instead of the FQCN if the file imports its other classes.)

- [ ] **Step 5: Replace the hook in `BranchRegistration::booted()`**

Replace lines 89–95:

```php
        // A training group belongs to one category: leaving the category ends the membership
        // the day before. One place for every writer (player form, bulk edit, review page),
        // which also keeps the category history line. A review apply sets the date (season start).
        static::updated(function (BranchRegistration $registration) {
            if (! $registration->wasChanged('category_id')) {
                return;
            }
            $history = app(CategoryHistory::class);
            $on = $history->moveDate();
            app(GroupMembership::class)->closeInBranch((int) $registration->player_id, (int) $registration->branch_id, $on);
            $from = $registration->getRawOriginal('category_id');
            $history->record($registration, $from === null ? null : (int) $from, $registration->category_id === null ? null : (int) $registration->category_id, $on);
        });
```

Add `use App\Services\Player\CategoryHistory;` to the imports.

- [ ] **Step 6: Merge keeps lines of a clashing registration**

In `app/Services/Player/Merge/PlayerMerger.php`, right after the `registration_status_changes` update line (~145):

```php
            DB::table('registration_category_changes')->where('branch_registration_id', $loser)->update(['branch_registration_id' => $winner]);
```

Add to `tests/Feature/PlayerMergerTest.php` a test next to the existing status-changes merge test, copying its setup (two players registered in the same branch, merge), then:

```php
        $this->assertSame(1, DB::table('registration_category_changes')->where('branch_registration_id', $winnerRegistrationId)->count());
```

where the loser registration had one `registration_category_changes` row inserted before the merge with `DB::table(...)->insert([... 'origin' => 'manual', 'changed_on' => '2026-01-01', 'created_at' => now(), 'updated_at' => now()])`. Read the existing status-changes merge test first and mirror its variable names.

- [ ] **Step 7: Run tests**

Run: `php artisan test --filter="CategoryHistoryTest|PlayerMergerTest|GroupMembership|TrainingGroup"`
Expected: PASS. Existing training-group tests must stay green (hand moves still close from today).

- [ ] **Step 8: Commit**

```bash
git add app/Services/Player/CategoryHistory.php app/Models/BranchRegistration.php app/Providers/AppServiceProvider.php app/Services/Player/Merge/PlayerMerger.php tests/Feature/CategoryMoves/CategoryHistoryTest.php tests/Feature/PlayerMergerTest.php
git commit -m "feat(categories): history line on every category change, review context sets date"
```

---

### Task 3: Age band in category settings

**Files:**
- Modify: `app/Http/Controllers/CategoryController.php` (`validateNames` → also bounds; `destroy` guard)
- Modify: `resources/js/Pages/Settings/Partials/MemberCategoriesPanel.vue`
- Create: `resources/js/lib/categoryBand.js`
- Create: `tests/js/categoryBand.test.mjs`
- Modify: `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/CategoryMoves/CategoryAgeBandTest.php`

**Interfaces:**
- Produces: `categoryBand.js` exports `bandLabel(min, max): string` (`'15–16'`, `'17+'`, `'≤ 12'`, `'—'`) and `bornYears(min, max, seasonStartYear): {from: number|null, to: number|null}|null` (null = no rule). Born `to` = start − min, `from` = start − max.
- Produces: Inertia prop `seasonStartYear` on the categories pages (`Season::current()->startYear`).

- [ ] **Step 1: Write the failing PHP test**

```php
<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\Branch;
use App\Models\Category;
use App\Models\RegistrationCategoryChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RegistrationFixtures;
use Tests\TestCase;

class CategoryAgeBandTest extends TestCase
{
    use RefreshDatabase;
    use RegistrationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create());
        $this->twoSportClub();
    }

    #[Test]
    public function a_band_is_saved_on_create_and_update(): void
    {
        $this->post(route('categories.store'), ['branch_id' => $this->foot->id, 'name' => 'Cadet', 'min_age' => 15, 'max_age' => 16])->assertSessionHasNoErrors();
        $cadet = Category::where('name', 'Cadet')->firstOrFail();
        $this->assertSame([15, 16], [$cadet->min_age, $cadet->max_age]);

        $this->put(route('categories.update', $cadet), ['name' => 'Cadet', 'min_age' => 15, 'max_age' => null])->assertSessionHasNoErrors();
        $this->assertNull($cadet->fresh()->max_age);
    }

    #[Test]
    public function both_bounds_are_optional_but_min_cannot_pass_max(): void
    {
        $this->post(route('categories.store'), ['branch_id' => $this->foot->id, 'name' => 'Open'])->assertSessionHasNoErrors();
        $this->post(route('categories.store'), ['branch_id' => $this->foot->id, 'name' => 'Bad', 'min_age' => 17, 'max_age' => 15])->assertSessionHasErrors('max_age');
        $this->post(route('categories.store'), ['branch_id' => $this->foot->id, 'name' => 'Old', 'min_age' => 100])->assertSessionHasErrors('min_age');
    }

    #[Test]
    public function overlapping_bands_in_one_branch_are_allowed(): void
    {
        Category::create(['name' => 'Minime', 'branch_id' => $this->foot->id, 'min_age' => 13, 'max_age' => 14]);
        $this->post(route('categories.store'), ['branch_id' => $this->foot->id, 'name' => 'Ecole', 'min_age' => 9, 'max_age' => 13])->assertSessionHasNoErrors();
    }

    #[Test]
    public function a_category_named_in_history_cannot_be_deleted(): void
    {
        $old = Category::create(['name' => 'Old', 'branch_id' => $this->foot->id]);
        $registration = $this->bothActive()->registrations()->where('branch_id', $this->foot->id)->firstOrFail();
        RegistrationCategoryChange::create(['branch_registration_id' => $registration->id, 'from_category_id' => $old->id, 'to_category_id' => $this->senior->id, 'changed_on' => '2026-09-01', 'origin' => 'manual']);

        $this->delete(route('categories.destroy', $old))->assertSessionHas('error', 'flash.category_has_history');
        $this->assertNotNull($old->fresh());
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=CategoryAgeBandTest`
Expected: FAIL (bounds not saved, delete succeeds).

- [ ] **Step 3: Controller changes**

In `CategoryController::validateNames()` add to the rules array:

```php
            'min_age' => ['nullable', 'integer', 'between:0,99'],
            // gte only when a min is given: with an empty min, gte would always fail.
            'max_age' => ['nullable', 'integer', 'between:0,99', Rule::when($request->filled('min_age'), ['gte:min_age'])],
```

In `destroy()` after the registrations guard:

```php
        // A category named in a history line keeps that past readable: deactivate it instead.
        if (RegistrationCategoryChange::where('from_category_id', $category->id)->orWhere('to_category_id', $category->id)->exists()) {
            return back()->with('error', 'flash.category_has_history');
        }
```

Import `App\Models\RegistrationCategoryChange`. In `index()` and `show()` add `'seasonStartYear' => Season::current()->startYear,` to the props (import `App\Support\Season`).

- [ ] **Step 4: Run PHP test**

Run: `php artisan test --filter="CategoryAgeBandTest|CategoryDeletionTest"`
Expected: PASS.

- [ ] **Step 5: Write the failing JS test**

`tests/js/categoryBand.test.mjs`:

```js
import test from 'node:test';
import assert from 'node:assert/strict';
import { bandLabel, bornYears } from '../../resources/js/lib/categoryBand.js';

test('bandLabel', () => {
    assert.equal(bandLabel(15, 16), '15–16');
    assert.equal(bandLabel(17, null), '17+');
    assert.equal(bandLabel(null, 12), '≤ 12');
    assert.equal(bandLabel(null, null), '—');
    assert.equal(bandLabel(10, 10), '10');
});

test('bornYears follows the season start year', () => {
    assert.deepEqual(bornYears(15, 16, 2026), { from: 2010, to: 2011 });
    assert.deepEqual(bornYears(17, null, 2026), { from: null, to: 2009 });
    assert.deepEqual(bornYears(null, 12, 2026), { from: 2014, to: null });
    assert.equal(bornYears(null, null, 2026), null);
});
```

Run: `node --test tests/js/categoryBand.test.mjs` → FAIL (module missing).

- [ ] **Step 6: Write `resources/js/lib/categoryBand.js`**

```js
// Pure helpers for a category's age band (spec 2026-12-18). Age = season start
// year − birth year, so a band maps to birth years that move every season.
// No Vue and no `@/` imports, so `node --test` can load this file directly.

const blank = (v) => v === null || v === undefined || v === '';

export function bandLabel(min, max) {
    if (blank(min) && blank(max)) return '—';
    if (blank(max)) return `${min}+`;
    if (blank(min)) return `≤ ${max}`;
    return Number(min) === Number(max) ? `${min}` : `${min}–${max}`;
}

/** Birth years the band covers in that season; null when the category has no rule. */
export function bornYears(min, max, seasonStartYear) {
    if (blank(min) && blank(max)) return null;
    return {
        from: blank(max) ? null : seasonStartYear - Number(max),
        to: blank(min) ? null : seasonStartYear - Number(min),
    };
}
```

Run: `node --test tests/js/categoryBand.test.mjs` → PASS.

- [ ] **Step 7: Panel UI**

In `MemberCategoriesPanel.vue`:

1. Imports: `import { bandLabel, bornYears } from '@/lib/categoryBand';` and `import { usePage } from '@inertiajs/vue3';` (merge into the existing inertia import).
2. Forms: add `min_age: '', max_age: ''` to both `useForm` objects; `startEdit` sets `editForm.min_age = cat.min_age ?? ''; editForm.max_age = cat.max_age ?? '';`; `addCategory` `onSuccess` reset list adds `'min_age', 'max_age'`.
3. Hint helper:

```js
const page = usePage();
const seasonStart = computed(() => page.props.seasonStartYear);
const seasonLabel = computed(() => `${seasonStart.value}-${String(seasonStart.value + 1).slice(2)}`);
function bornHint(min, max) {
    const years = bornYears(min, max, seasonStart.value);
    if (!years) return t('category_band.no_rule');
    if (years.from === null) return t('category_band.born_or_earlier', { season: seasonLabel.value, year: years.to });
    if (years.to === null) return t('category_band.born_or_later', { season: seasonLabel.value, year: years.from });
    return t('category_band.born_between', { season: seasonLabel.value, from: years.from, to: years.to });
}
```

(import `computed` from vue.)

4. Add form grid: after the English name field add

```html
                <div>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('category_band.min_age') }}</label>
                    <TextInput v-model="form.min_age" type="number" min="0" max="99" class="mt-1 w-full" data-help="cat-min-age" />
                    <InputError :message="form.errors.min_age" class="mt-1" />
                </div>
                <div>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('category_band.max_age') }}</label>
                    <TextInput v-model="form.max_age" type="number" min="0" max="99" class="mt-1 w-full" />
                    <InputError :message="form.errors.max_age" class="mt-1" />
                </div>
                <p class="text-xs text-slate-500 dark:text-slate-400 sm:col-span-2">{{ bornHint(form.min_age, form.max_age) }}</p>
```

5. Edit mode (both phone `#below` block and desktop name cell): add two number inputs bound to `editForm.min_age` / `editForm.max_age` (placeholders `t('category_band.min_age')` / `t('category_band.max_age')`), the `InputError`s for both, and the `bornHint(editForm.min_age, editForm.max_age)` line.
6. Display: desktop table gets a column `t('category_band.column')` between Description and Members showing `bandLabel(cat.min_age, cat.max_age)` with `:title="bornHint(cat.min_age, cat.max_age)"`; bump the empty row `colspan` to 5. Phone `#meta` adds `<span>{{ t('category_band.column') }}: {{ bandLabel(item.min_age, item.max_age) }}</span>`.

- [ ] **Step 8: i18n keys**

Add to `en.json` (keep alphabetical order where the file is sorted):

```json
    "category_band.born_between": "{season}: born {from}–{to}",
    "category_band.born_or_earlier": "{season}: born {year} or earlier",
    "category_band.born_or_later": "{season}: born {year} or later",
    "category_band.column": "Age band",
    "category_band.max_age": "Max age",
    "category_band.min_age": "Min age",
    "category_band.no_rule": "No age rule: never moved automatically",
    "flash.category_has_history": "This category appears in players' category history. Deactivate it instead.",
```

`fr.json`:

```json
    "category_band.born_between": "{season} : nés {from}–{to}",
    "category_band.born_or_earlier": "{season} : nés en {year} ou avant",
    "category_band.born_or_later": "{season} : nés en {year} ou après",
    "category_band.column": "Tranche d'âge",
    "category_band.max_age": "Âge max",
    "category_band.min_age": "Âge min",
    "category_band.no_rule": "Pas de règle d'âge : jamais déplacé automatiquement",
    "flash.category_has_history": "Cette catégorie figure dans l'historique des catégories des joueurs. Désactivez-la plutôt.",
```

`ar.json`:

```json
    "category_band.born_between": "{season}: مواليد {from}–{to}",
    "category_band.born_or_earlier": "{season}: مواليد {year} فما قبل",
    "category_band.born_or_later": "{season}: مواليد {year} فما بعد",
    "category_band.column": "الفئة العمرية",
    "category_band.max_age": "أقصى سن",
    "category_band.min_age": "أدنى سن",
    "category_band.no_rule": "بدون قاعدة سن: لا تُقترح أي نقلة",
    "flash.category_has_history": "هذه الفئة موجودة في سجل فئات اللاعبين. عطّلها بدل حذفها.",
```

Run: `npm run i18n:check` → no missing keys.

- [ ] **Step 9: Commit**

```bash
git add app/Http/Controllers/CategoryController.php resources/js/Pages/Settings/Partials/MemberCategoriesPanel.vue resources/js/lib/categoryBand.js tests/js/categoryBand.test.mjs resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/CategoryMoves/CategoryAgeBandTest.php
git commit -m "feat(categories): optional age band with born-years hint; history blocks delete"
```

---

### Task 4: The placement rule

**Files:**
- Create: `app/Services/Player/CategoryPlacement.php`
- Test: `tests/Feature/CategoryMoves/CategoryPlacementTest.php`

**Interfaces:**
- Consumes: `Category.min_age/max_age`, `BranchRegistration::active()`, `branch_player.category_locked`, `Season`.
- Produces:
  - `CategoryPlacement::ageIn(Season $season, ?CarbonInterface $birthdate): ?int`
  - `CategoryPlacement::hasRule(Category $c): bool`
  - `CategoryPlacement::fits(Category $c, int $age): bool`
  - `CategoryPlacement::review(Season $season, ?int $branchId = null): array{proposals: list<Row>, choose: list<Row>, cantDecide: list<Row>}`
  - `CategoryPlacement::mismatchCount(Season $season): int`
  - Row = `array{registration_id: int, player_id: int, name: string, branch_id: int|null, birth_year: int|null, age: int|null, current_category_id: int, direction: 'up'|'down'|null, target_category_id: int|null, candidate_ids: list<int>, reason: 'no_birthdate'|'no_fit'|null}`

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\Branch;
use App\Models\BranchRegistration;
use App\Models\Category;
use App\Models\Player;
use App\Services\Player\CategoryPlacement;
use App\Services\Player\RegistrationService;
use App\Support\Season;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CategoryPlacementTest extends TestCase
{
    use RefreshDatabase;

    private Branch $foot;

    private Category $minime;   // 13–14

    private Category $cadet;    // 15–16

    private Category $senior;   // 17+

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->foot = Branch::create(['name' => 'Football', 'code' => 'FB']);
        $this->minime = Category::create(['name' => 'Minime', 'branch_id' => $this->foot->id, 'min_age' => 13, 'max_age' => 14]);
        $this->cadet = Category::create(['name' => 'Cadet', 'branch_id' => $this->foot->id, 'min_age' => 15, 'max_age' => 16]);
        $this->senior = Category::create(['name' => 'Senior', 'branch_id' => $this->foot->id, 'min_age' => 17]);
    }

    private function player(?string $birthdate, Category $category): BranchRegistration
    {
        $player = Player::create(['membership_id' => 'CP-'.++$this->n, 'firstname' => 'P'.$this->n, 'lastname' => 'Test', 'join_year' => 2020, 'birthdate' => $birthdate]);

        return app(RegistrationService::class)->register($player, ['branch_id' => $this->foot->id, 'category_id' => $category->id]);
    }

    private function review(int $startYear = 2026): array
    {
        return app(CategoryPlacement::class)->review(Season::forStartYear($startYear));
    }

    #[Test]
    public function age_is_season_start_year_minus_birth_year(): void
    {
        $placement = app(CategoryPlacement::class);
        $this->assertSame(16, $placement->ageIn(Season::forStartYear(2026), \Carbon\CarbonImmutable::parse('2010-12-31')));
        $this->assertNull($placement->ageIn(Season::forStartYear(2026), null));
    }

    #[Test]
    public function a_player_who_fits_is_not_proposed(): void
    {
        $this->player('2010-05-01', $this->cadet); // 16

        $this->assertSame([], $this->review()['proposals']);
    }

    #[Test]
    public function an_aged_out_player_is_proposed_up_and_next_season_shifts_by_one(): void
    {
        $registration = $this->player('2011-05-01', $this->minime); // 15 in 2026

        $row = $this->review()['proposals'][0];
        $this->assertSame($registration->id, $row['registration_id']);
        $this->assertSame('up', $row['direction']);
        $this->assertSame($this->cadet->id, $row['target_category_id']);
        $this->assertSame(15, $row['age']);
        $this->assertSame([], $this->review(2025)['proposals'], 'in 2025-26 he is 14 and still fits');
    }

    #[Test]
    public function a_too_young_player_is_proposed_down(): void
    {
        $this->player('2013-01-01', $this->senior); // 13

        $row = $this->review()['proposals'][0];
        $this->assertSame('down', $row['direction']);
        $this->assertSame($this->minime->id, $row['target_category_id']);
    }

    #[Test]
    public function an_open_top_category_never_moves_anyone_out(): void
    {
        $this->player('1980-01-01', $this->senior);

        $this->assertSame(['proposals' => [], 'choose' => [], 'cantDecide' => []], $this->review());
    }

    #[Test]
    public function a_category_without_rule_is_skipped_both_ways(): void
    {
        $free = Category::create(['name' => 'Free', 'branch_id' => $this->foot->id]);
        $this->player('2016-01-01', $free); // 10, no category fits, but Free has no rule

        $this->assertSame(['proposals' => [], 'choose' => [], 'cantDecide' => []], $this->review());
    }

    #[Test]
    public function two_fitting_categories_make_a_choose_row(): void
    {
        $u15 = Category::create(['name' => 'U15', 'branch_id' => $this->foot->id, 'min_age' => 14, 'max_age' => 15]);
        $this->player('2011-01-01', $this->minime); // 15: Cadet and U15 fit

        $review = $this->review();
        $this->assertSame([], $review['proposals']);
        $this->assertNull($review['choose'][0]['target_category_id']);
        $this->assertEqualsCanonicalizing([$this->cadet->id, $u15->id], $review['choose'][0]['candidate_ids']);
    }

    #[Test]
    public function no_fit_and_no_birthdate_go_to_cant_decide(): void
    {
        $this->player('2016-01-01', $this->minime); // 10: nothing fits
        $this->player(null, $this->minime);

        $reasons = array_column($this->review()['cantDecide'], 'reason');
        $this->assertEqualsCanonicalizing(['no_fit', 'no_birthdate'], $reasons);
    }

    #[Test]
    public function locked_left_and_inactive_targets_are_left_out(): void
    {
        $locked = $this->player('2011-01-01', $this->minime);
        $locked->forceFill(['category_locked' => true])->save();
        $left = $this->player('2011-01-01', $this->minime);
        app(RegistrationService::class)->leave($left->player, [$this->foot->id], '2026-06-01');

        $this->assertSame([], $this->review()['proposals']);

        $this->cadet->update(['is_active' => false]);
        $this->player('2011-01-01', $this->minime);
        $this->assertSame('no_fit', $this->review()['cantDecide'][0]['reason']);
    }

    #[Test]
    public function the_branch_filter_and_the_count(): void
    {
        $this->player('2011-01-01', $this->minime);
        $this->player(null, $this->minime);
        $swim = Branch::create(['name' => 'Swimming', 'code' => 'SW']);

        $this->assertSame(2, app(CategoryPlacement::class)->mismatchCount(Season::forStartYear(2026)));
        $this->assertSame([], app(CategoryPlacement::class)->review(Season::forStartYear(2026), $swim->id)['proposals']);
    }
}
```

Note: `Player::leftStatusId()` must exist for `leave()`; if the fixture DB has no `left` status, seed it the way `RegistrationFixtures` users do (check `tests/Support` or the status seeder; `StatusHistoryRecordTest` relies on it being present after migrations).

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=CategoryPlacementTest`
Expected: FAIL (class not found).

- [ ] **Step 3: Write the service**

```php
<?php

namespace App\Services\Player;

use App\Models\BranchRegistration;
use App\Models\Category;
use App\Models\Player;
use App\Support\Season;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Who no longer fits their category's age band, and where they could go (spec
 * 2026-12-18). Worked out live on every call: nothing is stored. Age is the season
 * start year minus the birth year, so the bands move by themselves every season.
 */
class CategoryPlacement
{
    public function ageIn(Season $season, ?CarbonInterface $birthdate): ?int
    {
        return $birthdate === null ? null : $season->startYear - $birthdate->year;
    }

    public function hasRule(Category $category): bool
    {
        return $category->min_age !== null || $category->max_age !== null;
    }

    public function fits(Category $category, int $age): bool
    {
        return $this->hasRule($category)
            && ($category->min_age === null || $age >= $category->min_age)
            && ($category->max_age === null || $age <= $category->max_age);
    }

    /** @return array{proposals: list<array>, choose: list<array>, cantDecide: list<array>} */
    public function review(Season $season, ?int $branchId = null): array
    {
        $out = ['proposals' => [], 'choose' => [], 'cantDecide' => []];
        $categories = Category::query()->get(['id', 'branch_id', 'name', 'name_ar', 'name_fr', 'name_en', 'min_age', 'max_age', 'is_active'])->keyBy('id');
        $ruled = $categories->filter(fn (Category $c) => $this->hasRule($c));
        if ($ruled->isEmpty()) {
            return $out;
        }

        $registrations = BranchRegistration::query()
            ->active()
            ->where('category_locked', false)
            ->whereIn('category_id', $ruled->keys()->all())
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->whereHas('player')
            ->with(['player' => fn ($q) => $q->select(['id', 'birthdate', ...Player::NAME_COLUMNS])])
            ->get(['id', 'player_id', 'branch_id', 'category_id']);

        foreach ($registrations as $registration) {
            $row = $this->row($registration, $categories, $season);
            if ($row === null) {
                continue;
            }
            $section = match (true) {
                $row['reason'] !== null => 'cantDecide',
                count($row['candidate_ids']) === 1 => 'proposals',
                default => 'choose',
            };
            $out[$section][] = $row;
        }

        foreach ($out as $section => $rows) {
            usort($rows, fn (array $a, array $b) => [$a['branch_id'], $a['current_category_id'], $a['name']] <=> [$b['branch_id'], $b['current_category_id'], $b['name']]);
            $out[$section] = $rows;
        }

        return $out;
    }

    public function mismatchCount(Season $season): int
    {
        $review = $this->review($season);

        return count($review['proposals']) + count($review['choose']) + count($review['cantDecide']);
    }

    /** @param  Collection<int, Category>  $categories */
    private function row(BranchRegistration $registration, Collection $categories, Season $season): ?array
    {
        $current = $categories[$registration->category_id];
        $player = $registration->player;
        $age = $this->ageIn($season, $player->birthdate);
        if ($age !== null && $this->fits($current, $age)) {
            return null;
        }

        $candidates = $age === null ? collect() : $categories->filter(fn (Category $c) => $c->is_active
            && in_array($c->branch_id, [null, $registration->branch_id], false)
            && $this->fits($c, $age));

        return [
            'registration_id' => (int) $registration->id,
            'player_id' => (int) $player->id,
            'name' => $player->fullname,
            'branch_id' => $registration->branch_id === null ? null : (int) $registration->branch_id,
            'birth_year' => $player->birthdate?->year,
            'age' => $age,
            'current_category_id' => (int) $current->id,
            'direction' => match (true) {
                $age === null => null,
                $current->max_age !== null && $age > $current->max_age => 'up',
                default => 'down',
            },
            'target_category_id' => $candidates->count() === 1 ? (int) $candidates->first()->id : null,
            'candidate_ids' => $candidates->keys()->map(fn ($id) => (int) $id)->values()->all(),
            'reason' => match (true) {
                $age === null => 'no_birthdate',
                $candidates->isEmpty() => 'no_fit',
                default => null,
            },
        ];
    }
}
```

- [ ] **Step 4: Run tests**

Run: `php artisan test --filter=CategoryPlacementTest`
Expected: PASS (10 tests).

- [ ] **Step 5: Commit**

```bash
git add app/Services/Player/CategoryPlacement.php tests/Feature/CategoryMoves/CategoryPlacementTest.php
git commit -m "feat(categories): age-band placement rule with proposals, choose and can't-decide rows"
```

---

### Task 5: Review page backend (routes, rights, index, apply, lock)

**Files:**
- Create: `app/Http/Controllers/PlayerCategoryMoveController.php`
- Create: `app/Http/Requests/ApplyCategoryMovesRequest.php`
- Modify: `routes/web.php` (before `Route::resource('players', …)`, next to the duplicates block)
- Modify: `config/permissions.php` (`overrides`, next to `players.status-changes.*`)
- Test: `tests/Feature/CategoryMoves/CategoryMovesPageTest.php`

**Interfaces:**
- Consumes: `CategoryPlacement::review()`, `CategoryHistory::during()`, `RegistrationService::refreshMirror(Player)`, `Season`.
- Produces routes:
  - `GET /players/category-moves` → `players.category-moves.index` (query: `branch_id?`, `season?` = current or next start year)
  - `POST /players/category-moves` → `players.category-moves.apply` (body: `season`, `moves[]: {registration_id, from_category_id, category_id}`)
  - `POST /players/registrations/{registration}/category-lock` → `players.category-lock` (toggles)
- Produces Inertia page `Players/CategoryMoves` with props: `filters {branch_id, season}`, `seasons: [{start_year, label}]`, `seasonStart` (`Y-m-d`), `branches: [{id, localized_name}]`, `categories: [{id, branch_id, localized_name, min_age, max_age}]` (active only), `rows {proposals, choose, cantDecide}` (Row shape from Task 4).

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\Branch;
use App\Models\BranchRegistration;
use App\Models\Category;
use App\Models\Player;
use App\Models\RegistrationCategoryChange;
use App\Models\Role;
use App\Models\User;
use App\Services\Player\RegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CategoryMovesPageTest extends TestCase
{
    use RefreshDatabase;

    private Branch $foot;

    private Category $minime;

    private Category $cadet;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-10 09:00:00'); // season 2026-27, start 2026-09-01
        $this->foot = Branch::create(['name' => 'Football', 'code' => 'FB']);
        $this->minime = Category::create(['name' => 'Minime', 'branch_id' => $this->foot->id, 'min_age' => 13, 'max_age' => 14]);
        $this->cadet = Category::create(['name' => 'Cadet', 'branch_id' => $this->foot->id, 'min_age' => 15, 'max_age' => 16]);
    }

    private function agedOut(): BranchRegistration
    {
        $player = Player::create(['membership_id' => 'CM-'.uniqid(), 'firstname' => 'Ali', 'lastname' => 'Test', 'join_year' => 2020, 'birthdate' => '2011-03-01']);

        return app(RegistrationService::class)->register($player, ['branch_id' => $this->foot->id, 'category_id' => $this->minime->id]);
    }

    private function move(BranchRegistration $r, ?int $to = null, ?int $from = null): array
    {
        return ['registration_id' => $r->id, 'from_category_id' => $from ?? $this->minime->id, 'category_id' => $to ?? $this->cadet->id];
    }

    private function editor(array $actions = ['view', 'edit']): User
    {
        return User::factory()->create([
            'privileges' => ['user'], 'approved' => true, 'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => ['players' => $actions]])->id,
        ]);
    }

    #[Test]
    public function the_page_lists_the_proposals(): void
    {
        $registration = $this->agedOut();
        $this->actingAs($this->editor());

        $this->get(route('players.category-moves.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Players/CategoryMoves')
            ->where('filters.season', 2026)
            ->where('seasonStart', '2026-09-01')
            ->where('rows.proposals.0.registration_id', $registration->id)
            ->where('rows.proposals.0.target_category_id', $this->cadet->id));
    }

    #[Test]
    public function apply_moves_from_season_start_and_writes_a_review_line(): void
    {
        $registration = $this->agedOut();
        $user = $this->editor();
        $this->actingAs($user);
        $moneyBefore = [DB::table('transactions')->count(), DB::table('player_subscriptions')->count()];

        $this->post(route('players.category-moves.apply'), ['season' => 2026, 'moves' => [$this->move($registration)]])
            ->assertRedirect()->assertSessionHas('success');

        $this->assertSame($this->cadet->id, (int) $registration->fresh()->category_id);
        $this->assertSame($this->cadet->id, (int) Player::find($registration->player_id)->category_id, 'main mirror follows');
        $line = RegistrationCategoryChange::sole();
        $this->assertSame(['review', '2026-09-01', $user->id], [$line->origin, $line->changed_on->toDateString(), $line->user_id]);
        $this->assertSame($moneyBefore, [DB::table('transactions')->count(), DB::table('player_subscriptions')->count()]);
    }

    #[Test]
    public function a_row_changed_meanwhile_is_skipped_and_reported(): void
    {
        $registration = $this->agedOut();
        $this->actingAs($this->editor());
        $registration->forceFill(['category_id' => $this->cadet->id])->save(); // someone else moved him

        $this->post(route('players.category-moves.apply'), ['season' => 2026, 'moves' => [$this->move($registration, $this->minime->id, $this->minime->id)]])
            ->assertSessionHas('success', fn ($flash) => $flash['params']['skipped'] === 1 && $flash['params']['moved'] === 0);
        $this->assertSame($this->cadet->id, (int) $registration->fresh()->category_id);
    }

    #[Test]
    public function another_branch_category_or_an_inactive_one_is_refused(): void
    {
        $registration = $this->agedOut();
        $this->actingAs($this->editor());
        $swim = Branch::create(['name' => 'Swimming', 'code' => 'SW']);
        $foreign = Category::create(['name' => 'Swim', 'branch_id' => $swim->id, 'min_age' => 15]);
        $inactive = Category::create(['name' => 'Old', 'branch_id' => $this->foot->id, 'is_active' => false]);

        $this->post(route('players.category-moves.apply'), ['season' => 2026, 'moves' => [$this->move($registration, $foreign->id)]])->assertSessionHasErrors('moves');
        $this->post(route('players.category-moves.apply'), ['season' => 2026, 'moves' => [$this->move($registration, $inactive->id)]])->assertSessionHasErrors('moves');
        $this->assertSame($this->minime->id, (int) $registration->fresh()->category_id);
    }

    #[Test]
    public function only_the_current_or_next_season_is_accepted(): void
    {
        $this->actingAs($this->editor());
        $this->get(route('players.category-moves.index', ['season' => 2020]))->assertSessionHasErrors('season');
        $this->get(route('players.category-moves.index', ['season' => 2027]))->assertOk();
    }

    #[Test]
    public function lock_toggles_and_hides_the_row(): void
    {
        $registration = $this->agedOut();
        $this->actingAs($this->editor());

        $this->post(route('players.category-lock', $registration))->assertRedirect();
        $this->assertTrue($registration->fresh()->category_locked);
        $this->get(route('players.category-moves.index'))->assertInertia(fn (Assert $page) => $page->where('rows.proposals', []));

        $this->post(route('players.category-lock', $registration));
        $this->assertFalse($registration->fresh()->category_locked);
    }

    #[Test]
    public function everything_needs_the_players_edit_right(): void
    {
        $registration = $this->agedOut();
        $this->actingAs($this->editor(['view', 'add', 'delete']));

        $this->get(route('players.category-moves.index'))->assertForbidden();
        $this->post(route('players.category-moves.apply'), ['season' => 2026, 'moves' => [$this->move($registration)]])->assertForbidden();
        $this->post(route('players.category-lock', $registration))->assertForbidden();
    }
}
```

Check the subscription-assignment table name before running (`grep -rn "Schema::create('player_subscriptions\|Schema::create('subscription_player" database/migrations`) and use the real one in the money assertion.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=CategoryMovesPageTest`
Expected: FAIL (route not defined).

- [ ] **Step 3: Routes and rights**

`routes/web.php`, right after the duplicates block (before `// Players` / `Route::resource('players', …)`):

```php
    // Category age moves (before the resource so the static path wins); Players → edit (config/permissions.php).
    Route::get('/players/category-moves', [PlayerCategoryMoveController::class, 'index'])->name('players.category-moves.index');
    Route::post('/players/category-moves', [PlayerCategoryMoveController::class, 'apply'])->name('players.category-moves.apply');
    Route::post('/players/registrations/{registration}/category-lock', [PlayerCategoryMoveController::class, 'lock'])->name('players.category-lock');
```

Add `use App\Http\Controllers\PlayerCategoryMoveController;` with the other imports. Check how `{registration}` binds elsewhere (`players.registrations.destroy` / `JoinDateController::update`): if it relies on a `Route::model('registration', BranchRegistration::class)` or a type-hint, use the same (type-hint `BranchRegistration $registration` in the controller).

`config/permissions.php` `overrides`, after `'players.status-changes.destroy'`:

```php
        // Category age moves change players' categories: Players → edit, whatever the verb.
        'players.category-moves.index' => ['players', 'edit'],
        'players.category-moves.apply' => ['players', 'edit'],
        'players.category-lock' => ['players', 'edit'],
```

If the routes are cached in tests, nothing to do; on the dev server run `php artisan config:cache` after deploy (config is cached there).

- [ ] **Step 4: Form request**

`app/Http/Requests/ApplyCategoryMovesRequest.php`:

```php
<?php

namespace App\Http\Requests;

use App\Support\Season;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApplyCategoryMovesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Players → edit is checked by the permission middleware.
    }

    public function rules(): array
    {
        $current = Season::current()->startYear;

        return [
            'season' => ['required', 'integer', Rule::in([$current, $current + 1])],
            'moves' => ['required', 'array', 'min:1', 'max:2000'],
            'moves.*.registration_id' => ['required', 'integer', 'distinct'],
            'moves.*.from_category_id' => ['required', 'integer'],
            'moves.*.category_id' => ['required', 'integer'],
        ];
    }
}
```

- [ ] **Step 5: Controller**

`app/Http/Controllers/PlayerCategoryMoveController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Http\Requests\ApplyCategoryMovesRequest;
use App\Models\Branch;
use App\Models\BranchRegistration;
use App\Models\Category;
use App\Models\Player;
use App\Models\RegistrationCategoryChange;
use App\Services\Player\CategoryHistory;
use App\Services\Player\CategoryPlacement;
use App\Services\Player\RegistrationService;
use App\Support\Season;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** «تغيير الفئات»: players outside their category's age band, moved only on the owner's Apply. */
class PlayerCategoryMoveController extends Controller
{
    public function index(Request $request, CategoryPlacement $placement): Response
    {
        $current = Season::current()->startYear;
        $filters = $request->validate([
            'season' => ['nullable', 'integer', Rule::in([$current, $current + 1])],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);
        $season = Season::forStartYear((int) ($filters['season'] ?? $current));
        $branchId = isset($filters['branch_id']) ? (int) $filters['branch_id'] : null;

        return Inertia::render('Players/CategoryMoves', [
            'filters' => ['season' => $season->startYear, 'branch_id' => $branchId],
            'seasons' => collect([$current, $current + 1])->map(fn (int $y) => ['start_year' => $y, 'label' => $y.'-'.substr((string) ($y + 1), 2)])->all(),
            'seasonStart' => $season->start()->toDateString(),
            'branches' => Branch::query()->orderBy('id')->get()->map(fn (Branch $b) => ['id' => $b->id, 'localized_name' => $b->localized_name])->all(),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get()
                ->map(fn (Category $c) => $c->only(['id', 'branch_id', 'localized_name', 'min_age', 'max_age']))->all(),
            'rows' => $placement->review($season, $branchId),
        ]);
    }

    public function apply(ApplyCategoryMovesRequest $request, CategoryHistory $history, RegistrationService $registrations): RedirectResponse
    {
        $season = Season::forStartYear((int) $request->validated('season'));
        $on = $season->start()->toDateString();
        $moves = collect($request->validated('moves'));

        $rows = BranchRegistration::query()->active()->whereKey($moves->pluck('registration_id'))->get()->keyBy('id');
        $targets = Category::query()->where('is_active', true)->whereKey($moves->pluck('category_id'))->get()->keyBy('id');

        // A target must be an active category of the registration's branch (or a branch-less one).
        foreach ($moves as $move) {
            $registration = $rows[$move['registration_id']] ?? null;
            $target = $targets[$move['category_id']] ?? null;
            if ($registration !== null && ($target === null || ! in_array($target->branch_id, [null, $registration->branch_id], false))) {
                throw ValidationException::withMessages(['moves' => __('validation.in', ['attribute' => 'category'])]);
            }
        }

        $moved = 0;
        $skipped = 0;
        DB::transaction(fn () => $history->during(RegistrationCategoryChange::ORIGIN_REVIEW, $on, function () use ($moves, $rows, $registrations, &$moved, &$skipped) {
            $players = [];
            foreach ($moves as $move) {
                $registration = $rows[$move['registration_id']] ?? null;
                // Left, deleted, or moved by someone else since the page loaded.
                if ($registration === null || (int) $registration->category_id !== (int) $move['from_category_id']) {
                    $skipped++;

                    continue;
                }
                if ((int) $move['category_id'] === (int) $registration->category_id) {
                    continue;
                }
                $registration->category_id = (int) $move['category_id'];
                $registration->save();
                $players[$registration->player_id] = true;
                $moved++;
            }
            Player::query()->whereKey(array_keys($players))->get()->each(fn (Player $p) => $registrations->refreshMirror($p));
        }));

        return back()->with('success', ['key' => 'flash.category_moves_applied', 'params' => ['moved' => $moved, 'skipped' => $skipped]]);
    }

    public function lock(BranchRegistration $registration): RedirectResponse
    {
        $registration->forceFill(['category_locked' => ! $registration->category_locked])->save();

        return back()->with('success', $registration->category_locked ? 'flash.category_locked' : 'flash.category_unlocked');
    }
}
```

`RegistrationService::refreshMirror()` must be public (it is, line 469). If `Branch` has no `localized_name` accessor, use `$b->only(['id', 'name', 'localized_name'])` as `CategoryController::show` does (`$branch->only([... 'localized_name' ...])` — it exists).

- [ ] **Step 6: Flash keys** (`en`/`fr`/`ar`)

```json
    "flash.category_locked": "Category locked: this player is no longer proposed for moves.",
    "flash.category_moves_applied": "{moved} players moved. {skipped} skipped: changed meanwhile.",
    "flash.category_unlocked": "Category unlocked.",
```

```json
    "flash.category_locked": "Catégorie verrouillée : ce joueur n'est plus proposé.",
    "flash.category_moves_applied": "{moved} joueurs déplacés. {skipped} ignorés : modifiés entre-temps.",
    "flash.category_unlocked": "Catégorie déverrouillée.",
```

```json
    "flash.category_locked": "تم تثبيت الفئة: لن يُقترح نقل هذا اللاعب.",
    "flash.category_moves_applied": "نُقل {moved} لاعب. تُرك {skipped}: تغيّرت فئتهم في الأثناء.",
    "flash.category_unlocked": "أُلغي تثبيت الفئة.",
```

- [ ] **Step 7: Run tests**

Run: `php artisan test --filter="CategoryMovesPageTest|PermissionMap"`
Expected: PASS. (`CategoryMovesPageTest` renders the page component name only; the Vue file is created in Task 6 — if the Inertia testing config checks that the page file exists (`inertia.testing.ensure_pages_exist`), create an empty placeholder `resources/js/Pages/Players/CategoryMoves.vue` with `<template><div /></template>` now and fill it in Task 6.)

- [ ] **Step 8: Commit**

```bash
git add app/Http/Controllers/PlayerCategoryMoveController.php app/Http/Requests/ApplyCategoryMovesRequest.php routes/web.php config/permissions.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/CategoryMoves/CategoryMovesPageTest.php resources/js/Pages/Players/CategoryMoves.vue
git commit -m "feat(categories): category moves page backend — review, apply at season start, lock"
```

---

### Task 6: Review page UI

**Files:**
- Modify (fill): `resources/js/Pages/Players/CategoryMoves.vue`
- Modify: `resources/js/i18n/{ar,fr,en}.json`

**Interfaces:**
- Consumes: props from Task 5; routes `players.category-moves.index`, `players.category-moves.apply`, `players.category-lock`, `players.show`.

- [ ] **Step 1: Write the page**

```vue
<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';
import { bandLabel } from '@/lib/categoryBand';
import { Head, Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { computed, reactive, ref, watch } from 'vue';

const { t, locale } = useI18n();
const isPhone = useIsPhone();

const props = defineProps({
    filters: Object,
    seasons: Array,
    seasonStart: String,
    branches: Array,
    categories: Array,
    rows: Object,
});

const selectClass = 'rounded-lg border-slate-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100';

// Per registration: the chosen target and the tick. Proposals start ticked; choose rows start empty.
const picks = reactive({});
function resetPicks() {
    Object.keys(picks).forEach((k) => delete picks[k]);
    for (const row of props.rows.proposals) picks[row.registration_id] = { to: row.target_category_id, on: true };
    for (const row of props.rows.choose) picks[row.registration_id] = { to: null, on: false };
}
resetPicks();
watch(() => props.rows, resetPicks);

const byId = computed(() => Object.fromEntries(props.categories.map((c) => [c.id, c])));
const branchName = (id) => props.branches.find((b) => b.id === id)?.localized_name ?? '';
const categoryName = (id) => byId.value[id]?.localized_name ?? '—';
const optionsFor = (row) => props.categories.filter((c) => c.branch_id === null || c.branch_id === row.branch_id);
const optionLabel = (c) => `${c.localized_name} (${bandLabel(c.min_age, c.max_age)})`;

const movable = computed(() => [...props.rows.proposals, ...props.rows.choose]);
const ticked = computed(() => movable.value.filter((r) => picks[r.registration_id]?.on && picks[r.registration_id]?.to));
const allTicked = computed(() => movable.value.length > 0 && ticked.value.length === movable.value.length);
function tickAll(on) {
    for (const row of movable.value) if (picks[row.registration_id].to) picks[row.registration_id].on = on;
}
function choose(row, value) {
    picks[row.registration_id].to = value ? Number(value) : null;
    picks[row.registration_id].on = !!value;
}

function filter(changes) {
    router.get(route('players.category-moves.index'), { ...props.filters, ...changes }, { preserveState: false, preserveScroll: true });
}

const confirming = ref(false);
const busy = ref(false);
const startLabel = computed(() => new Date(props.seasonStart).toLocaleDateString(locale.value === 'ar' ? 'ar-DZ' : locale.value, { day: '2-digit', month: '2-digit', year: 'numeric' }));
function apply() {
    busy.value = true;
    router.post(route('players.category-moves.apply'), {
        season: props.filters.season,
        moves: ticked.value.map((r) => ({ registration_id: r.registration_id, from_category_id: r.current_category_id, category_id: picks[r.registration_id].to })),
    }, {
        preserveScroll: true,
        onFinish: () => { busy.value = false; confirming.value = false; },
    });
}

function lock(row) {
    router.post(route('players.category-lock', row.registration_id), {}, { preserveScroll: true });
}

const arrow = (row) => (row.direction === 'up' ? '↑' : row.direction === 'down' ? '↓' : '');
const reasonText = (row) => (row.reason === 'no_birthdate' ? t('category_moves.no_birthdate') : t('category_moves.no_fit', { age: row.age }));
const sections = computed(() => [
    { key: 'proposals', title: t('category_moves.proposals'), rows: props.rows.proposals },
    { key: 'choose', title: t('category_moves.choose'), rows: props.rows.choose },
]);
</script>

<template>
    <Head :title="t('category_moves.title')" />

    <AuthenticatedLayout>
        <template #header>
            <h1 class="text-lg font-bold text-slate-900 dark:text-slate-100 sm:text-xl">{{ t('category_moves.title') }}</h1>
        </template>

        <div class="space-y-6 p-4 sm:p-6">
            <div class="flex flex-wrap items-end gap-3" data-help="category-moves-filters">
                <label class="text-sm text-slate-700 dark:text-slate-200">
                    {{ t('category_moves.season') }}
                    <select :class="selectClass" class="ms-2" :value="filters.season" @change="filter({ season: Number($event.target.value) })">
                        <option v-for="s in seasons" :key="s.start_year" :value="s.start_year">{{ s.label }}</option>
                    </select>
                </label>
                <label v-if="branches.length > 1" class="text-sm text-slate-700 dark:text-slate-200">
                    {{ t('branch') }}
                    <select :class="selectClass" class="ms-2" :value="filters.branch_id ?? ''" @change="filter({ branch_id: $event.target.value || null })">
                        <option value="">{{ t('all') }}</option>
                        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.localized_name }}</option>
                    </select>
                </label>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('category_moves.move_date', { date: startLabel }) }}</p>
            </div>

            <p v-if="!movable.length && !rows.cantDecide.length" class="rounded-2xl bg-white p-8 text-center text-sm text-slate-500 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:text-slate-400 dark:ring-slate-800">
                {{ t('category_moves.empty') }}
            </p>

            <template v-for="section in sections" :key="section.key">
                <section v-if="section.rows.length" class="space-y-2" :data-help="`category-moves-${section.key}`">
                    <h2 class="text-sm font-semibold text-slate-700 dark:text-slate-200">{{ section.title }} ({{ section.rows.length }})</h2>

                    <PhoneCardList v-if="isPhone" :items="section.rows" item-key="registration_id">
                        <template #leading="{ item }">
                            <input type="checkbox" class="rounded" :checked="picks[item.registration_id].on" :disabled="!picks[item.registration_id].to" :aria-label="t('category_moves.tick')" @change="picks[item.registration_id].on = $event.target.checked" />
                        </template>
                        <template #title="{ item }"><Link :href="route('players.show', item.player_id)">{{ item.name }}</Link></template>
                        <template #meta="{ item }">
                            <span>{{ item.birth_year }} · {{ t('category_moves.age', { age: item.age }) }}</span>
                            <span>{{ categoryName(item.current_category_id) }} {{ arrow(item) }}</span>
                            <span v-if="branches.length > 1">{{ branchName(item.branch_id) }}</span>
                        </template>
                        <template #below="{ item }">
                            <select :class="selectClass" class="w-full" :value="picks[item.registration_id].to ?? ''" @change="choose(item, $event.target.value)">
                                <option value="">{{ t('category_moves.pick') }}</option>
                                <option v-for="c in optionsFor(item)" :key="c.id" :value="c.id">{{ optionLabel(c) }}</option>
                            </select>
                        </template>
                        <template #actions="{ item }">
                            <IconButton icon="lock" :label="t('category_moves.lock')" plain size="sm" icon-only @click="lock(item)" />
                        </template>
                    </PhoneCardList>

                    <div v-else class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                        <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                            <thead class="bg-slate-50 text-xs font-semibold uppercase text-slate-500 dark:bg-slate-950 dark:text-slate-400">
                                <tr>
                                    <th class="w-10 px-3 py-3"></th>
                                    <th class="px-3 py-3 text-start">{{ t('name') }}</th>
                                    <th v-if="branches.length > 1" class="px-3 py-3 text-start">{{ t('branch') }}</th>
                                    <th class="px-3 py-3 text-start">{{ t('category_moves.birth_year') }}</th>
                                    <th class="px-3 py-3 text-start">{{ t('category_moves.current') }}</th>
                                    <th class="px-3 py-3 text-start">{{ t('category_moves.target') }}</th>
                                    <th class="px-3 py-3 text-end">{{ t('actions') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                <tr v-for="row in section.rows" :key="row.registration_id">
                                    <td class="px-3 py-2"><input type="checkbox" class="rounded" :checked="picks[row.registration_id].on" :disabled="!picks[row.registration_id].to" :aria-label="t('category_moves.tick')" @change="picks[row.registration_id].on = $event.target.checked" /></td>
                                    <td class="px-3 py-2"><Link :href="route('players.show', row.player_id)" class="font-medium text-slate-900 hover:underline dark:text-slate-100">{{ row.name }}</Link></td>
                                    <td v-if="branches.length > 1" class="px-3 py-2 text-slate-600 dark:text-slate-300">{{ branchName(row.branch_id) }}</td>
                                    <td class="px-3 py-2 tabular-nums text-slate-600 dark:text-slate-300">{{ row.birth_year }} · {{ t('category_moves.age', { age: row.age }) }}</td>
                                    <td class="px-3 py-2 text-slate-600 dark:text-slate-300">{{ categoryName(row.current_category_id) }} <span class="font-bold" :title="t(`category_moves.${row.direction}`)">{{ arrow(row) }}</span></td>
                                    <td class="px-3 py-2">
                                        <select :class="selectClass" :value="picks[row.registration_id].to ?? ''" @change="choose(row, $event.target.value)">
                                            <option value="">{{ t('category_moves.pick') }}</option>
                                            <option v-for="c in optionsFor(row)" :key="c.id" :value="c.id">{{ optionLabel(c) }}</option>
                                        </select>
                                    </td>
                                    <td class="px-3 py-2 text-end"><IconButton icon="lock" :label="t('category_moves.lock')" plain size="sm" @click="lock(row)" /></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </template>

            <div v-if="movable.length" class="sticky bottom-0 flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-white p-3 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <label class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                    <input type="checkbox" class="rounded" :checked="allTicked" @change="tickAll($event.target.checked)" />
                    {{ t('category_moves.ticked', { n: ticked.length }) }}
                </label>
                <PrimaryButton data-help="category-moves-apply" :disabled="!ticked.length || busy" @click="confirming = true">{{ t('category_moves.apply') }}</PrimaryButton>
            </div>

            <section v-if="rows.cantDecide.length" class="space-y-2" data-help="category-moves-cant-decide">
                <h2 class="text-sm font-semibold text-slate-700 dark:text-slate-200">{{ t('category_moves.cant_decide') }} ({{ rows.cantDecide.length }})</h2>
                <ul class="divide-y divide-slate-100 rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:divide-slate-800 dark:bg-slate-900 dark:ring-slate-800">
                    <li v-for="row in rows.cantDecide" :key="row.registration_id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm">
                        <span>
                            <Link :href="route('players.show', row.player_id)" class="font-medium text-slate-900 hover:underline dark:text-slate-100">{{ row.name }}</Link>
                            <span class="ms-2 text-slate-500 dark:text-slate-400">{{ categoryName(row.current_category_id) }} · {{ reasonText(row) }}</span>
                        </span>
                        <IconButton icon="lock" :label="t('category_moves.lock')" plain size="sm" icon-only @click="lock(row)" />
                    </li>
                </ul>
            </section>
        </div>

        <ConfirmModal
            :show="confirming"
            :title="t('category_moves.apply')"
            :message="t('category_moves.confirm', { n: ticked.length, date: startLabel })"
            :busy="busy"
            @confirm="apply"
            @cancel="confirming = false"
        />
    </AuthenticatedLayout>
</template>
```

Before writing: check `IconButton` has a `lock` icon (`grep -n "lock" resources/js/Components/Icon*.vue`); if not, use the closest existing one (e.g. `pin`) or add a `lock` path to the icon set. Check `t('branch')`, `t('all')`, `t('name')`, `t('actions')` keys exist (`grep -n '"branch"\|"all"' resources/js/i18n/en.json`); reuse existing ones. If `categories[].localized_name` is missing from `only()` because it is an appended attribute, use `['id','branch_id','min_age','max_age'] + ['localized_name' => $c->localized_name]` in the controller. Check how other pages format dates (`formatDate` helper in `RegistrationsSection.vue`) and reuse it instead of `toLocaleDateString` if it exists.

- [ ] **Step 2: i18n keys** (`en`)

```json
    "category_moves.age": "{age} y",
    "category_moves.apply": "Apply moves",
    "category_moves.birth_year": "Born",
    "category_moves.cant_decide": "Can't decide",
    "category_moves.choose": "Choose a category",
    "category_moves.confirm": "Move {n} players to their new category from {date}?",
    "category_moves.current": "Current category",
    "category_moves.down": "Too young for this category",
    "category_moves.empty": "Every player fits their category's age band.",
    "category_moves.lock": "Keep in this category",
    "category_moves.move_date": "Moves count from {date} (season start).",
    "category_moves.no_birthdate": "No birthdate",
    "category_moves.no_fit": "No category fits age {age}",
    "category_moves.pick": "Pick…",
    "category_moves.proposals": "Proposed moves",
    "category_moves.season": "Season",
    "category_moves.target": "New category",
    "category_moves.tick": "Move this player",
    "category_moves.ticked": "{n} ticked",
    "category_moves.title": "Category moves",
    "category_moves.up": "Too old for this category",
```

`fr`:

```json
    "category_moves.age": "{age} ans",
    "category_moves.apply": "Appliquer",
    "category_moves.birth_year": "Né en",
    "category_moves.cant_decide": "Impossible de décider",
    "category_moves.choose": "Choisir une catégorie",
    "category_moves.confirm": "Déplacer {n} joueurs vers leur nouvelle catégorie à partir du {date} ?",
    "category_moves.current": "Catégorie actuelle",
    "category_moves.down": "Trop jeune pour cette catégorie",
    "category_moves.empty": "Tous les joueurs sont dans la tranche d'âge de leur catégorie.",
    "category_moves.lock": "Garder dans cette catégorie",
    "category_moves.move_date": "Les changements comptent à partir du {date} (début de saison).",
    "category_moves.no_birthdate": "Pas de date de naissance",
    "category_moves.no_fit": "Aucune catégorie pour {age} ans",
    "category_moves.pick": "Choisir…",
    "category_moves.proposals": "Changements proposés",
    "category_moves.season": "Saison",
    "category_moves.target": "Nouvelle catégorie",
    "category_moves.tick": "Déplacer ce joueur",
    "category_moves.ticked": "{n} cochés",
    "category_moves.title": "Changements de catégorie",
    "category_moves.up": "Trop âgé pour cette catégorie",
```

`ar`:

```json
    "category_moves.age": "{age} سنة",
    "category_moves.apply": "تطبيق النقل",
    "category_moves.birth_year": "سنة الميلاد",
    "category_moves.cant_decide": "يتعذّر الاقتراح",
    "category_moves.choose": "اختر الفئة",
    "category_moves.confirm": "نقل {n} لاعب إلى فئتهم الجديدة ابتداءً من {date}؟",
    "category_moves.current": "الفئة الحالية",
    "category_moves.down": "أصغر من سن هذه الفئة",
    "category_moves.empty": "كل اللاعبين في الفئة المناسبة لسنّهم.",
    "category_moves.lock": "إبقاؤه في هذه الفئة",
    "category_moves.move_date": "يُحتسب النقل من {date} (بداية الموسم).",
    "category_moves.no_birthdate": "بدون تاريخ ميلاد",
    "category_moves.no_fit": "لا توجد فئة لسن {age}",
    "category_moves.pick": "اختر…",
    "category_moves.proposals": "النقل المقترح",
    "category_moves.season": "الموسم",
    "category_moves.target": "الفئة الجديدة",
    "category_moves.tick": "نقل هذا اللاعب",
    "category_moves.ticked": "{n} محدّد",
    "category_moves.title": "تغيير الفئات",
    "category_moves.up": "أكبر من سن هذه الفئة",
```

- [ ] **Step 3: Check and build**

Run: `npm run i18n:check && npm run build`
Expected: no missing keys, build succeeds.

- [ ] **Step 4: Browser check**

Run the dev server (`php artisan serve --port=2026 --no-reload`), set bands on two dev categories (Football Minime 12–13, Cadet 14–15), open `/players/category-moves`: proposals listed, ticks work, a "choose" row needs a pick before its tick enables, Apply asks to confirm, flash shows counts, phone width (375 px) shows cards. Then remove the dev bands again (dev DB is shared test data).

- [ ] **Step 5: Commit**

```bash
git add resources/js/Pages/Players/CategoryMoves.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json
git commit -m "feat(categories): category moves review page"
```

---

### Task 7: Reminder — menu badge, quick search, Players banner

**Files:**
- Modify: `app/Http/Middleware/HandleInertiaRequests.php`
- Modify: `resources/js/lib/navigation.js` (`visibleSections` honours `item.action`)
- Modify: `tests/js/navigation.test.mjs`
- Modify: `resources/js/Composables/useNavigation.js`
- Modify: `resources/js/Pages/Players/Index.vue`
- Test: `tests/Feature/CategoryMoves/CategoryMovesReminderTest.php`

**Interfaces:**
- Consumes: `CategoryPlacement::mismatchCount(Season)`.
- Produces: shared prop `categoryMovesCount` (int; 0 for users without Players → edit); nav item field `action` (default `'view'`).

- [ ] **Step 1: Write the failing PHP test**

```php
<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Player;
use App\Models\Role;
use App\Models\User;
use App\Services\Player\RegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CategoryMovesReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-10 09:00:00');
        $foot = Branch::create(['name' => 'Football', 'code' => 'FB']);
        $minime = Category::create(['name' => 'Minime', 'branch_id' => $foot->id, 'min_age' => 13, 'max_age' => 14]);
        $player = Player::create(['membership_id' => 'RM-1', 'firstname' => 'Ali', 'lastname' => 'Test', 'join_year' => 2020, 'birthdate' => '2011-03-01']);
        app(RegistrationService::class)->register($player, ['branch_id' => $foot->id, 'category_id' => $minime->id]);
    }

    private function user(array $actions): User
    {
        return User::factory()->create([
            'privileges' => ['user'], 'approved' => true, 'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => ['players' => $actions]])->id,
        ]);
    }

    #[Test]
    public function an_editor_gets_the_count(): void
    {
        $this->actingAs($this->user(['view', 'edit']));
        $this->get(route('players.index'))->assertInertia(fn (Assert $page) => $page->where('categoryMovesCount', 1));
    }

    #[Test]
    public function a_viewer_gets_zero(): void
    {
        $this->actingAs($this->user(['view']));
        $this->get(route('players.index'))->assertInertia(fn (Assert $page) => $page->where('categoryMovesCount', 0));
    }
}
```

Run: `php artisan test --filter=CategoryMovesReminderTest` → FAIL (prop missing).

- [ ] **Step 2: Shared prop**

In `HandleInertiaRequests::share()`, after `pendingApprovals`:

```php
            // Players outside their category's age band (spec 2026-12-18): menu badge + Players banner.
            'categoryMovesCount' => $user?->hasPermission('players', 'edit')
                ? fn () => app(CategoryPlacement::class)->mismatchCount(Season::current())
                : 0,
```

Import `App\Services\Player\CategoryPlacement` and `App\Support\Season`. `mismatchCount` returns early with one query when no category has a rule, so clubs without bands pay almost nothing.

Run the test → PASS.

- [ ] **Step 3: Failing JS test for `action`**

Append to `tests/js/navigation.test.mjs`:

```js
test('visibleSections: an item with an action needs that action', () => {
    const items = [
        { key: 's', label: 'S', items: [
            { label: 'Players', module: 'players' },
            { label: 'Moves', module: 'players', action: 'edit' },
        ] },
    ];
    const viewer = (module, action) => module === 'players' && action === 'view';
    const out = visibleSections(items, { can: viewer, isSuperadmin: false, isDesktop: false });
    assert.deepEqual(out[0].items.map((i) => i.label), ['Players']);
    const editor = (module) => module === 'players';
    assert.equal(visibleSections(items, { can: editor, isSuperadmin: false, isDesktop: false })[0].items.length, 2);
});
```

Run: `node --test tests/js/navigation.test.mjs` → FAIL (Moves shown to viewer).

- [ ] **Step 4: `navigation.js`**

Change `viewable` in `visibleSections`:

```js
    // `action` (default view): an item whose page needs more than viewing, e.g. Category moves → edit.
    const viewable = (i) => (i.modules ?? [i.module]).some((m) => can(m, i.action ?? 'view'));
```

Update the comment block above to mention `action`. Run the node test → PASS.

- [ ] **Step 5: Menu entry**

In `useNavigation.js` `sections`:

```js
        const categoryMoves = page.props.categoryMovesCount ?? 0;
```

and in the `members` items, right after Players:

```js
                { label: t('players'), href: '/players', icon: 'players', prefix: '/players', match: /^\/players(?!\/category-moves)/, module: 'players' },
                { label: t('category_moves.title'), href: '/players/category-moves', icon: 'players', prefix: '/players/category-moves', module: 'players', action: 'edit', badge: categoryMoves || null },
```

(Replace the existing Players line with the version carrying `match`. Pick a more fitting existing icon name if one exists, e.g. `arrows`/`swap`; check the icon set.)

- [ ] **Step 6: Players banner**

In `resources/js/Pages/Players/Index.vue`, inside the main content just above the filters/list (first element after the `#header` template), add:

```html
            <Link
                v-if="$page.props.categoryMovesCount > 0"
                :href="route('players.category-moves.index')"
                data-help="category-moves-banner"
                class="mb-4 flex items-center justify-between gap-3 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-800 ring-1 ring-amber-200 hover:bg-amber-100 dark:bg-amber-950/40 dark:text-amber-200 dark:ring-amber-900 dark:hover:bg-amber-950/60"
            >
                <span>{{ t('category_moves.banner', { n: $page.props.categoryMovesCount }) }}</span>
                <span class="font-semibold">{{ t('category_moves.review') }}</span>
            </Link>
```

Ensure `Link` is imported from `@inertiajs/vue3` in that file. Keys:

```json
en: "category_moves.banner": "{n} players are outside their category's age band.", "category_moves.review": "Review",
fr: "category_moves.banner": "{n} joueurs sont hors de la tranche d'âge de leur catégorie.", "category_moves.review": "Vérifier",
ar: "category_moves.banner": "{n} لاعب خارج السن المحدّد لفئته.", "category_moves.review": "مراجعة",
```

- [ ] **Step 7: Run checks**

Run: `php artisan test --filter=CategoryMovesReminderTest && npm run test:js && npm run i18n:check && npm run build`
Expected: all pass.

- [ ] **Step 8: Commit**

```bash
git add app/Http/Middleware/HandleInertiaRequests.php resources/js/lib/navigation.js tests/js/navigation.test.mjs resources/js/Composables/useNavigation.js resources/js/Pages/Players/Index.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/CategoryMoves/CategoryMovesReminderTest.php
git commit -m "feat(categories): category moves menu badge, quick search entry and Players banner"
```

---

### Task 8: Player page — category history and lock

**Files:**
- Modify: `app/Http/Controllers/PlayerController.php` (~line 287, `show`)
- Modify: `resources/js/Pages/Players/Partials/RegistrationsSection.vue`
- Modify: `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/CategoryMoves/PlayerPageCategoryHistoryTest.php`

**Interfaces:**
- Consumes: `CategoryHistory::attachTo()` (Task 2), route `players.category-lock` (Task 5), `registration.category_locked`.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\Category;
use App\Models\User;
use App\Services\Player\CategoryHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RegistrationFixtures;
use Tests\TestCase;

class PlayerPageCategoryHistoryTest extends TestCase
{
    use RefreshDatabase;
    use RegistrationFixtures;

    #[Test]
    public function each_registration_carries_its_category_lines_and_lock(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->twoSportClub();
        $junior = Category::create(['name' => 'Junior', 'branch_id' => $this->foot->id]);
        $player = $this->bothActive();
        $registration = $player->registrations()->where('branch_id', $this->foot->id)->firstOrFail();
        app(CategoryHistory::class)->record($registration, $junior->id, $this->senior->id, '2026-09-01');

        $this->get(route('players.show', $player))->assertInertia(fn (Assert $page) => $page
            ->where('player.registrations', fn ($regs) => collect($regs)->firstWhere('id', $registration->id)['category_history'][0]['changed_on'] === '2026-09-01'
                && collect($regs)->firstWhere('id', $registration->id)['category_locked'] === false));
    }
}
```

Run: `php artisan test --filter=PlayerPageCategoryHistoryTest` → FAIL (`category_history` missing).

- [ ] **Step 2: Controller**

In `PlayerController::show`, right after `app(StatusHistory::class)->attachTo($player->registrations);`:

```php
        // Each branch's past categories, as `category_history` on its registration.
        app(CategoryHistory::class)->attachTo($player->registrations);
```

Import `App\Services\Player\CategoryHistory`. Run the test → PASS.

- [ ] **Step 3: UI**

In `RegistrationsSection.vue`:

1. In the category `<div>` of the `<dl>` (the line with `t('category')`), after the group name add:

```html
<span v-if="registration.category_locked" class="ms-1 rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ t('category_history.locked') }}</span>
<button v-if="canEditHistory()" type="button" class="ms-1 text-xs text-primary-600 hover:underline dark:text-primary-300" @click="toggleLock(registration)">{{ registration.category_locked ? t('category_history.unlock') : t('category_moves.lock') }}</button>
```

2. Script: add

```js
function toggleLock(registration) {
    router.post(route('players.category-lock', registration.id), {}, { preserveScroll: true });
}
```

(import `router` from `@inertiajs/vue3` if not already imported; `canEditHistory()` already gates on Players → edit — check its definition and reuse.)

3. After the status-history `<section>`, add:

```html
            <section v-if="registration.category_history?.length" class="mt-3 border-t border-slate-100 pt-3 dark:border-slate-800" :data-help="index === 0 ? 'player-category-history' : undefined">
                <h4 class="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('category_history.title') }}</h4>
                <ul class="mt-1 space-y-1 text-sm text-slate-600 dark:text-slate-300">
                    <li v-for="line in registration.category_history" :key="line.id">
                        <span class="tabular-nums">{{ formatDate(line.changed_on) }}</span>:
                        {{ line.from_category?.localized_name ?? '—' }} → <span class="font-medium text-slate-800 dark:text-slate-100">{{ line.to_category?.localized_name ?? '—' }}</span>
                        <span class="ms-1 rounded bg-slate-100 px-1.5 py-0.5 text-xs dark:bg-slate-800">{{ t(`category_history.origin_${line.origin}`) }}</span>
                        <span v-if="line.user" class="ms-1 text-xs text-slate-400"><template v-for="(part, i) in byParts()" :key="i"><bdi v-if="i > 0">{{ line.user }}</bdi>{{ part }}</template></span>
                    </li>
                </ul>
            </section>
```

(`byParts()` is the existing helper in this file for "by {name}"; check its exact use in the status lines and copy it.)

4. Keys:

```json
en: "category_history.locked": "Locked", "category_history.origin_manual": "by hand", "category_history.origin_review": "season review", "category_history.title": "Category history", "category_history.unlock": "Unlock",
fr: "category_history.locked": "Verrouillée", "category_history.origin_manual": "à la main", "category_history.origin_review": "revue de saison", "category_history.title": "Historique des catégories", "category_history.unlock": "Déverrouiller",
ar: "category_history.locked": "مثبّتة", "category_history.origin_manual": "يدوي", "category_history.origin_review": "مراجعة الموسم", "category_history.title": "سجل الفئات", "category_history.unlock": "إلغاء التثبيت",
```

- [ ] **Step 4: Checks**

Run: `php artisan test --filter="PlayerPageCategoryHistoryTest|StatusHistory" && npm run i18n:check && npm run build`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/PlayerController.php resources/js/Pages/Players/Partials/RegistrationsSection.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/CategoryMoves/PlayerPageCategoryHistoryTest.php
git commit -m "feat(players): category history and lock on the player page"
```

---

### Task 9: Help Center article (ar + fr + en)

**Files:**
- Create: `resources/help/ar/players/category-moves.md`, `resources/help/fr/players/category-moves.md`, `resources/help/en/players/category-moves.md`
- Modify: `resources/help/topics.php` (players articles list, after `status-history`)
- Modify: `resources/help/shots.js` (shots `category-band-form`, `category-moves-page`)
- Create: `public/help-shots/{ar,fr,en}/category-*.{png,json}` (generated)

- [ ] **Step 1: Read the rules**

Read `resources/help/README.md` (rules: "How do I…" title, ≤ 15 words a sentence, 3–7 steps, button names exactly as in `ar.json` in «…», one example: أحمد بن علي) and `resources/help/en/players/status-history.md` as the model.

- [ ] **Step 2: Write the English article**

```markdown
---
title: How do I move players to their next category
summary: Give each category an age band, then confirm the proposed moves at the start of the season.
pages: [players.category-moves.index, categories.show]
keywords: [category, age, move up, next category, season, birth year, age band]
related: [players/branch-registrations, players/status-history]
---

Each category can have an age band. When a player gets too old, the app proposes the next category. Nothing moves until you click “Apply moves”.

:::example
**أحمد بن علي** was born in 2011. He plays in **الأصاغر** (13–14). In season 2026-27 he is 15, so the app proposes **الأشبال** (15–16).
:::

:::step Give each category its age band
In Settings, open the branch, then the “Categories” tab. Type “Min age” and “Max age”. Leave “Max age” empty for Senior.
::figure category-band-form ring=cat-min-age
:::

:::step Open “Category moves”
In the menu, click “Category moves”. The number next to it shows how many players are waiting.
::figure category-moves-page ring=category-moves-filters
:::

:::step Check the proposed moves
Each ticked row shows the current and the new category. Untick a player to leave them, or pick another category.
::figure category-moves-page ring=category-moves-proposals
:::

:::step Keep a player where they are
To keep a player in their category on purpose, click the lock. They are no longer proposed.
:::

:::step Click “Apply moves”
Confirm. The moves count from the season start. The player page keeps each move in “Category history”.
::figure category-moves-page ring=category-moves-apply
:::

:::tip
“Can't decide” lists players with no birthdate, or with no category for their age. Fill the birthdate, then come back.
:::
```

- [ ] **Step 3: Arabic and French twins**

Translate the same structure. Arabic button names must match `ar.json` exactly: «تغيير الفئات», «تطبيق النقل», «أدنى سن», «أقصى سن», «سجل الفئات», «يتعذّر الاقتراح», «إبقاؤه في هذه الفئة». French: «Changements de catégorie», «Appliquer», «Âge min», «Âge max», «Historique des catégories», «Impossible de décider», «Garder dans cette catégorie». Keep `pages`, `related` and figure lines identical.

- [ ] **Step 4: Register and shoot**

Add `'category-moves'` after `'status-history'` in the players `articles` list in `topics.php`. In `shots.js` add two shots modelled on `player-status-history` (line ~289): `category-band-form` (page: the football branch's categories tab, targets `['cat-min-age']`) and `category-moves-page` (page `/players/category-moves`, targets `['category-moves-filters', 'category-moves-proposals', 'category-moves-apply']`; its `before` sets bands on the demo categories so proposals exist — follow how other shots prepare demo data). Then:

```bash
npm run build
npm run help:shots -- category-band-form category-moves-page
npm run help:shots -- --locale=fr category-band-form category-moves-page
npm run help:shots -- --locale=en category-band-form category-moves-page
```

Run the Help tests: `php artisan test --filter=Help`
Expected: PASS (article front matter, figures and topics consistent).

- [ ] **Step 5: Commit**

```bash
git add resources/help/ar/players/category-moves.md resources/help/fr/players/category-moves.md resources/help/en/players/category-moves.md resources/help/topics.php resources/help/shots.js public/help-shots/ar public/help-shots/fr public/help-shots/en
git commit -m "docs(help): how to move players to their next category (ar, fr, en)"
```

(Stage only the new `category-*` shot files: `git add public/help-shots/*/category-*`.)

---

### Task 10: Full verification

- [ ] **Step 1: Full PHP suite**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`
Expected: all green (no parallel runs).

- [ ] **Step 2: JS + i18n + build**

Run: `npm run test:js && npm run i18n:check && npm run build`
Expected: all pass.

- [ ] **Step 3: Pint**

Run: `vendor/bin/pint --dirty`
Commit any formatting: `git commit -am "style: pint"` (only if pint changed files of this branch).

- [ ] **Step 4: Browser QA (owner gate)**

Dev server on 127.0.0.1:2026: set bands on the dev categories, check the badge, the Players banner, the review page (desktop + 375 px phone + dark mode), Apply, the player page history line, the lock both ways, the Help article. Report to the owner and stop for merge approval. Merge, push and desktop build are separate owner decisions; at deploy: `php artisan migrate` and `php artisan config:cache`.
