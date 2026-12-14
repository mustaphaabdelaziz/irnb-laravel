# Coach fees P2 — Coach presence — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Record which coach ran each training session (present / absent / replaced), with the price frozen on each line, so P3 can turn presence into money.

**Architecture:** Coaches are set on each weekly-plan slot (`schedule_coaches`). Every session gets coach lines (`session_coaches`): the generator copies the slot's coaches into new sessions, a slot change re-copies them into future sessions nobody answered, and a hand-added session picks its own. The session page answers each line. Saving a present line on a planned session makes it held and freezes its price (`CoachRates`). A one-time tool turns the old typed coach names into present lines. A coach page lists the lines, and a monthly sheet prints them. No money totals in P2.

**Tech Stack:** Laravel 13, Inertia + Vue 3 (`<script setup>`), Tailwind, PHPUnit 11 (`#[Test]` attributes), SQLite (dev/desktop/tests) + MySQL (web), mPDF through `PdfService`.

**Spec:** `docs/superpowers/specs/2026-12-14-coach-fees-design.md` (sections "schedule_coaches", "session_coaches", "Rules → Held rule / Replacement / Volunteers", "Screens", "Prints → 4", "Phases → P2", "Testing → P2").

**Builds on P1** (branch `feat/coaches-p1`): `App\Models\Coach` (`kind`, `name`, `is_paid`, `default_rate`, `is_active`, `teams()`, `isInUse()`, `hasLostLink()`), `App\Enums\CoachKind`, `App\Enums\CoachRole` (`head | assistant`), the `coaches` permission module, `CoachController` (index/store/update/destroy), `resources/js/Pages/Coaches/Index.vue`.

## Global Constraints

- Worktree: `git worktree add D:\irnb-coaches-p2 -b feat/coaches-p2 feat/coaches-p1` (from the P1 branch, not main). Copy `vendor`, `node_modules` and `.env` from `D:\irnb-coaches` into it (no junctions). The `.env` must have `TWO_FACTOR_ENABLED=false`. Run `php artisan config:clear` there before tests and `npm run build` once before feature tests that render pages.
- Subagents use ABSOLUTE paths under `D:\irnb-coaches-p2` only. Never write into `D:\irnb-laravel` or `D:\irnb-coaches`.
- Run tests with `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter <Name>`, and the whole suite with `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`. Never run test suites in parallel. Never run `artisan migrate --env=testing`.
- No SQL that only SQLite understands (the web runs MySQL). Index and foreign-key names ≤ 64 characters. MySQL foreign-key names are unique per database: name them explicitly only where a table is rebuilt (none in P2).
- Never rebuild `training_sessions` or `training_schedules` (they have cascading children). Only new tables in P2.
- Every model uses `App\Models\Concerns\SerializesClubDates`.
- Dates are `Y-m-d` strings and times `H:i` strings (attendance convention); money is `decimal(12,2)`, sent to the page as the model's string (`'1500.00'`).
- Money (prices) leaves the server only when `CoachMoney::canSee($user)` (Finance → view) and is saved only when `CoachMoney::canEdit($user)` (Finance → view and edit); otherwise sent prices are ignored, never refused.
- Presence answers: `present | absent` (`App\Enums\CoachPresence`), null = not answered. Session page error keys start with `att.error.` (the page's `tr()` translates only those).
- i18n: flat dotted keys in `resources/js/i18n/{ar,fr,en}.json`. Insert each key in alphabetical position among its neighbours and never reorder existing keys. Every new key goes in all three files. Use `t()` in Vue, never `te()`. A key segment must never come after an existing message or be a String method name (`link`, `search`, …). Run `npm run i18n:check`.
- Role labels reuse `comp.coach_head` / `comp.coach_assistant`; kind labels reuse `coach.kind.*`.
- No CDN or remote resources: the desktop app runs offline.
- Stage explicit files only (`git add <paths>`). Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- A Help Center sentence changed in one language changes in its ar/fr/en twins too.

---

## File map

| File | Responsibility |
|---|---|
| `database/migrations/2026_12_14_200000_create_coach_presence_tables.php` (new) | `schedule_coaches`, `session_coaches`, `coach_name_links`. |
| `app/Enums/CoachPresence.php` (new) | `present | absent`. |
| `app/Models/SessionCoach.php`, `app/Models/CoachNameLink.php` (new) | A coach line of a session; a handled old typed name. |
| `app/Models/TrainingSchedule.php`, `TrainingSession.php`, `Coach.php` | Relations; `unmarkedPlanned` also requires no answered coach line; `isInUse()` counts slots and lines. |
| `app/Support/CoachMoney.php` (new) | Who sees / edits coach prices. |
| `app/Services/Coaches/SlotCoaches.php` (new) | Save a slot's coaches; copy them into sessions; propagate to unanswered future sessions. |
| `app/Services/Attendance/SessionGenerator.php` | New sessions get their slot's coaches. |
| `app/Http/Controllers/AttendanceSettingsController.php`, `resources/js/Pages/Attendance/Settings.vue` | Coaches picker on each weekly slot. |
| `app/Services/Coaches/CoachRates.php`, `PresenceRecorder.php` (new) | Price of one line; save the session's lines (held rule, replacement, frozen price). |
| `app/Http/Controllers/SessionCoachController.php` (new), `routes/web.php` | `PUT attendance/sessions/{session}/coaches`. |
| `app/Http/Controllers/AttendanceController.php`, `TrainingSessionController.php`, `app/Services/Attendance/MarkRecorder.php`, `app/Http/Requests/SaveAttendanceMarksRequest.php` | Session props; reset/destroy; the free-text coach stops being written. |
| `resources/js/Pages/Attendance/Partials/SessionCoaches.vue` (new), `Session.vue` | Coaches block on the session page. |
| `app/Http/Controllers/AttendanceSheetController.php` | Session sheet prints the coach lines. |
| `resources/js/Pages/Attendance/Partials/AddSessionModal.vue`, `Index.vue`, `AttendanceCalendarController.php` | A hand-added session picks its coaches. |
| `app/Services/Coaches/CoachSessions.php` (new), `CoachController::show`, `resources/js/Pages/Coaches/Show.vue` (new) | Coach page. |
| `app/Services/Coaches/CoachNameLinker.php` (new), `app/Http/Controllers/CoachLegacyNameController.php` (new), `resources/js/Pages/Coaches/LegacyNames.vue` (new) | Linking tool for old typed names. |
| `app/Reports/Attendance/SessionsOverview.php` | Coach filter, column and chart read coach lines. |
| `app/Services/Coaches/CoachPresenceSheet.php` (new), `app/Http/Controllers/CoachPresenceSheetController.php` (new), `resources/views/pdf/coach-presence-sheet.blade.php` (new) | Monthly presence sheet PDF. |
| `app/Services/Activity/ActivityAction.php` | `COACH_PRESENCE_SAVED`. |
| `resources/help/{ar,fr,en}/attendance/take-attendance.md` | The "Save" step describes the coaches block. |
| `tests/Support/CoachPresenceFixtures.php` (new) | Coaches, slots, sessions, lines for the tests. |

---

### Task 1: Presence tables, models and money gate

**Files:**
- Create: `database/migrations/2026_12_14_200000_create_coach_presence_tables.php`, `app/Enums/CoachPresence.php`, `app/Models/SessionCoach.php`, `app/Models/CoachNameLink.php`, `app/Support/CoachMoney.php`, `tests/Support/CoachPresenceFixtures.php`, `tests/Feature/Coaches/CoachPresenceModelTest.php`
- Modify: `app/Models/TrainingSchedule.php`, `app/Models/TrainingSession.php`, `app/Models/Coach.php`, `app/Http/Controllers/CoachController.php`

**Interfaces:**
- Consumes: `Coach` (P1), `CoachRole` (P1).
- Produces:
  - `CoachPresence::Present|Absent`, `CoachPresence::values()`.
  - `SessionCoach` (table `session_coaches`): fillable `training_session_id, coach_id, role, presence, replaces_id, rate, recorded_by, recorded_at`. Casts: `role` → `CoachRole`, `presence` → `?CoachPresence`, `rate` → `decimal:2`. Relations `trainingSession()`, `coach()`, `replaces()`.
  - `CoachNameLink` (table `coach_name_links`): `name, coach_id, rate, sessions_linked, created_by`. Relation `coach()`.
  - `TrainingSchedule::coaches(): BelongsToMany` (pivot `schedule_coaches` with `role`, `rate`).
  - `TrainingSession::coachLines(): HasMany<SessionCoach>`.
  - `Coach::schedules(): BelongsToMany<TrainingSchedule>` (pivot `role`, `rate`) and `Coach::sessionLines(): HasMany<SessionCoach>`.
  - `Coach::isInUse()` is true on a team, a slot or a session line.
  - `CoachMoney::canSee(?User): bool` (Finance view) and `CoachMoney::canEdit(?User): bool` (Finance view and edit).
  - Test trait `Tests\Support\CoachPresenceFixtures`: `coach(array $extra = [])`, `paidCoach(string $rate = '1500', array $extra = [])`, `slot(Category, int $weekday, array $extra = [])`, `training(Category, string $date, array $extra = [])`, `line(TrainingSession, Coach, array $extra = [])`, `userWith(array $permissions)`. Use it next to `Tests\Support\AttendanceFixtures` (`category()`, `admin()`, `player()`).

- [ ] **Step 1: Write the test support trait**

`tests/Support/CoachPresenceFixtures.php`:

```php
<?php

namespace Tests\Support;

use App\Enums\CoachKind;
use App\Enums\SessionKind;
use App\Enums\SessionState;
use App\Models\Category;
use App\Models\Coach;
use App\Models\Role;
use App\Models\SessionCoach;
use App\Models\TrainingSchedule;
use App\Models\TrainingSession;
use App\Models\User;

/** Coaches, weekly slots, sessions and coach lines for the coach presence tests. Use with AttendanceFixtures. */
trait CoachPresenceFixtures
{
    private int $coachSeq = 0;

    private function coach(array $extra = []): Coach
    {
        return Coach::create($extra + ['kind' => CoachKind::External->value, 'name' => 'Coach '.(++$this->coachSeq)]);
    }

    private function paidCoach(string $rate = '1500', array $extra = []): Coach
    {
        return $this->coach($extra + ['is_paid' => true, 'default_rate' => $rate]);
    }

    private function slot(Category $category, int $weekday, array $extra = []): TrainingSchedule
    {
        return TrainingSchedule::create($extra + [
            'category_id' => $category->id, 'weekday' => $weekday, 'start_time' => '18:00', 'end_time' => '19:30',
            'valid_from' => '2026-01-01',
        ]);
    }

    private function training(Category $category, string $date, array $extra = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'category_id' => $category->id, 'date' => $date, 'start_time' => '18:00', 'end_time' => '19:30',
            'kind' => SessionKind::Regular, 'state' => SessionState::Planned,
        ], $extra));
    }

    private function line(TrainingSession $session, Coach $coach, array $extra = []): SessionCoach
    {
        return SessionCoach::create($extra + ['training_session_id' => $session->id, 'coach_id' => $coach->id, 'role' => 'head']);
    }

    private function userWith(array $permissions): User
    {
        return User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $permissions])->id]);
    }
}
```

- [ ] **Step 2: Write the failing model test**

`tests/Feature/Coaches/CoachPresenceModelTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachPresence;
use App\Enums\CoachRole;
use App\Enums\SessionState;
use App\Models\SessionCoach;
use App\Models\TrainingSession;
use App\Models\User;
use App\Support\CoachMoney;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachPresenceModelTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    #[Test]
    public function a_session_line_casts_its_values_and_goes_with_its_session(): void
    {
        $session = $this->training($this->category(), '2026-10-05');
        $line = $this->line($session, $this->coach(), ['presence' => 'present', 'rate' => '1500']);

        $fresh = $line->fresh();
        $this->assertSame(CoachPresence::Present, $fresh->presence);
        $this->assertSame(CoachRole::Head, $fresh->role);
        $this->assertSame('1500.00', $fresh->rate);
        $this->assertTrue($session->coachLines()->whereKey($line->id)->exists());

        $session->delete();
        $this->assertDatabaseMissing('session_coaches', ['id' => $line->id]);
    }

    #[Test]
    public function a_replacement_line_loses_its_link_when_the_replaced_line_goes(): void
    {
        $session = $this->training($this->category(), '2026-10-05');
        $usual = $this->line($session, $this->coach(), ['presence' => 'absent']);
        $stand_in = $this->line($session, $this->coach(), ['presence' => 'present', 'replaces_id' => $usual->id]);
        $this->assertSame($usual->id, $stand_in->replaces->id);

        $usual->delete();
        $this->assertNull($stand_in->fresh()->replaces_id);
    }

    #[Test]
    public function a_coach_on_a_slot_or_a_session_is_in_use(): void
    {
        $u15 = $this->category();
        [$onSlot, $onSession, $free] = [$this->coach(), $this->coach(), $this->coach()];
        $this->slot($u15, 1)->coaches()->attach($onSlot->id, ['role' => 'head', 'rate' => '1800']);
        $this->line($this->training($u15, '2026-10-05'), $onSession);

        $this->assertTrue($onSlot->isInUse());
        $this->assertTrue($onSession->isInUse());
        $this->assertFalse($free->isInUse());
        $this->assertEquals(1800, (float) $onSlot->schedules()->sole()->pivot->rate);
        $this->assertSame(1, $onSession->sessionLines()->count());
    }

    #[Test]
    public function a_planned_session_with_an_answered_coach_line_is_not_unmarked(): void
    {
        $u15 = $this->category();
        $blank = $this->training($u15, '2026-10-05');
        $this->line($blank, $this->coach());
        $answered = $this->training($u15, '2026-10-06');
        $this->line($answered, $this->coach(), ['presence' => 'absent']);

        $this->assertSame([$blank->id], TrainingSession::unmarkedPlanned()->pluck('id')->all());
    }

    #[Test]
    public function prices_are_seen_with_finance_view_and_edited_with_view_and_edit(): void
    {
        $viewer = $this->userWith(['finance' => ['view']]);
        $editor = $this->userWith(['finance' => ['view', 'edit']]);
        $blind = $this->userWith(['finance' => ['edit']]);

        $this->assertTrue(CoachMoney::canSee($viewer));
        $this->assertFalse(CoachMoney::canEdit($viewer));
        $this->assertTrue(CoachMoney::canEdit($editor));
        $this->assertFalse(CoachMoney::canEdit($blind));
        $this->assertFalse(CoachMoney::canSee(null));
    }
}
```

- [ ] **Step 3: Run it to see it fail**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachPresenceModelTest`
Expected: FAIL (`Class "App\Enums\CoachPresence" not found`, or no such table `session_coaches`).

- [ ] **Step 4: Write the migration**

`database/migrations/2026_12_14_200000_create_coach_presence_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Coach presence (coach fees P2): the coaches of each weekly slot, a coach
 * line per session (answered present / absent, price frozen when present),
 * and the old typed coach names already handled by the linking tool.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_coaches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_schedule_id')->constrained('training_schedules')->cascadeOnDelete();
            $table->foreignId('coach_id')->constrained('coaches')->restrictOnDelete();
            $table->string('role', 20)->default('head');
            // Blank = the coach's default_rate.
            $table->decimal('rate', 12, 2)->nullable();
            $table->timestamps();
            $table->unique(['training_schedule_id', 'coach_id'], 'schedule_coaches_slot_coach_unique');
        });

        Schema::create('session_coaches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_session_id')->constrained('training_sessions')->cascadeOnDelete();
            $table->foreignId('coach_id')->constrained('coaches')->restrictOnDelete();
            $table->string('role', 20)->default('head');
            // null = not answered; present | absent.
            $table->string('presence', 10)->nullable();
            // This line stands in for the (absent) line it points to.
            $table->foreignId('replaces_id')->nullable()->constrained('session_coaches')->nullOnDelete();
            // Frozen when the line becomes present; 0 for a volunteer.
            $table->decimal('rate', 12, 2)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at')->nullable();
            $table->timestamps();
            $table->unique(['training_session_id', 'coach_id'], 'session_coaches_session_coach_unique');
            $table->index(['coach_id', 'presence'], 'session_coaches_coach_presence_index');
        });

        Schema::create('coach_name_links', function (Blueprint $table) {
            $table->id();
            // A coach name as typed on old sessions (trimmed).
            $table->string('name', 100)->unique();
            // null = skipped.
            $table->foreignId('coach_id')->nullable()->constrained('coaches')->nullOnDelete();
            $table->decimal('rate', 12, 2)->nullable();
            $table->unsignedInteger('sessions_linked')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coach_name_links');
        Schema::dropIfExists('session_coaches');
        Schema::dropIfExists('schedule_coaches');
    }
};
```

- [ ] **Step 5: Write the enum, models and money gate**

`app/Enums/CoachPresence.php`:

```php
<?php

namespace App\Enums;

/** A coach's answer for one session; null on the line = not answered yet. */
enum CoachPresence: string
{
    case Present = 'present';
    case Absent = 'absent';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
```

`app/Models/SessionCoach.php`:

```php
<?php

namespace App\Models;

use App\Enums\CoachPresence;
use App\Enums\CoachRole;
use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One coach on one training session. `presence` null = not answered. `rate`
 * is the price of this session for this coach, frozen when the line becomes
 * present (see App\Services\Coaches\PresenceRecorder); a replacement line
 * points at the absent line it stands in for (`replaces_id`).
 */
class SessionCoach extends Model
{
    use SerializesClubDates;

    protected $table = 'session_coaches';

    protected $fillable = ['training_session_id', 'coach_id', 'role', 'presence', 'replaces_id', 'rate', 'recorded_by', 'recorded_at'];

    protected function casts(): array
    {
        return [
            'training_session_id' => 'integer',
            'coach_id' => 'integer',
            'replaces_id' => 'integer',
            'role' => CoachRole::class,
            'presence' => CoachPresence::class,
            'rate' => 'decimal:2',
            'recorded_at' => 'datetime',
        ];
    }

    public function trainingSession(): BelongsTo
    {
        return $this->belongsTo(TrainingSession::class, 'training_session_id');
    }

    public function coach(): BelongsTo
    {
        return $this->belongsTo(Coach::class);
    }

    /** The absent line this one stands in for. */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(SessionCoach::class, 'replaces_id');
    }
}
```

`app/Models/CoachNameLink.php`:

```php
<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An old typed coach name the linking tool handled: linked to a coach, or skipped (coach_id null). */
class CoachNameLink extends Model
{
    use SerializesClubDates;

    protected $fillable = ['name', 'coach_id', 'rate', 'sessions_linked', 'created_by'];

    protected function casts(): array
    {
        return ['coach_id' => 'integer', 'rate' => 'decimal:2', 'sessions_linked' => 'integer'];
    }

    public function coach(): BelongsTo
    {
        return $this->belongsTo(Coach::class);
    }
}
```

`app/Support/CoachMoney.php`:

```php
<?php

namespace App\Support;

use App\Models\User;

/** Coach prices are money: seen with Finance → view, changed with Finance → view and edit. */
final class CoachMoney
{
    public static function canSee(?User $user): bool
    {
        return $user !== null && $user->hasPermission('finance', 'view');
    }

    public static function canEdit(?User $user): bool
    {
        return self::canSee($user) && $user->hasPermission('finance', 'edit');
    }
}
```

- [ ] **Step 6: Add the relations and the in-use rules**

In `app/Models/TrainingSchedule.php`, add `use Illuminate\Database\Eloquent\Relations\BelongsToMany;` and:

```php
    /** The coaches of this slot; each generated session copies them (App\Services\Coaches\SlotCoaches). */
    public function coaches(): BelongsToMany
    {
        return $this->belongsToMany(Coach::class, 'schedule_coaches')->withPivot(['role', 'rate'])->withTimestamps();
    }
```

In `app/Models/TrainingSession.php`, add:

```php
    /** The coaches of this session, answered or not. */
    public function coachLines(): HasMany
    {
        return $this->hasMany(SessionCoach::class, 'training_session_id');
    }
```

and replace `scopeUnmarkedPlanned` with:

```php
    /** Planned sessions nobody has marked yet (no player mark, no coach answer): safe to delete and regenerate. */
    public function scopeUnmarkedPlanned(Builder $query): void
    {
        $query->where('state', SessionState::Planned->value)
            ->whereDoesntHave('attendances')
            ->whereDoesntHave('coachLines', fn (Builder $lines) => $lines->whereNotNull('presence'));
    }
```

In `app/Models/Coach.php`, add `use Illuminate\Database\Eloquent\Relations\HasMany;` and:

```php
    /** The weekly slots this coach is on (pivot role, rate). */
    public function schedules(): BelongsToMany
    {
        return $this->belongsToMany(TrainingSchedule::class, 'schedule_coaches')->withPivot(['role', 'rate'])->withTimestamps();
    }

    public function sessionLines(): HasMany
    {
        return $this->hasMany(SessionCoach::class);
    }
```

and replace `isInUse()` with:

```php
    /** On a team (any season), a weekly slot or a session: deactivate instead of deleting. */
    public function isInUse(): bool
    {
        return DB::table('team_coaches')->where('coach_id', $this->id)->exists()
            || DB::table('schedule_coaches')->where('coach_id', $this->id)->exists()
            || DB::table('session_coaches')->where('coach_id', $this->id)->exists();
    }
```

- [ ] **Step 7: Use `CoachMoney` in `CoachController`**

In `app/Http/Controllers/CoachController.php`:
- add `use App\Support\CoachMoney;`;
- in `index()` replace `$money = $viewer->hasPermission('finance', 'view');` with `$money = CoachMoney::canSee($viewer);` and `'canEditMoney' => $this->editsMoney($viewer),` with `'canEditMoney' => CoachMoney::canEdit($viewer),`;
- the in-use flag must follow `isInUse()`. Replace the `$inUse = …` line with:

```php
        $inUse = DB::table('team_coaches')->select('coach_id')
            ->union(DB::table('schedule_coaches')->select('coach_id'))
            ->union(DB::table('session_coaches')->select('coach_id'))
            ->pluck('coach_id')->map(fn ($id) => (int) $id)->flip();
```

- in `validated()` replace `$editsMoney = $this->editsMoney($request->user());` with `$editsMoney = CoachMoney::canEdit($request->user());`;
- delete the private `editsMoney()` method.

- [ ] **Step 8: Run the tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "CoachPresenceModelTest|CoachCrudTest|CoachModelTest|AttendanceSettingsTest|SessionGeneratorTest"`
Expected: PASS.

- [ ] **Step 9: Commit**

```bash
git add database/migrations/2026_12_14_200000_create_coach_presence_tables.php app/Enums/CoachPresence.php app/Models/SessionCoach.php app/Models/CoachNameLink.php app/Support/CoachMoney.php app/Models/TrainingSchedule.php app/Models/TrainingSession.php app/Models/Coach.php app/Http/Controllers/CoachController.php tests/Support/CoachPresenceFixtures.php tests/Feature/Coaches/CoachPresenceModelTest.php
git commit -m "feat(coaches): coach presence tables and models

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Slot coaches flow into sessions

**Files:**
- Create: `app/Services/Coaches/SlotCoaches.php`, `tests/Feature/Coaches/SlotCoachesTest.php`
- Modify: `app/Services/Attendance/SessionGenerator.php`

**Interfaces:**
- Consumes: `TrainingSchedule::coaches()`, `TrainingSession::coachLines()`, `SessionCoach` (Task 1).
- Produces:
  - `SlotCoaches::save(TrainingSchedule $schedule, array $rows, bool $editsMoney): void`. `$rows` is a list of `['coach_id' => int, 'role' => 'head'|'assistant', 'rate' => numeric|null]`.
  - `SlotCoaches::propagate(TrainingSchedule $schedule): void`.
  - `SlotCoaches::copy(array $sessionIds): void`.
  - `SessionGenerator`: every session it inserts gets unanswered lines for the slot's **active** coaches. Sessions that already exist are never touched by the generator.

- [ ] **Step 1: Write the failing tests**

`tests/Feature/Coaches/SlotCoachesTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachRole;
use App\Models\Coach;
use App\Models\SessionCoach;
use App\Services\Attendance\GenerationMarks;
use App\Services\Attendance\SessionGenerator;
use App\Services\Coaches\SlotCoaches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class SlotCoachesTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    #[Test]
    public function generated_sessions_take_the_active_slot_coaches_unanswered(): void
    {
        $u15 = $this->category();
        $slot = $this->slot($u15, 1); // Mondays
        [$head, $assistant, $gone] = [$this->paidCoach(), $this->coach(), $this->coach(['is_active' => false])];
        $slot->coaches()->attach([
            $head->id => ['role' => 'head', 'rate' => '2000'],
            $assistant->id => ['role' => 'assistant'],
            $gone->id => ['role' => 'assistant'],
        ]);

        app(SessionGenerator::class)->forMonth($u15->id, 2026, 10); // 5, 12, 19, 26 October

        $lines = SessionCoach::all();
        $this->assertCount(8, $lines);
        $this->assertEqualsCanonicalizing([$head->id, $assistant->id], $lines->pluck('coach_id')->unique()->values()->all());
        $this->assertTrue($lines->every(fn (SessionCoach $l) => $l->presence === null && $l->rate === null));
        $this->assertSame(CoachRole::Assistant, $lines->firstWhere('coach_id', $assistant->id)->role);
    }

    #[Test]
    public function the_generator_never_touches_sessions_that_already_exist(): void
    {
        $u15 = $this->category();
        $slot = $this->slot($u15, 1);
        app(SessionGenerator::class)->forMonth($u15->id, 2026, 10);

        $slot->coaches()->attach($this->coach()->id, ['role' => 'head']);
        GenerationMarks::forgetCategories($u15->id);
        app(SessionGenerator::class)->forMonth($u15->id, 2026, 10);

        $this->assertSame(0, SessionCoach::count());
    }

    #[Test]
    public function the_range_generation_copies_slot_coaches_too(): void
    {
        $u15 = $this->category();
        $this->slot($u15, 3)->coaches()->attach($this->coach()->id, ['role' => 'head']); // Wednesdays

        app(SessionGenerator::class)->forRange('2026-10-01', '2026-11-30');

        $this->assertSame(\App\Models\TrainingSession::count(), SessionCoach::count());
        $this->assertGreaterThan(0, SessionCoach::count());
    }

    #[Test]
    public function saving_slot_coaches_updates_only_future_sessions_nobody_answered(): void
    {
        $this->travelTo('2026-10-14 10:00');
        $u15 = $this->category();
        $slot = $this->slot($u15, 1);
        [$old, $new] = [$this->coach(), $this->coach()];
        $past = $this->training($u15, '2026-10-12', ['schedule_id' => $slot->id]);
        $future = $this->training($u15, '2026-10-19', ['schedule_id' => $slot->id]);
        $answered = $this->training($u15, '2026-10-14', ['schedule_id' => $slot->id, 'start_time' => '10:00', 'end_time' => '11:00']);
        $this->line($past, $old);
        $this->line($future, $old);
        $this->line($answered, $old, ['presence' => 'absent']);

        app(SlotCoaches::class)->save($slot, [['coach_id' => $new->id, 'role' => 'head', 'rate' => null]], true);

        $this->assertSame([$old->id], $past->coachLines()->pluck('coach_id')->all());
        $this->assertSame([$new->id], $future->coachLines()->pluck('coach_id')->all());
        $this->assertSame([$old->id], $answered->coachLines()->pluck('coach_id')->all());
        $this->assertSame([$new->id], $slot->coaches()->pluck('coaches.id')->all());
    }

    #[Test]
    public function without_finance_edit_the_sent_prices_are_ignored(): void
    {
        $slot = $this->slot($this->category(), 1);
        [$kept, $added] = [$this->paidCoach(), $this->paidCoach()];
        $slot->coaches()->attach($kept->id, ['role' => 'head', 'rate' => '1800']);

        app(SlotCoaches::class)->save($slot, [
            ['coach_id' => $kept->id, 'role' => 'head', 'rate' => '9999'],
            ['coach_id' => $added->id, 'role' => 'assistant', 'rate' => '9999'],
        ], false);

        $rates = $slot->coaches()->get()->mapWithKeys(fn (Coach $c) => [$c->id => $c->pivot->rate]);
        $this->assertEquals(1800, (float) $rates[$kept->id]);
        $this->assertNull($rates[$added->id]);
    }

    #[Test]
    public function with_finance_edit_a_blank_price_means_the_coach_price(): void
    {
        $slot = $this->slot($this->category(), 1);
        $coach = $this->paidCoach();

        app(SlotCoaches::class)->save($slot, [['coach_id' => $coach->id, 'role' => 'head', 'rate' => '']], true);
        $this->assertNull($slot->coaches()->sole()->pivot->rate);

        app(SlotCoaches::class)->save($slot, [['coach_id' => $coach->id, 'role' => 'head', 'rate' => '2500']], true);
        $this->assertEquals(2500, (float) $slot->coaches()->sole()->pivot->rate);
    }
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter SlotCoachesTest`
Expected: FAIL (`Class "App\Services\Coaches\SlotCoaches" not found`, 0 lines generated).

- [ ] **Step 3: Write `SlotCoaches`**

`app/Services/Coaches/SlotCoaches.php`:

```php
<?php

namespace App\Services\Coaches;

use App\Enums\SessionState;
use App\Models\Coach;
use App\Models\SessionCoach;
use App\Models\TrainingSchedule;
use App\Models\TrainingSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The coaches of a weekly slot and how they reach its sessions: a new session
 * copies them (SessionGenerator), and a change reaches the slot's future
 * planned sessions whose lines nobody answered. Past and answered sessions
 * keep their lines.
 */
final class SlotCoaches
{
    /**
     * Saves a slot's coaches. Without Finance edit ($editsMoney false) the sent
     * prices are ignored: a coach already on the slot keeps its price, a new
     * one gets none (= the coach's own price).
     *
     * @param  list<array{coach_id: int|string, role: string, rate?: mixed}>  $rows
     */
    public function save(TrainingSchedule $schedule, array $rows, bool $editsMoney): void
    {
        $current = $schedule->coaches()->get()->mapWithKeys(fn (Coach $c) => [$c->id => $c->pivot->rate]);
        $sync = [];
        foreach ($rows as $row) {
            $coachId = (int) $row['coach_id'];
            $sent = $row['rate'] ?? null;
            $sync[$coachId] = [
                'role' => $row['role'],
                'rate' => $editsMoney ? ($sent === null || $sent === '' ? null : $sent) : ($current[$coachId] ?? null),
            ];
        }

        DB::transaction(function () use ($schedule, $sync) {
            $schedule->coaches()->sync($sync);
            $this->propagate($schedule);
        });
    }

    /** The slot's future planned sessions (today included) whose lines nobody answered take its coaches again. */
    public function propagate(TrainingSchedule $schedule): void
    {
        $sessionIds = TrainingSession::where('schedule_id', $schedule->id)
            ->where('state', SessionState::Planned->value)
            ->where('date', '>=', now()->toDateString())
            ->whereDoesntHave('coachLines', fn (Builder $lines) => $lines->whereNotNull('presence'))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        foreach (array_chunk($sessionIds, 500) as $chunk) {
            SessionCoach::whereIn('training_session_id', $chunk)->delete();
        }
        $this->copy($sessionIds);
    }

    /**
     * Gives each session an unanswered line per active coach of its slot. A
     * line already there stays as it is (unique session + coach).
     *
     * @param  list<int>  $sessionIds
     */
    public function copy(array $sessionIds): void
    {
        $now = now()->toDateTimeString();
        foreach (array_chunk($sessionIds, 500) as $chunk) {
            DB::table('session_coaches')->insertOrIgnoreUsing(
                ['training_session_id', 'coach_id', 'role', 'created_at', 'updated_at'],
                DB::table('training_sessions as s')
                    ->join('schedule_coaches as sc', 'sc.training_schedule_id', '=', 's.schedule_id')
                    ->join('coaches as c', 'c.id', '=', 'sc.coach_id')
                    ->where('c.is_active', true)
                    ->whereIn('s.id', $chunk)
                    ->select(['s.id', 'sc.coach_id', 'sc.role'])
                    ->selectRaw('? as created_at, ? as updated_at', [$now, $now]),
            );
        }
    }
}
```

- [ ] **Step 4: Make the generator copy into the sessions it inserts**

In `app/Services/Attendance/SessionGenerator.php`:
- add `use App\Services\Coaches\SlotCoaches;`;
- add a constructor (the class has none). The default lets `new SessionGenerator()` keep working:

```php
    public function __construct(private readonly SlotCoaches $slotCoaches = new SlotCoaches) {}
```

- in `generate()`, replace the start of the transaction closure:

```php
        return DB::transaction(function () use ($rows, $categoryId, $first, $from, $to, $version) {
            $inserted = $rows === [] ? 0 : DB::table('training_sessions')->insertOrIgnore($rows);
```

with:

```php
        return DB::transaction(function () use ($rows, $categoryId, $first, $from, $to, $version) {
            // insertOrIgnore returns no ids: the sessions it created are this category's
            // generated sessions of the month above the highest id read before it.
            $lastId = (int) DB::table('training_sessions')->max('id');
            $inserted = $rows === [] ? 0 : DB::table('training_sessions')->insertOrIgnore($rows);
            if ($inserted > 0) {
                $this->slotCoaches->copy(DB::table('training_sessions')
                    ->where('id', '>', $lastId)
                    ->where('category_id', $categoryId)
                    ->whereBetween('date', [$from, $to])
                    ->whereNotNull('schedule_id')
                    ->pluck('id')->map(fn ($id) => (int) $id)->all());
            }
```

Leave the rest of the closure (pivot link, `GenerationMarks::mark`, `return $inserted;`) as it is. Then update the class docblock: add one sentence at the end of its first paragraph: `A session it inserts gets its slot's coaches (SlotCoaches::copy); sessions that already exist are left alone.`

- [ ] **Step 5: Run the tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "SlotCoachesTest|SessionGenerator|SessionGenerationMarksTest|AttendanceCalendar"`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Services/Coaches/SlotCoaches.php app/Services/Attendance/SessionGenerator.php tests/Feature/Coaches/SlotCoachesTest.php
git commit -m "feat(coaches): sessions take their weekly slot's coaches

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: Coaches on the weekly plan (settings page)

**Files:**
- Modify: `app/Http/Controllers/AttendanceSettingsController.php`, `resources/js/Pages/Attendance/Settings.vue`, `resources/js/i18n/{ar,fr,en}.json`
- Test: `tests/Feature/Coaches/ScheduleCoachesHttpTest.php`

**Interfaces:**
- Consumes: `SlotCoaches::save()` (Task 2), `CoachMoney` (Task 1).
- Produces:
  - `POST attendance.schedules.store` and `PUT attendance.schedules.update` accept `coaches: [{coach_id, role, rate}]`. Left out of the request = the slot's coaches stay as they are. A coach new to the slot must be active, else the error is `coaches => att.error.coach_inactive`.
  - Settings props:
    - `schedules.*.coaches` = `[{coach_id, role, rate?}]`; `rate` is included only with Finance view.
    - `coachOptions` = `[{value, label, description, active}]`: active coaches plus any coach already on a slot.
    - `canSeeMoney` and `canEditMoney`.

- [ ] **Step 1: Write the failing tests**

`tests/Feature/Coaches/ScheduleCoachesHttpTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Models\TrainingSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class ScheduleCoachesHttpTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function payload(int $categoryId, array $coaches): array
    {
        return ['category_id' => $categoryId, 'weekday' => 2, 'start_time' => '18:00', 'end_time' => '19:30', 'valid_from' => '2026-09-01', 'coaches' => $coaches];
    }

    #[Test]
    public function the_weekly_plan_saves_coaches_and_prices_only_for_finance_editors(): void
    {
        $u15 = $this->category();
        $coach = $this->paidCoach();
        $payload = $this->payload($u15->id, [['coach_id' => $coach->id, 'role' => 'head', 'rate' => '2200']]);

        $this->actingAs($this->userWith(['attendance' => ['view', 'add', 'edit']]))
            ->post(route('attendance.schedules.store'), $payload)->assertSessionHasNoErrors();
        $slot = TrainingSchedule::sole();
        $this->assertNull($slot->coaches()->sole()->pivot->rate);

        $this->actingAs($this->userWith(['attendance' => ['view', 'add', 'edit'], 'finance' => ['view', 'edit']]))
            ->put(route('attendance.schedules.update', $slot), $payload)->assertSessionHasNoErrors();
        $this->assertEquals(2200, (float) $slot->coaches()->sole()->pivot->rate);
    }

    #[Test]
    public function a_new_inactive_coach_is_refused_but_one_already_on_the_slot_stays(): void
    {
        $u15 = $this->category();
        $slot = $this->slot($u15, 2);
        $kept = $this->coach();
        $slot->coaches()->attach($kept->id, ['role' => 'head']);
        $kept->update(['is_active' => false]);
        $inactive = $this->coach(['is_active' => false]);
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('attendance.schedules.update', $slot), $this->payload($u15->id, [
            ['coach_id' => $kept->id, 'role' => 'head'], ['coach_id' => $inactive->id, 'role' => 'assistant'],
        ]))->assertSessionHasErrors(['coaches' => 'att.error.coach_inactive']);

        $this->actingAs($admin)->put(route('attendance.schedules.update', $slot), $this->payload($u15->id, [
            ['coach_id' => $kept->id, 'role' => 'assistant'],
        ]))->assertSessionHasNoErrors();
        $this->assertSame('assistant', $slot->coaches()->sole()->pivot->role);
    }

    #[Test]
    public function an_update_without_coaches_leaves_them(): void
    {
        $u15 = $this->category();
        $slot = $this->slot($u15, 2);
        $slot->coaches()->attach($this->coach()->id, ['role' => 'head']);
        $payload = $this->payload($u15->id, []);
        unset($payload['coaches']);

        $this->actingAs($this->admin())->put(route('attendance.schedules.update', $slot), $payload)->assertSessionHasNoErrors();
        $this->assertSame(1, $slot->coaches()->count());
    }

    #[Test]
    public function the_settings_page_lists_slot_coaches_and_hides_prices_without_finance(): void
    {
        $u15 = $this->category();
        $coach = $this->paidCoach();
        $this->slot($u15, 2)->coaches()->attach($coach->id, ['role' => 'head', 'rate' => '1700']);
        $this->coach(['is_active' => false]); // not offered

        $this->actingAs($this->userWith(['attendance' => ['view', 'edit']]))->get(route('attendance.settings'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Attendance/Settings')
                ->where('schedules.0.coaches.0.coach_id', $coach->id)
                ->where('schedules.0.coaches.0.role', 'head')
                ->missing('schedules.0.coaches.0.rate')
                ->has('coachOptions', 1)
                ->where('canSeeMoney', false));

        $this->actingAs($this->userWith(['attendance' => ['view', 'edit'], 'finance' => ['view']]))->get(route('attendance.settings'))
            ->assertInertia(fn (Assert $page) => $page->where('schedules.0.coaches.0.rate', '1700.00')
                ->where('canSeeMoney', true)->where('canEditMoney', false));
    }
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter ScheduleCoachesHttpTest`
Expected: FAIL (no coaches saved; props missing).

- [ ] **Step 3: Controller**

In `app/Http/Controllers/AttendanceSettingsController.php` add the imports `App\Enums\CoachRole`, `App\Models\Coach`, `App\Services\Coaches\SlotCoaches`, `App\Support\CoachMoney`, `App\Support\UiLang`.

Change `index()` to `public function index(Request $request, GroupBoard $board): Response`. Add `$money = CoachMoney::canSee($request->user());` at its top. Replace the `'schedules' => …` entry with:

```php
            'schedules' => TrainingSchedule::with('coaches:id,name')
                ->orderBy('branch_id')->orderBy('category_id')->orderBy('weekday')->orderBy('start_time')
                ->get(['id', 'branch_id', 'category_id', 'group_id', 'weekday', 'start_time', 'end_time', 'valid_from', 'valid_to'])
                ->map(fn (TrainingSchedule $s) => $s->only(['id', 'branch_id', 'category_id', 'group_id', 'weekday', 'start_time', 'end_time', 'valid_from', 'valid_to']) + [
                    'coaches' => $s->coaches->map(fn (Coach $c) => [
                        'coach_id' => $c->id,
                        'role' => $c->pivot->role,
                        ...($money ? ['rate' => $c->pivot->rate === null ? null : number_format((float) $c->pivot->rate, 2, '.', '')] : []),
                    ])->values()->all(),
                ])->values(),
            // The slot coaches picker: active coaches, plus any coach already on a slot (for its name).
            'coachOptions' => Coach::query()->where('is_active', true)
                ->orWhereIn('id', DB::table('schedule_coaches')->select('coach_id'))
                ->orderBy('name')->get(['id', 'name', 'kind', 'is_active'])
                ->map(fn (Coach $c) => ['value' => $c->id, 'label' => $c->name, 'description' => UiLang::get('coach.kind.'.$c->kind->value), 'active' => $c->is_active])
                ->values(),
            'canSeeMoney' => $money,
            'canEditMoney' => CoachMoney::canEdit($request->user()),
```

Replace `storeSchedule()` and `updateSchedule()` with:

```php
    public function storeSchedule(Request $request, SlotCoaches $slotCoaches): RedirectResponse
    {
        $data = $this->validateSchedule($request);
        $coaches = $this->scheduleCoaches($request, null);
        DB::transaction(function () use ($data, $coaches, $slotCoaches, $request) {
            $schedule = TrainingSchedule::create($data);
            if ($coaches !== null) {
                $slotCoaches->save($schedule, $coaches, CoachMoney::canEdit($request->user()));
            }
        });

        return back()->with('success', 'flash.training_schedule_saved');
    }

    public function updateSchedule(Request $request, TrainingSchedule $schedule, SlotCoaches $slotCoaches): RedirectResponse
    {
        $data = $this->validateSchedule($request, $schedule);
        $coaches = $this->scheduleCoaches($request, $schedule);
        // One transaction: see purgeFuturePlanned().
        DB::transaction(function () use ($schedule, $data, $coaches, $slotCoaches, $request) {
            $schedule->update($data);
            // Sessions of this line nobody marked follow its group: past ones, and moved ones
            // the purge leaves alone. Saved sessions keep their group; their list is their marks.
            TrainingSession::where('schedule_id', $schedule->id)
                ->where('category_id', $schedule->category_id)
                ->whereDoesntHave('attendances')
                ->update(['group_id' => $schedule->group_id]);
            $this->purgeFuturePlanned($schedule);
            // Moved future sessions the purge keeps get the new coaches; purged ones are regenerated with them.
            if ($coaches !== null) {
                $slotCoaches->save($schedule, $coaches, CoachMoney::canEdit($request->user()));
            }
        });

        return back()->with('success', 'flash.training_schedule_saved');
    }
```

Add, next to `validateSchedule()`:

```php
    /**
     * The slot's coaches as sent, or null when the request leaves them out
     * (they stay as they are). A coach new to the slot must be active.
     *
     * @return list<array{coach_id: int|string, role: string, rate?: mixed}>|null
     */
    private function scheduleCoaches(Request $request, ?TrainingSchedule $schedule): ?array
    {
        if (! $request->has('coaches')) {
            return null;
        }
        $rows = $request->validate([
            'coaches' => ['array'],
            'coaches.*.coach_id' => ['required', 'integer', 'distinct', 'exists:coaches,id'],
            'coaches.*.role' => ['required', Rule::enum(CoachRole::class)],
            'coaches.*.rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ])['coaches'] ?? [];

        $kept = $schedule === null ? [] : $schedule->coaches()->pluck('coaches.id')->map(fn ($id) => (int) $id)->all();
        $new = array_diff(array_map(fn (array $row) => (int) $row['coach_id'], $rows), $kept);
        if ($new !== [] && Coach::whereIn('id', $new)->where('is_active', false)->exists()) {
            throw ValidationException::withMessages(['coaches' => 'att.error.coach_inactive']);
        }

        return $rows;
    }
```

- [ ] **Step 4: Settings page**

In `resources/js/Pages/Attendance/Settings.vue`:

1. Import `import SearchableSelect from '@/Components/SearchableSelect.vue';`.
2. Add these props:

```js
    coachOptions: { type: Array, default: () => [] }, // [{ value, label, description, active }]
    canSeeMoney: { type: Boolean, default: false },
    canEditMoney: { type: Boolean, default: false },
```

3. In the `scheduleForm` initial object add `coaches: []` (after `valid_to: ''`).
4. In `editSchedule(s)`, add `coaches: (s.coaches ?? []).map((c) => ({ coach_id: c.coach_id, role: c.role, rate: c.rate ?? '' })),` to the `Object.assign(scheduleForm, { … })` object.
5. In `submitSchedule()`, change the transform to:

```js
    scheduleForm.transform((d) => ({
        ...d, group_id: d.group_id || null, valid_to: d.valid_to || null,
        coaches: d.coaches.map((c) => ({ coach_id: c.coach_id, role: c.role, rate: c.rate === '' ? null : c.rate })),
    }));
```

6. Below the weekly schedule block of the script (after `submitSchedule`), add:

```js
// ---- Coaches of a weekly slot ----
const coachLabel = (id) => props.coachOptions.find((o) => o.value === id)?.label ?? '';
const slotCoachPick = ref('');
const slotCoachChoices = computed(() => props.coachOptions.filter((o) => o.active && !scheduleForm.coaches.some((c) => c.coach_id === o.value)));
function addSlotCoach(id) {
    if (id && !scheduleForm.coaches.some((c) => c.coach_id === id)) {
        scheduleForm.coaches.push({ coach_id: id, role: scheduleForm.coaches.length ? 'assistant' : 'head', rate: '' });
    }
    nextTick(() => { slotCoachPick.value = ''; });
}
const removeSlotCoach = (i) => scheduleForm.coaches.splice(i, 1);
const slotCoachNames = (s) => (s.coaches ?? []).map((c) => coachLabel(c.coach_id)).join(locale.value === 'ar' ? '، ' : ', ');
```

(If `locale` is not yet taken from `useI18n()` in this file, change `const { t } = useI18n();` to `const { t, locale } = useI18n();`.)

7. In the schedule `<form>`, insert before the submit button:

```html
                    <div data-help="set-schedule-coaches" class="w-full space-y-2">
                        <div class="text-xs text-slate-500 dark:text-slate-400">{{ t('att.coaches') }}</div>
                        <div v-for="(c, i) in scheduleForm.coaches" :key="c.coach_id" class="flex flex-wrap items-center gap-2">
                            <span class="min-w-40 text-sm font-medium text-slate-800 dark:text-slate-200">{{ coachLabel(c.coach_id) }}</span>
                            <select v-model="c.role" :aria-label="t('att.coaches')" :class="input">
                                <option v-for="r in ['head', 'assistant']" :key="r" :value="r">{{ t(`comp.coach_${r}`) }}</option>
                            </select>
                            <input v-if="canSeeMoney" v-model="c.rate" type="number" min="0" step="0.01" :disabled="!canEditMoney" :placeholder="t('coach.rate_blank_hint')" :aria-label="t('coach.rate_per_session')" :class="[input, 'w-44']" />
                            <IconButton icon="close" :label="t('att.delete')" variant="danger" plain size="sm" @click="removeSlotCoach(i)" />
                        </div>
                        <SearchableSelect v-model="slotCoachPick" :options="slotCoachChoices" :placeholder="t('att.add_coach')" class="max-w-sm" @update:model-value="addSlotCoach" />
                    </div>
```

8. In the schedules table row, insert after the time `<td>`:

```html
                            <td class="text-slate-600 dark:text-slate-300">{{ slotCoachNames(s) || '—' }}</td>
```

- [ ] **Step 5: i18n keys**

Add to `resources/js/i18n/{en,fr,ar}.json` (alphabetical position):

| Key | en | fr | ar |
|---|---|---|---|
| `att.add_coach` | Add a coach | Ajouter un entraîneur | إضافة مدرب |
| `att.coaches` | Coaches | Entraîneurs | المدربون |
| `att.error.coach_inactive` | This coach is inactive. | Cet entraîneur est désactivé. | هذا المدرب غير نشط. |
| `coach.rate_blank_hint` | Blank = coach's price | Vide = prix de l'entraîneur | فارغ = سعر المدرب |
| `coach.rate_per_session` | Price per session | Prix par séance | سعر الحصة |

Run: `npm run i18n:check` — Expected: no missing or extra keys.

- [ ] **Step 6: Run the tests and build**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "ScheduleCoachesHttpTest|AttendanceSettings|AttendanceScheduleGroupTest"` — Expected: PASS.
Run: `npm run build` — Expected: build succeeds.

- [ ] **Step 7: Commit**

```bash
git add app/Http/Controllers/AttendanceSettingsController.php resources/js/Pages/Attendance/Settings.vue resources/js/i18n/en.json resources/js/i18n/fr.json resources/js/i18n/ar.json tests/Feature/Coaches/ScheduleCoachesHttpTest.php
git commit -m "feat(attendance): coaches on each weekly slot

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Recording coach presence (server)

**Files:**
- Create: `app/Services/Coaches/CoachRates.php`, `app/Services/Coaches/PresenceRecorder.php`, `app/Http/Controllers/SessionCoachController.php`, `tests/Feature/Coaches/SessionCoachPresenceTest.php`
- Modify: `routes/web.php`, `app/Services/Activity/ActivityAction.php`, `app/Http/Controllers/AttendanceController.php`, `app/Http/Controllers/TrainingSessionController.php`, `app/Services/Attendance/MarkRecorder.php`, `app/Http/Requests/SaveAttendanceMarksRequest.php`, `resources/js/i18n/{ar,fr,en}.json`, `tests/Feature/AttendanceSessionTest.php`, `tests/Feature/TrainingSessionUpdateTest.php`

**Interfaces:**
- Consumes: `SessionCoach`, `CoachPresence`, `CoachMoney` (Task 1); `schedule_coaches.rate` (Task 2).
- Produces:
  - `CoachRates::for(TrainingSession $session, Coach $coach, bool $replacement): string`. It returns `'0.00'` for a volunteer. A replacement gets the coach's own `default_rate`. Any other coach gets the slot's price, else `default_rate`, else 0. The value always has 2 decimals.
  - `PresenceRecorder::save(TrainingSession $session, array $lines, ?User $user, bool $editsMoney): void`.
    - `$lines` is the full set: `[['coach_id', 'role', 'presence' => 'present'|'absent'|null, 'replaces_coach_id' => ?int, 'rate' => ?numeric], …]`. Lines left out are removed.
    - Errors, all on `lines`: `att.error.cancelled`, `att.error.coach_future`, `att.error.coach_replacement`, `att.error.coach_inactive`.
  - Route `PUT /attendance/sessions/{session}/coaches`, named `attendance.sessions.coaches`. Its derived right is attendance → edit. It flashes `flash.coach_presence_saved`.
  - `ActivityAction::COACH_PRESENCE_SAVED = 'coach_presence_saved'`.
    - Properties: `['changes' => [['coach', 'from', 'to', 'rate_from', 'rate_to'], …]]`.
    - `from` is `added` for a new line; `to` is `removed` for a line taken out.
  - `attendance.sessions.show` props:
    - `coachLines`: `[{coach_id, name, role, presence, replaces_coach_id, is_paid, rate?}]`. `rate` is sent only with Finance view.
    - `coachOptions`: `[{value, label, description, is_paid}]`, the active coaches plus those already on the session.
    - `legacyCoach`: the old typed text, or null.
    - `future` (bool), `canSeeMoney`, `canEditMoney`.
    - The `lastCoach` prop is removed.
  - Reset clears presence, rate and recorded_* on every line and deletes the replacement lines. Cancel keeps the lines. Delete removes them.
  - The free-text `coach` column is no longer written: marks and the Edit dialog ignore it.

- [ ] **Step 1: Write the failing tests**

`tests/Feature/Coaches/SessionCoachPresenceTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachPresence;
use App\Enums\SessionState;
use App\Models\ActivityLog;
use App\Models\SessionCoach;
use App\Models\TrainingSession;
use App\Services\Activity\ActivityAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class SessionCoachPresenceTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-10-15 12:00');
    }

    private function save(TrainingSession $session, array $lines, ?array $permissions = null)
    {
        $user = $permissions === null ? $this->admin() : $this->userWith($permissions);

        return $this->actingAs($user)->put(route('attendance.sessions.coaches', $session), ['lines' => $lines]);
    }

    #[Test]
    public function present_on_a_past_planned_session_makes_it_held_and_freezes_the_slot_price(): void
    {
        $u15 = $this->category();
        $coach = $this->paidCoach('1500');
        $slot = $this->slot($u15, 1);
        $slot->coaches()->attach($coach->id, ['role' => 'head', 'rate' => '1800']);
        $session = $this->training($u15, '2026-10-12', ['schedule_id' => $slot->id]);
        $this->line($session, $coach);

        $this->save($session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'present']])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.coach_presence_saved');

        $line = $session->coachLines()->sole();
        $this->assertSame(CoachPresence::Present, $line->presence);
        $this->assertSame('1800.00', $line->rate);
        $this->assertNotNull($line->recorded_by);
        $this->assertSame(SessionState::Held, $session->fresh()->state);

        // Frozen: a later slot price change does not move it.
        $slot->coaches()->updateExistingPivot($coach->id, ['rate' => '2500']);
        $this->save($session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'present']]);
        $this->assertSame('1800.00', $session->coachLines()->sole()->rate);
    }

    #[Test]
    public function absent_alone_keeps_the_session_planned_and_has_no_price(): void
    {
        $session = $this->training($this->category(), '2026-10-12');
        $coach = $this->paidCoach();

        $this->save($session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']])->assertSessionHasNoErrors();

        $this->assertSame(SessionState::Planned, $session->fresh()->state);
        $this->assertNull($session->coachLines()->sole()->rate);
    }

    #[Test]
    public function presence_is_refused_before_the_day_and_on_a_cancelled_session(): void
    {
        $u15 = $this->category();
        $coach = $this->coach();
        $future = $this->training($u15, '2026-10-19');
        $cancelled = $this->training($u15, '2026-10-12', ['state' => SessionState::Cancelled]);

        $this->save($future, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'present']])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_future']);
        $this->save($future, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => null]])->assertSessionHasNoErrors();
        $this->assertSame(1, $future->coachLines()->count());

        $this->save($cancelled, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => null]])
            ->assertSessionHasErrors(['lines' => 'att.error.cancelled']);
    }

    #[Test]
    public function a_replacement_stands_in_for_an_absent_coach_at_its_own_price(): void
    {
        $u15 = $this->category();
        [$usual, $standIn, $volunteer] = [$this->paidCoach('1500'), $this->paidCoach('1200'), $this->coach()];
        $slot = $this->slot($u15, 1);
        $slot->coaches()->attach($standIn->id, ['role' => 'assistant', 'rate' => '9000']); // a slot price is not a replacement's price
        $session = $this->training($u15, '2026-10-12', ['schedule_id' => $slot->id]);

        $this->save($session, [
            ['coach_id' => $usual->id, 'role' => 'head', 'presence' => 'absent'],
            ['coach_id' => $standIn->id, 'role' => 'head', 'presence' => 'present', 'replaces_coach_id' => $usual->id],
        ])->assertSessionHasNoErrors();

        $lines = $session->coachLines()->get()->keyBy('coach_id');
        $this->assertSame($lines[$usual->id]->id, $lines[$standIn->id]->replaces_id);
        $this->assertSame('1200.00', $lines[$standIn->id]->rate);
        $this->assertNull($lines[$usual->id]->rate);

        $other = $this->training($u15, '2026-10-13');
        $this->save($other, [
            ['coach_id' => $usual->id, 'role' => 'head', 'presence' => 'absent'],
            ['coach_id' => $volunteer->id, 'role' => 'head', 'presence' => 'present', 'replaces_coach_id' => $usual->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame('0.00', $other->coachLines()->where('coach_id', $volunteer->id)->sole()->rate);
    }

    #[Test]
    public function a_replacement_needs_an_absent_coach_in_the_same_session(): void
    {
        $session = $this->training($this->category(), '2026-10-12');
        [$a, $b] = [$this->coach(), $this->coach()];

        $this->save($session, [
            ['coach_id' => $a->id, 'role' => 'head', 'presence' => 'present'],
            ['coach_id' => $b->id, 'role' => 'head', 'presence' => 'present', 'replaces_coach_id' => $a->id],
        ])->assertSessionHasErrors(['lines' => 'att.error.coach_replacement']);
        $this->assertSame(0, SessionCoach::count());
    }

    #[Test]
    public function the_price_changes_by_hand_only_with_finance_edit_and_leaves_with_presence(): void
    {
        $session = $this->training($this->category(), '2026-10-12');
        $coach = $this->paidCoach('1500');
        $line = ['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'present', 'rate' => '3000'];

        $this->save($session, [$line], ['attendance' => ['view', 'edit']])->assertSessionHasNoErrors();
        $this->assertSame('1500.00', $session->coachLines()->sole()->rate);

        $this->save($session, [$line], ['attendance' => ['view', 'edit'], 'finance' => ['view', 'edit']])->assertSessionHasNoErrors();
        $this->assertSame('3000.00', $session->coachLines()->sole()->rate);

        $this->save($session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']])->assertSessionHasNoErrors();
        $this->assertNull($session->coachLines()->sole()->rate);
    }

    #[Test]
    public function an_inactive_coach_can_stay_on_a_session_but_not_be_added(): void
    {
        $session = $this->training($this->category(), '2026-10-12');
        $kept = $this->coach();
        $this->line($session, $kept);
        $kept->update(['is_active' => false]);
        $inactive = $this->coach(['is_active' => false]);

        $this->save($session, [
            ['coach_id' => $kept->id, 'role' => 'head', 'presence' => 'present'],
            ['coach_id' => $inactive->id, 'role' => 'assistant', 'presence' => null],
        ])->assertSessionHasErrors(['lines' => 'att.error.coach_inactive']);

        $this->save($session, [['coach_id' => $kept->id, 'role' => 'head', 'presence' => 'present']])->assertSessionHasNoErrors();
    }

    #[Test]
    public function saving_logs_what_changed_and_needs_attendance_edit(): void
    {
        $session = $this->training($this->category(), '2026-10-12');
        [$a, $b] = [$this->coach(['name' => 'Walid']), $this->coach(['name' => 'Karim'])];
        $this->line($session, $a);

        $this->save($session, [['coach_id' => $a->id, 'role' => 'head', 'presence' => 'present']], ['attendance' => ['view']])->assertForbidden();

        $this->save($session, [
            ['coach_id' => $a->id, 'role' => 'head', 'presence' => 'present'],
            ['coach_id' => $b->id, 'role' => 'assistant', 'presence' => null],
        ])->assertSessionHasNoErrors();

        $changes = ActivityLog::where('action', ActivityAction::COACH_PRESENCE_SAVED)->sole()->properties['changes'];
        $this->assertSame(['Walid', null, 'present'], [$changes[0]['coach'], $changes[0]['from'], $changes[0]['to']]);
        $this->assertSame(['Karim', 'added', null], [$changes[1]['coach'], $changes[1]['from'], $changes[1]['to']]);
    }

    #[Test]
    public function reset_clears_answers_and_replacements_cancel_keeps_lines_delete_removes_them(): void
    {
        $session = $this->training($this->category(), '2026-10-12', ['state' => SessionState::Held]);
        [$usual, $standIn] = [$this->paidCoach(), $this->coach()];
        $absent = $this->line($session, $usual, ['presence' => 'absent']);
        $this->line($session, $standIn, ['presence' => 'present', 'rate' => '0', 'replaces_id' => $absent->id]);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('attendance.sessions.reset', $session))->assertSessionHasNoErrors();
        $line = $session->coachLines()->sole();
        $this->assertSame([$usual->id, null, null, null], [$line->coach_id, $line->presence, $line->rate, $line->recorded_at]);

        $this->actingAs($admin)->post(route('attendance.sessions.cancel', $session), ['reason' => 'Rain']);
        $this->assertSame(1, $session->coachLines()->count());

        $this->actingAs($admin)->delete(route('attendance.sessions.destroy', $session));
        $this->assertSame(0, SessionCoach::count());
    }

    #[Test]
    public function the_session_page_sends_lines_and_options_with_prices_only_for_finance(): void
    {
        $session = $this->training($this->category(), '2026-10-12', ['coach' => 'Old name']);
        $coach = $this->paidCoach('1500', ['name' => 'Walid']);
        $this->coach(['is_active' => false]);
        $this->line($session, $coach, ['presence' => 'present', 'rate' => '1500']);

        $this->actingAs($this->userWith(['attendance' => ['view', 'edit']]))->get(route('attendance.sessions.show', $session))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Attendance/Session')
                ->where('coachLines.0.name', 'Walid')
                ->where('coachLines.0.presence', 'present')
                ->missing('coachLines.0.rate')
                ->has('coachOptions', 1)
                ->where('legacyCoach', 'Old name')
                ->where('future', false)
                ->missing('lastCoach'));

        $this->actingAs($this->userWith(['attendance' => ['view'], 'finance' => ['view']]))->get(route('attendance.sessions.show', $session))
            ->assertInertia(fn (Assert $page) => $page->where('coachLines.0.rate', '1500.00')->where('canSeeMoney', true));
    }

    #[Test]
    public function marks_and_the_edit_dialog_no_longer_write_the_typed_coach(): void
    {
        $u15 = $this->category();
        $player = $this->player($u15);
        $session = $this->training($u15, '2026-10-12', ['coach' => 'Old name']);
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('attendance.sessions.marks', $session), [
            'coach' => 'Karim', 'marks' => [['player_id' => $player->id, 'status' => 'present']],
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->put(route('attendance.sessions.update', $session), ['coach' => 'Karim', 'title' => 'Speed'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['Old name', 'Speed'], [$session->fresh()->coach, $session->fresh()->title]);
    }
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter SessionCoachPresenceTest`
Expected: FAIL (`Route [attendance.sessions.coaches] not defined`).

- [ ] **Step 3: Write `CoachRates` and `PresenceRecorder`**

`app/Services/Coaches/CoachRates.php`:

```php
<?php

namespace App\Services\Coaches;

use App\Models\Coach;
use App\Models\TrainingSession;
use Illuminate\Support\Facades\DB;

/** The price of one session for one coach, as frozen on a present line. */
final class CoachRates
{
    /**
     * 0 for a volunteer. A replacement is paid its own price (the coach's
     * default). Otherwise the slot's price for that coach, else the coach's.
     */
    public function for(TrainingSession $session, Coach $coach, bool $replacement): string
    {
        if (! $coach->is_paid) {
            return '0.00';
        }
        $rate = null;
        if (! $replacement && $session->schedule_id !== null) {
            $rate = DB::table('schedule_coaches')
                ->where('training_schedule_id', $session->schedule_id)
                ->where('coach_id', $coach->id)
                ->value('rate');
        }

        return number_format((float) ($rate ?? $coach->default_rate ?? 0), 2, '.', '');
    }
}
```

`app/Services/Coaches/PresenceRecorder.php`:

```php
<?php

namespace App\Services\Coaches;

use App\Enums\CoachPresence;
use App\Enums\SessionState;
use App\Models\Coach;
use App\Models\SessionCoach;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves a session's full set of coach lines from the session page; lines
 * left out are removed. Presence is answered on the session day or after,
 * never on a cancelled session, and a coach present on a planned session
 * makes it held. A line's price is frozen when it becomes present
 * (CoachRates); after that it changes only by hand with Finance edit. A
 * volunteer's price is always 0.
 */
final class PresenceRecorder
{
    public function __construct(private readonly CoachRates $rates) {}

    /** @param list<array{coach_id: int|string, role: string, presence?: ?string, replaces_coach_id?: int|string|null, rate?: mixed}> $lines */
    public function save(TrainingSession $session, array $lines, ?User $user, bool $editsMoney): void
    {
        $byCoach = collect($lines)->keyBy(fn (array $line) => (int) $line['coach_id']);
        $existing = $session->coachLines()->with('coach:id,name')->get()->keyBy('coach_id');
        $this->validate($session, $byCoach, $existing);
        $coaches = Coach::whereIn('id', $byCoach->keys())->get()->keyBy('id');

        DB::transaction(function () use ($session, $byCoach, $existing, $coaches, $user, $editsMoney) {
            $changes = [];
            $removed = $existing->except($byCoach->keys()->all());
            foreach ($removed as $line) {
                $changes[] = ['coach' => $line->coach?->name, 'from' => $line->presence?->value, 'to' => 'removed', 'rate_from' => $line->rate, 'rate_to' => null];
            }
            SessionCoach::whereIn('id', $removed->pluck('id'))->delete();

            $saved = [];
            // A replacement points at the line it replaces: those are saved first.
            foreach ($byCoach->sortBy(fn (array $l) => empty($l['replaces_coach_id']) ? 0 : 1) as $coachId => $input) {
                $coach = $coaches[$coachId];
                $line = $existing->get($coachId) ?? new SessionCoach(['training_session_id' => $session->id, 'coach_id' => $coachId]);
                $wasNew = ! $line->exists;
                $oldPresence = $line->presence?->value;
                $oldRate = $line->rate;
                $presence = $input['presence'] ?? null;

                $line->role = $input['role'];
                $line->replaces_id = empty($input['replaces_coach_id']) ? null : $saved[(int) $input['replaces_coach_id']]->id;
                $line->presence = $presence;
                $line->rate = $this->rate($session, $coach, $line, $input, $oldPresence, $editsMoney);
                if ($oldPresence !== $presence) {
                    $line->recorded_by = $user?->id;
                    $line->recorded_at = now();
                }
                $line->save();
                $saved[$coachId] = $line;

                if ($wasNew || $oldPresence !== $presence || (string) $oldRate !== (string) $line->rate) {
                    $changes[] = ['coach' => $coach->name, 'from' => $wasNew ? 'added' : $oldPresence, 'to' => $presence, 'rate_from' => $oldRate, 'rate_to' => $line->rate];
                }
            }

            $anyPresent = $byCoach->contains(fn (array $l) => ($l['presence'] ?? null) === CoachPresence::Present->value);
            if ($anyPresent && $session->state === SessionState::Planned) {
                $session->update(['state' => SessionState::Held]);
            }
            if ($changes !== []) {
                ActivityRecorder::record($user, ActivityAction::COACH_PRESENCE_SAVED, $session, ['changes' => $changes]);
            }
        });
    }

    private function rate(TrainingSession $session, Coach $coach, SessionCoach $line, array $input, ?string $oldPresence, bool $editsMoney): ?string
    {
        if ($line->presence !== CoachPresence::Present) {
            return null;
        }
        if (! $coach->is_paid) {
            return '0.00';
        }
        $sent = $input['rate'] ?? null;
        if ($editsMoney && $sent !== null && $sent !== '') {
            return number_format((float) $sent, 2, '.', '');
        }
        if ($oldPresence === CoachPresence::Present->value && $line->rate !== null) {
            return $line->rate; // frozen
        }

        return $this->rates->for($session, $coach, $line->replaces_id !== null);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $byCoach
     * @param  Collection<int, SessionCoach>  $existing
     */
    private function validate(TrainingSession $session, Collection $byCoach, Collection $existing): void
    {
        if ($session->state === SessionState::Cancelled) {
            throw ValidationException::withMessages(['lines' => 'att.error.cancelled']);
        }
        $new = $byCoach->keys()->diff($existing->keys());
        if ($new->isNotEmpty() && Coach::whereIn('id', $new)->where('is_active', false)->exists()) {
            throw ValidationException::withMessages(['lines' => 'att.error.coach_inactive']);
        }

        $future = $session->date > now()->toDateString();
        $replaced = [];
        foreach ($byCoach as $coachId => $line) {
            $presence = $line['presence'] ?? null;
            if ($presence !== null && $future) {
                throw ValidationException::withMessages(['lines' => 'att.error.coach_future']);
            }
            if (empty($line['replaces_coach_id'])) {
                continue;
            }
            $targetId = (int) $line['replaces_coach_id'];
            $target = $byCoach->get($targetId);
            if ($targetId === $coachId || $target === null || isset($replaced[$targetId])
                || ($target['presence'] ?? null) !== CoachPresence::Absent->value
                || ! empty($target['replaces_coach_id'])
                || $presence !== CoachPresence::Present->value) {
                throw ValidationException::withMessages(['lines' => 'att.error.coach_replacement']);
            }
            $replaced[$targetId] = true;
        }
    }
}
```

- [ ] **Step 4: Controller, route and activity action**

`app/Http/Controllers/SessionCoachController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Enums\CoachPresence;
use App\Enums\CoachRole;
use App\Models\TrainingSession;
use App\Services\Coaches\PresenceRecorder;
use App\Support\CoachMoney;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The session page's coaches block (attendance → edit, like player marks). */
class SessionCoachController extends Controller
{
    public function update(Request $request, TrainingSession $session, PresenceRecorder $recorder): RedirectResponse
    {
        $data = $request->validate([
            'lines' => ['present', 'array'],
            'lines.*.coach_id' => ['required', 'integer', 'distinct', 'exists:coaches,id'],
            'lines.*.role' => ['required', Rule::enum(CoachRole::class)],
            'lines.*.presence' => ['nullable', Rule::enum(CoachPresence::class)],
            'lines.*.replaces_coach_id' => ['nullable', 'integer'],
            'lines.*.rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ]);
        $recorder->save($session, $data['lines'] ?? [], $request->user(), CoachMoney::canEdit($request->user()));

        return back()->with('success', 'flash.coach_presence_saved');
    }
}
```

In `routes/web.php`, import `App\Http\Controllers\SessionCoachController` and add, right after the `attendance.sessions.marks` route:

```php
        Route::put('/attendance/sessions/{session}/coaches', [SessionCoachController::class, 'update'])->name('attendance.sessions.coaches');
```

In `app/Services/Activity/ActivityAction.php`:
- add `const COACH_PRESENCE_SAVED = 'coach_presence_saved';` right after `TRAINING_SESSION_RESET`;
- add `self::COACH_PRESENCE_SAVED,` after `self::TRAINING_SESSION_RESET,` in `ALL` **and** in `AREAS['attendance']`.

- [ ] **Step 5: Session page props, reset, delete, and retire the typed coach**

`app/Http/Controllers/AttendanceController.php`:
- add the imports `App\Models\Coach`, `App\Models\SessionCoach`, `App\Support\CoachMoney`, `App\Support\UiLang`, `Illuminate\Http\Request`;
- change the signature to `public function show(Request $request, TrainingSession $session, Roster $roster, AttendanceStatusCatalog $catalog): Response`;
- in the `'session' => [...]` array, remove `'coach' => $session->coach, ` (keep `moved_from`, `title`, `notes`);
- replace the whole `'lastCoach' => …->value('coach'),` entry with:

```php
            // The coaches block: lines with presence; prices only with Finance → view.
            'coachLines' => $this->coachLines($session, CoachMoney::canSee($request->user())),
            'coachOptions' => Coach::query()->where('is_active', true)
                ->orWhereIn('id', $session->coachLines()->select('coach_id'))
                ->orderBy('name')->get(['id', 'name', 'kind', 'is_paid'])
                ->map(fn (Coach $c) => ['value' => $c->id, 'label' => $c->name, 'description' => UiLang::get('coach.kind.'.$c->kind->value), 'is_paid' => $c->is_paid])
                ->values(),
            // The coach name typed before coach lines existed (read-only history).
            'legacyCoach' => $session->coach,
            'future' => $session->date > now()->toDateString(),
            'canSeeMoney' => CoachMoney::canSee($request->user()),
            'canEditMoney' => CoachMoney::canEdit($request->user()),
```

- add the private method:

```php
    /** @return list<array<string, mixed>> */
    private function coachLines(TrainingSession $session, bool $money): array
    {
        $lines = $session->coachLines()->with('coach:id,name,is_paid')->orderBy('id')->get();
        $coachOfLine = $lines->pluck('coach_id', 'id');

        return $lines->map(fn (SessionCoach $l) => [
            'coach_id' => $l->coach_id,
            'name' => $l->coach->name,
            'role' => $l->role->value,
            'presence' => $l->presence?->value,
            'replaces_coach_id' => $l->replaces_id === null ? null : $coachOfLine->get($l->replaces_id),
            'is_paid' => $l->coach->is_paid,
            ...($money ? ['rate' => $l->rate] : []),
        ])->values()->all();
    }
```

- in `saveMarks()`, replace the recorder call with `$recorder->save($session, $data['marks'], $request->user(), ['title' => $data['title'] ?? null, 'notes' => $data['notes'] ?? null]);`.

`app/Services/Attendance/MarkRecorder.php`: change `private const LOG_FIELDS = ['coach', 'title', 'notes'];` to `private const LOG_FIELDS = ['title', 'notes'];`.

`app/Http/Requests/SaveAttendanceMarksRequest.php`: delete the `'coach' => ['nullable', 'string', 'max:100'],` rule.

`app/Http/Controllers/TrainingSessionController.php`:
- in `update()`:
  - delete the `'coach' => ['sometimes', 'nullable', 'string', 'max:100'],` rule;
  - change `Arr::only($data, ['title', 'coach', 'notes', 'date', 'start_time', 'end_time'])` to `Arr::only($data, ['title', 'notes', 'date', 'start_time', 'end_time'])`;
  - in the docblock, change "Title, coach, notes, date and times can always change" to "Title, notes, date and times can always change (coaches are answered in their own block)".
- in `destroy()`, inside the transaction, before `$session->attendances()->delete();`, add `$session->coachLines()->delete();`;
- replace `reset()` with:

```php
    /** Erases every mark and coach answer and makes the session planned again (a cancelled one too). */
    public function reset(Request $request, TrainingSession $session): RedirectResponse
    {
        DB::transaction(function () use ($session, $request) {
            ActivityRecorder::record($request->user(), ActivityAction::TRAINING_SESSION_RESET, $session, ['marks' => $session->attendances()->count()]);
            $session->attendances()->delete();
            // Like the marks: answers and frozen prices go; a replacement line goes with its answer.
            $session->coachLines()->whereNotNull('replaces_id')->delete();
            $session->coachLines()->update(['presence' => null, 'rate' => null, 'recorded_by' => null, 'recorded_at' => null]);
            $session->update(['state' => SessionState::Planned, 'cancel_reason' => null]);
        });

        return back()->with('success', 'flash.training_session_reset');
    }
```

- [ ] **Step 6: Update the two existing tests that used the typed coach**

`tests/Feature/AttendanceSessionTest.php`:
- rename `an_unsaved_session_shows_the_expected_roster_as_present_with_the_last_coach` to `an_unsaved_session_shows_the_expected_roster_as_present`;
- in it, replace `->where('lastCoach', 'Karim')` with `->missing('lastCoach')`;
- in `marks_are_saved_and_validated`, change `'coach' => 'Karim', 'title' => 'Endurance',` to `'title' => 'Endurance',`.

`tests/Feature/TrainingSessionUpdateTest.php`, in `details_can_always_be_edited_even_after_marks`:
- change `'title' => 'Finishing', 'coach' => 'Karim', 'notes' => 'Wet pitch',` to `'title' => 'Finishing', 'notes' => 'Wet pitch',`;
- change the first assertion to:

```php
        $this->assertSame(['Finishing', 'Wet pitch', '2026-10-06', '17:00', '18:30', '2026-10-05'],
            [$fresh->title, $fresh->notes, $fresh->date, $fresh->start_time, $fresh->end_time, $fresh->moved_from]);
```

- change the expected fields list to `['date', 'end_time', 'moved_from', 'notes', 'start_time', 'title']`.

- [ ] **Step 7: i18n keys**

| Key | en | fr | ar |
|---|---|---|---|
| `activity.action.coach_presence_saved` | Coach presence saved | Présence des entraîneurs enregistrée | حفظ حضور المدربين |
| `att.error.coach_future` | Coach presence is recorded on the session day or after. | La présence des entraîneurs se note le jour de la séance ou après. | يُسجَّل حضور المدرب يوم الحصة أو بعده. |
| `att.error.coach_replacement` | A replacement needs an absent coach of this session. | Un remplaçant suppose un entraîneur absent de cette séance. | التعويض يتطلب مدربًا غائبًا عن هذه الحصة. |
| `flash.coach_presence_saved` | Coaches saved. | Entraîneurs enregistrés. | تم حفظ المدربين. |

Run: `npm run i18n:check` — Expected: clean.

- [ ] **Step 8: Run the tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "SessionCoachPresenceTest|AttendanceSessionTest|TrainingSessionUpdateTest|AttendanceSessionDeleteTest|AttendanceSessionBranchTest|TrainingSession|Activity"`
Expected: PASS.

- [ ] **Step 9: Commit**

```bash
git add app/Services/Coaches/CoachRates.php app/Services/Coaches/PresenceRecorder.php app/Http/Controllers/SessionCoachController.php routes/web.php app/Services/Activity/ActivityAction.php app/Http/Controllers/AttendanceController.php app/Http/Controllers/TrainingSessionController.php app/Services/Attendance/MarkRecorder.php app/Http/Requests/SaveAttendanceMarksRequest.php resources/js/i18n/en.json resources/js/i18n/fr.json resources/js/i18n/ar.json tests/Feature/Coaches/SessionCoachPresenceTest.php tests/Feature/AttendanceSessionTest.php tests/Feature/TrainingSessionUpdateTest.php
git commit -m "feat(attendance): record coach presence on a session

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 5: Coaches block on the session page, session sheet and help

**Files:**
- Create: `resources/js/Pages/Attendance/Partials/SessionCoaches.vue`, `tests/Feature/Coaches/SessionSheetCoachesTest.php`
- Modify: `resources/js/Pages/Attendance/Session.vue`, `app/Http/Controllers/AttendanceSheetController.php`, `resources/js/i18n/{ar,fr,en}.json`, `resources/help/{ar,fr,en}/attendance/take-attendance.md`

**Interfaces:**
- Consumes: the props and the `attendance.sessions.coaches` route from Task 4; `att.coaches`, `att.add_coach`, `coach.rate_per_session` (Task 3).
- Produces:
  - The session page shows a coaches block (`data-help="att-coach"`, kept for the help shots) in the side panel, above the title.
  - The Edit dialog no longer has a coach field.
  - The session sheet PDF's coach line lists the present and unanswered coach lines, head coaches first. With no line, it falls back to the old typed name.

- [ ] **Step 1: Write the failing sheet test**

`tests/Feature/Coaches/SessionSheetCoachesTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Models\TrainingSession;
use App\Services\Pdf\PdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class SessionSheetCoachesTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    private function sheetHtml(TrainingSession $session): string
    {
        $seen = new \ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('stream')->once()->andReturnUsing(function (string $html) use ($seen) {
                $seen['html'] = $html;

                return response('pdf');
            });
        });
        $this->actingAs($this->admin())->get(route('attendance.sheets.session', $session))->assertOk();

        return $seen['html'];
    }

    #[Test]
    public function the_session_sheet_prints_the_coach_lines_and_falls_back_to_the_typed_name(): void
    {
        $u15 = $this->category();
        $withLines = $this->training($u15, '2026-10-05', ['coach' => 'Old name']);
        $this->line($withLines, $this->coach(['name' => 'Karim']), ['role' => 'assistant']);
        $this->line($withLines, $this->coach(['name' => 'Walid']));
        $this->line($withLines, $this->coach(['name' => 'Absent One']), ['presence' => 'absent']);
        $typedOnly = $this->training($u15, '2026-10-06', ['coach' => 'Typed Coach']);

        $html = $this->sheetHtml($withLines);
        $this->assertStringContainsString('Walid, Karim', $html);
        $this->assertStringNotContainsString('Absent One', $html);
        $this->assertStringNotContainsString('Old name', $html);

        $this->assertStringContainsString('Typed Coach', $this->sheetHtml($typedOnly));
    }
}
```

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter SessionSheetCoachesTest` — Expected: FAIL (the sheet prints `Old name`).

- [ ] **Step 2: Session sheet reads the lines**

In `app/Http/Controllers/AttendanceSheetController.php`, add `use App\Enums\CoachPresence;` and `use App\Models\SessionCoach;`. In `session()`, replace `'coach' => $session->coach,` with:

```php
                // Who coaches it: present or not-yet-answered lines, head coaches first; else the old typed name.
                'coach' => $session->coachLines()->with('coach:id,name')->get()
                    ->reject(fn (SessionCoach $l) => $l->presence === CoachPresence::Absent)
                    ->sortBy(fn (SessionCoach $l) => ($l->role->value === 'head' ? 0 : 1) * 1_000_000_000 + $l->id)
                    ->map(fn (SessionCoach $l) => $l->coach->name)
                    ->implode(', ') ?: $session->coach,
```

Run the test again — Expected: PASS.

- [ ] **Step 3: The coaches block component**

`resources/js/Pages/Attendance/Partials/SessionCoaches.vue`:

```vue
<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import IconButton from '@/Components/IconButton.vue';
import InputError from '@/Components/InputError.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';

const props = defineProps({
    sessionId: { type: Number, required: true },
    lines: { type: Array, default: () => [] }, // [{ coach_id, name, role, presence, replaces_coach_id, is_paid, rate? }]
    coachOptions: { type: Array, default: () => [] }, // [{ value, label, description, is_paid }]
    legacyCoach: { type: String, default: null },
    editable: { type: Boolean, default: false },
    future: { type: Boolean, default: false },
    canSeeMoney: { type: Boolean, default: false },
    canEditMoney: { type: Boolean, default: false },
});
const { t } = useI18n();
const page = usePage();
const tr = (e) => (typeof e === 'string' && e.startsWith('att.') ? t(e) : e);
const error = computed(() => page.props.errors?.lines);
const input = 'rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';

const clone = (list) => list.map((l) => ({ ...l, rate: l.rate ?? '' }));
const rows = ref(clone(props.lines));
watch(() => props.lines, (list) => (rows.value = clone(list)));
const key = (list) => JSON.stringify(list.map((l) => [l.coach_id, l.role, l.presence ?? null, l.replaces_coach_id ?? null, l.rate === '' || l.rate == null ? null : Number(l.rate)]));
const unsaved = computed(() => key(rows.value) !== key(clone(props.lines)));

const option = (id) => props.coachOptions.find((o) => o.value === id);
const nameOf = (id) => rows.value.find((r) => r.coach_id === id)?.name ?? '';
const free = computed(() => props.coachOptions.filter((o) => !rows.value.some((r) => r.coach_id === o.value)));
const isReplaced = (row) => rows.value.some((r) => r.replaces_coach_id === row.coach_id);
const dropReplacement = (row) => (rows.value = rows.value.filter((r) => r.replaces_coach_id !== row.coach_id));

const addPick = ref('');
function add(id) {
    const o = option(id);
    if (o) rows.value.push({ coach_id: o.value, name: o.label, role: rows.value.length ? 'assistant' : 'head', presence: null, replaces_coach_id: null, is_paid: o.is_paid, rate: '' });
    nextTick(() => (addPick.value = ''));
}
function remove(row) {
    dropReplacement(row);
    rows.value = rows.value.filter((r) => r !== row);
}
function setPresence(row, presence) {
    row.presence = row.presence === presence ? null : presence;
    if (row.presence !== 'absent') dropReplacement(row);
    if (row.presence !== 'present') row.rate = '';
}

// "Replaced by": the line becomes absent and the chosen coach is added, present, standing in for it.
const replacing = ref(null);
const replacePick = ref('');
function replace(id) {
    const o = option(id);
    const target = rows.value.find((r) => r.coach_id === replacing.value);
    if (o && target) {
        target.presence = 'absent';
        target.rate = '';
        dropReplacement(target);
        rows.value.push({ coach_id: o.value, name: o.label, role: target.role, presence: 'present', replaces_coach_id: target.coach_id, is_paid: o.is_paid, rate: '' });
    }
    replacing.value = null;
    nextTick(() => (replacePick.value = ''));
}

const saving = ref(false);
function save() {
    router.put(route('attendance.sessions.coaches', props.sessionId), {
        lines: rows.value.map((r) => ({
            coach_id: r.coach_id, role: r.role, presence: r.presence, replaces_coach_id: r.replaces_coach_id,
            ...(props.canEditMoney && r.rate !== '' ? { rate: r.rate } : {}),
        })),
    }, { preserveScroll: true, onStart: () => (saving.value = true), onFinish: () => (saving.value = false) });
}

const chip = (on, tone) => (on
    ? (tone === 'present' ? 'bg-emerald-600 text-white' : 'bg-rose-600 text-white')
    : 'bg-slate-100 text-slate-500 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-400 dark:hover:bg-slate-700');
</script>

<template>
    <div data-help="att-coach" class="space-y-2">
        <div class="flex items-center justify-between gap-2">
            <span class="text-sm font-semibold text-slate-800 dark:text-slate-200">{{ t('att.coaches') }}</span>
            <span v-if="unsaved" class="text-xs text-amber-700 dark:text-amber-300">{{ t('coach.unsaved') }}</span>
        </div>
        <p v-if="!rows.length && legacyCoach" class="text-sm text-slate-500 dark:text-slate-400">{{ t('coach.legacy_name', { name: legacyCoach }) }}</p>
        <p v-if="future && editable" class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.future_hint') }}</p>
        <ul class="space-y-2">
            <li v-for="row in rows" :key="row.coach_id" class="rounded-lg p-2 ring-1 ring-slate-200 dark:ring-slate-700">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-sm font-medium text-slate-900 dark:text-slate-100">{{ row.name }}</span>
                    <IconButton v-if="editable" icon="close" :label="t('att.delete')" variant="danger" plain size="sm" @click="remove(row)" />
                </div>
                <p v-if="row.replaces_coach_id" class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.replaces', { name: nameOf(row.replaces_coach_id) }) }}</p>
                <div class="mt-1 flex flex-wrap items-center gap-1">
                    <select v-model="row.role" :disabled="!editable" :aria-label="t('att.coaches')" :class="[input, 'py-1']">
                        <option v-for="r in ['head', 'assistant']" :key="r" :value="r">{{ t(`comp.coach_${r}`) }}</option>
                    </select>
                    <template v-if="!row.replaces_coach_id">
                        <button type="button" :disabled="!editable || future" class="rounded-md px-2 py-1 text-xs font-semibold disabled:opacity-50" :class="chip(row.presence === 'present', 'present')" @click="setPresence(row, 'present')">{{ t('coach.presence.present') }}</button>
                        <button type="button" :disabled="!editable || future" class="rounded-md px-2 py-1 text-xs font-semibold disabled:opacity-50" :class="chip(row.presence === 'absent', 'absent')" @click="setPresence(row, 'absent')">{{ t('coach.presence.absent') }}</button>
                        <button v-if="editable && !future && !isReplaced(row)" type="button" class="rounded-md px-2 py-1 text-xs text-primary-700 hover:underline dark:text-primary-300" @click="replacing = row.coach_id">{{ t('coach.replaced_by') }}</button>
                    </template>
                    <input v-if="canSeeMoney && row.is_paid && row.presence === 'present'" v-model="row.rate" type="number" min="0" step="0.01" :disabled="!editable || !canEditMoney" :placeholder="t('coach.rate_per_session')" :aria-label="t('coach.rate_per_session')" :class="[input, 'w-28 py-1']" />
                </div>
                <SearchableSelect v-if="replacing === row.coach_id" v-model="replacePick" :options="free" :placeholder="t('coach.replaced_by')" class="mt-2" @update:model-value="replace" />
            </li>
        </ul>
        <SearchableSelect v-if="editable" v-model="addPick" :options="free" :placeholder="t('att.add_coach')" @update:model-value="add" />
        <InputError :message="tr(error)" />
        <button v-if="editable" type="button" :disabled="saving || !unsaved" class="w-full rounded-lg px-4 py-2 text-sm font-semibold text-primary-700 ring-1 ring-primary-200 hover:bg-primary-50 disabled:opacity-50 dark:text-primary-300 dark:ring-primary-500/30 dark:hover:bg-slate-800" @click="save">{{ t('coach.save_presence') }}</button>
    </div>
</template>
```

- [ ] **Step 4: Wire it into `Session.vue`**

In `resources/js/Pages/Attendance/Session.vue`:
1. Import the component: `import SessionCoaches from './Partials/SessionCoaches.vue';`.
2. In `defineProps`, replace `lastCoach: { type: String, default: null },` with:

```js
    coachLines: { type: Array, default: () => [] },
    coachOptions: { type: Array, default: () => [] },
    legacyCoach: { type: String, default: null },
    future: { type: Boolean, default: false },
    canSeeMoney: { type: Boolean, default: false },
    canEditMoney: { type: Boolean, default: false },
```

3. Change the `const log = reactive({ coach: …, title: …, notes: … });` line to `const log = reactive({ title: props.session.title ?? '', notes: props.session.notes ?? '' });`.
4. Remove the coach from the Edit dialog:
   - drop `coach: '',` from the `editForm` initial object;
   - drop `coach: log.coach, ` from the `Object.assign(editForm, …)` in the function that opens the dialog;
   - drop `coach: d.coach || null, ` from the `out` object in `editPayload`;
   - drop `coach: editForm.coach, ` from the `Object.assign(log, …)` in the success handler;
   - delete the template line `<label class="block text-sm">{{ t('att.coach') }}<input v-model="editForm.coach" … /></label>`.
5. In the side panel `<section>`, replace the line `<label data-help="att-coach" class="block text-sm">{{ t('att.coach') }}<input v-model="log.coach" … /></label>` with:

```html
                <SessionCoaches :session-id="session.id" :lines="coachLines" :coach-options="coachOptions" :legacy-coach="legacyCoach" :editable="editable" :future="future" :can-see-money="canSeeMoney" :can-edit-money="canEditMoney" />
                <hr class="border-slate-200 dark:border-slate-800" />
```

Then search the file for `log.coach`, `editForm.coach` and `lastCoach`. Expected: no match.

- [ ] **Step 5: i18n keys**

| Key | en | fr | ar |
|---|---|---|---|
| `coach.future_hint` | Presence is recorded on the session day or after. | La présence se note le jour de la séance ou après. | يُسجَّل الحضور يوم الحصة أو بعده. |
| `coach.legacy_name` | Typed before: {name} | Saisi avant : {name} | مكتوب سابقًا: {name} |
| `coach.presence.absent` | Absent | Absent | غائب |
| `coach.presence.none` | Not answered | Sans réponse | بدون إجابة |
| `coach.presence.present` | Present | Présent | حاضر |
| `coach.replaced_by` | Replaced by | Remplacé par | عوّضه |
| `coach.replaces` | Replaces {name} | Remplace {name} | يعوّض {name} |
| `coach.save_presence` | Save coaches | Enregistrer les entraîneurs | حفظ المدربين |
| `coach.unsaved` | Not saved | Non enregistré | غير محفوظ |

Run: `npm run i18n:check` — Expected: clean.

- [ ] **Step 6: Help Center sentence (ar/fr/en twins)**

In `resources/help/en/attendance/take-attendance.md`, replace:
`In the “Coach” field, the app wrote the previous session's coach. Correct it if it changed. Click “Save”.`
with:
`In the “Coaches” box, the session's coaches come from the weekly plan. Click “Present” or “Absent” for each one, then “Save coaches”. Then click “Save”.`

In `resources/help/fr/attendance/take-attendance.md`, replace:
`Dans le champ « Entraîneur », l'application a écrit l'entraîneur de la séance précédente. Corrigez-le s'il a changé. Cliquez sur « Enregistrer ».`
with:
`Dans le cadre « Entraîneurs », les entraîneurs de la séance viennent du planning hebdomadaire. Cliquez sur « Présent » ou « Absent » pour chacun, puis sur « Enregistrer les entraîneurs ». Cliquez ensuite sur « Enregistrer ».`

In `resources/help/ar/attendance/take-attendance.md`, replace:
`في خانة «المدرب»، كتب التطبيق مدرب الحصة السابقة. صحّحه إن تغيّر. اضغط «حفظ».`
with:
`في إطار «المدربون»، يأتي مدربو الحصة من البرنامج الأسبوعي. اضغط «حاضر» أو «غائب» لكل واحد، ثم «حفظ المدربين». ثم اضغط «حفظ».`

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter Help` — Expected: PASS.

- [ ] **Step 7: Build and run the session tests**

Run: `npm run build` — Expected: success.
Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "SessionSheetCoachesTest|AttendanceSessionSheetPdfTest|AttendanceSessionTest|SessionCoachPresenceTest"` — Expected: PASS.

- [ ] **Step 8: Commit**

```bash
git add resources/js/Pages/Attendance/Partials/SessionCoaches.vue resources/js/Pages/Attendance/Session.vue app/Http/Controllers/AttendanceSheetController.php resources/js/i18n/en.json resources/js/i18n/fr.json resources/js/i18n/ar.json resources/help/en/attendance/take-attendance.md resources/help/fr/attendance/take-attendance.md resources/help/ar/attendance/take-attendance.md tests/Feature/Coaches/SessionSheetCoachesTest.php
git commit -m "feat(attendance): coaches block on the session page

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 6: A hand-added session picks its coaches

**Files:**
- Modify: `app/Http/Controllers/TrainingSessionController.php`, `app/Http/Controllers/AttendanceCalendarController.php`, `resources/js/Pages/Attendance/Index.vue`, `resources/js/Pages/Attendance/Partials/AddSessionModal.vue`
- Test: `tests/Feature/Coaches/HandAddedSessionCoachesTest.php`

**Interfaces:**
- Consumes: `SessionCoach` (Task 1); `att.add_coach`, `att.coaches` (Task 3).
- Produces:
  - `POST attendance.sessions.store` accepts `coaches: [{coach_id, role}]`. Each coach must be active; the error goes on `coaches.N.coach_id`. The coaches are saved as unanswered lines.
  - The calendar has an optional prop `coachOptions` (`[{value, label, description}]`, active coaches only). It loads together with the add-session dialog's other optional props.

- [ ] **Step 1: Write the failing tests**

`tests/Feature/Coaches/HandAddedSessionCoachesTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Models\SessionCoach;
use App\Models\TrainingSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class HandAddedSessionCoachesTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    private function store(array $coaches)
    {
        return $this->actingAs($this->admin())->post(route('attendance.sessions.store'), [
            'category_id' => $this->category()->id, 'kind' => 'extra', 'date' => '2026-10-10', 'start_time' => '09:00', 'end_time' => '10:30',
            'coaches' => $coaches,
        ]);
    }

    #[Test]
    public function an_extra_session_is_created_with_its_coaches_unanswered(): void
    {
        [$head, $assistant] = [$this->coach(), $this->coach()];

        $this->store([['coach_id' => $head->id, 'role' => 'head'], ['coach_id' => $assistant->id, 'role' => 'assistant']])
            ->assertSessionHasNoErrors();

        $lines = TrainingSession::sole()->coachLines()->orderBy('coach_id')->get();
        $this->assertSame([$head->id, $assistant->id], $lines->pluck('coach_id')->all());
        $this->assertSame(['head', 'assistant'], $lines->map(fn (SessionCoach $l) => $l->role->value)->all());
        $this->assertTrue($lines->every(fn (SessionCoach $l) => $l->presence === null));
    }

    #[Test]
    public function an_inactive_coach_cannot_be_picked(): void
    {
        $this->store([['coach_id' => $this->coach(['is_active' => false])->id, 'role' => 'head']])
            ->assertSessionHasErrors('coaches.0.coach_id');
        $this->assertSame(0, TrainingSession::count());
    }

    #[Test]
    public function the_calendar_sends_coach_options_only_when_asked(): void
    {
        $this->coach(['name' => 'Walid']);
        $this->coach(['is_active' => false]);
        $user = $this->admin();
        $page = $this->actingAs($user)->get(route('attendance.index'))->viewData('page');
        $this->assertArrayNotHasKey('coachOptions', $page['props']);

        $props = $this->actingAs($user)->get(route('attendance.index'), [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $page['version'],
            'X-Inertia-Partial-Component' => 'Attendance/Index',
            'X-Inertia-Partial-Data' => 'coachOptions',
        ])->assertOk()->json('props');

        $this->assertSame(['Walid'], array_column($props['coachOptions'], 'label'));
    }
}
```

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter HandAddedSessionCoachesTest` — Expected: FAIL.

- [ ] **Step 2: Server**

In `app/Http/Controllers/TrainingSessionController.php`, in `store()`:
- add the imports `App\Enums\CoachRole` and `App\Models\SessionCoach`;
- add to the validation rules:

```php
            // The coaches of a hand-added session (regular ones take their weekly slot's).
            'coaches' => ['nullable', 'array'],
            'coaches.*.coach_id' => ['required', 'integer', 'distinct', Rule::exists('coaches', 'id')->where('is_active', true)],
            'coaches.*.role' => ['required', Rule::enum(CoachRole::class)],
```

- change `TrainingSession::create(Arr::except($data, 'category_ids') + ['state' => SessionState::Planned])` to `TrainingSession::create(Arr::except($data, ['category_ids', 'coaches']) + ['state' => SessionState::Planned])`;
- right after `$session->categories()->syncWithoutDetaching($categoryIds);` add:

```php
                foreach ($data['coaches'] ?? [] as $row) {
                    SessionCoach::create(['training_session_id' => $session->id, 'coach_id' => (int) $row['coach_id'], 'role' => $row['role']]);
                }
```

In `app/Http/Controllers/AttendanceCalendarController.php`, add the imports `App\Models\Coach` and `App\Support\UiLang`. Next to the `'groups' => Inertia::optional(...)` entry, add:

```php
            // The add-session dialog's coaches picker: optional too, fetched with the three above.
            'coachOptions' => Inertia::optional(fn () => Coach::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'kind'])
                ->map(fn (Coach $c) => ['value' => $c->id, 'label' => $c->name, 'description' => UiLang::get('coach.kind.'.$c->kind->value)])->values()),
```

- [ ] **Step 3: Calendar page and dialog**

`resources/js/Pages/Attendance/Index.vue`:
- add the prop `coachOptions: { type: Array, default: null }, // add-session dialog: active coaches (optional prop, loaded with playerStatuses)`;
- in `openCreate`, change `only: ['playerStatuses', 'rosterStatusIds', 'groups']` to `only: ['playerStatuses', 'rosterStatusIds', 'groups', 'coachOptions']`;
- on `<AddSessionModal …>` add `:coach-options="coachOptions ?? []"`.

`resources/js/Pages/Attendance/Partials/AddSessionModal.vue`:
- import `SearchableSelect` from `@/Components/SearchableSelect.vue`, and add `nextTick` and `ref` to the `vue` import if they are missing;
- add the prop `coachOptions: { type: Array, default: () => [] }, // [{ value, label, description }]`;
- add `coaches: []` to the `useForm({...})` initial object;
- in the `.transform((d) => ({ … }))`, add `coaches: d.coaches.map(({ coach_id, role }) => ({ coach_id, role })),`;
- add to the script:

```js
// ---- Coaches of the new session ----
const coachPick = ref('');
const coachLabel = (id) => props.coachOptions.find((o) => o.value === id)?.label ?? '';
const coachChoices = computed(() => props.coachOptions.filter((o) => !form.coaches.some((c) => c.coach_id === o.value)));
function addCoach(id) {
    if (id && !form.coaches.some((c) => c.coach_id === id)) form.coaches.push({ coach_id: id, role: form.coaches.length ? 'assistant' : 'head' });
    nextTick(() => { coachPick.value = ''; });
}
```

- in the template, insert before the submit buttons:

```html
            <div class="space-y-2 text-sm">
                <div>{{ t('att.coaches') }}</div>
                <div v-for="(c, i) in form.coaches" :key="c.coach_id" class="flex items-center gap-2">
                    <span class="flex-1 font-medium text-slate-800 dark:text-slate-200">{{ coachLabel(c.coach_id) }}</span>
                    <select v-model="c.role" :aria-label="t('att.coaches')" class="rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900">
                        <option v-for="r in ['head', 'assistant']" :key="r" :value="r">{{ t(`comp.coach_${r}`) }}</option>
                    </select>
                    <button type="button" class="text-xs text-rose-600 hover:underline dark:text-rose-400" @click="form.coaches.splice(i, 1)">{{ t('att.delete') }}</button>
                </div>
                <SearchableSelect v-model="coachPick" :options="coachChoices" :placeholder="t('att.add_coach')" @update:model-value="addCoach" />
            </div>
```

- [ ] **Step 4: Run the tests and build**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "HandAddedSessionCoachesTest|AttendanceCalendar|TrainingSession"` — Expected: PASS.
Run: `npm run build` — Expected: success.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/TrainingSessionController.php app/Http/Controllers/AttendanceCalendarController.php resources/js/Pages/Attendance/Index.vue resources/js/Pages/Attendance/Partials/AddSessionModal.vue tests/Feature/Coaches/HandAddedSessionCoachesTest.php
git commit -m "feat(attendance): a hand-added session picks its coaches

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 7: Coach page

**Files:**
- Create: `app/Services/Coaches/CoachSessions.php`, `resources/js/Pages/Coaches/Show.vue`, `tests/Feature/Coaches/CoachPageTest.php`
- Modify: `app/Http/Controllers/CoachController.php`, `routes/web.php`, `resources/js/Pages/Coaches/Index.vue`, `resources/js/i18n/{ar,fr,en}.json`

**Interfaces:**
- Consumes: `Coach::schedules()`, `SessionCoach::trainingSession()`/`replaces()`, `CoachMoney` (Task 1).
- Produces:
  - Route `GET /coaches/{coach}`, named `coaches.show` (coaches → view). Query `from`, `to` (`Y-m-d`); the default is the current season.
  - Props:
    - `coach`
    - `slots`: `[{id, where, weekday, time, role, rate?}]`
    - `teams`: `[{id, name, role}]`, this season
    - `range`: `{from, to}`
    - `sessions`: `[{session_id, date, time, where, kind, state, role, presence, replaces, counted, rate?}]`, oldest first
    - `totals`: `{counted, absent, replacements, unanswered}`
    - `unanswered`: past, not cancelled, no answer; newest first, at most 100
    - `canSeeMoney`
  - `CoachSessions::inRange(Coach, string $from, string $to, bool $money): array`, `unanswered(Coach): array`, `slots(Coach, bool $money): array`, `static totals(array $rows): array`.

- [ ] **Step 1: Write the failing tests**

`tests/Feature/Coaches/CoachPageTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachPageTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-10-20 12:00');
    }

    #[Test]
    public function the_coach_page_lists_the_sessions_of_the_range_and_what_counts(): void
    {
        $u15 = $this->category();
        $coach = $this->paidCoach('1500');
        $usual = $this->coach(['name' => 'Usual']);
        $held = $this->training($u15, '2026-10-05', ['state' => SessionState::Held]);
        $absent = $this->training($u15, '2026-10-12', ['state' => SessionState::Held]);
        $standIn = $this->training($u15, '2026-10-13', ['state' => SessionState::Held]);
        $open = $this->training($u15, '2026-10-14');
        $outside = $this->training($u15, '2026-08-01', ['state' => SessionState::Held]);
        $this->line($held, $coach, ['presence' => 'present', 'rate' => '1500']);
        $this->line($absent, $coach, ['presence' => 'absent']);
        $replaced = $this->line($standIn, $usual, ['presence' => 'absent']);
        $this->line($standIn, $coach, ['presence' => 'present', 'rate' => '1500', 'replaces_id' => $replaced->id]);
        $this->line($open, $coach);
        $this->line($outside, $coach, ['presence' => 'present', 'rate' => '1500']);

        $this->actingAs($this->userWith(['coaches' => ['view']]))
            ->get(route('coaches.show', ['coach' => $coach->id, 'from' => '2026-10-01', 'to' => '2026-10-31']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Coaches/Show')
                ->has('sessions', 4)
                ->where('sessions.0.session_id', $held->id)
                ->where('sessions.0.counted', true)
                ->missing('sessions.0.rate')
                ->where('sessions.2.replaces', 'Usual')
                ->where('totals', ['counted' => 2, 'absent' => 1, 'replacements' => 1, 'unanswered' => 1])
                ->has('unanswered', 1)
                ->where('unanswered.0.session_id', $open->id)
                ->where('canSeeMoney', false));
    }

    #[Test]
    public function with_finance_view_the_page_shows_prices_and_the_slots(): void
    {
        $u15 = $this->category();
        $coach = $this->paidCoach('1500');
        $this->slot($u15, 2)->coaches()->attach($coach->id, ['role' => 'assistant', 'rate' => '1700']);
        $this->slot($u15, 4, ['valid_to' => '2026-09-30'])->coaches()->attach($coach->id, ['role' => 'head']); // ended
        $this->line($this->training($u15, '2026-10-05', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1700']);

        $this->actingAs($this->userWith(['coaches' => ['view'], 'finance' => ['view']]))
            ->get(route('coaches.show', $coach))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sessions.0.rate', '1700.00')
                ->has('slots', 1)
                ->where('slots.0.weekday', 2)
                ->where('slots.0.role', 'assistant')
                ->where('slots.0.rate', '1700.00')
                ->where('canSeeMoney', true));
    }

    #[Test]
    public function the_coach_page_needs_the_coaches_right(): void
    {
        $this->actingAs($this->userWith(['attendance' => ['view']]))->get(route('coaches.show', $this->coach()))->assertForbidden();
    }
}
```

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachPageTest` — Expected: FAIL (`Route [coaches.show] not defined`).

- [ ] **Step 2: `CoachSessions`**

`app/Services/Coaches/CoachSessions.php`:

```php
<?php

namespace App\Services\Coaches;

use App\Enums\CoachPresence;
use App\Enums\SessionState;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Coach;
use App\Models\SessionCoach;
use App\Models\TrainingGroup;
use App\Models\TrainingSchedule;
use Illuminate\Database\Eloquent\Builder;

/** A coach's weekly slots and session lines, as the coach page shows them. */
final class CoachSessions
{
    /** @return list<array<string, mixed>> lines on sessions dated within [from, to], oldest first */
    public function inRange(Coach $coach, string $from, string $to, bool $money): array
    {
        return $this->lines($coach)
            ->whereHas('trainingSession', fn (Builder $q) => $q->whereBetween('date', [$from, $to]))
            ->get()
            ->sortBy(fn (SessionCoach $l) => $l->trainingSession->date.' '.$l->trainingSession->start_time)
            ->map(fn (SessionCoach $l) => $this->row($l, $money))
            ->values()->all();
    }

    /** @return list<array<string, mixed>> past sessions (before today), not cancelled, with no answer for this coach; newest first */
    public function unanswered(Coach $coach): array
    {
        return $this->lines($coach)
            ->whereNull('presence')
            ->whereHas('trainingSession', fn (Builder $q) => $q->where('date', '<', now()->toDateString())
                ->where('state', '!=', SessionState::Cancelled->value))
            ->get()
            ->sortByDesc(fn (SessionCoach $l) => $l->trainingSession->date.' '.$l->trainingSession->start_time)
            ->take(100)
            ->map(fn (SessionCoach $l) => $this->row($l, false))
            ->values()->all();
    }

    /** @return list<array<string, mixed>> weekly slots still running (no end, or ending today or later) */
    public function slots(Coach $coach, bool $money): array
    {
        return $coach->schedules()->with(['branch', 'category', 'group'])
            ->where(fn (Builder $q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', now()->toDateString()))
            ->orderBy('weekday')->orderBy('start_time')->get()
            ->map(fn (TrainingSchedule $s) => [
                'id' => $s->id,
                'where' => $this->where($s->branch, $s->category, $s->group),
                'weekday' => (int) $s->weekday,
                'time' => "{$s->start_time}–{$s->end_time}",
                'role' => $s->pivot->role,
                ...($money ? ['rate' => $s->pivot->rate === null ? null : number_format((float) $s->pivot->rate, 2, '.', '')] : []),
            ])->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $rows  rows of inRange()
     * @return array{counted: int, absent: int, replacements: int, unanswered: int}
     */
    public static function totals(array $rows): array
    {
        $count = fn (callable $test) => count(array_filter($rows, $test));

        return [
            'counted' => $count(fn (array $r) => $r['counted']),
            'absent' => $count(fn (array $r) => $r['presence'] === CoachPresence::Absent->value),
            'replacements' => $count(fn (array $r) => $r['replaces'] !== null),
            'unanswered' => $count(fn (array $r) => $r['presence'] === null && $r['state'] !== SessionState::Cancelled->value),
        ];
    }

    private function lines(Coach $coach): Builder
    {
        return SessionCoach::query()->where('coach_id', $coach->id)
            ->with(['trainingSession.branch', 'trainingSession.category', 'trainingSession.group', 'replaces.coach:id,name']);
    }

    /** @return array<string, mixed> */
    private function row(SessionCoach $line, bool $money): array
    {
        $session = $line->trainingSession;

        return [
            'session_id' => $session->id,
            'date' => $session->date,
            'time' => "{$session->start_time}–{$session->end_time}",
            'where' => $this->where($session->branch, $session->category, $session->group),
            'kind' => $session->kind->value,
            'state' => $session->state->value,
            'role' => $line->role->value,
            'presence' => $line->presence?->value,
            'replaces' => $line->replaces?->coach?->name,
            // Counts for pay: present on a held session.
            'counted' => $line->presence === CoachPresence::Present && $session->state === SessionState::Held,
            ...($money ? ['rate' => $line->rate] : []),
        ];
    }

    private function where(?Branch $branch, ?Category $category, ?TrainingGroup $group): string
    {
        return implode(' · ', array_filter([$branch?->localized_name, $category?->localized_name, $group?->name]));
    }
}
```

- [ ] **Step 3: Controller and route**

In `app/Http/Controllers/CoachController.php`, add the imports `App\Models\Team` and `App\Services\Coaches\CoachSessions`, and add:

```php
    /** One coach: weekly slots, teams this season, session lines of a date range (default: the season), unanswered past sessions. */
    public function show(Request $request, Coach $coach, CoachSessions $sessions): Response
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $season = Season::current();
        $from = $data['from'] ?? $season->start()->toDateString();
        $to = $data['to'] ?? $season->end()->toDateString();
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $money = CoachMoney::canSee($request->user());
        $rows = $sessions->inRange($coach, $from, $to, $money);

        return Inertia::render('Coaches/Show', [
            'coach' => [
                'id' => $coach->id, 'name' => $coach->name, 'kind' => $coach->kind->value, 'phone' => $coach->phone,
                'is_paid' => $coach->is_paid, 'is_active' => $coach->is_active, 'notes' => $coach->notes, 'link_lost' => $coach->hasLostLink(),
                ...($money ? ['default_rate' => $coach->default_rate] : []),
            ],
            'slots' => $sessions->slots($coach, $money),
            'teams' => $coach->teams()->wherePivot('season_start_year', $season->startYear)->orderBy('teams.name')->get()
                ->map(fn (Team $team) => ['id' => $team->id, 'name' => $team->name, 'role' => $team->pivot->role])->values(),
            'range' => ['from' => $from, 'to' => $to],
            'sessions' => $rows,
            'totals' => CoachSessions::totals($rows),
            'unanswered' => $sessions->unanswered($coach),
            'canSeeMoney' => $money,
        ]);
    }
```

In `routes/web.php`, change `Route::resource('coaches', CoachController::class)->only(['index', 'store', 'update', 'destroy']);` to `Route::resource('coaches', CoachController::class)->only(['index', 'show', 'store', 'update', 'destroy']);`.

- [ ] **Step 4: Coach page**

`resources/js/Pages/Coaches/Show.vue`:

```vue
<script setup>
import { reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useCan } from '@/Composables/useCan.js';

const props = defineProps({
    coach: { type: Object, required: true },
    slots: { type: Array, default: () => [] },
    teams: { type: Array, default: () => [] },
    range: { type: Object, required: true },
    sessions: { type: Array, default: () => [] },
    totals: { type: Object, required: true },
    unanswered: { type: Array, default: () => [] },
    canSeeMoney: { type: Boolean, default: false },
});
const { t, locale } = useI18n();
const { can } = useCan();

const filters = reactive({ from: props.range.from, to: props.range.to });
const apply = () => router.get(route('coaches.show', props.coach.id), { ...filters }, { preserveScroll: true });

// ISO weekday (1 = Monday): 1 January 2024 was a Monday.
const weekdayName = (n) => new Date(Date.UTC(2024, 0, n)).toLocaleDateString(locale.value, { weekday: 'long', timeZone: 'UTC' });
const money = (v) => (v === null || v === undefined || v === '' ? '—' : Number(v).toLocaleString());
const presenceLabel = (row) => (row.state === 'cancelled' ? t('att.state.cancelled') : t(`coach.presence.${row.presence ?? 'none'}`));
const presenceClass = (row) => {
    if (row.state === 'cancelled') return 'text-slate-400 line-through dark:text-slate-500';
    return { present: 'text-emerald-700 dark:text-emerald-400', absent: 'text-rose-700 dark:text-rose-400' }[row.presence] ?? 'text-slate-500 dark:text-slate-400';
};
const card = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800';
const input = 'rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800';
const sep = () => (locale.value === 'ar' ? '، ' : ', ');
</script>

<template>
    <Head :title="coach.name" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center gap-2">
                <Link :href="route('coaches.index')" class="text-sm text-primary-700 hover:underline dark:text-primary-300">{{ t('coaches') }}</Link>
                <span class="text-slate-400">/</span>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ coach.name }}</h1>
                <span class="rounded bg-slate-100 px-2 py-0.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ t('coach.kind.' + coach.kind) }}</span>
                <span class="rounded px-2 py-0.5 text-xs" :class="coach.is_paid ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300'">{{ coach.is_paid ? t('coach.paid') : t('coach.volunteer') }}</span>
                <span v-if="!coach.is_active" class="text-xs text-amber-700 dark:text-amber-300">{{ t('coach.inactive') }}</span>
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4">
            <section :class="card">
                <h2 class="mb-3 font-bold text-slate-900 dark:text-slate-100">{{ t('coach.page.assignments') }}</h2>
                <p v-if="!slots.length && !teams.length" class="text-sm text-slate-500 dark:text-slate-400">{{ t('coach.page.no_slots') }}</p>
                <table v-if="slots.length" class="w-full text-sm">
                    <tbody>
                        <tr v-for="s in slots" :key="s.id" class="border-t border-slate-100 first:border-0 dark:border-slate-800">
                            <td class="py-2 font-medium text-slate-800 dark:text-slate-200">{{ s.where }}</td>
                            <td>{{ weekdayName(s.weekday) }}</td>
                            <td dir="ltr" class="text-start">{{ s.time }}</td>
                            <td>{{ t(`comp.coach_${s.role}`) }}</td>
                            <td v-if="canSeeMoney" class="text-end tabular-nums">{{ money(s.rate ?? coach.default_rate) }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-if="teams.length" class="mt-3 text-sm text-slate-600 dark:text-slate-300">{{ t('coach.teams') }}: {{ teams.map((x) => x.name).join(sep()) }}</p>
            </section>

            <section :class="card">
                <div class="flex flex-wrap items-end gap-2">
                    <label class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.page.from') }}<input v-model="filters.from" type="date" :class="[input, 'block']" /></label>
                    <label class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.page.to') }}<input v-model="filters.to" type="date" :class="[input, 'block']" /></label>
                    <button type="button" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700" @click="apply">{{ t('coach.page.apply') }}</button>
                </div>
                <div class="mt-3 flex flex-wrap gap-2 text-sm">
                    <span class="rounded-lg bg-emerald-50 px-3 py-1 text-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-300">{{ t('coach.page.counted') }}: <b>{{ totals.counted }}</b></span>
                    <span class="rounded-lg bg-rose-50 px-3 py-1 text-rose-800 dark:bg-rose-500/10 dark:text-rose-300">{{ t('coach.page.absences') }}: <b>{{ totals.absent }}</b></span>
                    <span class="rounded-lg bg-sky-50 px-3 py-1 text-sky-800 dark:bg-sky-500/10 dark:text-sky-300">{{ t('coach.page.replacements') }}: <b>{{ totals.replacements }}</b></span>
                    <span class="rounded-lg bg-slate-100 px-3 py-1 text-slate-700 dark:bg-slate-800 dark:text-slate-300">{{ t('coach.presence.none') }}: <b>{{ totals.unanswered }}</b></span>
                </div>
                <div class="mt-3 overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                        <thead>
                            <tr class="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
                                <th class="py-2 text-start">{{ t('att.date') }}</th>
                                <th class="text-start">{{ t('coach.page.session') }}</th>
                                <th class="text-start">{{ t('coach.page.role') }}</th>
                                <th class="text-start">{{ t('coach.page.presence') }}</th>
                                <th v-if="canSeeMoney" class="text-end">{{ t('coach.rate_per_session') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="row in sessions" :key="row.session_id">
                                <td class="whitespace-nowrap py-2">
                                    <Link v-if="can('attendance', 'view')" :href="route('attendance.sessions.show', row.session_id)" class="text-primary-700 hover:underline dark:text-primary-300">{{ row.date }}</Link>
                                    <span v-else>{{ row.date }}</span>
                                    <span dir="ltr" class="ms-1 text-slate-500 dark:text-slate-400">{{ row.time }}</span>
                                </td>
                                <td>{{ row.where }}</td>
                                <td>{{ t(`comp.coach_${row.role}`) }}</td>
                                <td :class="presenceClass(row)">
                                    {{ presenceLabel(row) }}
                                    <span v-if="row.replaces" class="ms-1 text-xs text-slate-500 dark:text-slate-400">({{ t('coach.replaces', { name: row.replaces }) }})</span>
                                </td>
                                <td v-if="canSeeMoney" class="text-end tabular-nums">{{ row.counted ? money(row.rate) : '—' }}</td>
                            </tr>
                            <tr v-if="!sessions.length">
                                <td :colspan="canSeeMoney ? 5 : 4" class="py-6 text-center text-slate-500 dark:text-slate-400">{{ t('coach.page.no_sessions') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section :class="card">
                <h2 class="mb-2 font-bold text-slate-900 dark:text-slate-100">{{ t('coach.page.unanswered') }}</h2>
                <p v-if="!unanswered.length" class="text-sm text-slate-500 dark:text-slate-400">{{ t('coach.page.all_answered') }}</p>
                <ul v-else class="space-y-1 text-sm">
                    <li v-for="row in unanswered" :key="row.session_id">
                        <Link v-if="can('attendance', 'view')" :href="route('attendance.sessions.show', row.session_id)" class="text-primary-700 hover:underline dark:text-primary-300">{{ row.date }} · {{ row.where }}</Link>
                        <span v-else>{{ row.date }} · {{ row.where }}</span>
                    </li>
                </ul>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
```

- [ ] **Step 5: Link from the list**

In `resources/js/Pages/Coaches/Index.vue`, add `Link` to the `@inertiajs/vue3` import. In the name cell, replace `{{ c.name }}` with:

```html
                                <Link :href="route('coaches.show', c.id)" class="hover:underline">{{ c.name }}</Link>
```

- [ ] **Step 6: i18n keys**

| Key | en | fr | ar |
|---|---|---|---|
| `coach.inactive` | Inactive | Inactif | غير نشط |
| `coach.page.absences` | Absences | Absences | الغيابات |
| `coach.page.all_answered` | Every past session has an answer. | Toutes les séances passées ont une réponse. | كل الحصص السابقة لها إجابة. |
| `coach.page.apply` | Show | Afficher | عرض |
| `coach.page.assignments` | Weekly plan and teams | Planning et équipes | البرنامج الأسبوعي والفرق |
| `coach.page.counted` | Counted | Comptées | محتسبة |
| `coach.page.from` | From | Du | من |
| `coach.page.no_sessions` | No session in this period. | Aucune séance sur cette période. | لا توجد حصص في هذه الفترة. |
| `coach.page.no_slots` | No weekly slot and no team. | Aucun créneau ni équipe. | لا موعد أسبوعي ولا فريق. |
| `coach.page.presence` | Presence | Présence | الحضور |
| `coach.page.replacements` | Replacements | Remplacements | التعويضات |
| `coach.page.role` | Role | Rôle | الدور |
| `coach.page.session` | Session | Séance | الحصة |
| `coach.page.to` | To | Au | إلى |
| `coach.page.unanswered` | Past sessions with no answer | Séances passées sans réponse | حصص سابقة بدون إجابة |

Run: `npm run i18n:check` — Expected: clean.

- [ ] **Step 7: Run the tests and build**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "CoachPageTest|CoachCrudTest"` — Expected: PASS.
Run: `npm run build` — Expected: success.

- [ ] **Step 8: Commit**

```bash
git add app/Services/Coaches/CoachSessions.php app/Http/Controllers/CoachController.php routes/web.php resources/js/Pages/Coaches/Show.vue resources/js/Pages/Coaches/Index.vue resources/js/i18n/en.json resources/js/i18n/fr.json resources/js/i18n/ar.json tests/Feature/Coaches/CoachPageTest.php
git commit -m "feat(coaches): coach page with slots, sessions and unanswered list

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 8: Link the old typed coach names

**Files:**
- Create: `app/Services/Coaches/CoachNameLinker.php`, `app/Http/Controllers/CoachLegacyNameController.php`, `resources/js/Pages/Coaches/LegacyNames.vue`, `tests/Feature/Coaches/CoachLegacyNamesTest.php`
- Modify: `routes/web.php`, `resources/js/Pages/Coaches/Index.vue`, `resources/js/i18n/{ar,fr,en}.json`

**Interfaces:**
- Consumes: `CoachNameLink`, `SessionCoach`, `CoachMoney` (Task 1).
- Produces:
  - `GET /coaches/legacy-names`, named `coaches.legacy-names.index` (coaches → view).
  - `POST /coaches/legacy-names`, named `coaches.legacy-names.store` (coaches → add). Body `{name, coach_id|null, rate|null}`.
    - A null `coach_id` means skip the name.
    - Linking the same name to the same coach again adds nothing.
    - A name already handled in another way is refused with `name => coach.legacy.already_handled`.
  - `CoachNameLinker::names(): array` returns `[{name, sessions, first, last, coach, handled, skipped, linked}]`, pending names first and the busiest first within each group.
  - `CoachNameLinker::link(string $name, ?Coach $coach, ?string $rate, ?User $user): int` returns the number of lines created.
    - It gives each held session with that typed name (trimmed) a `present` head line. Its rate is `$rate` for a paid coach (default 0) and 0 for a volunteer.

- [ ] **Step 1: Write the failing tests**

`tests/Feature/Coaches/CoachLegacyNamesTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachPresence;
use App\Enums\SessionState;
use App\Models\CoachNameLink;
use App\Models\SessionCoach;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachLegacyNamesTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function sessionsTypedBy(): array
    {
        $u15 = $this->category();

        return [
            'held1' => $this->training($u15, '2026-09-07', ['state' => SessionState::Held, 'coach' => 'Walid']),
            'held2' => $this->training($u15, '2026-09-14', ['state' => SessionState::Held, 'coach' => ' Walid ']),
            'planned' => $this->training($u15, '2026-09-21', ['coach' => 'Walid']),
            'other' => $this->training($u15, '2026-09-08', ['state' => SessionState::Held, 'coach' => 'Karim']),
        ];
    }

    #[Test]
    public function the_tool_lists_each_typed_name_of_held_sessions(): void
    {
        $this->sessionsTypedBy();

        $this->actingAs($this->admin())->get(route('coaches.legacy-names.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Coaches/LegacyNames')
                ->has('names', 2)
                ->where('names.0.name', 'Walid')
                ->where('names.0.sessions', 2)
                ->where('names.0.first', '2026-09-07')
                ->where('names.0.last', '2026-09-14')
                ->where('names.0.handled', false)
                ->where('names.1.name', 'Karim'));
    }

    #[Test]
    public function linking_makes_present_lines_on_held_sessions_once(): void
    {
        $s = $this->sessionsTypedBy();
        $walid = $this->paidCoach('1500');
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('coaches.legacy-names.store'), ['name' => 'Walid', 'coach_id' => $walid->id, 'rate' => '1200'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.coach_name_linked');

        $lines = SessionCoach::orderBy('training_session_id')->get();
        $this->assertSame([$s['held1']->id, $s['held2']->id], $lines->pluck('training_session_id')->all());
        $this->assertTrue($lines->every(fn (SessionCoach $l) => $l->presence === CoachPresence::Present && $l->rate === '1200.00'));
        $this->assertSame(2, CoachNameLink::where('name', 'Walid')->value('sessions_linked'));

        // Again with the same coach: nothing new.
        $this->actingAs($admin)->post(route('coaches.legacy-names.store'), ['name' => 'Walid', 'coach_id' => $walid->id])->assertSessionHasNoErrors();
        $this->assertSame(2, SessionCoach::count());

        // Another coach or a skip for a handled name: refused.
        $this->actingAs($admin)->post(route('coaches.legacy-names.store'), ['name' => 'Walid', 'coach_id' => $this->coach()->id])
            ->assertSessionHasErrors(['name' => 'coach.legacy.already_handled']);
        $this->actingAs($admin)->post(route('coaches.legacy-names.store'), ['name' => 'Walid', 'coach_id' => null])
            ->assertSessionHasErrors(['name' => 'coach.legacy.already_handled']);
    }

    #[Test]
    public function a_volunteer_and_a_user_without_finance_edit_link_at_zero(): void
    {
        $this->sessionsTypedBy();
        $volunteer = $this->coach();
        $paid = $this->paidCoach();

        $this->actingAs($this->admin())->post(route('coaches.legacy-names.store'), ['name' => 'Karim', 'coach_id' => $volunteer->id, 'rate' => '900']);
        $this->assertSame('0.00', SessionCoach::where('coach_id', $volunteer->id)->sole()->rate);

        $this->actingAs($this->userWith(['coaches' => ['view', 'add']]))
            ->post(route('coaches.legacy-names.store'), ['name' => 'Walid', 'coach_id' => $paid->id, 'rate' => '900'])->assertSessionHasNoErrors();
        $this->assertSame(['0.00'], SessionCoach::where('coach_id', $paid->id)->distinct()->pluck('rate')->all());
    }

    #[Test]
    public function skipping_records_the_name_without_lines_and_needs_the_add_right(): void
    {
        $this->sessionsTypedBy();

        $this->actingAs($this->userWith(['coaches' => ['view']]))
            ->post(route('coaches.legacy-names.store'), ['name' => 'Karim', 'coach_id' => null])->assertForbidden();

        $this->actingAs($this->admin())->post(route('coaches.legacy-names.store'), ['name' => 'Karim', 'coach_id' => null])
            ->assertSessionHas('success', 'flash.coach_name_skipped');
        $this->assertSame(0, SessionCoach::count());

        $this->actingAs($this->admin())->get(route('coaches.legacy-names.index'))
            ->assertInertia(fn (Assert $page) => $page->where('names.1.name', 'Karim')->where('names.1.handled', true)->where('names.1.skipped', true));
    }
}
```

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachLegacyNamesTest` — Expected: FAIL (route not defined).

- [ ] **Step 2: `CoachNameLinker`**

`app/Services/Coaches/CoachNameLinker.php`:

```php
<?php

namespace App\Services\Coaches;

use App\Enums\CoachPresence;
use App\Enums\CoachRole;
use App\Enums\SessionState;
use App\Models\Coach;
use App\Models\CoachNameLink;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One-time tool for the coach names typed on sessions before coach lines
 * existed: each name (trimmed) is linked to a coach once, which gives every
 * held session with that name a present line, or it is skipped. The typed
 * text stays on the sessions as history.
 */
final class CoachNameLinker
{
    /** @return list<array{name: string, sessions: int, first: string, last: string, coach: ?string, handled: bool, skipped: bool, linked: int}> */
    public function names(): array
    {
        $links = CoachNameLink::with('coach:id,name')->get()->keyBy('name');

        return $this->heldSessions()
            ->groupBy(fn (object $s) => trim($s->coach))
            ->map(function (Collection $sessions, string $name) use ($links) {
                $link = $links->get($name);

                return [
                    'name' => $name,
                    'sessions' => $sessions->count(),
                    'first' => (string) $sessions->min('date'),
                    'last' => (string) $sessions->max('date'),
                    'coach' => $link?->coach?->name,
                    'handled' => $link !== null,
                    'skipped' => $link !== null && $link->coach_id === null,
                    'linked' => (int) ($link?->sessions_linked ?? 0),
                ];
            })
            ->sort(fn (array $a, array $b) => [$a['handled'], -$a['sessions'], $a['name']] <=> [$b['handled'], -$b['sessions'], $b['name']])
            ->values()->all();
    }

    /** Links (or, with no coach, skips) a typed name. Returns the lines created; an existing line is never doubled. */
    public function link(string $name, ?Coach $coach, ?string $rate, ?User $user): int
    {
        $name = trim($name);

        return DB::transaction(function () use ($name, $coach, $rate, $user) {
            $created = 0;
            $value = null;
            if ($coach !== null) {
                $value = $coach->is_paid ? number_format((float) ($rate ?? 0), 2, '.', '') : '0.00';
                $now = now();
                $ids = $this->heldSessions()->filter(fn (object $s) => trim($s->coach) === $name)->pluck('id');
                foreach ($ids->chunk(500) as $chunk) {
                    $created += DB::table('session_coaches')->insertOrIgnore($chunk->map(fn ($id) => [
                        'training_session_id' => (int) $id,
                        'coach_id' => $coach->id,
                        'role' => CoachRole::Head->value,
                        'presence' => CoachPresence::Present->value,
                        'rate' => $value,
                        'recorded_by' => $user?->id,
                        'recorded_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->values()->all());
                }
            }

            $link = CoachNameLink::firstOrNew(['name' => $name]);
            $link->coach_id = $coach?->id;
            $link->rate = $value;
            $link->sessions_linked = (int) $link->sessions_linked + $created;
            $link->created_by ??= $user?->id;
            $link->save();

            return $created;
        });
    }

    /** @return Collection<int, object{id: int, coach: string, date: string}> held sessions with a typed coach name */
    private function heldSessions(): Collection
    {
        return DB::table('training_sessions')
            ->where('state', SessionState::Held->value)
            ->whereNotNull('coach')
            ->get(['id', 'coach', 'date'])
            ->filter(fn (object $s) => trim((string) $s->coach) !== '')
            ->values();
    }
}
```

- [ ] **Step 3: Controller and routes**

`app/Http/Controllers/CoachLegacyNameController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\Coach;
use App\Models\CoachNameLink;
use App\Services\Coaches\CoachNameLinker;
use App\Services\Competitions\TeamAccess;
use App\Support\CoachMoney;
use App\Support\UiLang;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The one-time tool that links old typed coach names to coaches (coaches → view to read, add to link). */
class CoachLegacyNameController extends Controller
{
    public function index(Request $request, CoachNameLinker $linker): Response
    {
        return Inertia::render('Coaches/LegacyNames', [
            'names' => $linker->names(),
            'coachOptions' => Coach::query()->orderBy('name')->get(['id', 'name', 'kind', 'is_paid'])
                ->map(fn (Coach $c) => ['value' => $c->id, 'label' => $c->name, 'description' => UiLang::get('coach.kind.'.$c->kind->value), 'is_paid' => $c->is_paid])
                ->values(),
            'canEditMoney' => CoachMoney::canEdit($request->user()),
        ]);
    }

    public function store(Request $request, CoachNameLinker $linker): RedirectResponse
    {
        abort_if(TeamAccess::isScoped($request->user()), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'coach_id' => ['nullable', 'integer', 'exists:coaches,id'],
            'rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ]);
        $name = trim($data['name']);
        $coachId = isset($data['coach_id']) ? (int) $data['coach_id'] : null;
        $link = CoachNameLink::where('name', $name)->first();
        if ($link !== null && ($link->coach_id === null || $link->coach_id !== $coachId)) {
            throw ValidationException::withMessages(['name' => 'coach.legacy.already_handled']);
        }
        $rate = CoachMoney::canEdit($request->user()) && isset($data['rate']) ? (string) $data['rate'] : null;
        $linker->link($name, $coachId === null ? null : Coach::find($coachId), $rate, $request->user());

        return back()->with('success', $coachId === null ? 'flash.coach_name_skipped' : 'flash.coach_name_linked');
    }
}
```

In `routes/web.php`, import `App\Http\Controllers\CoachLegacyNameController`. Add these routes **before** the `Route::resource('coaches', …)` line, so `legacy-names` is not taken for a `{coach}` id:

```php
        Route::get('/coaches/legacy-names', [CoachLegacyNameController::class, 'index'])->name('coaches.legacy-names.index');
        Route::post('/coaches/legacy-names', [CoachLegacyNameController::class, 'store'])->name('coaches.legacy-names.store');
```

- [ ] **Step 4: Tool page**

`resources/js/Pages/Coaches/LegacyNames.vue`:

```vue
<script setup>
import { computed, reactive } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { useCan } from '@/Composables/useCan.js';

const props = defineProps({
    names: { type: Array, default: () => [] }, // [{ name, sessions, first, last, coach, handled, skipped, linked }]
    coachOptions: { type: Array, default: () => [] }, // [{ value, label, description, is_paid }]
    canEditMoney: { type: Boolean, default: false },
});
const { t } = useI18n();
const { can } = useCan();
const page = usePage();
const error = computed(() => page.props.errors?.name);
const tr = (e) => (typeof e === 'string' && e.startsWith('coach.') ? t(e) : e);
const input = 'rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800';

const picks = reactive({});
const pickOf = (name) => (picks[name] ??= { coach_id: '', rate: '' });
const isPaid = (id) => props.coachOptions.find((o) => o.value === id)?.is_paid ?? false;
const busy = reactive({});
function send(name, coachId) {
    const pick = pickOf(name);
    router.post(route('coaches.legacy-names.store'), {
        name,
        coach_id: coachId || null,
        rate: coachId && props.canEditMoney && isPaid(coachId) && pick.rate !== '' ? pick.rate : null,
    }, { preserveScroll: true, onStart: () => (busy[name] = true), onFinish: () => (busy[name] = false) });
}
</script>

<template>
    <Head :title="t('coach.legacy.title')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center gap-2">
                <Link :href="route('coaches.index')" class="text-sm text-primary-700 hover:underline dark:text-primary-300">{{ t('coaches') }}</Link>
                <span class="text-slate-400">/</span>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('coach.legacy.title') }}</h1>
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4">
            <p class="text-sm text-slate-600 dark:text-slate-300">{{ t('coach.legacy.intro') }}</p>
            <InputError :message="tr(error)" />
            <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                    <thead class="bg-slate-50 dark:bg-slate-950">
                        <tr class="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
                            <th class="px-4 py-3 text-start">{{ t('name') }}</th>
                            <th class="px-4 py-3 text-end">{{ t('coach.legacy.sessions') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('coach.legacy.span') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="n in names" :key="n.name" :class="{ 'opacity-70': n.handled }">
                            <td class="px-4 py-3 font-medium text-slate-900 dark:text-slate-100">{{ n.name }}</td>
                            <td class="px-4 py-3 text-end tabular-nums">{{ n.sessions }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-slate-600 dark:text-slate-300">{{ n.first }} → {{ n.last }}</td>
                            <td class="px-4 py-3">
                                <span v-if="n.skipped" class="text-slate-500 dark:text-slate-400">{{ t('coach.legacy.skipped') }}</span>
                                <span v-else-if="n.handled" class="text-emerald-700 dark:text-emerald-400">{{ t('coach.legacy.linked_to', { name: n.coach ?? '—', count: n.linked }) }}</span>
                                <div v-else-if="can('coaches', 'add')" class="flex flex-wrap items-center gap-2">
                                    <SearchableSelect v-model="pickOf(n.name).coach_id" :options="coachOptions" :placeholder="t('coach.legacy.pick')" class="min-w-56" />
                                    <input v-if="canEditMoney && isPaid(pickOf(n.name).coach_id)" v-model="pickOf(n.name).rate" type="number" min="0" step="0.01" :placeholder="t('coach.legacy.rate_hint')" :aria-label="t('coach.rate_per_session')" :class="[input, 'w-44']" />
                                    <button type="button" :disabled="!pickOf(n.name).coach_id || busy[n.name]" class="rounded-lg bg-primary-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50" @click="send(n.name, pickOf(n.name).coach_id)">{{ t('coach.legacy.do_link') }}</button>
                                    <button type="button" :disabled="busy[n.name]" class="rounded-lg px-3 py-1.5 text-sm text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50 dark:text-slate-300 dark:ring-slate-700 dark:hover:bg-slate-800" @click="send(n.name, null)">{{ t('coach.legacy.skip') }}</button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!names.length">
                            <td colspan="4" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">{{ t('coach.legacy.none') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
```

In `resources/js/Pages/Coaches/Index.vue`, wrap the header's `PrimaryButton` in `<div class="flex flex-wrap items-center gap-2">…</div>` and add before it:

```html
                    <Link v-if="can('coaches', 'add')" :href="route('coaches.legacy-names.index')" class="rounded-lg px-3 py-2 text-sm text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 dark:text-slate-300 dark:ring-slate-700 dark:hover:bg-slate-800">{{ t('coach.legacy.open') }}</Link>
```

- [ ] **Step 5: i18n keys**

| Key | en | fr | ar |
|---|---|---|---|
| `coach.legacy.already_handled` | This name was already handled. | Ce nom a déjà été traité. | تمت معالجة هذا الاسم من قبل. |
| `coach.legacy.do_link` | Link | Relier | ربط |
| `coach.legacy.intro` | Coach names typed on held sessions before the Coaches list. Pick the coach of each name to count those sessions for them, or skip it. Do it once per name. | Noms d'entraîneurs saisis sur les séances tenues avant la liste des entraîneurs. Choisissez l'entraîneur de chaque nom pour lui compter ces séances, ou ignorez-le. Une seule fois par nom. | أسماء مدربين كُتبت في الحصص المنجزة قبل قائمة المدربين. اختر مدرب كل اسم لتُحتسب له تلك الحصص، أو تجاهله. مرة واحدة لكل اسم. |
| `coach.legacy.linked_to` | Linked to {name} ({count} sessions) | Relié à {name} ({count} séances) | مربوط بـ {name} ({count} حصة) |
| `coach.legacy.none` | No typed coach name left. | Aucun nom d'entraîneur saisi. | لا توجد أسماء مدربين مكتوبة. |
| `coach.legacy.open` | Old names | Anciens noms | الأسماء القديمة |
| `coach.legacy.pick` | Choose the coach | Choisir l'entraîneur | اختر المدرب |
| `coach.legacy.rate_hint` | Price per session (blank = 0) | Prix par séance (vide = 0) | سعر الحصة (فارغ = 0) |
| `coach.legacy.sessions` | Held sessions | Séances tenues | الحصص المنجزة |
| `coach.legacy.skip` | Skip | Ignorer | تجاهل |
| `coach.legacy.skipped` | Skipped | Ignoré | تم تجاهله |
| `coach.legacy.span` | Period | Période | الفترة |
| `coach.legacy.title` | Link old coach names | Relier les anciens noms d'entraîneurs | ربط أسماء المدربين القديمة |
| `flash.coach_name_linked` | Name linked to the coach. | Nom relié à l'entraîneur. | تم ربط الاسم بالمدرب. |
| `flash.coach_name_skipped` | Name skipped. | Nom ignoré. | تم تجاهل الاسم. |

Run: `npm run i18n:check` — Expected: clean.

- [ ] **Step 6: Run the tests and build**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "CoachLegacyNamesTest|CoachCrudTest|CoachPageTest"` — Expected: PASS.
Run: `npm run build` — Expected: success.

- [ ] **Step 7: Commit**

```bash
git add app/Services/Coaches/CoachNameLinker.php app/Http/Controllers/CoachLegacyNameController.php routes/web.php resources/js/Pages/Coaches/LegacyNames.vue resources/js/Pages/Coaches/Index.vue resources/js/i18n/en.json resources/js/i18n/fr.json resources/js/i18n/ar.json tests/Feature/Coaches/CoachLegacyNamesTest.php
git commit -m "feat(coaches): link old typed coach names to coaches

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 9: Sessions overview report reads the coach lines

**Files:**
- Modify: `app/Reports/Attendance/SessionsOverview.php`
- Test: `tests/Feature/Coaches/SessionsOverviewCoachesTest.php`

**Interfaces:**
- Consumes: `TrainingSession::coachLines()`, `SessionCoach` (Task 1).
- Produces:
  - The `coach` filter values are `c{coachId}` (coaches with any line) and `n:{typed name}` (typed names on sessions that have no line).
  - The `coach` column shows the names of the present and unanswered lines, falling back to the typed text.
  - The column is no longer sortable.
  - The `held_by_coach` chart counts the present lines of held sessions per coach. Held sessions without any line are counted under their typed name.

- [ ] **Step 1: Write the failing test**

`tests/Feature/Coaches/SessionsOverviewCoachesTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class SessionsOverviewCoachesTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function report(array $query = []): array
    {
        $props = [];
        $this->actingAs($this->admin())->get(route('reports.view', ['attendance', 'sessions', 'from' => '2026-10-01', ...$query]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    #[Test]
    public function the_coach_filter_column_and_chart_read_the_coach_lines(): void
    {
        $u15 = $this->category();
        $walid = $this->coach(['name' => 'Walid']);
        $absent = $this->coach(['name' => 'Absent One']);
        $withLine = $this->training($u15, '2026-10-05', ['state' => SessionState::Held]);
        $this->line($withLine, $walid, ['presence' => 'present', 'rate' => '0']);
        $this->line($withLine, $absent, ['presence' => 'absent']);
        $this->training($u15, '2026-10-06', ['state' => SessionState::Held, 'coach' => 'Karim']);
        $linked = $this->training($u15, '2026-10-07', ['state' => SessionState::Held, 'coach' => 'Walid typed']);
        $this->line($linked, $walid, ['presence' => 'present', 'rate' => '0']);

        $all = $this->report();
        $this->assertSame(3, $all['rows']['total']);
        $this->assertSame(
            ['2026-10-05' => 'Walid', '2026-10-06' => 'Karim', '2026-10-07' => 'Walid'],
            collect($all['rows']['data'])->pluck('coach', 'date')->sortKeys()->all(),
        );
        $chart = collect($all['charts'][0]['stats'])->pluck('count', 'label')->all();
        $this->assertSame(['Walid' => 2, 'Karim' => 1], $chart);

        $this->assertSame(2, $this->report(['coach' => ['c'.$walid->id]])['rows']['total']);
        $this->assertSame(1, $this->report(['coach' => ['n:Karim']])['rows']['total']);
    }
}
```

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter SessionsOverviewCoachesTest` — Expected: FAIL.

- [ ] **Step 2: Report changes**

In `app/Reports/Attendance/SessionsOverview.php`:
- add the imports `App\Enums\CoachPresence`, `App\Models\Coach`, `App\Models\SessionCoach`;
- update the class docblock: "… with the coaches of the session (its coach lines; for an old session without lines, the name typed on it) and how many players were marked. …";
- replace the `Filter::multi('coach', …)` entry with `Filter::multi('coach', 'reports.col.coach', $this->coachOptions()),`;
- change `sortable()` to `return ['date' => 'training_sessions.date', 'marked' => 'attendances_count'];`;
- change `rows()` to `return $this->base($filters)->with(['branch', 'category', 'categories', 'coachLines.coach:id,name'])->withCount('attendances');`;
- in `row()`, replace `'coach' => $record->coach,` with:

```php
            'coach' => $record->coachLines->isNotEmpty()
                ? $record->coachLines->reject(fn (SessionCoach $l) => $l->presence === CoachPresence::Absent)
                    ->map(fn (SessionCoach $l) => $l->coach?->name)->filter()->implode(', ')
                : $record->coach,
```

- replace `charts()` with:

```php
    public function charts(ReportFilters $filters): array
    {
        $held = $this->base($filters)->where('training_sessions.state', SessionState::Held->value);
        $byCoach = DB::table('session_coaches')
            ->join('coaches', 'coaches.id', '=', 'session_coaches.coach_id')
            ->whereIn('session_coaches.training_session_id', (clone $held)->select('training_sessions.id'))
            ->where('session_coaches.presence', CoachPresence::Present->value)
            ->groupBy('coaches.id', 'coaches.name')
            ->selectRaw('coaches.id as id, coaches.name as c, COUNT(*) as n')->get()
            ->map(fn ($r) => ['key' => 'c'.$r->id, 'label' => $r->c, 'count' => (int) $r->n]);
        // Old sessions with no coach line: counted under the typed name.
        $byName = (clone $held)->toBase()
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('session_coaches')->whereColumn('session_coaches.training_session_id', 'training_sessions.id'))
            ->groupBy('training_sessions.coach')->selectRaw('training_sessions.coach as c, COUNT(*) as n')->get()
            ->map(fn ($r) => ['key' => 'n:'.($r->c ?? 'none'), 'label' => $r->c ?: UiLang::get('reports.none'), 'count' => (int) $r->n]);

        return [
            ['type' => 'bar', 'title' => 'reports.chart.held_by_coach', 'unit' => 'reports.kpi.sessions',
                'stats' => $byCoach->concat($byName)->sortByDesc('count')->values()->all()],
        ];
    }
```

- in `base()`, change the loop to `foreach (['state', 'kind'] as $column)` and add after it:

```php
        // A coach (c{id}: any line of the session) or a typed name (n:{name}: sessions without coach lines).
        if ($filters->filled('coach')) {
            $values = array_map('strval', (array) $filters->get('coach'));
            $ids = array_values(array_map(fn (string $v) => (int) substr($v, 1), array_filter($values, fn (string $v) => str_starts_with($v, 'c'))));
            $names = array_values(array_map(fn (string $v) => substr($v, 2), array_filter($values, fn (string $v) => str_starts_with($v, 'n:'))));
            $query->where(function (Builder $q) use ($ids, $names) {
                if ($ids !== []) {
                    $q->orWhereIn('training_sessions.id', DB::table('session_coaches')->whereIn('coach_id', $ids)->select('training_session_id'));
                }
                if ($names !== []) {
                    $q->orWhere(fn (Builder $n) => $n->whereIn('training_sessions.coach', $names)->whereDoesntHave('coachLines'));
                }
            });
        }
```

- add:

```php
    /** @return list<array{value: string, label: string}> coaches with any session line, then names typed on sessions without lines */
    private function coachOptions(): array
    {
        $coaches = Coach::query()->whereIn('id', DB::table('session_coaches')->select('coach_id'))->orderBy('name')->get(['id', 'name'])
            ->map(fn (Coach $c) => ['value' => 'c'.$c->id, 'label' => $c->name]);
        $names = TrainingSession::query()->whereNotNull('coach')->where('coach', '!=', '')->whereDoesntHave('coachLines')
            ->distinct()->orderBy('coach')->pluck('coach')
            ->map(fn (string $n) => ['value' => 'n:'.$n, 'label' => $n]);

        return $coaches->concat($names)->values()->all();
    }
```

- [ ] **Step 3: Run the tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "SessionsOverviewCoachesTest|OperationsReportsTest|Reports"` — Expected: PASS.

- [ ] **Step 4: Commit**

```bash
git add app/Reports/Attendance/SessionsOverview.php tests/Feature/Coaches/SessionsOverviewCoachesTest.php
git commit -m "feat(reports): sessions overview reads coach lines

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 10: Monthly coach presence sheet (PDF)

**Files:**
- Create: `app/Services/Coaches/CoachPresenceSheet.php`, `app/Http/Controllers/CoachPresenceSheetController.php`, `resources/views/pdf/coach-presence-sheet.blade.php`, `tests/Feature/Coaches/CoachPresenceSheetTest.php`
- Modify: `routes/web.php`, `config/permissions.php`, `app/Http/Controllers/CoachController.php`, `resources/js/Pages/Coaches/Index.vue`, `resources/js/i18n/{ar,fr,en}.json`

**Interfaces:**
- Consumes: `session_coaches` (Task 1); `coach.page.counted`, `coach.page.absences`, `coach.page.replacements` (Task 7).
- Produces:
  - `GET /coaches/presence-sheet?month=Y-m&branch_id=`, named `coaches.presence-sheet`. It needs coaches → view (an override in `config/permissions.php`). No money.
  - `CoachPresenceSheet::build(string $month, ?int $branchId): array{days: list<int>, rows: list<array{name, cells: array<int, string>, present: int, absent: int, replacements: int}>}`.
    - Cell codes: `P` present, `R` present as a replacement, `A` absent, `—` cancelled session, `?` not answered. Two sessions on the same day are joined with `/`.
    - `present` counts P and R lines on held sessions.
  - The Coaches list gets a `branches` prop (`[{id, name}]`) and a "Presence sheet" control (month + branch).

- [ ] **Step 1: Write the failing tests**

`tests/Feature/Coaches/CoachPresenceSheetTest.php`:

```php
<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\Branch;
use App\Services\Coaches\CoachPresenceSheet;
use App\Services\Pdf\PdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachPresenceSheetTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    #[Test]
    public function the_sheet_has_a_code_per_day_and_totals_per_coach(): void
    {
        $u15 = $this->category();
        $walid = $this->coach(['name' => 'Walid']);
        $karim = $this->coach(['name' => 'Karim']);
        $held = fn (string $date, array $extra = []) => $this->training($u15, $date, $extra + ['state' => SessionState::Held]);

        $this->line($held('2026-10-05'), $walid, ['presence' => 'present', 'rate' => '0']);
        $usual = $this->line($s = $held('2026-10-06'), $walid, ['presence' => 'absent']);
        $this->line($s, $karim, ['presence' => 'present', 'rate' => '0', 'replaces_id' => $usual->id]);
        $this->line($this->training($u15, '2026-10-07', ['state' => SessionState::Cancelled]), $walid);
        $this->line($this->training($u15, '2026-10-08'), $walid);
        $this->line($held('2026-10-09'), $walid, ['presence' => 'present', 'rate' => '0']);
        $this->line($held('2026-10-09', ['start_time' => '09:00', 'end_time' => '10:00']), $walid, ['presence' => 'absent']);
        $this->line($held('2026-11-02'), $walid, ['presence' => 'present', 'rate' => '0']); // other month

        $sheet = app(CoachPresenceSheet::class)->build('2026-10', null);

        $this->assertCount(31, $sheet['days']);
        $this->assertSame(['Karim', 'Walid'], array_column($sheet['rows'], 'name'));
        [$k, $w] = $sheet['rows'];
        $this->assertSame([6 => 'R'], $k['cells']);
        $this->assertSame([1, 0, 1], [$k['present'], $k['absent'], $k['replacements']]);
        $this->assertSame([5 => 'P', 6 => 'A', 7 => '—', 8 => '?', 9 => 'A/P'], $w['cells']);
        $this->assertSame([2, 2, 0], [$w['present'], $w['absent'], $w['replacements']]);
    }

    #[Test]
    public function the_sheet_keeps_to_one_branch_when_asked(): void
    {
        $u15 = $this->category();
        $swim = Branch::create(['name' => 'Swimming', 'code' => 'SW']);
        $foot = Branch::create(['name' => 'Football', 'code' => 'FB']);
        $coach = $this->coach(['name' => 'Walid']);
        $this->line($this->training($u15, '2026-10-05', ['branch_id' => $swim->id, 'state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '0']);
        $this->line($this->training($u15, '2026-10-06', ['branch_id' => $foot->id, 'state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '0']);

        $this->assertSame([5 => 'P'], app(CoachPresenceSheet::class)->build('2026-10', $swim->id)['rows'][0]['cells']);
    }

    #[Test]
    public function the_pdf_needs_the_coaches_right_and_prints_the_names(): void
    {
        $u15 = $this->category();
        $this->line($this->training($u15, '2026-10-05', ['state' => SessionState::Held]), $this->coach(['name' => 'Walid']), ['presence' => 'present', 'rate' => '0']);

        $this->actingAs($this->userWith(['attendance' => ['view']]))->get(route('coaches.presence-sheet', ['month' => '2026-10']))->assertForbidden();

        $seen = new \ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('stream')->once()->andReturnUsing(function (string $html, string $filename) use ($seen) {
                $seen['html'] = $html;
                $seen['file'] = $filename;

                return response('pdf');
            });
        });
        $this->actingAs($this->userWith(['coaches' => ['view']]))->get(route('coaches.presence-sheet', ['month' => '2026-10']))->assertOk();

        $this->assertStringContainsString('Walid', $seen['html']);
        $this->assertSame('coach-presence-2026-10.pdf', $seen['file']);
    }
}
```

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter CoachPresenceSheetTest` — Expected: FAIL.

- [ ] **Step 2: `CoachPresenceSheet`**

`app/Services/Coaches/CoachPresenceSheet.php`:

```php
<?php

namespace App\Services\Coaches;

use App\Enums\CoachPresence;
use App\Enums\SessionState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The monthly coach presence sheet: coaches × days. P present, R present as
 * a replacement, A absent, — cancelled session, ? not answered; two sessions
 * on one day are joined with "/". No money on it.
 */
final class CoachPresenceSheet
{
    /** @return array{days: list<int>, rows: list<array{name: string, cells: array<int, string>, present: int, absent: int, replacements: int}>} */
    public function build(string $month, ?int $branchId): array
    {
        $first = CarbonImmutable::createFromFormat('!Y-m', $month);
        $lines = DB::table('session_coaches')
            ->join('training_sessions', 'training_sessions.id', '=', 'session_coaches.training_session_id')
            ->join('coaches', 'coaches.id', '=', 'session_coaches.coach_id')
            ->whereBetween('training_sessions.date', [$first->toDateString(), $first->endOfMonth()->toDateString()])
            ->when($branchId !== null, fn ($q) => $q->where('training_sessions.branch_id', $branchId))
            ->orderBy('coaches.name')->orderBy('coaches.id')->orderBy('training_sessions.date')->orderBy('training_sessions.start_time')
            ->get(['session_coaches.coach_id', 'session_coaches.presence', 'session_coaches.replaces_id', 'coaches.name', 'training_sessions.date', 'training_sessions.state']);

        $rows = [];
        foreach ($lines->groupBy('coach_id') as $coachLines) {
            $cells = [];
            $present = $absent = $replacements = 0;
            foreach ($coachLines as $line) {
                $code = match (true) {
                    $line->state === SessionState::Cancelled->value => '—',
                    $line->presence === CoachPresence::Present->value => $line->replaces_id !== null ? 'R' : 'P',
                    $line->presence === CoachPresence::Absent->value => 'A',
                    default => '?',
                };
                $day = (int) substr((string) $line->date, 8, 2);
                $cells[$day] = isset($cells[$day]) ? $cells[$day].'/'.$code : $code;
                if (($code === 'P' || $code === 'R') && $line->state === SessionState::Held->value) {
                    $present++;
                }
                $absent += $code === 'A' ? 1 : 0;
                $replacements += $code === 'R' ? 1 : 0;
            }
            $rows[] = ['name' => (string) $coachLines->first()->name, 'cells' => $cells, 'present' => $present, 'absent' => $absent, 'replacements' => $replacements];
        }

        return ['days' => range(1, (int) $first->daysInMonth), 'rows' => $rows];
    }
}
```

- [ ] **Step 3: Controller, route, permission override**

`app/Http/Controllers/CoachPresenceSheetController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Services\Coaches\CoachPresenceSheet;
use App\Services\Pdf\ClubHeader;
use App\Services\Pdf\PdfService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The monthly coach presence sheet, A4 landscape (coaches → view; no money). */
class CoachPresenceSheetController extends Controller
{
    public function __invoke(Request $request, CoachPresenceSheet $sheet, PdfService $pdf): Response
    {
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);
        $branch = isset($data['branch_id']) ? Branch::find($data['branch_id']) : null;
        $locale = app()->getLocale();

        $html = view('pdf.coach-presence-sheet', [
            'club' => ClubHeader::data(),
            'branch' => $branch?->localized_name,
            'monthLabel' => CarbonImmutable::createFromFormat('!Y-m', $data['month'])->locale($locale)->translatedFormat('F Y'),
            'rtl' => $locale === 'ar',
            ...$sheet->build($data['month'], $branch?->id),
        ])->render();

        return $pdf->stream($html, "coach-presence-{$data['month']}.pdf", $locale === 'ar', true);
    }
}
```

In `routes/web.php`, import `App\Http\Controllers\CoachPresenceSheetController` and add, before the `Route::resource('coaches', …)` line:

```php
        Route::get('/coaches/presence-sheet', CoachPresenceSheetController::class)->name('coaches.presence-sheet');
```

In `config/permissions.php`, in `'overrides'` next to the other print overrides, add:

```php
        // "presence-sheet" is not a view verb: printing the coach sheet needs only coaches → view.
        'coaches.presence-sheet' => ['coaches', 'view'],
```

- [ ] **Step 4: PDF view**

`resources/views/pdf/coach-presence-sheet.blade.php`:

```blade
@php
    $L = fn (string $key) => \App\Support\UiLang::get($key);
    $start = $rtl ? 'right' : 'left';
    $footer = ($branch ? $branch.' · ' : '').$monthLabel.' — '.strtr($L('att.sheet.page'), ['{page}' => '{PAGENO}', '{pages}' => '{nbpg}']);
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-size: 9px; color: #1e293b; }
        .title { font-size: 15px; font-weight: bold; color: #02a85c; }
        .sub { font-size: 11px; color: #334155; margin-bottom: 6px; }
        table.sheet { width: 100%; border-collapse: collapse; }
        table.sheet th { background: #f1f5f9; color: #334155; font-size: 8px; padding: 2px; border: 1px solid #94a3b8; text-align: center; }
        table.sheet td { height: 6mm; padding: 1px 2px; border: 1px solid #94a3b8; text-align: center; font-size: 8px; font-weight: bold; }
        td.name { text-align: {{ $start }}; white-space: nowrap; }
        th.total, td.total { background: #f8fafc; }
        .legend { margin-top: 5px; font-size: 8px; color: #64748b; }
        .muted { color: #64748b; }
    </style>
</head>
<body>
    <htmlpagefooter name="sheet"><div style="font-size:7px; color:#94a3b8; text-align:center;">{{ $footer }}</div></htmlpagefooter>
    <sethtmlpagefooter name="sheet" value="on" />

    @include('pdf.partials.header')
    <div class="title">{{ $L('coach.sheet.title') }}</div>
    <div class="sub">@if ($branch){{ $L('branch') }}: <b>{{ $branch }}</b> &middot; @endif{{ $L('coach.sheet.month') }}: <b>{{ $monthLabel }}</b></div>

    @if ($rows === [])
        <div class="muted">{{ $L('coach.sheet.none') }}</div>
    @else
        <table class="sheet">
            <thead>
                <tr>
                    <th>{{ $L('att.coach') }}</th>
                    @foreach ($days as $day)
                        <th>{{ $day }}</th>
                    @endforeach
                    <th class="total">{{ $L('coach.page.counted') }}</th>
                    <th class="total">{{ $L('coach.page.absences') }}</th>
                    <th class="total">{{ $L('coach.page.replacements') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <td class="name">{{ $row['name'] }}</td>
                        @foreach ($days as $day)
                            <td>{{ $row['cells'][$day] ?? '' }}</td>
                        @endforeach
                        <td class="total">{{ $row['present'] }}</td>
                        <td class="total">{{ $row['absent'] }}</td>
                        <td class="total">{{ $row['replacements'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <div class="legend">{{ $L('coach.sheet.legend') }}</div>
    @endif
</body>
</html>
```

- [ ] **Step 5: Presence sheet control on the Coaches list**

In `app/Http/Controllers/CoachController.php` `index()`, add `use App\Models\Branch;` and the prop:

```php
            // The presence sheet's branch choice.
            'branches' => Branch::query()->orderBy('id')->get()->map(fn (Branch $b) => ['id' => $b->id, 'name' => $b->localized_name])->values(),
```

In `resources/js/Pages/Coaches/Index.vue`:
- add the prop `branches: { type: Array, default: () => [] },` and `import { localToday } from '@/lib/localDate';`;
- add to the script:

```js
// ---- Monthly presence sheet ----
const sheetMonth = ref(localToday().slice(0, 7));
const sheetBranch = ref('');
const sheetHref = computed(() => route('coaches.presence-sheet', { month: sheetMonth.value, ...(sheetBranch.value ? { branch_id: sheetBranch.value } : {}) }));
```

- in the filters row (the `div` holding the search `TextInput`), add at the end:

```html
                <div class="ms-auto flex flex-wrap items-center gap-2">
                    <input v-model="sheetMonth" type="month" :aria-label="t('coach.sheet.month')" class="rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800" />
                    <select v-if="branches.length" v-model="sheetBranch" :aria-label="t('branch')" class="rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                        <option value="">{{ t('coach.sheet.all_branches') }}</option>
                        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                    </select>
                    <IconButton :href="sheetHref" external target="_blank" icon="print" :label="t('coach.sheet.open')" />
                </div>
```

- [ ] **Step 6: i18n keys**

| Key | en | fr | ar |
|---|---|---|---|
| `coach.sheet.all_branches` | All branches | Toutes les branches | كل الفروع |
| `coach.sheet.legend` | P present · R replacement · A absent · — cancelled · ? not answered | P présent · R remplacement · A absent · — annulée · ? sans réponse | P حاضر · R تعويض · A غائب · — ملغاة · ? بدون إجابة |
| `coach.sheet.month` | Month | Mois | الشهر |
| `coach.sheet.none` | No coach on a session this month. | Aucun entraîneur sur une séance ce mois-ci. | لا يوجد مدرب في أي حصة هذا الشهر. |
| `coach.sheet.open` | Presence sheet | Feuille de présence | ورقة الحضور |
| `coach.sheet.title` | Coach presence sheet | Feuille de présence des entraîneurs | ورقة حضور المدربين |

Run: `npm run i18n:check` — Expected: clean.

- [ ] **Step 7: Run the tests and build**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit --filter "CoachPresenceSheetTest|CoachCrudTest|PermissionMap|Permission"` — Expected: PASS.
Run: `npm run build` — Expected: success.

- [ ] **Step 8: Commit**

```bash
git add app/Services/Coaches/CoachPresenceSheet.php app/Http/Controllers/CoachPresenceSheetController.php resources/views/pdf/coach-presence-sheet.blade.php routes/web.php config/permissions.php app/Http/Controllers/CoachController.php resources/js/Pages/Coaches/Index.vue resources/js/i18n/en.json resources/js/i18n/fr.json resources/js/i18n/ar.json tests/Feature/Coaches/CoachPresenceSheetTest.php
git commit -m "feat(coaches): monthly coach presence sheet

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 11: Whole-branch verification

**Files:** none new (fix only what the checks below find).

- [ ] **Step 1: Full suite**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`
Expected: all green, except tests that already fail on `feat/coaches-p1` for reasons outside this branch. Compare against a run on the P1 tip if anything fails.

- [ ] **Step 2: i18n and build**

Run: `npm run i18n:check` and `npm run build`. Expected: clean, success.

- [ ] **Step 3: Leftovers**

Search `app/`, `resources/js/` and `resources/views/` for `lastCoach`, `log.coach` and `editForm.coach`. Expected: no match. The `training_sessions.coach` column stays, as read-only history.

- [ ] **Step 4: MySQL dry run**

On a private MariaDB/MySQL (never the user's databases), run `php artisan migrate:fresh`, then `php artisan migrate:rollback --step=1`, then `php artisan migrate`. Then run the `--filter Coaches` tests against it.
Expected: all three commands succeed and the tests pass.

- [ ] **Step 5: Report**

Write what was run and its output tails to the report file named in the dispatch. No commit unless a fix was needed.
