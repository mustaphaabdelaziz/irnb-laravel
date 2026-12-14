# Coach fees P1 — Coaches list + team coaches merge — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Coaches list (outside person, club player, board member or app user; paid or volunteer) that replaces user accounts as the coaches of teams.

**Architecture:** New `coaches` table + `Coach` model whose `name` is a stored copy kept in step with the linked person (same pattern as `BoardMember::name`). `team_coaches.user_id` becomes `team_coaches.coach_id`; a coach login is matched through `coaches.user_id`. A new `coaches` permission module with a CRUD page; money fields (price, withholding, bank) only with Finance rights.

**Tech Stack:** Laravel 13, Inertia + Vue 3 (`<script setup>`), Tailwind, PHPUnit 11 (`#[Test]` attributes), SQLite (dev/desktop/tests) + MySQL (web).

**Spec:** `docs/superpowers/specs/2026-12-14-coach-fees-design.md` (sections "Data model → coaches", "team_coaches merge", "Access", "Phases → P1").

## Global Constraints

- Work in a worktree: `git worktree add D:\irnb-coaches -b feat/coaches-p1` from local `main`; copy `vendor` and `node_modules` into it (no junctions); run `php artisan config:clear` there before tests; run `npm run build` once before feature tests that render pages.
- Subagents use ABSOLUTE paths under `D:\irnb-coaches` only. Never write into `D:\irnb-laravel`.
- Run tests with `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter <Name>`; the whole suite with `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`. Never run test suites in parallel. Never run `artisan migrate --env=testing`.
- No SQL that only SQLite understands (web runs MySQL). Index names ≤ 64 characters.
- No SQLite rebuild of a table with cascading children. `team_coaches` has no children: its rebuild is allowed.
- Every model uses `App\Models\Concerns\SerializesClubDates`.
- i18n: flat dotted keys in `resources/js/i18n/{ar,fr,en}.json`, inserted in alphabetical position, never reorder existing keys. Every new key in all three files. Use `t()` (not `te()`) in Vue. A key segment after an existing message must not be a String method name (`link`, `search`, …). Run `npm run i18n:check`.
- No CDN or remote resources (desktop runs offline).
- Stage explicit files only (`git add <paths>`); the main folder holds unrelated untracked files.
- Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`; check the trailer after each subagent commit.
- Coach kinds: `external | player | board_member | user`. Team coach roles stay `head | assistant` (`App\Enums\CoachRole`).
- Owner rule for new rights: they start empty except the system roles (full access) — done by a migration because the desktop build never seeds.

---

## File map

| File | Responsibility |
|---|---|
| `app/Enums/CoachKind.php` (new) | The four kinds. |
| `database/migrations/2026_12_14_100000_create_coaches_table.php` (new) | `coaches` table. |
| `app/Models/Coach.php` (new) | Identity copy from the link, name sync helpers, `teams()`, `isInUse()`. |
| `app/Models/Player.php`, `app/Models/User.php`, `app/Models/BoardMember.php` | Call the name sync on rename. |
| `app/Services/Player/Merge/PlayerMerger.php`, `MergePreview.php` | Merging players moves a coach link. |
| `database/migrations/2026_12_14_100001_move_team_coaches_to_coaches.php` (new) | One coach per current team-coach user; `team_coaches.coach_id`. |
| `app/Models/Team.php`, `app/Services/Competitions/TeamAccess.php` | Coaches relation; login scoping through `coaches.user_id`. |
| `app/Http/Controllers/TeamController.php`, `TeamCoachController.php`, `resources/js/Pages/Teams/Show.vue` | Team coach picker uses coaches. |
| `app/Http/Controllers/GameCallUpController.php`, `app/Services/Competitions/MatchSheets.php`, `app/Services/LiteraryReport/Sections/MembersSection.php` | Read coach names. |
| `app/Models/MissionOrderTraveler.php`, `app/Services/Secretariat/MissionTravelers.php`, `MissionOrders.php`, `app/Http/Requests/Mission/SaveMissionOrderRequest.php`, `resources/js/Pages/Missions/{Create,Edit}.vue`, `Partials/MissionOrderForm.vue` | Traveler type `coach`. |
| `app/Models/Role.php`, `config/permissions.php`, `database/migrations/2026_12_14_100002_grant_coach_permissions.php` (new) | `coaches` module. |
| `app/Http/Controllers/CoachController.php` (new), `routes/web.php` | Coaches CRUD. |
| `resources/js/Pages/Coaches/Index.vue` (new), `resources/js/Composables/useNavigation.js` | Coaches page + sidebar entry. |
| `tests/Support/CompetitionFixtures.php`, `database/seeders/HelpDemoCompetitionsSeeder.php` | Fixtures and demo data on coaches. |

---

### Task 1: Coach model, kinds and name sync

**Files:**
- Create: `app/Enums/CoachKind.php`
- Create: `database/migrations/2026_12_14_100000_create_coaches_table.php`
- Create: `app/Models/Coach.php`
- Modify: `app/Models/Player.php` (the `static::updated` block near line 86)
- Modify: `app/Models/User.php` (`booted()` near line 23)
- Modify: `app/Models/BoardMember.php` (add `booted()`)
- Modify: `app/Services/Player/Merge/PlayerMerger.php` (transaction near line 79; new private method)
- Modify: `app/Services/Player/Merge/MergePreview.php` (`FOREIGN_KEYS`, line 12)
- Modify: `resources/js/i18n/{ar,fr,en}.json` (key `dup.count.coaches`)
- Test: `tests/Feature/Coaches/CoachModelTest.php`

**Interfaces:**
- Produces: `App\Enums\CoachKind` (`External='external'`, `Player='player'`, `BoardMember='board_member'`, `User='user'`, `static values(): array`).
- Produces: `App\Models\Coach` with fillable `kind, player_id, board_member_id, user_id, name, phone, is_paid, default_rate, withholding_rate, bank_name, rib, notes, is_active`; `teams(): BelongsToMany` (pivot `season_start_year`, `role`); `isInUse(): bool`; `hasLostLink(): bool`; `static syncPlayerName(Player)`, `static syncUserName(User)`, `static syncBoardMemberName(BoardMember)`.
- `teams()` and `isInUse()` read `team_coaches.coach_id`, which Task 2 creates; Task 1 tests do not call them.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Coaches/CoachModelTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachKind;
use App\Models\BoardMember;
use App\Models\Coach;
use App\Models\User;
use App\Services\Player\Merge\PlayerMerger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\TestCase;

class CoachModelTest extends TestCase
{
    use AttendanceFixtures, RefreshDatabase;

    #[Test]
    public function an_outside_coach_keeps_the_typed_name_and_phone(): void
    {
        $coach = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid Karboua', 'phone' => '0550000001']);

        $this->assertSame('Walid Karboua', $coach->fresh()->name);
        $this->assertSame('0550000001', $coach->fresh()->phone);
        $this->assertFalse($coach->fresh()->is_paid);
        $this->assertTrue($coach->fresh()->is_active);
    }

    #[Test]
    public function a_player_coach_copies_the_players_name_and_first_phone_and_follows_a_rename(): void
    {
        $player = $this->player($this->category(), ['phones' => ['0660000002']]);
        $coach = Coach::create(['kind' => CoachKind::Player, 'player_id' => $player->id, 'name' => '']);

        $this->assertSame($player->fullname, $coach->fresh()->name);
        $this->assertSame('0660000002', $coach->fresh()->phone);

        $player->update(['firstname' => 'Renamed']);
        $this->assertSame($player->fresh()->fullname, $coach->fresh()->name);
    }

    #[Test]
    public function a_board_member_coach_follows_the_members_player(): void
    {
        $player = $this->player($this->category());
        $member = BoardMember::create(['name' => $player->fullname, 'player_id' => $player->id, 'role' => 'member']);
        $coach = Coach::create(['kind' => CoachKind::BoardMember, 'board_member_id' => $member->id, 'name' => '']);

        $this->assertSame($player->fullname, $coach->fresh()->name);

        $player->update(['lastname' => 'Newname']);
        $this->assertSame($player->fresh()->fullname, $coach->fresh()->name);
    }

    #[Test]
    public function a_user_coach_follows_a_user_rename(): void
    {
        $user = User::factory()->create(['firstname' => 'Samir', 'lastname' => 'Coach']);
        $coach = Coach::create(['kind' => CoachKind::User, 'user_id' => $user->id, 'name' => '']);

        $this->assertSame('Samir Coach', $coach->fresh()->name);

        $user->update(['lastname' => 'Trainer']);
        $this->assertSame('Samir Trainer', $coach->fresh()->name);
    }

    #[Test]
    public function changing_the_kind_drops_the_other_links_but_keeps_the_login(): void
    {
        $player = $this->player($this->category());
        $user = User::factory()->create();
        $coach = Coach::create(['kind' => CoachKind::Player, 'player_id' => $player->id, 'user_id' => $user->id, 'name' => '']);

        $coach->update(['kind' => CoachKind::External, 'name' => 'Typed Name']);

        $coach->refresh();
        $this->assertNull($coach->player_id);
        $this->assertSame($user->id, $coach->user_id);
        $this->assertSame('Typed Name', $coach->name);
    }

    #[Test]
    public function a_deleted_player_leaves_the_name_and_marks_the_link_lost(): void
    {
        $player = $this->player($this->category());
        $coach = Coach::create(['kind' => CoachKind::Player, 'player_id' => $player->id, 'name' => '']);
        $name = $coach->fresh()->name;

        $player->delete();

        $coach->refresh();
        $this->assertNull($coach->player_id);
        $this->assertSame($name, $coach->name);
        $this->assertTrue($coach->hasLostLink());
    }

    #[Test]
    public function merging_players_moves_the_coach_link_to_the_keeper(): void
    {
        $category = $this->category();
        $keeper = $this->player($category);
        $duplicate = $this->player($category);
        $coach = Coach::create(['kind' => CoachKind::Player, 'player_id' => $duplicate->id, 'name' => '']);

        app(PlayerMerger::class)->merge($keeper, $duplicate, [], User::factory()->admin()->create());

        $this->assertSame($keeper->id, $coach->fresh()->player_id);
    }
}
```

(`Player` is not soft-deleting, so `delete()` removes the row and the FK nulls `coaches.player_id`.)

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachModelTest`
Expected: FAIL with `Class "App\Enums\CoachKind" not found`.

- [ ] **Step 3: Write the enum**

`app/Enums/CoachKind.php`:

```php
<?php

namespace App\Enums;

/** Who a coach is: someone from outside, a club player, a board member or an app user. */
enum CoachKind: string
{
    case External = 'external';
    case Player = 'player';
    case BoardMember = 'board_member';
    case User = 'user';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
```

- [ ] **Step 4: Write the migration**

`database/migrations/2026_12_14_100000_create_coaches_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Coach fees P1: the coaches list. A coach is an outside person, a player, a
 * board member or an app user; `name` is typed for an outside person and a
 * copy of the linked person's name otherwise (kept in step by the models).
 * `user_id` is also the optional login link of any kind (team access).
 * Money columns are read and written only with Finance rights.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('coaches')) {
            return;
        }

        Schema::create('coaches', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16);
            $table->foreignId('player_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('board_member_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('name', 200);
            $table->string('phone', 50)->nullable();
            $table->boolean('is_paid')->default(false);
            $table->decimal('default_rate', 12, 2)->nullable();
            $table->decimal('withholding_rate', 5, 2)->default(0);
            $table->string('bank_name', 150)->nullable();
            $table->string('rib', 30)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['is_active', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coaches');
    }
};
```

- [ ] **Step 5: Write the model**

`app/Models/Coach.php`:

```php
<?php

namespace App\Models;

use App\Enums\CoachKind;
use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

/**
 * A coach of the club: an outside person, a club player, a board member or an
 * app user, paid per session or a volunteer. `name` is the display name: typed
 * for an outside person, otherwise a copy of the linked person's name that the
 * Player, User and BoardMember models keep in step (it survives the link being
 * deleted). `user_id` is the login link of any kind: TeamAccess matches it.
 */
class Coach extends Model
{
    use SerializesClubDates;

    protected $fillable = [
        'kind', 'player_id', 'board_member_id', 'user_id', 'name', 'phone',
        'is_paid', 'default_rate', 'withholding_rate', 'bank_name', 'rib', 'notes', 'is_active',
    ];

    protected $attributes = ['is_paid' => false, 'is_active' => true, 'withholding_rate' => 0];

    protected function casts(): array
    {
        return [
            'kind' => CoachKind::class,
            'player_id' => 'integer',
            'board_member_id' => 'integer',
            'user_id' => 'integer',
            'is_paid' => 'boolean',
            'is_active' => 'boolean',
            'default_rate' => 'decimal:2',
            'withholding_rate' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Coach $coach) {
            if ($coach->kind !== CoachKind::Player) {
                $coach->player_id = null;
            }
            if ($coach->kind !== CoachKind::BoardMember) {
                $coach->board_member_id = null;
            }
            [$name, $phone] = $coach->linkedIdentity();
            if ($name !== null && $name !== '') {
                $coach->name = $name;
            }
            if (blank($coach->phone) && filled($phone)) {
                $coach->phone = $phone;
            }
        });
    }

    /** Every season's team rows; filter the pivot by season_start_year for one season. */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'team_coaches')
            ->withPivot(['season_start_year', 'role'])->withTimestamps();
    }

    /** Assigned to a team in any season: deactivate instead of deleting. */
    public function isInUse(): bool
    {
        return DB::table('team_coaches')->where('coach_id', $this->id)->exists();
    }

    /** A linked kind whose person was deleted: the stored name is all that is left. */
    public function hasLostLink(): bool
    {
        return match ($this->kind) {
            CoachKind::Player => $this->player_id === null,
            CoachKind::BoardMember => $this->board_member_id === null,
            CoachKind::User => $this->user_id === null,
            default => false,
        };
    }

    /** @return array{0: ?string, 1: ?string} the linked person's name and first phone */
    public function linkedIdentity(): array
    {
        if ($this->kind === CoachKind::Player && $this->player_id) {
            $player = Player::query()->find($this->player_id, ['id', 'phones', ...Player::NAME_COLUMNS]);

            return $player ? [$player->fullname, self::firstPhone($player->phones)] : [null, null];
        }
        if ($this->kind === CoachKind::BoardMember && $this->board_member_id) {
            $member = BoardMember::query()->withPlayer()->find($this->board_member_id);

            return $member ? [$member->name, $member->phone ?: null] : [null, null];
        }
        if ($this->kind === CoachKind::User && $this->user_id) {
            $user = User::query()->find($this->user_id);

            return $user ? [$user->fullname, self::firstPhone($user->phones)] : [null, null];
        }

        return [null, null];
    }

    public static function syncPlayerName(Player $player): void
    {
        $name = $player->fullname;
        static::query()->where('player_id', $player->id)->update(['name' => $name]);
        $members = BoardMember::query()->where('player_id', $player->id)->pluck('id');
        if ($members->isNotEmpty()) {
            static::query()->whereIn('board_member_id', $members)->update(['name' => $name]);
        }
    }

    public static function syncUserName(User $user): void
    {
        static::query()->where('kind', CoachKind::User->value)->where('user_id', $user->id)
            ->update(['name' => $user->fullname]);
    }

    public static function syncBoardMemberName(BoardMember $member): void
    {
        $name = BoardMember::query()->withPlayer()->find($member->id)?->name ?? $member->name;
        static::query()->where('board_member_id', $member->id)->update(['name' => $name]);
    }

    private static function firstPhone(mixed $phones): ?string
    {
        $first = is_array($phones) ? ($phones[0] ?? null) : null;

        return is_string($first) && $first !== '' ? $first : null;
    }
}
```

- [ ] **Step 6: Hook the renames**

In `app/Models/Player.php`, the existing block becomes:

```php
        // Board members and coaches keep a copy of their player's name for narrow lookups.
        static::updated(function (Player $player) {
            if ($player->wasChanged(self::NAME_COLUMNS)) {
                BoardMember::where('player_id', $player->id)->update(['name' => $player->fullname]);
                Coach::syncPlayerName($player);
            }
        });
```

In `app/Models/User.php` `booted()`, after the `static::saving(...)` block, add:

```php
        // Coaches of kind "user" show the account's name.
        static::updated(function (User $user) {
            if ($user->wasChanged(['name', 'firstname', 'lastname'])) {
                Coach::syncUserName($user);
            }
        });
```

In `app/Models/BoardMember.php` add (the model has no `booted()` yet):

```php
    protected static function booted(): void
    {
        // A board-member coach shows the member's name (its player's, when linked).
        static::updated(function (BoardMember $member) {
            if ($member->wasChanged(['name', 'player_id'])) {
                Coach::syncBoardMemberName($member);
            }
        });
    }
```

All three files are in the `App\Models` namespace, so `Coach` needs no import.

- [ ] **Step 7: Teach the merge about coaches**

In `app/Services/Player/Merge/MergePreview.php` add `'coaches.player_id'` at the end of `FOREIGN_KEYS`, before `'player_duplicate_decisions.player_a_id'`:

```php
        'branch_player.player_id', 'training_group_members.player_id', 'coaches.player_id',
```

In `app/Services/Player/Merge/PlayerMerger.php`, inside the transaction, right after `$this->repointMorphs($k, $d);` add `$this->moveCoach($k, $d);`, and add the method after `repointMorphs()`:

```php
    /** A coach file follows its player. When both had one, the duplicate's keeps its name and loses the link (deleted with the player). */
    private function moveCoach(int $k, int $d): void
    {
        if (! DB::table('coaches')->where('player_id', $k)->exists()) {
            DB::table('coaches')->where('player_id', $d)->update(['player_id' => $k]);
        }
    }
```

Add the merge-preview label to the three i18n files (alphabetical, next to `dup.count.board_members`):
- en: `"dup.count.coaches": "Coach file"`
- fr: `"dup.count.coaches": "Fiche entraîneur"`
- ar: `"dup.count.coaches": "ملف مدرب"`

- [ ] **Step 8: Run the tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "CoachModelTest|PlayerMergeRulesTest|PlayerMergerTest"`
Expected: all PASS (`the_foreign_key_list_matches_the_live_schema` passes because `coaches.player_id` is listed).

- [ ] **Step 9: Commit**

```bash
git add app/Enums/CoachKind.php database/migrations/2026_12_14_100000_create_coaches_table.php app/Models/Coach.php app/Models/Player.php app/Models/User.php app/Models/BoardMember.php app/Services/Player/Merge/PlayerMerger.php app/Services/Player/Merge/MergePreview.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json tests/Feature/Coaches/CoachModelTest.php
git commit -m "feat(coaches): coach model with kinds and a name kept in step with the linked person

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Move team coaches onto coaches

**Files:**
- Create: `database/migrations/2026_12_14_100001_move_team_coaches_to_coaches.php`
- Modify: `app/Models/Team.php:72-81`
- Modify: `app/Services/Competitions/TeamAccess.php`
- Modify: `tests/Support/CompetitionFixtures.php:105-108`
- Modify: `database/seeders/HelpDemoCompetitionsSeeder.php:180-184`
- Modify: `tests/Feature/Help/HelpDemoCompetitionsSeederTest.php:107-110`
- Test: `tests/Feature/Coaches/TeamCoachesMigrationTest.php`

**Interfaces:**
- Consumes: `Coach`, `CoachKind` (Task 1).
- Produces: `team_coaches(id, team_id, season_start_year, coach_id, role, timestamps)` with unique index `team_coaches_team_season_coach_unique`. `Team::coaches(): BelongsToMany` of `Coach` (pivot `season_start_year`, `role`); `Team::coachesFor(int $season)`. Fixture `assignCoach(Team $team, User $user, int $season, string $role = 'head'): void` (unchanged signature) and new fixture `coachFor(User $user): Coach`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Coaches/TeamCoachesMigrationTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachKind;
use App\Models\Coach;
use App\Models\User;
use App\Services\Competitions\TeamAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class TeamCoachesMigrationTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_14_100001_move_team_coaches_to_coaches.php');
    }

    #[Test]
    public function existing_user_coaches_become_coach_files_and_keep_their_teams(): void
    {
        $this->migration()->down();
        $team = $this->team();
        $other = $this->team();
        $samir = User::factory()->create(['firstname' => 'Samir', 'lastname' => 'Coach']);
        $karim = User::factory()->create(['firstname' => 'Karim', 'lastname' => 'Aide']);
        DB::table('team_coaches')->insert([
            ['team_id' => $team->id, 'season_start_year' => 2026, 'user_id' => $samir->id, 'role' => 'head', 'created_at' => now(), 'updated_at' => now()],
            ['team_id' => $team->id, 'season_start_year' => 2026, 'user_id' => $karim->id, 'role' => 'assistant', 'created_at' => now(), 'updated_at' => now()],
            ['team_id' => $other->id, 'season_start_year' => 2025, 'user_id' => $samir->id, 'role' => 'head', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->migration()->up();

        $this->assertFalse(Schema::hasColumn('team_coaches', 'user_id'));
        $this->assertSame(2, Coach::count());
        $samirCoach = Coach::where('user_id', $samir->id)->firstOrFail();
        $this->assertSame(CoachKind::User, $samirCoach->kind);
        $this->assertSame('Samir Coach', $samirCoach->name);
        $this->assertFalse($samirCoach->is_paid);
        $this->assertSame(['head'], $team->coachesFor(2026)->where('coaches.id', $samirCoach->id)->get()->pluck('pivot.role')->all());
        $this->assertSame(1, $other->coachesFor(2025)->count());
    }

    #[Test]
    public function running_it_again_changes_nothing(): void
    {
        $team = $this->team();
        $this->assignCoach($team, User::factory()->create(), 2026);
        $before = DB::table('team_coaches')->get()->toArray();

        $this->migration()->up();

        $this->assertEquals($before, DB::table('team_coaches')->get()->toArray());
        $this->assertSame(1, Coach::count());
    }

    #[Test]
    public function a_coach_login_still_manages_only_its_own_team(): void
    {
        $mine = $this->team();
        $theirs = $this->team();
        $login = $this->coach();
        $this->assignCoach($mine, $login, 2026);

        $this->assertTrue(TeamAccess::canManage($login, $mine, 2026));
        $this->assertFalse(TeamAccess::canManage($login, $theirs, 2026));
        $this->assertSame([$mine->id], TeamAccess::manageableTeamIds($login, 2026));
    }

    #[Test]
    public function an_outside_coach_on_a_team_gives_nobody_access(): void
    {
        $team = $this->team();
        $outside = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid']);
        $team->coaches()->attach($outside->id, ['season_start_year' => 2026, 'role' => 'head']);
        $login = $this->coach();

        $this->assertFalse(TeamAccess::canManage($login, $team, 2026));
        $this->assertSame([], TeamAccess::manageableTeamIds($login, 2026));
    }

    #[Test]
    public function the_unique_index_name_fits_mysql(): void
    {
        foreach (Schema::getIndexes('team_coaches') as $index) {
            $this->assertLessThanOrEqual(64, strlen($index['name']));
        }
        $this->assertTrue(Schema::hasIndex('team_coaches', 'team_coaches_team_season_coach_unique', 'unique'));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter TeamCoachesMigrationTest`
Expected: FAIL (migration file missing).

- [ ] **Step 3: Write the migration**

`database/migrations/2026_12_14_100001_move_team_coaches_to_coaches.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coach fees P1: team coaches come from the coaches list. Each user who is a
 * team coach today gets one coach file (kind "user", volunteer, no price) and
 * every team_coaches row points at it. team_coaches has no child tables, so
 * it is rebuilt (SQLite) safely. Idempotent: does nothing once coach_id exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('team_coaches', 'coach_id')) {
            return;
        }

        $rows = DB::table('team_coaches')->orderBy('id')->get();
        $coachOf = [];
        foreach ($rows->pluck('user_id')->unique() as $userId) {
            $existing = DB::table('coaches')->where('user_id', $userId)->value('id');
            if ($existing !== null) {
                $coachOf[$userId] = (int) $existing;

                continue;
            }
            $user = DB::table('users')->where('id', $userId)->first(['firstname', 'lastname', 'name']);
            $full = trim(trim((string) ($user->firstname ?? '')).' '.trim((string) ($user->lastname ?? '')));
            $coachOf[$userId] = (int) DB::table('coaches')->insertGetId([
                'kind' => 'user',
                'user_id' => $userId,
                'name' => $full !== '' ? $full : (string) ($user->name ?? ''),
                'is_paid' => false,
                'withholding_rate' => 0,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::drop('team_coaches');
        $this->createTable('coach_id', 'coaches', 'team_coaches_team_season_coach_unique');
        foreach ($rows->chunk(500) as $chunk) {
            DB::table('team_coaches')->insert($chunk->map(fn ($row) => [
                'id' => $row->id,
                'team_id' => $row->team_id,
                'season_start_year' => $row->season_start_year,
                'coach_id' => $coachOf[$row->user_id],
                'role' => $row->role,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])->values()->all());
        }
    }

    /** Back to user accounts: rows whose coach has no login are dropped. */
    public function down(): void
    {
        if (! Schema::hasColumn('team_coaches', 'coach_id')) {
            return;
        }

        $rows = DB::table('team_coaches')
            ->join('coaches', 'coaches.id', '=', 'team_coaches.coach_id')
            ->whereNotNull('coaches.user_id')
            ->orderBy('team_coaches.id')
            ->get(['team_coaches.*', 'coaches.user_id']);

        Schema::drop('team_coaches');
        $this->createTable('user_id', 'users', 'team_coaches_team_id_season_start_year_user_id_unique');
        foreach ($rows->chunk(500) as $chunk) {
            DB::table('team_coaches')->insert($chunk->map(fn ($row) => [
                'id' => $row->id,
                'team_id' => $row->team_id,
                'season_start_year' => $row->season_start_year,
                'user_id' => $row->user_id,
                'role' => $row->role,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])->values()->all());
        }
    }

    private function createTable(string $personColumn, string $personTable, string $uniqueName): void
    {
        Schema::create('team_coaches', function (Blueprint $table) use ($personColumn, $personTable, $uniqueName) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('season_start_year');
            $person = $table->foreignId($personColumn)->constrained($personTable);
            $personTable === 'coaches' ? $person->restrictOnDelete() : $person->cascadeOnDelete();
            $table->string('role', 16);
            $table->timestamps();
            $table->unique(['team_id', 'season_start_year', $personColumn], $uniqueName);
        });
    }
};
```

- [ ] **Step 4: Point Team and TeamAccess at coaches**

In `app/Models/Team.php` replace the two methods:

```php
    /** Every season's coach rows; use coachesFor() for one season. */
    public function coaches(): BelongsToMany
    {
        return $this->belongsToMany(Coach::class, 'team_coaches')
            ->withPivot(['season_start_year', 'role'])->withTimestamps();
    }

    public function coachesFor(int $season): BelongsToMany
    {
        return $this->coaches()->wherePivot('season_start_year', $season);
    }
```

In `app/Services/Competitions/TeamAccess.php` replace the two queries:

```php
    public static function canManage(User $user, Team $team, int $season): bool
    {
        if (! self::isScoped($user)) {
            return true;
        }

        return self::assignments($user, $season)->where('team_coaches.team_id', $team->id)->exists();
    }
```

```php
    /** @return list<int>|null the team ids the user manages in $season; null means every team. */
    public static function manageableTeamIds(User $user, int $season): ?array
    {
        if (! self::isScoped($user)) {
            return null;
        }

        return self::assignments($user, $season)->pluck('team_coaches.team_id')->map(fn ($id) => (int) $id)->all();
    }

    /** The user's team rows for the season, through the coach file linked to the login. */
    private static function assignments(User $user, int $season): \Illuminate\Database\Query\Builder
    {
        return DB::table('team_coaches')
            ->join('coaches', 'coaches.id', '=', 'team_coaches.coach_id')
            ->where('coaches.user_id', $user->id)
            ->where('team_coaches.season_start_year', $season);
    }
```

Also update the class doc line "the teams they are assigned to" → "the teams whose coach file is linked to their login".

- [ ] **Step 5: Fixtures, demo seeder, seeder test**

`tests/Support/CompetitionFixtures.php` — replace `assignCoach` and add `coachFor` (imports `App\Enums\CoachKind`, `App\Models\Coach`):

```php
    /** The coach file linked to $user's login (created once). */
    private function coachFor(User $user): Coach
    {
        return Coach::firstOrCreate(['user_id' => $user->id], ['kind' => CoachKind::User, 'name' => $user->fullname]);
    }

    private function assignCoach(Team $team, User $user, int $season, string $role = 'head'): void
    {
        $team->coaches()->attach($this->coachFor($user)->id, ['season_start_year' => $season, 'role' => $role]);
    }
```

`database/seeders/HelpDemoCompetitionsSeeder.php` — replace the `team_coaches` insert (imports `App\Enums\CoachKind`, `App\Models\Coach`):

```php
        $samir = User::where('username', HelpDemoUsersSeeder::COACH)->firstOrFail();
        $samirCoach = Coach::firstOrCreate(['user_id' => $samir->id], ['kind' => CoachKind::User, 'name' => $samir->fullname]);
        DB::table('team_coaches')->insert([
            'team_id' => $u17->id, 'season_start_year' => $season, 'coach_id' => $samirCoach->id, 'role' => 'head',
            'created_at' => now(), 'updated_at' => now(),
        ]);
```

`tests/Feature/Help/HelpDemoCompetitionsSeederTest.php` lines 107-110 become:

```php
        $coaches = $u17->coachesFor($s)->get();
        $this->assertCount(1, $coaches);
        $this->assertSame(HelpDemoUsersSeeder::COACH, User::findOrFail($coaches[0]->user_id)->username);
        $this->assertSame('head', $coaches[0]->pivot->role);
```

(add `use App\Models\User;` if missing).

- [ ] **Step 6: Run the tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "TeamCoachesMigrationTest|HelpDemoCompetitionsSeederTest|CompetitionPermissionsTest|ManualSuspensionsTest|MatchReportTest"`
Expected: PASS. `TeamsTest` still fails in the coaches test until Task 3 — that is expected here.

- [ ] **Step 7: Commit**

```bash
git add database/migrations/2026_12_14_100001_move_team_coaches_to_coaches.php app/Models/Team.php app/Services/Competitions/TeamAccess.php tests/Support/CompetitionFixtures.php database/seeders/HelpDemoCompetitionsSeeder.php tests/Feature/Help/HelpDemoCompetitionsSeederTest.php tests/Feature/Coaches/TeamCoachesMigrationTest.php
git commit -m "feat(coaches): team coaches come from the coaches list

Each current team-coach user becomes a coach file; logins are scoped
through coaches.user_id.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: Team page, call-up, match sheets and literary report read coaches

**Files:**
- Modify: `app/Http/Controllers/TeamController.php` (index lines 35-54; show lines 130-132; imports)
- Modify: `app/Http/Controllers/TeamCoachController.php`
- Modify: `resources/js/Pages/Teams/Show.vue` (props line 27; coach rows lines 69-73; template lines 184-200)
- Modify: `app/Http/Controllers/GameCallUpController.php:166-168`
- Modify: `app/Services/Competitions/MatchSheets.php:118-123`
- Modify: `app/Services/LiteraryReport/Sections/MembersSection.php:75-82`
- Modify: `tests/Feature/Competitions/TeamsTest.php:143-153`
- Modify: `resources/js/i18n/{ar,fr,en}.json` (keys `comp.coach_add_hint`, `coach.kind.*` — kind keys are also used by Task 6)
- Test: `tests/Feature/Coaches/TeamCoachPickerTest.php`

**Interfaces:**
- Consumes: `Team::coaches()/coachesFor()` of `Coach` (Task 2), `CoachKind`.
- Produces: `teams.show` props `coaches: [{coach_id, role}]` and `coachOptions: [{value, label, description}]` (prop `users` removed). `teams.coaches.update` body `{season, coaches: [{coach_id, role}]}`. i18n keys `coach.kind.external|player|board_member|user`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Coaches/TeamCoachPickerTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachKind;
use App\Models\Coach;
use App\Services\LiteraryReport\Sections\MembersSection;
use App\Support\Season;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class TeamCoachPickerTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    #[Test]
    public function the_team_page_offers_active_coaches_of_any_kind_and_keeps_an_assigned_inactive_one(): void
    {
        $season = Season::current()->startYear;
        $team = $this->team();
        $walid = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid Karboua']);
        $old = Coach::create(['kind' => CoachKind::External, 'name' => 'Old Coach', 'is_active' => false]);
        Coach::create(['kind' => CoachKind::External, 'name' => 'Gone Coach', 'is_active' => false]);
        $team->coaches()->attach($old->id, ['season_start_year' => $season, 'role' => 'assistant']);

        $this->actingAs($this->admin())->get(route('teams.show', $team))
            ->assertInertia(fn (Assert $page) => $page
                ->where('coaches', [['coach_id' => $old->id, 'role' => 'assistant']])
                ->where('coachOptions', fn ($options) => collect($options)->pluck('label')->sort()->values()->all() === ['Old Coach', 'Walid Karboua'])
                ->missing('users'));
    }

    #[Test]
    public function an_admin_assigns_an_outside_coach_and_the_list_shows_head_coaches(): void
    {
        $season = Season::current()->startYear;
        $team = $this->team();
        $walid = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid Karboua']);

        $this->actingAs($this->admin())->put(route('teams.coaches.update', $team), [
            'season' => $season, 'coaches' => [['coach_id' => $walid->id, 'role' => 'head']],
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.team_coaches_saved');

        $this->actingAs($this->admin())->get(route('teams.index'))
            ->assertInertia(fn (Assert $page) => $page->where('teams.0.head_coaches', ['Walid Karboua']));
    }

    #[Test]
    public function an_inactive_coach_not_yet_on_the_team_is_refused(): void
    {
        $team = $this->team();
        $old = Coach::create(['kind' => CoachKind::External, 'name' => 'Old Coach', 'is_active' => false]);

        $this->actingAs($this->admin())->put(route('teams.coaches.update', $team), [
            'season' => 2026, 'coaches' => [['coach_id' => $old->id, 'role' => 'head']],
        ])->assertSessionHasErrors('coaches.0.coach_id');
    }

}
```

Also add this method to `tests/Feature/LiteraryReport/MembersSectionTest.php` (it uses that class's own `build()` helper and fixtures, like `joins_coaches_and_an_empty_club` at line 148; add `use App\Enums\CoachKind;` and `use App\Models\Coach;`):

```php
    #[Test]
    public function lists_an_outside_coach_by_name(): void
    {
        $u15 = Category::create(['name' => 'U15']);
        $team = $this->team($u15, ['name' => 'U15 A']);
        $walid = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid Karboua']);
        $team->coaches()->attach($walid->id, ['season_start_year' => 2025, 'role' => 'head']);

        $this->assertSame([['name' => 'Walid Karboua', 'team' => 'U15 A', 'role' => 'head']], $this->build()['coaches']);
    }
```

Remove the unused `use App\Services\LiteraryReport\Sections\MembersSection;` from `TeamCoachPickerTest`.

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter TeamCoachPickerTest`
Expected: FAIL (`coachOptions` missing; `coaches.*.user_id` required).

- [ ] **Step 3: TeamController**

In `index()` the eager load and the mapped field become:

```php
                'coaches' => fn ($q) => $q->wherePivot('season_start_year', $season)->wherePivot('role', 'head')->orderBy('coaches.name'),
```

```php
                'head_coaches' => $team->coaches->map(fn (Coach $coach) => $coach->name)->values(),
```

In `show()` replace the `'coaches'` and `'users'` props with:

```php
            'coaches' => $team->coachesFor($season)->get()->map(fn (Coach $coach) => ['coach_id' => $coach->id, 'role' => $coach->pivot->role])->values(),
            // Active coaches of any kind, plus an inactive one already on this season's team (so its row keeps a label).
            'coachOptions' => Coach::query()
                ->where(fn ($q) => $q->where('is_active', true)
                    ->orWhereIn('id', DB::table('team_coaches')->where('team_id', $team->id)->where('season_start_year', $season)->select('coach_id')))
                ->orderBy('name')->get(['id', 'kind', 'name'])
                ->map(fn (Coach $coach) => ['value' => $coach->id, 'label' => $coach->name, 'description' => UiLang::get('coach.kind.'.$coach->kind->value)])
                ->values(),
```

Imports: add `use App\Models\Coach;` and `use App\Support\UiLang;`; remove `use App\Models\User;` only if nothing else in the file uses it (check with grep).

- [ ] **Step 4: TeamCoachController**

```php
<?php

namespace App\Http\Controllers;

use App\Enums\CoachRole;
use App\Models\Coach;
use App\Models\Team;
use App\Services\Competitions\TeamAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TeamCoachController extends Controller
{
    /** Replaces the team's coaches for one season. Admin-only: coach assignment is what TeamAccess scopes coach logins by. */
    public function update(Request $request, Team $team): RedirectResponse
    {
        abort_if(TeamAccess::isScoped($request->user()), 403);
        $season = (int) $request->validate(['season' => ['required', 'integer', 'min:2000', 'max:2100']])['season'];
        // An inactive coach may stay on a team it is already on, but is not added anew.
        $current = DB::table('team_coaches')->where('team_id', $team->id)->where('season_start_year', $season)->pluck('coach_id')->all();
        $data = $request->validate([
            'coaches' => ['present', 'array'],
            'coaches.*.coach_id' => ['required', 'integer', 'distinct', Rule::exists('coaches', 'id')->where(
                fn ($q) => $q->where('is_active', true)->orWhereIn('id', $current ?: [0])
            )],
            'coaches.*.role' => ['required', Rule::enum(CoachRole::class)],
        ]);

        DB::transaction(function () use ($team, $season, $data) {
            DB::table('team_coaches')->where('team_id', $team->id)->where('season_start_year', $season)->delete();
            $now = now();
            DB::table('team_coaches')->insert(array_map(fn (array $c) => [
                'team_id' => $team->id, 'season_start_year' => $season, 'coach_id' => $c['coach_id'],
                'role' => $c['role'], 'created_at' => $now, 'updated_at' => $now,
            ], $data['coaches']));
        });

        return back()->with('success', 'flash.team_coaches_saved');
    }
}
```

(`Coach` import is unused if not referenced — omit it if Pint/IDE flags it.)

- [ ] **Step 5: Teams/Show.vue**

- In `defineProps`, replace `users: Array` with `coachOptions: Array`.
- Replace lines 69-73:

```js
const coachRows = ref(props.coaches.map((c) => ({ ...c })));
const coachForm = useForm({ season: props.season, coaches: [] });
function saveCoaches() {
    coachForm.coaches = coachRows.value.filter((c) => c.coach_id);
    coachForm.put(route('teams.coaches.update', props.team.id), { preserveScroll: true });
}
```

- In the coaches section: `v-model="c.coach_id" :options="coachOptions"` on the `SearchableSelect` (keep `data-help` values as they are, so help screenshots keep working); the add button pushes `{ coach_id: '', role: 'head' }`; show per-row errors with `<InputError :message="coachForm.errors[`coaches.${i}.coach_id`]" />` under the row; and under the list add:

```vue
                <p v-if="canEditTeam && can('coaches', 'view')" class="text-sm text-slate-500 dark:text-slate-400">
                    {{ t('comp.coach_add_hint') }}
                    <Link :href="route('coaches.index')" class="text-primary-600 underline dark:text-primary-300">{{ t('coaches') }}</Link>
                </p>
```

Ensure `Link` is imported from `@inertiajs/vue3` and `can` is available (the page already uses `can('games', 'view')`). The route `coaches.index` is added in Task 5; until then this line errors in the browser only, not in PHP tests.

- [ ] **Step 6: Call-up, match sheets, literary report**

`GameCallUpController::convocation`:

```php
        $coaches = $game->team->coachesFor($game->season_start_year)->get()
            ->sortBy(fn (Coach $coach) => $coach->pivot->role === 'head' ? 0 : 1)
            ->map(fn (Coach $coach) => $coach->name)->values()->all();
```

`MatchSheets::coaches()`:

```php
        return $game->team->coachesFor($game->season_start_year)->get()
            ->sortBy(fn (Coach $coach) => $coach->pivot->role === 'head' ? 0 : 1)
            ->map(fn (Coach $coach) => $coach->name)->values()->all();
```

Add `use App\Models\Coach;` to both; remove `use App\Models\User;` where it becomes unused.

`MembersSection` coaches query:

```php
            'coaches' => DB::table('team_coaches')
                ->join('teams', 'teams.id', '=', 'team_coaches.team_id')
                ->join('coaches', 'coaches.id', '=', 'team_coaches.coach_id')
                ->whereBetween('team_coaches.season_start_year', [Season::forDate($from)->startYear, Season::forDate($to)->startYear])
                ->distinct()
                ->orderBy('coaches.name')->orderBy('teams.name')
                ->get(['coaches.name as name', 'teams.name as team', 'team_coaches.role as role'])
                ->map(fn ($row) => (array) $row)
                ->all(),
```

- [ ] **Step 7: Update TeamsTest**

In `tests/Feature/Competitions/TeamsTest.php` (test `only_the_assigned_coach_edits_a_teams_roster_and_coaches`) replace lines 143-153:

```php
        // Coach assignment is the root of team access: only admins change it.
        $assistant = $this->coach();
        $coaches = [
            'season' => 2026,
            'coaches' => [
                ['coach_id' => $this->coachFor($coach)->id, 'role' => 'head'],
                ['coach_id' => $this->coachFor($assistant)->id, 'role' => 'assistant'],
            ],
        ];
        $this->actingAs($coach)->put(route('teams.coaches.update', $team), $coaches)->assertForbidden();
        $this->assertNull($team->coachesFor(2026)->where('coaches.user_id', $assistant->id)->first());

        $this->actingAs($this->admin())->put(route('teams.coaches.update', $team), $coaches)
            ->assertSessionHas('success', 'flash.team_coaches_saved');
        $this->assertSame('assistant', $team->coachesFor(2026)->where('coaches.user_id', $assistant->id)->first()->pivot->role);
```

- [ ] **Step 8: i18n**

Add to all three files (alphabetical):

| key | en | fr | ar |
|---|---|---|---|
| `comp.coach_add_hint` | Coach not in the list? Add them on the page | Entraîneur absent de la liste ? Ajoutez-le dans la page | المدرب غير موجود في القائمة؟ أضفه من صفحة |
| `coach.kind.external` | Outside person | Personne extérieure | شخص من خارج النادي |
| `coach.kind.player` | Club player | Joueur du club | لاعب من النادي |
| `coach.kind.board_member` | Board member | Membre du bureau | عضو في المكتب |
| `coach.kind.user` | App user | Utilisateur de l'application | مستخدم التطبيق |
| `coaches` | Coaches | Entraîneurs | المدربون |

- [ ] **Step 9: Run the tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "TeamCoachPickerTest|TeamsTest|MembersSectionTest|CallUp|MatchSheet"`
Expected: PASS. Then `npm run i18n:check` → no errors.

- [ ] **Step 10: Commit**

```bash
git add app/Http/Controllers/TeamController.php app/Http/Controllers/TeamCoachController.php resources/js/Pages/Teams/Show.vue app/Http/Controllers/GameCallUpController.php app/Services/Competitions/MatchSheets.php app/Services/LiteraryReport/Sections/MembersSection.php tests/Feature/Competitions/TeamsTest.php tests/Feature/Coaches/TeamCoachPickerTest.php tests/Feature/LiteraryReport/MembersSectionTest.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json
git commit -m "feat(coaches): team pages, sheets and literary report use the coaches list

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Mission orders — traveler type `coach`

**Files:**
- Modify: `app/Models/MissionOrderTraveler.php`
- Modify: `app/Http/Requests/Mission/SaveMissionOrderRequest.php:23-27, 60`
- Modify: `app/Services/Secretariat/MissionOrders.php:206-210`
- Modify: `app/Services/Secretariat/MissionTravelers.php` (`options()`, `team()`)
- Modify: `resources/js/Pages/Missions/Create.vue`, `Edit.vue`, `Partials/MissionOrderForm.vue`
- Modify: `tests/Feature/MissionTravelersTest.php:104-125, 139-…`, `tests/Feature/MissionOrderHttpTest.php:295-306`
- Modify: `resources/js/i18n/{ar,fr,en}.json` (`mis.kind.coach`)
- Test: `tests/Feature/MissionTravelersTest.php` (new test method)

**Interfaces:**
- Consumes: `Coach`, `Team::coachesFor()` (Task 2).
- Produces: `MissionOrderTraveler::COACH = 'coach'`, `MissionOrderTraveler::MODELS` (type → model class). `MissionTravelers::options()` gains key `coaches: list<{value,label,function}>`. `MissionTravelers::team()` returns coach rows with `traveler_type = 'coach'`, `traveler_id = coach id`.

- [ ] **Step 1: Write the failing test**

In `tests/Feature/MissionTravelersTest.php`, change the expected coach row of `adding_a_team_brings_its_coaches_then_its_players_of_this_season` (line ~122) to:

```php
            ['traveler_type' => 'coach', 'traveler_id' => $this->coachFor($coach)->id, 'name' => 'Karim Coach', 'function' => 'Entraîneur'],
```

In `adding_a_team_leaves_out_archived_players_and_inactive_coaches`, wherever the test deactivates the coach user (`is_active => false` on the User), deactivate the coach file instead: `$this->coachFor($coachUser)->update(['is_active' => false]);` (read that test first and keep its intent).

Add a new test method:

```php
    #[Test]
    public function the_form_offers_active_coaches_including_outside_ones(): void
    {
        \App\Models\Coach::create(['kind' => \App\Enums\CoachKind::External, 'name' => 'Walid Karboua']);
        \App\Models\Coach::create(['kind' => \App\Enums\CoachKind::External, 'name' => 'Old Coach', 'is_active' => false]);

        $coaches = collect(app(MissionTravelers::class)->options(User::factory()->admin()->create())['coaches']);

        $this->assertSame(['Walid Karboua'], $coaches->pluck('label')->all());
        $this->assertSame(MissionTravelers::coachFunction(), $coaches->first()['function']);
    }
```

In `tests/Feature/MissionOrderHttpTest.php` around line 306 change the assertion to the coach file id:

```php
            ->assertJsonPath('travelers.0.traveler_id', $this->coachFor($coach)->id)
```

and, if that test asserts `traveler_type` `user` for the team row, change it to `coach`. (Both test classes must `use CompetitionFixtures` for `coachFor`; check — they already call `assignCoach`, so they do.)

Add a test in `MissionOrderHttpTest` that a coach traveler saves:

```php
    #[Test]
    public function an_order_can_carry_a_coach_file_traveler(): void
    {
        $coach = \App\Models\Coach::create(['kind' => \App\Enums\CoachKind::External, 'name' => 'Walid Karboua']);
        $user = $this->userWith(['missions' => ['view', 'add']]);

        $this->actingAs($user)->post(route('missions.store'), $this->payload(['travelers' => [
            ['traveler_type' => 'coach', 'traveler_id' => $coach->id, 'name' => 'Walid Karboua', 'function' => 'Entraîneur'],
        ]]))->assertSessionHasNoErrors();

        $this->assertDatabaseHas('mission_order_travelers', ['traveler_type' => 'coach', 'traveler_id' => $coach->id]);
    }
```

(`userWith()` and `payload()` are that test class's existing helpers, used at line 82-84.)

- [ ] **Step 2: Run the tests to verify they fail**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "MissionTravelersTest|MissionOrderHttpTest"`
Expected: FAIL (type `coach` unknown; `coaches` key missing).

- [ ] **Step 3: Model constants**

`app/Models/MissionOrderTraveler.php`:

```php
    public const USER = 'user';

    public const BOARD_MEMBER = 'board_member';

    public const PLAYER = 'player';

    public const COACH = 'coach';

    public const TYPES = [self::USER, self::BOARD_MEMBER, self::PLAYER, self::COACH];

    /** Traveler type → the model its id points at. */
    public const MODELS = [
        self::USER => User::class,
        self::BOARD_MEMBER => BoardMember::class,
        self::PLAYER => Player::class,
        self::COACH => Coach::class,
    ];
```

Update the class doc: "an app user, a coach file, a board member, a player, or a typed name (type null)".

- [ ] **Step 4: Use MODELS in the request and the service**

`SaveMissionOrderRequest`: delete the private `MODELS` constant; in `withValidator` loop over `MissionOrderTraveler::MODELS`. Remove now-unused imports (`User`, `BoardMember`, `Player`) if nothing else uses them.

`MissionOrders::writeTravelers`: replace the inline array with `foreach (MissionOrderTraveler::MODELS as $kind => $model) {`. Remove unused imports likewise.

- [ ] **Step 5: MissionTravelers**

In `options()` add after `'users' => …,`:

```php
            'coaches' => Coach::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Coach $coach) => ['value' => $coach->id, 'label' => $coach->name, 'function' => self::coachFunction()])
                ->values()->all(),
```

Update the `@return` docblock to include `coaches: list<array<string, mixed>>`.

In `team()` replace the `$coaches` line:

```php
        // Same people as the pickers: no inactive coach, no archived player.
        $coaches = $team->coachesFor($season)->where('coaches.is_active', true)->orderBy('coaches.name')->get()
            ->map(fn (Coach $coach) => self::row(MissionOrderTraveler::COACH, $coach->id, $coach->name, self::coachFunction()));
```

Add `use App\Models\Coach;`. Update the class doc: "users and coach files (coach by default), …".

- [ ] **Step 6: Vue**

`Missions/Create.vue` and `Edit.vue`: add `coaches: Array` to `defineProps` and pass `:coaches="coaches"` to `MissionOrderForm`. Confirm the controller passes `options()` spread into the page props (grep `MissionTravelers` in `app/Http/Controllers`); if it lists keys one by one, add `coaches` there.

`MissionOrderForm.vue`:

```js
    coaches: { type: Array, default: () => [] },
```

```js
const kinds = computed(() => ['coach', 'user', 'board_member', ...(props.players ? ['player'] : []), 'typed']);
const kind = ref('coach');
```

```js
const lists = computed(() => ({ coach: props.coaches, user: props.users, board_member: props.boardMembers, player: props.players ?? [] }));
```

i18n `mis.kind.coach`: en "Coach", fr "Entraîneur", ar "مدرب".

- [ ] **Step 7: Run the tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "Mission"`
Expected: PASS. `npm run i18n:check` → OK.

- [ ] **Step 8: Commit**

```bash
git add app/Models/MissionOrderTraveler.php app/Http/Requests/Mission/SaveMissionOrderRequest.php app/Services/Secretariat/MissionOrders.php app/Services/Secretariat/MissionTravelers.php resources/js/Pages/Missions/Create.vue resources/js/Pages/Missions/Edit.vue resources/js/Pages/Missions/Partials/MissionOrderForm.vue tests/Feature/MissionTravelersTest.php tests/Feature/MissionOrderHttpTest.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json
git commit -m "feat(coaches): mission orders take coach files as travelers

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

(Add the controller file too if Step 6 changed it.)

---

### Task 5: `coaches` right and the Coaches CRUD endpoints

**Files:**
- Modify: `app/Models/Role.php` (`MODULE_GROUPS['members']`, `MODULES`)
- Modify: `config/permissions.php` (`modules` map)
- Create: `database/migrations/2026_12_14_100002_grant_coach_permissions.php`
- Create: `app/Http/Controllers/CoachController.php`
- Modify: `routes/web.php` (after the `suppliers` resource, line 462)
- Test: `tests/Feature/Coaches/CoachCrudTest.php`

**Interfaces:**
- Consumes: `Coach`, `CoachKind` (Task 1).
- Produces: routes `coaches.index` (GET `/coaches`), `coaches.store` (POST), `coaches.update` (PUT `/coaches/{coach}`), `coaches.destroy` (DELETE). Page `Coaches/Index` props: `coaches: list<CoachRow>`, `options: {players: ?list, boardMembers: list, users: list}`, `canSeeMoney: bool`, `canEditMoney: bool`. `CoachRow = {id, kind, name, phone, player_id, board_member_id, user_id, is_paid, is_active, notes, link_lost, in_use, teams: list<string>}` plus `default_rate, withholding_rate, bank_name, rib` only when `canSeeMoney`. Flash keys `flash.coach_created|updated|deleted|in_use`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Coaches/CoachCrudTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachKind;
use App\Models\BoardMember;
use App\Models\Coach;
use App\Models\Role;
use App\Models\User;
use App\Support\Season;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class CoachCrudTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function userWith(array $permissions): User
    {
        return User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $permissions])->id]);
    }

    #[Test]
    public function coaches_is_a_permission_module_in_the_members_group(): void
    {
        $this->assertContains('coaches', Role::MODULES);
        $this->assertContains('coaches', Role::MODULE_GROUPS['members']);
    }

    #[Test]
    public function the_list_needs_the_coaches_right_and_hides_money_without_finance(): void
    {
        $coach = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid Karboua', 'is_paid' => true, 'default_rate' => 1000, 'rib' => '00100000000000001234']);
        $team = $this->team(null, ['name' => 'Seniors']);
        $team->coaches()->attach($coach->id, ['season_start_year' => Season::current()->startYear, 'role' => 'head']);

        $this->actingAs($this->userWith([]))->get(route('coaches.index'))->assertForbidden();

        $this->actingAs($this->userWith(['coaches' => ['view']]))->get(route('coaches.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Coaches/Index')
                ->where('coaches.0.name', 'Walid Karboua')
                ->where('coaches.0.is_paid', true)
                ->where('coaches.0.in_use', true)
                ->where('coaches.0.teams', ['Seniors'])
                ->missing('coaches.0.default_rate')
                ->missing('coaches.0.rib')
                ->where('canSeeMoney', false));

        $this->actingAs($this->userWith(['coaches' => ['view'], 'finance' => ['view']]))->get(route('coaches.index'))
            ->assertInertia(fn (Assert $page) => $page->where('coaches.0.default_rate', '1000.00')->where('canSeeMoney', true));
    }

    #[Test]
    public function an_outside_coach_is_created_with_money_only_when_allowed(): void
    {
        $payload = ['kind' => 'external', 'name' => 'Walid Karboua', 'phone' => '0550000001', 'is_paid' => true, 'default_rate' => 1000, 'withholding_rate' => 10, 'rib' => '0010 0000 0000 0000 1234'];

        $this->actingAs($this->userWith(['coaches' => ['view', 'add']]))->post(route('coaches.store'), $payload)
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.coach_created');
        $plain = Coach::where('name', 'Walid Karboua')->firstOrFail();
        $this->assertFalse($plain->is_paid);
        $this->assertNull($plain->default_rate);
        $plain->delete();

        $this->actingAs($this->userWith(['coaches' => ['view', 'add'], 'finance' => ['view', 'edit']]))->post(route('coaches.store'), $payload)
            ->assertSessionHasNoErrors();
        $paid = Coach::where('name', 'Walid Karboua')->firstOrFail();
        $this->assertTrue($paid->is_paid);
        $this->assertSame('1000.00', $paid->default_rate);
        $this->assertSame('10.00', $paid->withholding_rate);
        $this->assertSame('00100000000000001234', $paid->rib);
    }

    #[Test]
    public function each_kind_needs_its_person_and_a_person_is_one_coach_only(): void
    {
        $admin = $this->admin();
        $player = $this->player($this->category());
        $member = BoardMember::create(['name' => 'M', 'player_id' => $player->id, 'role' => 'member']);
        $user = User::factory()->create(['firstname' => 'Samir', 'lastname' => 'Coach']);

        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'external'])->assertSessionHasErrors('name');
        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'player'])->assertSessionHasErrors('player_id');
        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'board_member'])->assertSessionHasErrors('board_member_id');
        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'user'])->assertSessionHasErrors('user_id');

        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'player', 'player_id' => $player->id])->assertSessionHasNoErrors();
        $this->assertSame($player->fullname, Coach::where('player_id', $player->id)->value('name'));
        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'player', 'player_id' => $player->id])->assertSessionHasErrors('player_id');

        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'board_member', 'board_member_id' => $member->id])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'user', 'user_id' => $user->id])->assertSessionHasNoErrors();
        $this->assertSame('Samir Coach', Coach::where('kind', 'user')->value('name'));
        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'external', 'name' => 'X', 'user_id' => $user->id])->assertSessionHasErrors('user_id');
    }

    #[Test]
    public function editing_without_finance_keeps_the_money_fields(): void
    {
        $coach = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid', 'is_paid' => true, 'default_rate' => 1000]);

        $this->actingAs($this->userWith(['coaches' => ['view', 'edit']]))->put(route('coaches.update', $coach), [
            'kind' => 'external', 'name' => 'Walid Karboua', 'is_paid' => false, 'default_rate' => 0, 'is_active' => true,
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.coach_updated');

        $coach->refresh();
        $this->assertSame('Walid Karboua', $coach->name);
        $this->assertTrue($coach->is_paid);
        $this->assertSame('1000.00', $coach->default_rate);
    }

    #[Test]
    public function a_coach_on_a_team_is_not_deleted(): void
    {
        $coach = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid']);
        $this->team()->coaches()->attach($coach->id, ['season_start_year' => 2026, 'role' => 'head']);
        $free = Coach::create(['kind' => CoachKind::External, 'name' => 'Free']);

        $this->actingAs($this->admin())->delete(route('coaches.destroy', $coach))->assertSessionHas('error', 'flash.coach_in_use');
        $this->assertModelExists($coach);

        $this->actingAs($this->admin())->delete(route('coaches.destroy', $free))->assertSessionHas('success', 'flash.coach_deleted');
        $this->assertModelMissing($free);
    }

    #[Test]
    public function system_roles_get_every_coaches_right_and_others_none(): void
    {
        $system = Role::factory()->create(['is_system' => true, 'permissions' => ['players' => ['view']]]);
        $other = Role::factory()->create(['is_system' => false, 'permissions' => ['players' => ['view']]]);

        (require database_path('migrations/2026_12_14_100002_grant_coach_permissions.php'))->up();

        $this->assertSame(['view', 'add', 'edit', 'delete'], $system->fresh()->permissions['coaches']);
        $this->assertArrayNotHasKey('coaches', $other->fresh()->permissions);
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachCrudTest`
Expected: FAIL (route `coaches.index` not defined).

- [ ] **Step 3: Module, config, grant migration**

`app/Models/Role.php`:
- `MODULE_GROUPS['members']` → `['players', 'documents', 'attendance', 'coaches', 'subscriptions']`
- `MODULES` first line → `'players', 'documents', 'attendance', 'coaches', 'subscriptions',`

`config/permissions.php`, in the `modules` map (next to `'suppliers' => 'suppliers'`): `'coaches' => 'coaches',`.

`database/migrations/2026_12_14_100002_grant_coach_permissions.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coach fees P1: the coaches right. Owner's rule for new rights: they start
 * empty except the system roles (full access). A migration because the
 * desktop build never seeds. Idempotent: a role that has the module keeps it.
 */
return new class extends Migration
{
    private const GRANT = ['coaches' => ['view', 'add', 'edit', 'delete']];

    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        foreach (DB::table('roles')->where('is_system', true)->get(['id', 'permissions']) as $role) {
            $permissions = json_decode((string) $role->permissions, true) ?: [];
            foreach (self::GRANT as $module => $actions) {
                $permissions[$module] ??= $actions;
            }
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($permissions)]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        foreach (DB::table('roles')->get(['id', 'permissions']) as $role) {
            $permissions = json_decode((string) $role->permissions, true) ?: [];
            foreach (array_keys(self::GRANT) as $module) {
                unset($permissions[$module]);
            }
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($permissions)]);
        }
    }
};
```

- [ ] **Step 4: Controller**

`app/Http/Controllers/CoachController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Enums\CoachKind;
use App\Models\BoardMember;
use App\Models\BoardRole;
use App\Models\Coach;
use App\Models\Player;
use App\Models\User;
use App\Support\Season;
use App\Support\UiLang;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The coaches list. Price, withholding and bank details are money: they are
 * sent only with Finance → view and saved only with Finance → edit.
 */
class CoachController extends Controller
{
    private const MONEY = ['is_paid', 'default_rate', 'withholding_rate', 'bank_name', 'rib'];

    public function index(Request $request): Response
    {
        $viewer = $request->user();
        $money = $viewer->hasPermission('finance', 'view');
        $teams = DB::table('team_coaches')->join('teams', 'teams.id', '=', 'team_coaches.team_id')
            ->where('team_coaches.season_start_year', Season::current()->startYear)
            ->orderBy('teams.name')->get(['team_coaches.coach_id', 'teams.name'])
            ->groupBy('coach_id');
        $inUse = DB::table('team_coaches')->distinct()->pluck('coach_id')->map(fn ($id) => (int) $id)->flip();

        return Inertia::render('Coaches/Index', [
            'coaches' => Coach::query()->orderBy('name')->get()->map(fn (Coach $coach) => [
                'id' => $coach->id,
                'kind' => $coach->kind->value,
                'name' => $coach->name,
                'phone' => $coach->phone,
                'player_id' => $coach->player_id,
                'board_member_id' => $coach->board_member_id,
                'user_id' => $coach->user_id,
                'is_paid' => $coach->is_paid,
                'is_active' => $coach->is_active,
                'notes' => $coach->notes,
                'link_lost' => $coach->hasLostLink(),
                'in_use' => isset($inUse[$coach->id]),
                'teams' => ($teams[$coach->id] ?? collect())->pluck('name')->values()->all(),
                ...($money ? [
                    'default_rate' => $coach->default_rate,
                    'withholding_rate' => $coach->withholding_rate,
                    'bank_name' => $coach->bank_name,
                    'rib' => $coach->rib,
                ] : []),
            ])->values(),
            'options' => [
                'players' => $viewer->hasPermission('players', 'view') ? $this->players() : null,
                'boardMembers' => $this->boardMembers(),
                'users' => User::query()->where('is_active', true)->orderBy('lastname')->orderBy('firstname')->orderBy('name')
                    ->get(['id', 'name', 'firstname', 'lastname'])
                    ->map(fn (User $user) => ['value' => $user->id, 'label' => $user->fullname])->values()->all(),
            ],
            'canSeeMoney' => $money,
            'canEditMoney' => $viewer->hasPermission('finance', 'edit'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Coach::create($this->validated($request));

        return back()->with('success', 'flash.coach_created');
    }

    public function update(Request $request, Coach $coach): RedirectResponse
    {
        $coach->update($this->validated($request, $coach));

        return back()->with('success', 'flash.coach_updated');
    }

    public function destroy(Coach $coach): RedirectResponse
    {
        if ($coach->isInUse()) {
            return back()->with('error', 'flash.coach_in_use');
        }
        $coach->delete();

        return back()->with('success', 'flash.coach_deleted');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Coach $coach = null): array
    {
        $editsMoney = $request->user()->hasPermission('finance', 'edit');
        if ($editsMoney) {
            $request->merge(['rib' => $request->filled('rib') ? preg_replace('/\s+/', '', (string) $request->input('rib')) : null]);
        }
        $kind = (string) $request->input('kind');

        $rules = [
            'kind' => ['required', Rule::enum(CoachKind::class)],
            'name' => ['exclude_unless:kind,external', 'required', 'string', 'max:200'],
            'player_id' => ['exclude_unless:kind,player', 'required', 'integer', 'exists:players,id', Rule::unique('coaches', 'player_id')->ignore($coach?->id)],
            'board_member_id' => ['exclude_unless:kind,board_member', 'required', 'integer', 'exists:board_members,id', Rule::unique('coaches', 'board_member_id')->ignore($coach?->id)],
            'user_id' => [Rule::requiredIf($kind === CoachKind::User->value), 'nullable', 'integer', 'exists:users,id', Rule::unique('coaches', 'user_id')->ignore($coach?->id)],
            'phone' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
        if ($editsMoney) {
            $rules += [
                'is_paid' => ['sometimes', 'boolean'],
                'default_rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
                'withholding_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
                'bank_name' => ['nullable', 'string', 'max:150'],
                'rib' => ['nullable', 'string', 'regex:/^\d{10,30}$/'],
            ];
        }

        $data = $request->validate($rules);
        $data['is_active'] = $request->boolean('is_active', true);
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        } else {
            $data['name'] = $coach?->name ?? '';
        }
        if ($editsMoney) {
            $data['is_paid'] = $request->boolean('is_paid');
            $data['withholding_rate'] = $data['withholding_rate'] ?? 0;
        } else {
            $data = array_diff_key($data, array_flip(self::MONEY));
        }

        return $data;
    }

    /** @return list<array<string, mixed>> players still in the club, A–Z */
    private function players(): array
    {
        return Player::query()->where('archived', false)->notLeft()->with('category')
            ->orderBy('lastname')->orderBy('firstname')
            ->get(['id', 'category_id', 'membership_id', ...Player::NAME_COLUMNS])
            ->map(fn (Player $player) => [
                'value' => $player->id,
                'label' => $player->fullname,
                'description' => implode(' · ', array_filter([$player->membership_id, $player->category?->localized_name])),
            ])->values()->all();
    }

    /** @return list<array<string, mixed>> active members of the current term, their role as description */
    private function boardMembers(): array
    {
        $labels = BoardRole::query()->whereNotNull('label')->where('label', '!=', '')->pluck('label', 'name');

        return BoardMember::query()->withPlayer()->inCurrentTerm()->where('status', 'active')
            ->orderBy('sort_order')->orderBy('id')->get()
            ->map(function (BoardMember $member) use ($labels) {
                $role = (string) $member->role;

                return ['value' => $member->id, 'label' => $member->name, 'description' => $role === '' ? '' : ($labels[$role] ?? UiLang::get($role, $role))];
            })->values()->all();
    }
}
```

Note: a board member who left the current term but is a coach is still shown by the coach row (stored name); the picker only offers current members.

- [ ] **Step 5: Routes**

In `routes/web.php` right after `Route::resource('suppliers', …)`:

```php
        Route::resource('coaches', CoachController::class)->only(['index', 'store', 'update', 'destroy']);
```

and add `use App\Http\Controllers\CoachController;` to the imports at the top (alphabetical).

- [ ] **Step 6: Flash i18n keys**

All three files (alphabetical in the `flash.` block):

| key | en | fr | ar |
|---|---|---|---|
| `flash.coach_created` | Coach added. | Entraîneur ajouté. | تمت إضافة المدرب. |
| `flash.coach_deleted` | Coach deleted. | Entraîneur supprimé. | تم حذف المدرب. |
| `flash.coach_in_use` | This coach is on a team: deactivate them instead. | Cet entraîneur est affecté à une équipe : désactivez-le plutôt. | هذا المدرب مسجل في فريق: عطّله بدلاً من حذفه. |
| `flash.coach_updated` | Coach updated. | Entraîneur mis à jour. | تم تحديث المدرب. |

- [ ] **Step 7: Run the tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "CoachCrudTest|PerListPermissionsTest|RoleExtraActionsTest|HelpLibraryTest"`
Expected: PASS. (`Coaches/Index` page component is created in Task 6; `withoutVite()` keeps the page test independent of it.)

- [ ] **Step 8: Commit**

```bash
git add app/Models/Role.php config/permissions.php database/migrations/2026_12_14_100002_grant_coach_permissions.php app/Http/Controllers/CoachController.php routes/web.php tests/Feature/Coaches/CoachCrudTest.php resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json
git commit -m "feat(coaches): coaches right and list endpoints, money behind Finance

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 6: Coaches page and sidebar entry

**Files:**
- Create: `resources/js/Pages/Coaches/Index.vue`
- Modify: `resources/js/Composables/useNavigation.js:28`
- Modify: `resources/js/i18n/{ar,fr,en}.json` (`coach.*` keys below)
- Test: `npm run build` (page compiles) + `npm run i18n:check` + browser check in Task 7

**Interfaces:**
- Consumes: Task 5 props and routes; i18n `coach.kind.*`, `coaches` (Task 3).

- [ ] **Step 1: Sidebar entry**

In `resources/js/Composables/useNavigation.js`, after the attendance item (line 28):

```js
                { label: t('coaches'), href: '/coaches', icon: 'members', prefix: '/coaches', module: 'coaches' },
```

- [ ] **Step 2: Page**

`resources/js/Pages/Coaches/Index.vue`:

```vue
<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import Modal from '@/Components/Modal.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan.js';
import { computed, ref } from 'vue';

const { t } = useI18n();
const { can } = useCan();

const props = defineProps({
    coaches: Array,
    // { players: ?[{ value, label, description }], boardMembers: [...], users: [...] }
    options: Object,
    canSeeMoney: Boolean,
    canEditMoney: Boolean,
});

const KINDS = ['external', 'player', 'board_member', 'user'];
const blank = () => ({
    kind: 'external', name: '', phone: '', player_id: '', board_member_id: '', user_id: '',
    notes: '', is_active: true, is_paid: false, default_rate: '', withholding_rate: '', bank_name: '', rib: '',
});

const query = ref('');
const pay = ref('all'); // all | paid | volunteer
const showInactive = ref(false);
const editing = ref(null); // null = closed, 0 = new, id = existing
const deleteId = ref(null);
const form = useForm(blank());

const kinds = computed(() => KINDS.filter((k) => k !== 'player' || props.options.players !== null));

const shown = computed(() => {
    const q = query.value.trim().toLowerCase();
    return props.coaches.filter((c) => (showInactive.value || c.is_active)
        && (pay.value === 'all' || (pay.value === 'paid') === c.is_paid)
        && (!q || [c.name, c.phone, ...c.teams].some((v) => (v || '').toLowerCase().includes(q))));
});

function open(coach = null) {
    form.clearErrors();
    const values = blank();
    if (coach) {
        Object.keys(values).forEach((key) => {
            if (coach[key] !== undefined && coach[key] !== null) values[key] = coach[key];
        });
    }
    Object.assign(form, values);
    editing.value = coach ? coach.id : 0;
}

function save() {
    const options = { preserveScroll: true, onSuccess: () => { editing.value = null; } };
    form.transform((data) => ({
        ...data,
        player_id: data.player_id || null,
        board_member_id: data.board_member_id || null,
        user_id: data.user_id || null,
    }));
    if (editing.value) form.put(route('coaches.update', editing.value), options);
    else form.post(route('coaches.store'), options);
}

function destroy() {
    router.delete(route('coaches.destroy', deleteId.value), { preserveScroll: true, onFinish: () => { deleteId.value = null; } });
}

const money = (value) => (value === null || value === undefined || value === '' ? '—' : Number(value).toLocaleString());
</script>

<template>
    <Head :title="t('coaches')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('coaches') }}</h1>
                <PrimaryButton v-if="can('coaches', 'add')" data-help="coach-add" @click="open()">{{ t('coach.add') }}</PrimaryButton>
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4">
            <div class="flex flex-wrap items-center gap-3">
                <TextInput v-model="query" class="w-full sm:w-72" :placeholder="t('coach.filter_placeholder')" />
                <select v-model="pay" class="rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                    <option value="all">{{ t('all') }}</option>
                    <option value="paid">{{ t('coach.paid') }}</option>
                    <option value="volunteer">{{ t('coach.volunteer') }}</option>
                </select>
                <label class="flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
                    <input v-model="showInactive" type="checkbox" class="rounded" /> {{ t('coach.show_inactive') }}
                </label>
            </div>

            <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                    <thead class="bg-slate-50 dark:bg-slate-950">
                        <tr class="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
                            <th class="px-4 py-3 text-start">{{ t('name') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('coach.kind') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('phone') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('coach.teams') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('coach.pay') }}</th>
                            <th v-if="canSeeMoney" class="px-4 py-3 text-end">{{ t('coach.field.default_rate') }}</th>
                            <th class="px-4 py-3 text-end">{{ t('actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="c in shown" :key="c.id" :class="{ 'opacity-60': !c.is_active }">
                            <td class="px-4 py-3 font-medium text-slate-900 dark:text-slate-100">
                                {{ c.name }}
                                <span v-if="c.link_lost" class="ms-1 rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-800 dark:bg-amber-500/15 dark:text-amber-300">{{ t('coach.link_lost') }}</span>
                            </td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300">{{ t('coach.kind.' + c.kind) }}</td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300"><bdi dir="ltr">{{ c.phone }}</bdi></td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300">{{ c.teams.join('، ') || '—' }}</td>
                            <td class="px-4 py-3">
                                <span :class="c.is_paid ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300' : 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300'" class="rounded px-1.5 py-0.5 text-xs font-medium">
                                    {{ c.is_paid ? t('coach.paid') : t('coach.volunteer') }}
                                </span>
                            </td>
                            <td v-if="canSeeMoney" class="px-4 py-3 text-end tabular-nums">{{ c.is_paid ? money(c.default_rate) : '—' }}</td>
                            <td class="px-4 py-3 text-end">
                                <div class="flex justify-end gap-2">
                                    <IconButton v-if="can('coaches', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" @click="open(c)" />
                                    <IconButton v-if="can('coaches', 'delete') && !c.in_use" icon="trash" :label="t('delete')" variant="danger" plain size="sm" @click="deleteId = c.id" />
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!shown.length">
                            <td :colspan="canSeeMoney ? 7 : 6" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">{{ t('no_results') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Modal :show="editing !== null" max-width="2xl" @close="editing = null">
            <form class="space-y-4 p-6" @submit.prevent="save">
                <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ editing ? t('coach.edit') : t('coach.add') }}</h2>

                <div>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('coach.kind') }}</label>
                    <div class="mt-1 grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <label v-for="k in kinds" :key="k" class="flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm dark:border-slate-700" :class="form.kind === k ? 'border-primary-500 bg-primary-50 dark:bg-primary-500/15' : 'border-slate-300'">
                            <input v-model="form.kind" type="radio" :value="k" class="text-primary-600" /> {{ t('coach.kind.' + k) }}
                        </label>
                    </div>
                    <InputError :message="form.errors.kind" class="mt-1" />
                </div>

                <div v-if="form.kind === 'external'">
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('coach.field.name') }}</label>
                    <TextInput v-model="form.name" class="mt-1 w-full" required />
                    <InputError :message="form.errors.name" class="mt-1" />
                </div>
                <div v-else>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('coach.field.person') }}</label>
                    <SearchableSelect v-if="form.kind === 'player'" v-model="form.player_id" :options="options.players ?? []" class="mt-1" />
                    <SearchableSelect v-if="form.kind === 'board_member'" v-model="form.board_member_id" :options="options.boardMembers" class="mt-1" />
                    <SearchableSelect v-if="form.kind === 'user'" v-model="form.user_id" :options="options.users" class="mt-1" />
                    <InputError :message="form.errors.player_id || form.errors.board_member_id || (form.kind === 'user' ? form.errors.user_id : '')" class="mt-1" />
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('phone') }}</label>
                        <TextInput v-model="form.phone" class="mt-1 w-full" dir="ltr" />
                        <InputError :message="form.errors.phone" class="mt-1" />
                    </div>
                    <div v-if="form.kind !== 'user'">
                        <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('coach.field.login') }}</label>
                        <SearchableSelect v-model="form.user_id" :options="options.users" class="mt-1" />
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('coach.field.login_hint') }}</p>
                        <InputError :message="form.errors.user_id" class="mt-1" />
                    </div>
                </div>

                <fieldset v-if="canEditMoney" class="space-y-3 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700 dark:text-slate-200">
                        <input v-model="form.is_paid" type="checkbox" class="rounded" /> {{ t('coach.field.is_paid') }}
                    </label>
                    <div v-if="form.is_paid" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div v-for="f in ['default_rate', 'withholding_rate', 'bank_name', 'rib']" :key="f">
                            <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('coach.field.' + f) }}</label>
                            <TextInput v-model="form[f]" class="mt-1 w-full" :type="f.endsWith('rate') ? 'number' : 'text'" :step="f.endsWith('rate') ? '0.01' : undefined" min="0" :dir="f === 'rib' || f.endsWith('rate') ? 'ltr' : undefined" />
                            <InputError :message="form.errors[f]" class="mt-1" />
                        </div>
                    </div>
                </fieldset>
                <p v-else class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.money_hint') }}</p>

                <div>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('notes') }}</label>
                    <textarea v-model="form.notes" rows="2" class="mt-1 w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800"></textarea>
                    <InputError :message="form.errors.notes" class="mt-1" />
                </div>
                <label class="flex items-center gap-2 text-sm"><input v-model="form.is_active" type="checkbox" class="rounded" /> {{ t('active') }}</label>

                <div class="flex justify-end gap-2">
                    <SecondaryButton type="button" @click="editing = null">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="form.processing">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <ConfirmModal :show="!!deleteId" :message="t('are_you_sure')" @confirm="destroy" @cancel="deleteId = null" />
    </AuthenticatedLayout>
</template>
```

(`Modal.vue` accepts `max-width="2xl"`.)

- [ ] **Step 3: i18n keys**

All three files (alphabetical):

| key | en | fr | ar |
|---|---|---|---|
| `coach.add` | Add coach | Ajouter un entraîneur | إضافة مدرب |
| `coach.edit` | Edit coach | Modifier l'entraîneur | تعديل المدرب |
| `coach.field.bank_name` | Bank | Banque | البنك |
| `coach.field.default_rate` | Price per session | Prix par séance | سعر الحصة |
| `coach.field.is_paid` | Paid coach (fee per session) | Entraîneur rémunéré (par séance) | مدرب بأجر (حسب الحصة) |
| `coach.field.login` | Login account (optional) | Compte de connexion (facultatif) | حساب الدخول (اختياري) |
| `coach.field.login_hint` | Lets a coach account manage its own teams. | Permet à un compte entraîneur de gérer ses équipes. | يسمح لحساب المدرب بإدارة فرقه. |
| `coach.field.name` | Full name | Nom complet | الاسم الكامل |
| `coach.field.person` | Person | Personne | الشخص |
| `coach.field.rib` | RIB | RIB | RIB |
| `coach.field.withholding_rate` | Withholding (%) | Retenue (%) | نسبة الاقتطاع (%) |
| `coach.filter_placeholder` | Search a coach, phone or team | Rechercher un entraîneur, téléphone ou équipe | ابحث عن مدرب أو هاتف أو فريق |
| `coach.kind` | Kind | Type | النوع |
| `coach.link_lost` | link removed | lien supprimé | الرابط محذوف |
| `coach.money_hint` | Pay and bank details need the Finance edit right. | La rémunération et la banque demandent le droit Finances → modifier. | الأجر والبنك يتطلبان صلاحية تعديل المالية. |
| `coach.paid` | Paid | Rémunéré | بأجر |
| `coach.pay` | Pay | Rémunération | الأجر |
| `coach.show_inactive` | Show inactive | Afficher les inactifs | إظهار غير النشطين |
| `coach.teams` | Teams this season | Équipes cette saison | الفرق هذا الموسم |
| `coach.volunteer` | Volunteer | Bénévole | متطوع |

Collision check: `coach.kind` is a message AND a prefix of `coach.kind.external` etc. `kind` follows `coach` (not a message), and `external|player|board_member|user` are not String methods, so the rule holds; `npm run i18n:check` confirms it. If the checker refuses a message that is also a prefix, rename `coach.kind` to `coach.kind_label` in the page and the table.

- [ ] **Step 4: Build and check**

Run: `npm run i18n:check` → no errors. Run: `npm run build` → succeeds. Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "CoachCrudTest"` → PASS.

- [ ] **Step 5: Commit**

```bash
git add resources/js/Pages/Coaches/Index.vue resources/js/Composables/useNavigation.js resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json
git commit -m "feat(coaches): coaches page and sidebar entry

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 7: Whole-suite run, help wording, browser check

**Files:**
- Modify (only if needed): `resources/help/**` articles that tell the reader to pick a **user** as team coach.

- [ ] **Step 1: Full suite**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`
Expected: all green. Fix any test that still writes `team_coaches.user_id` or reads `users.*` through `Team::coaches()` (search: `grep -rn "team_coaches\|coachesFor\|->coaches()" tests app database/seeders`).

- [ ] **Step 2: JS tests and i18n**

Run: `node --test tests/js/` (or the project's JS test script from `package.json`) and `npm run i18n:check`. Expected: pass.

- [ ] **Step 3: Help wording**

Run: `grep -rln "team-coach\|coach" resources/help/ar resources/help/fr resources/help/en`. In each team article that says coaches are picked from users/accounts, change the sentence to say they are picked from the Coaches list (Arabic, French and English twins together). Do not retake screenshots in P1 (P3 rewrites the coach help).

- [ ] **Step 4: Browser check on a database copy**

Copy `D:\irnb-laravel\database\database.sqlite` to `D:\irnb-coaches\database\qa.sqlite`, run `php artisan migrate --force` with `DB_DATABASE=D:\irnb-coaches\database\qa.sqlite`, serve with `php artisan serve --port=2031 --no-reload` (same env), and check:
1. Sidebar shows Coaches after Attendance for a superadmin.
2. Add one coach of each kind; a player coach shows the player's full name.
3. Team page → Coaches tab lists those coaches; save an outside coach as head; team list shows the name.
4. Convocation PDF of a game of that team prints the coach.
5. Mission order → Add a team brings the coach as kind "Coach".
6. A user with only Coaches → view sees no price column; with Finance → view sees it.
7. Existing team coaches of the copied data appear as coach files (volunteer, kind user).

Copy players/branches media into the worktree's storage first, or photos 404 (cosmetic only).

- [ ] **Step 5: Commit any fixes**

```bash
git add <the files changed in steps 1-3>
git commit -m "fix(coaches): <what the full run or browser check found>

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

Then stop: owner QA before merge. Merge only on the owner's word: merge `main` into the branch, re-run the suite, `git merge --ff-only`, check `git log origin/main..main` before pushing.

---

## Deploy notes (P1)

- `php artisan migrate` (3 migrations: create coaches, move team coaches, grant rights), then `php artisan config:cache` (permission map changed) and `npm run build`.
- Run the two table migrations once on a MySQL copy before the production deploy (only SQLite-tested in the suite).
- Desktop: next installer build; `PreMigrationBackup` covers the migration.
