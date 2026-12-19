# Player batch P2 — Institutions list — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the free-text school name of a player's academic year with a managed list of institutions (name, type, wilaya, city, address), kept in App Configuration and picked (or quick-added) in the academic forms.

**Architecture:** New `institutions` table + `Institution` model; `player_academic_years.institution_id` (nullable FK, nullOnDelete) next to the old `institution` text, which stays as a read-only fallback. A data migration turns each distinct typed name into one institution and links the years. `PlayerAcademicYear::institutionLabel()` (appended as `institution_label`) gives "Name (City)" or the old text, and every screen and PDF prints it. The list follows the App Configuration template (own `institutions` right, resource controller, `Settings/Institutions.vue`); two JSON endpoints (`institutions.quick.store`, `institutions.geo`) serve the quick-add modal on the player page. The wilaya/commune lists move from `PlayerController::algeriaGeo()` to `App\Support\AlgeriaGeo::lists()`.

**Tech Stack:** Laravel 13, PHPUnit 11 (`#[Test]` attributes, `RefreshDatabase`), Inertia v2 + Vue 3 `<script setup>`, vue-i18n flat dotted keys in `resources/js/i18n/{ar,en,fr}.json`, JS unit tests via `node --test tests/js/*.mjs`.

**Spec:** `docs/superpowers/specs/2026-12-18-player-batch-dec-design.md` (section P2, "Owner decisions", "Cross-cutting").

## Global Constraints

- Work only in the worktree `D:\irnb-p1` on branch `feat/player-batch-p2`; never edit `D:\irnb-laravel`. In Git Bash, start each command with `cd /d/irnb-p1 && …` (the working directory resets between commands). Python is not installed.
- Stage explicit files only (`git add <path>`), never `git add -A` / `git add .`.
- Never run two PHPUnit processes at once. Focused tests: `php artisan test --filter=…`. Full suite once at the end: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`.
- Feature tests that render an Inertia page need the Vite manifest to contain that page: run `npm run build` after adding or changing a page/component and before running such tests. If `bootstrap/cache/config.php` exists the tests refuse to run: `php artisan config:clear` first (also after permission config changes).
- i18n: flat dotted keys; insert only (never rename or remove); the three locales get the same keys; add keys with `node scripts/i18n-add.mjs <file.json>` (it inserts in place in all three catalogs); `npm run i18n:check` must pass. Use `t()` directly (vue-i18n `te()` is unreliable for flash keys). A key segment after an existing message key must not be a String method name (`link`, `search`, …): all new UI keys live under the new `inst.` prefix, which is not itself a message.
- Migrations must be desktop-safe: the desktop build runs `migrate` on every boot and never seeds. No seeding; every DDL step guarded (`hasTable` / `hasColumn`); the data migration is idempotent; rights for the new `institutions` module come from a grant migration to `is_system` roles; SQL must work on SQLite and MySQL (no SQLite-only functions).
- SQLite rebuilds a table to add a foreign key. The migration that adds `player_academic_years.institution_id` must declare `public $withinTransaction = false;` — inside a transaction `PRAGMA foreign_keys=OFF` is a no-op and dropping the old table would cascade-delete every `player_academic_records` row.
- No CDN or remote resources. Dark mode (on dark backgrounds use `primary-300`, not `primary-400`) and 320 px phone width must work; lists on phones use `PhoneCardList`; search inputs use `:value` + `@input`, never `v-model` (Arabic IME).
- Help Center: no article describes the academic section or its institution field (checked: `resources/help/**` has no "institution", "établissement", "المؤسسة" or academic article). P2 changes no help article.
- Owner decisions (do not reopen): institution fields name (required, ≤255), type nullable in `primary|middle|secondary|university|vocational`, wilaya_id nullable FK `country_states` nullOnDelete, city nullable, address nullable; exact name+city duplicate → warning in the form, never a block; list name «المؤسسات التعليمية» / Établissements / Institutions; own `institutions` right; delete refused while a school year uses it; picker label "Name — City", institutions whose type matches the year's level first; "+ New" quick add only with `institutions` → add, new one selected on save; display "Name (City)" everywhere, falling back to the old text.
- Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

---

### Task 1: Institutions table, model, and the link on academic years

**Files:**
- Create: `database/migrations/2026_12_18_100000_create_institutions_table.php`
- Create: `app/Models/Institution.php`
- Modify: `app/Models/PlayerAcademicYear.php`
- Test: `tests/Feature/InstitutionModelTest.php`

**Interfaces:**
- Consumes: existing `country_states` table (`App\Models\CountryState`), `player_academic_years` table (`App\Models\PlayerAcademicYear`, column `institution` = old free text).
- Produces:
  - Table `institutions`: `id`, `name` string(255), `type` string(20) nullable, `wilaya_id` nullable FK `country_states` nullOnDelete, `city` string nullable, `address` string nullable, timestamps, index on `name`.
  - Column `player_academic_years.institution_id` nullable FK `institutions` nullOnDelete.
  - `App\Models\Institution` — `const TYPES = ['primary', 'middle', 'secondary', 'university', 'vocational']`; fillable `name, type, wilaya_id, city, address`; `wilaya(): BelongsTo` (CountryState, `wilaya_id`); `academicYears(): HasMany` (PlayerAcademicYear); `isInUse(): bool`; `label(): string` ("Name (City)" or "Name"); `static options(): Collection` (all rows ordered by name, columns `id, name, city, type`).
  - `PlayerAcademicYear` — `institution_id` fillable; `school(): BelongsTo` (Institution via `institution_id`; named `school` because `institution` is the old text column); `institutionLabel(): ?string`; appended attribute `institution_label`.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/InstitutionModelTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\CountryState;
use App\Models\Institution;
use App\Models\Player;
use App\Models\PlayerAcademicYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class InstitutionModelTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function year(array $attributes = []): PlayerAcademicYear
    {
        $player = Player::create([
            'membership_id' => '60'.str_pad((string) ++$this->seq, 8, '0', STR_PAD_LEFT),
            'firstname' => 'A',
            'lastname' => 'Student',
            'is_student' => true,
            'outstanding_debt' => 0,
        ]);

        return $player->academicYears()->create(array_merge(
            ['academic_year' => 2025, 'education_level' => 'secondary'],
            $attributes,
        ));
    }

    #[Test]
    public function the_five_types_are_in_school_order(): void
    {
        $this->assertSame(['primary', 'middle', 'secondary', 'university', 'vocational'], Institution::TYPES);
    }

    #[Test]
    public function a_linked_year_shows_the_institution_name_and_city(): void
    {
        $lycee = Institution::create(['name' => 'Lycée Ibn Khaldoun', 'type' => 'secondary', 'city' => 'Béjaïa']);
        $year = $this->year(['institution' => 'old typed text', 'institution_id' => $lycee->id]);

        $this->assertSame('Lycée Ibn Khaldoun (Béjaïa)', $year->fresh()->institutionLabel());
        $this->assertSame('Lycée Ibn Khaldoun (Béjaïa)', $year->fresh()->toArray()['institution_label']);
    }

    #[Test]
    public function an_institution_without_a_city_shows_its_name_alone(): void
    {
        $cem = Institution::create(['name' => 'CEM El Feth']);

        $this->assertSame('CEM El Feth', $cem->label());
        $this->assertSame('CEM El Feth', $this->year(['institution_id' => $cem->id])->fresh()->institutionLabel());
    }

    #[Test]
    public function an_unlinked_year_falls_back_to_the_old_text(): void
    {
        $this->assertSame('Lycée El Khansa', $this->year(['institution' => '  Lycée El Khansa '])->fresh()->institutionLabel());
        PlayerAcademicYear::query()->delete();
        $this->assertNull($this->year(['institution' => '   '])->fresh()->institutionLabel());
        PlayerAcademicYear::query()->delete();
        $this->assertNull($this->year()->fresh()->institution_label);
    }

    #[Test]
    public function an_institution_knows_its_wilaya_and_whether_a_year_uses_it(): void
    {
        $ghardaia = CountryState::query()->where('code', '47')->firstOrFail();
        $institution = Institution::create(['name' => 'Lycée Moufdi Zakaria', 'wilaya_id' => $ghardaia->id, 'city' => 'Ghardaïa']);

        $this->assertSame('47', $institution->wilaya->code);
        $this->assertFalse($institution->isInUse());

        $this->year(['institution_id' => $institution->id]);
        $this->assertTrue($institution->fresh()->isInUse());
    }

    #[Test]
    public function deleting_an_institution_unlinks_its_years(): void
    {
        $institution = Institution::create(['name' => 'Gone']);
        $year = $this->year(['institution_id' => $institution->id]);

        $institution->delete();

        $this->assertNull($year->fresh()->institution_id);
    }

    #[Test]
    public function options_are_slim_and_by_name(): void
    {
        Institution::create(['name' => 'Lycée B', 'city' => 'Alger', 'type' => 'secondary', 'address' => 'Rue 1']);
        Institution::create(['name' => 'CEM A']);

        $options = Institution::options();

        $this->assertSame(['CEM A', 'Lycée B'], $options->pluck('name')->all());
        $this->assertSame(['id', 'name', 'city', 'type'], array_keys($options->first()->toArray()));
    }

    #[Test]
    public function adding_the_link_keeps_every_trimester(): void
    {
        $migration = require database_path('migrations/2026_12_18_100000_create_institutions_table.php');
        $year = $this->year();
        $year->records()->create(['period' => 'T1', 'gpa' => 12]);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('player_academic_years', 'institution_id'));
        $this->assertFalse(Schema::hasTable('institutions'));

        $migration->up();
        $this->assertTrue(Schema::hasColumn('player_academic_years', 'institution_id'));
        // The SQLite rebuild of player_academic_years must not cascade away its trimesters.
        $this->assertSame(1, DB::table('player_academic_records')->where('player_academic_year_id', $year->id)->count());

        $migration->up(); // a second boot of the desktop app: nothing to do, no error
        $this->assertTrue(Schema::hasTable('institutions'));
    }
}
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=InstitutionModelTest`
Expected: FAIL — `Class "App\Models\Institution" not found` (and the migration file is missing).

- [ ] **Step 3: Create the migration**

Create `database/migrations/2026_12_18_100000_create_institutions_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Schools, lycées, universities and training centres (owner, 2026-12-18),
 * picked on each school year instead of a typed name. The old `institution`
 * text column stays as a read-only fallback.
 *
 * Runs outside a transaction: on SQLite adding the foreign key rebuilds
 * player_academic_years, and only outside a transaction can foreign keys be
 * switched off for it — inside one, dropping the old table would cascade away
 * every trimester (player_academic_records). Each step checks its own work,
 * because the desktop build runs migrate on every boot.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasTable('institutions')) {
            Schema::create('institutions', function (Blueprint $table) {
                $table->id();
                $table->string('name', 255);
                // primary | middle | secondary | university | vocational (Institution::TYPES)
                $table->string('type', 20)->nullable();
                $table->foreignId('wilaya_id')->nullable()->constrained('country_states')->nullOnDelete();
                $table->string('city')->nullable();
                $table->string('address')->nullable();
                $table->timestamps();

                $table->index('name');
            });
        }

        if (! Schema::hasColumn('player_academic_years', 'institution_id')) {
            Schema::table('player_academic_years', function (Blueprint $table) {
                $table->foreignId('institution_id')->nullable()->after('institution')
                    ->constrained('institutions')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('player_academic_years', 'institution_id')) {
            Schema::table('player_academic_years', function (Blueprint $table) {
                $table->dropConstrainedForeignId('institution_id');
            });
        }

        Schema::dropIfExists('institutions');
    }
};
```

- [ ] **Step 4: Create the model**

Create `app/Models/Institution.php`:

```php
<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A school, lycée, university or training centre a player attends
 * (App Configuration list, picked on each school year).
 */
class Institution extends Model
{
    use SerializesClubDates;

    /** In school order. Mirrored by INSTITUTION_TYPES in resources/js/lib/institutions.js. */
    public const TYPES = ['primary', 'middle', 'secondary', 'university', 'vocational'];

    protected $fillable = ['name', 'type', 'wilaya_id', 'city', 'address'];

    public function wilaya(): BelongsTo
    {
        return $this->belongsTo(CountryState::class, 'wilaya_id');
    }

    public function academicYears(): HasMany
    {
        return $this->hasMany(PlayerAcademicYear::class);
    }

    /** A school year points at it: it stays (Venue rule). */
    public function isInUse(): bool
    {
        return $this->academicYears()->exists();
    }

    /** "Name (City)", or the name alone when no city is known. */
    public function label(): string
    {
        return $this->city ? "{$this->name} ({$this->city})" : $this->name;
    }

    /**
     * The slim list the academic forms pick from.
     *
     * @return Collection<int, Institution>
     */
    public static function options(): Collection
    {
        return self::query()->orderBy('name')->get(['id', 'name', 'city', 'type']);
    }
}
```

- [ ] **Step 5: Link the academic year**

In `app/Models/PlayerAcademicYear.php`, replace:

```php
    protected $fillable = ['player_id', 'academic_year', 'education_level', 'institution', 'field_of_study'];

    protected $appends = ['scale', 'average', 'is_provisional'];
```

with:

```php
    // `institution` is the old typed name: read-only fallback since the
    // institutions list (2026-12-18); new choices go to `institution_id`.
    protected $fillable = ['player_id', 'academic_year', 'education_level', 'institution', 'institution_id', 'field_of_study'];

    protected $appends = ['scale', 'average', 'is_provisional', 'institution_label'];
```

and after the `player()` method add:

```php
    /** The picked institution. Not `institution()`: that name is the old text column. */
    public function school(): BelongsTo
    {
        return $this->belongsTo(Institution::class, 'institution_id');
    }

    /** "Name (City)" of the picked institution; the old typed text when none is picked. */
    public function institutionLabel(): ?string
    {
        if ($this->institution_id && $this->school) {
            return $this->school->label();
        }

        $text = trim((string) $this->institution);

        return $text === '' ? null : $text;
    }

    public function getInstitutionLabelAttribute(): ?string
    {
        return $this->institutionLabel();
    }
```

- [ ] **Step 6: Run the tests to verify they pass**

Run: `cd /d/irnb-p1 && php artisan test --filter=InstitutionModelTest`
Expected: PASS (8 tests).

Then the academic tests that serialize years: `cd /d/irnb-p1 && php artisan test --filter="PlayerAcademicRecordTest|PlayerAcademicYearTest|AcademicResultsPrintTest"`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
cd /d/irnb-p1 && git add database/migrations/2026_12_18_100000_create_institutions_table.php app/Models/Institution.php app/Models/PlayerAcademicYear.php tests/Feature/InstitutionModelTest.php
git commit -m "feat(institutions): institutions table and the link on school years

institution_id on player_academic_years (nullOnDelete), the old typed name
kept as a read-only fallback. institution_label gives 'Name (City)' or the
old text. Migration runs outside a transaction so the SQLite rebuild never
cascades away trimesters.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Turn the typed school names into institutions

**Files:**
- Create: `database/migrations/2026_12_18_100001_link_academic_years_to_institutions.php`
- Test: `tests/Feature/InstitutionBackfillTest.php`

**Interfaces:**
- Consumes: table `institutions` and column `player_academic_years.institution_id` from Task 1; model `App\Models\Institution` (tests only).
- Produces: a migration whose `up()` creates one institution (name only, `city` null, `type` guessed) per distinct trimmed non-empty `player_academic_years.institution` text among years with `institution_id` null, and links those years. Level → type: `primary→primary`, `middle→middle`, `secondary→secondary`, `vocational→vocational`, `licence|master|doctorate→university`, other → null. The guessed type comes from the most common `education_level` of the name's years (tie: the level of the oldest year). Re-running creates nothing; a name already created with no city is reused.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/InstitutionBackfillTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\Player;
use App\Models\PlayerAcademicYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class InstitutionBackfillTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_18_100001_link_academic_years_to_institutions.php'))->up();
    }

    private function player(): Player
    {
        return Player::create([
            'membership_id' => '62'.str_pad((string) ++$this->seq, 8, '0', STR_PAD_LEFT),
            'firstname' => 'B'.$this->seq,
            'lastname' => 'Backfill',
            'is_student' => true,
            'outstanding_debt' => 0,
        ]);
    }

    /** Raw insert: the level column takes any string, as on old databases. */
    private function year(?string $institution, string $level = 'secondary', int $academicYear = 2025): PlayerAcademicYear
    {
        $id = DB::table('player_academic_years')->insertGetId([
            'player_id' => $this->player()->id,
            'academic_year' => $academicYear,
            'education_level' => $level,
            'institution' => $institution,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PlayerAcademicYear::findOrFail($id);
    }

    #[Test]
    public function each_distinct_typed_name_becomes_one_institution_and_its_years_point_at_it(): void
    {
        $a = $this->year(' Lycée El Khansa ');
        $b = $this->year('Lycée El Khansa');
        $c = $this->year('CEM Ibn Badis', 'middle');
        $blank = $this->year('   ');
        $none = $this->year(null);

        $this->migrate();

        $this->assertSame(['CEM Ibn Badis', 'Lycée El Khansa'], Institution::orderBy('name')->pluck('name')->all());
        $khansa = Institution::where('name', 'Lycée El Khansa')->sole();
        $this->assertSame('secondary', $khansa->type);
        $this->assertNull($khansa->city);
        $this->assertSame($khansa->id, $a->fresh()->institution_id);
        $this->assertSame($khansa->id, $b->fresh()->institution_id);
        $this->assertSame('middle', Institution::where('name', 'CEM Ibn Badis')->value('type'));
        $this->assertSame(Institution::where('name', 'CEM Ibn Badis')->value('id'), $c->fresh()->institution_id);
        $this->assertNull($blank->fresh()->institution_id);
        $this->assertNull($none->fresh()->institution_id);
        // The typed text is kept as it was (read-only fallback).
        $this->assertSame(' Lycée El Khansa ', $a->fresh()->institution);
    }

    #[Test]
    public function the_type_follows_the_most_common_level_of_the_names_years(): void
    {
        $this->year('Université de Béjaïa', 'master');
        $this->year('Université de Béjaïa', 'licence');
        $this->year('Université de Béjaïa', 'licence');
        $this->year('École El Fath', 'primary');
        $this->year('École El Fath', 'middle'); // tie: the oldest year's level wins
        $this->year('Crèche Les Petits', 'kindergarten'); // unknown level: no type

        $this->migrate();

        $this->assertSame('university', Institution::where('name', 'Université de Béjaïa')->value('type'));
        $this->assertSame('primary', Institution::where('name', 'École El Fath')->value('type'));
        $this->assertNull(Institution::where('name', 'Crèche Les Petits')->value('type'));
    }

    #[Test]
    public function a_second_run_creates_nothing_and_links_a_new_year_to_the_existing_institution(): void
    {
        $this->year('Lycée El Khansa');
        $this->migrate();
        $this->migrate();
        $this->assertSame(1, Institution::count());

        $late = $this->year('Lycée El Khansa', 'secondary', 2026);
        $this->migrate();

        $this->assertSame(1, Institution::count());
        $this->assertSame(Institution::sole()->id, $late->fresh()->institution_id);
    }

    #[Test]
    public function a_year_already_linked_is_left_alone(): void
    {
        $picked = Institution::create(['name' => 'Lycée Moufdi Zakaria', 'city' => 'Ghardaïa']);
        $year = $this->year('Some other text');
        $year->update(['institution_id' => $picked->id]);

        $this->migrate();

        $this->assertSame(1, Institution::count());
        $this->assertSame($picked->id, $year->fresh()->institution_id);
    }
}
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=InstitutionBackfillTest`
Expected: FAIL — `Failed opening required '.../2026_12_18_100001_link_academic_years_to_institutions.php'`.

- [ ] **Step 3: Write the data migration**

Create `database/migrations/2026_12_18_100001_link_academic_years_to_institutions.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The school names typed so far become institutions (owner, 2026-12-18): one
 * per distinct trimmed name, linked to the years that typed it. The typed
 * text stays on the year as a read-only fallback.
 *
 * Idempotent (the desktop build runs migrate on every boot): only years with
 * no institution yet are read, and a name already created without a city is
 * reused, so a second run creates nothing and a half-done run finishes. On
 * MySQL that lookup ignores case (column collation): two spellings differing
 * only in case share one institution there.
 *
 * The type is guessed from the most common education level of the name's
 * years (tie: the level of the oldest year); an unknown level gives no type.
 * Self-contained on purpose: a migration must not depend on app classes.
 */
return new class extends Migration
{
    private const LEVEL_TO_TYPE = [
        'primary' => 'primary',
        'middle' => 'middle',
        'secondary' => 'secondary',
        'vocational' => 'vocational',
        'licence' => 'university',
        'master' => 'university',
        'doctorate' => 'university',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('institutions') || ! Schema::hasColumn('player_academic_years', 'institution_id')) {
            return;
        }

        $groups = [];
        $rows = DB::table('player_academic_years')
            ->whereNull('institution_id')
            ->whereNotNull('institution')
            ->orderBy('id')
            ->get(['id', 'institution', 'education_level']);

        foreach ($rows as $row) {
            $name = self::clean((string) $row->institution);
            if ($name === '') {
                continue;
            }
            $groups[$name]['ids'][] = (int) $row->id;
            $groups[$name]['levels'][] = (string) $row->education_level;
        }

        foreach ($groups as $name => $group) {
            $name = (string) $name; // a numeric name became an int array key

            $id = DB::table('institutions')->where('name', $name)->whereNull('city')->orderBy('id')->value('id');
            if ($id === null) {
                $now = now();
                $id = DB::table('institutions')->insertGetId([
                    'name' => $name,
                    'type' => self::guessType($group['levels']),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            foreach (array_chunk($group['ids'], 500) as $chunk) {
                DB::table('player_academic_years')->whereIn('id', $chunk)->update(['institution_id' => $id]);
            }
        }
    }

    /** Links may have been edited since: nothing to undo safely. */
    public function down(): void {}

    /** Trimmed of ASCII and no-break spaces. */
    private static function clean(string $text): string
    {
        return (string) preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $text);
    }

    /** @param  list<string>  $levels  in year order, oldest first */
    private static function guessType(array $levels): ?string
    {
        $counts = array_count_values($levels); // keys in order of first appearance
        arsort($counts); // stable since PHP 8: a tie keeps the oldest year's level first

        return self::LEVEL_TO_TYPE[array_key_first($counts)] ?? null;
    }
};
```

- [ ] **Step 4: Run the tests to verify they pass**

Run: `cd /d/irnb-p1 && php artisan test --filter=InstitutionBackfillTest`
Expected: PASS (4 tests).

- [ ] **Step 5: Commit**

```bash
cd /d/irnb-p1 && git add database/migrations/2026_12_18_100001_link_academic_years_to_institutions.php tests/Feature/InstitutionBackfillTest.php
git commit -m "feat(institutions): typed school names become institutions, years linked

One institution per distinct trimmed name, type guessed from the most
common level of its years. Idempotent: a re-run creates nothing and a late
year with a known name joins the existing institution.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: Shared wilaya/commune lists (`AlgeriaGeo`)

**Files:**
- Create: `app/Support/AlgeriaGeo.php`
- Modify: `app/Http/Controllers/PlayerController.php` (method `algeriaGeo()` and its two callers in `create()` and `edit()`; imports)
- Test: `tests/Feature/AlgeriaGeoTest.php` (and the existing `tests/Feature/PlayerWilayaTest.php` as regression)

**Interfaces:**
- Consumes: `App\Models\CountryState` (`code`, `name`, `name_fr`, `name_ar`, `ar_name`, `external_id`, appended `localized_name`), `database/seeders/algeria_wilayas.json` (`communes` keyed by official wilaya number).
- Produces: `App\Support\AlgeriaGeo::lists(): array` → `['wilayas' => list<array{id:int, code:string, name:string, ar_name:?string, localized_name:string}>, 'communes' => array<int $countryStateId, list<string>>]`. Only coded rows; ordered by code. Same output as the former `PlayerController::algeriaGeo()`, which is removed.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/AlgeriaGeoTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\CountryState;
use App\Support\AlgeriaGeo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AlgeriaGeoTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_lists_every_coded_wilaya_with_both_names(): void
    {
        $wilayas = AlgeriaGeo::lists()['wilayas'];

        $this->assertCount(58, $wilayas);
        $ghardaia = collect($wilayas)->firstWhere('code', '47');
        $this->assertSame(['id', 'code', 'name', 'ar_name', 'localized_name'], array_keys($ghardaia));
        $this->assertSame('Ghardaïa', $ghardaia['name']);
        $this->assertSame('غرداية', $ghardaia['ar_name']);
    }

    #[Test]
    public function communes_are_keyed_by_the_wilaya_row_id(): void
    {
        $ghardaia = CountryState::query()->where('code', '47')->firstOrFail();
        $communes = AlgeriaGeo::lists()['communes'];

        $this->assertArrayHasKey($ghardaia->id, $communes);
        $this->assertNotEmpty($communes[$ghardaia->id]);
    }

    #[Test]
    public function an_uncoded_stray_row_is_left_out(): void
    {
        CountryState::query()->create([
            'country_id' => CountryState::query()->where('code', '01')->value('country_id'),
            'external_id' => null,
            'code' => null,
            'name' => 'Stray Legacy Row',
            'ar_name' => null,
        ]);

        $wilayas = AlgeriaGeo::lists()['wilayas'];

        $this->assertCount(58, $wilayas);
        $this->assertFalse(collect($wilayas)->contains(fn ($w) => $w['name'] === 'Stray Legacy Row'));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cd /d/irnb-p1 && php artisan test --filter=AlgeriaGeoTest`
Expected: FAIL — `Class "App\Support\AlgeriaGeo" not found`.

- [ ] **Step 3: Create the helper**

Create `app/Support/AlgeriaGeo.php`:

```php
<?php

namespace App\Support;

use App\Models\CountryState;
use Illuminate\Support\Facades\File;

/**
 * The wilaya list and each wilaya's communes, for every form that asks for a
 * place (player form, institutions). Formerly PlayerController::algeriaGeo().
 */
final class AlgeriaGeo
{
    /**
     * The wilayas from the table the migration owns, plus the commune lists
     * keyed by the SAME id the forms submit.
     *
     * Rows with no `code` are stray/duplicate legacy rows the wilaya-sync
     * migration could not identify (see 2026_09_23_100003_official_wilayas.php)
     * — they are excluded so no form offers an uncoded row.
     *
     * @return array{wilayas: array<int, array{id:int,code:?string,name:string,ar_name:?string,localized_name:string}>, communes: array<int, array<int,string>>}
     */
    public static function lists(): array
    {
        $states = CountryState::query()->whereNotNull('code')->orderBy('code')->get();

        $wilayas = $states->map(fn (CountryState $state) => [
            'id' => $state->id,
            'code' => $state->code,
            'name' => $state->name_fr ?: $state->name,
            'ar_name' => $state->name_ar ?: $state->ar_name,
            'localized_name' => $state->localized_name,
        ])->values()->all();

        // The commune file is keyed by the official wilaya number; the forms work
        // in row ids, so translate the keys once here.
        $data = json_decode(File::get(database_path('seeders/algeria_wilayas.json')), true);
        $communes = [];

        foreach ($states as $state) {
            $list = $data['communes'][(string) $state->external_id] ?? [];
            if ($list !== []) {
                $communes[$state->id] = $list;
            }
        }

        return ['wilayas' => $wilayas, 'communes' => $communes];
    }
}
```

- [ ] **Step 4: Point the player form at it**

In `app/Http/Controllers/PlayerController.php`:

1. Delete the whole private method `algeriaGeo()` together with its docblock (the block that starts with `/**` + ` * The wilaya list for the player form, from the table the migration owns,` and ends with `return ['wilayas' => $wilayas, 'communes' => $communes];` + `}`).
2. Replace both occurrences of `$geo = $this->algeriaGeo();` (in `create()` and in `edit()`) with `$geo = AlgeriaGeo::lists();`.
3. Imports: add `use App\Support\AlgeriaGeo;` just before `use App\Support\CertificateThresholds;`. Then check `grep -n "CountryState\|File::" app/Http/Controllers/PlayerController.php`: if nothing but the two `use` lines is left, delete `use App\Models\CountryState;` and `use Illuminate\Support\Facades\File;`.

- [ ] **Step 5: Run the tests to verify they pass**

Run: `cd /d/irnb-p1 && php artisan test --filter="AlgeriaGeoTest|PlayerWilayaTest"`
Expected: PASS (AlgeriaGeoTest 3 tests, PlayerWilayaTest unchanged and green).

Run: `cd /d/irnb-p1 && vendor/bin/pint --test app/Support/AlgeriaGeo.php app/Http/Controllers/PlayerController.php`
Expected: no style issues (an unused import would show here).

- [ ] **Step 6: Commit**

```bash
cd /d/irnb-p1 && git add app/Support/AlgeriaGeo.php app/Http/Controllers/PlayerController.php tests/Feature/AlgeriaGeoTest.php
git commit -m "refactor(geo): wilaya and commune lists in a shared AlgeriaGeo helper

Moved out of PlayerController so the institutions list can use the same
lists. Output unchanged.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Institution rules for the screens (`lib/institutions.js`)

**Files:**
- Create: `resources/js/lib/institutions.js`
- Test: `tests/js/institutions.test.mjs`

**Interfaces:**
- Consumes: nothing.
- Produces (ES module `@/lib/institutions`):
  - `INSTITUTION_TYPES: string[]` = `['primary', 'middle', 'secondary', 'university', 'vocational']`
  - `levelToInstitutionType(level: string): string|null` — `primary→primary`, `middle→middle`, `secondary→secondary`, `vocational→vocational`, `licence|master|doctorate→university`, anything else → `null`.
  - `institutionLabel(institution: {name, city?}): string` — `"Name — City"`, or the name alone.
  - `institutionOptions(list: Array<{id, name, city?, type?}>, level: string): Array<{value, label, keywords}>` — institutions whose `type` equals `levelToInstitutionType(level)` first, each group by name (`localeCompare`); `label` = `institutionLabel`, `keywords` = city or `''`. Shape fits `SearchableSelect`'s `options`.
  - `findDuplicate(list, name, city, ignoreId = null): object|null` — the first institution (other than `ignoreId`) whose trimmed, lower-cased name and city equal the given ones (blank city = no city); `null` for a blank name.

- [ ] **Step 1: Write the failing test**

Create `tests/js/institutions.test.mjs`:

```js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    INSTITUTION_TYPES,
    findDuplicate,
    institutionLabel,
    institutionOptions,
    levelToInstitutionType,
} from '../../resources/js/lib/institutions.js';

test('the five institution types, in school order', () => {
    assert.deepEqual(INSTITUTION_TYPES, ['primary', 'middle', 'secondary', 'university', 'vocational']);
});

test('each education level maps to the institution type that teaches it', () => {
    assert.equal(levelToInstitutionType('primary'), 'primary');
    assert.equal(levelToInstitutionType('middle'), 'middle');
    assert.equal(levelToInstitutionType('secondary'), 'secondary');
    assert.equal(levelToInstitutionType('vocational'), 'vocational');
    for (const level of ['licence', 'master', 'doctorate']) assert.equal(levelToInstitutionType(level), 'university');
    assert.equal(levelToInstitutionType(''), null);
    assert.equal(levelToInstitutionType('kindergarten'), null);
    assert.equal(levelToInstitutionType('toString'), null);
});

test('the select label is "Name — City", the name alone without a city', () => {
    assert.equal(institutionLabel({ name: 'Lycée A', city: 'Oran' }), 'Lycée A — Oran');
    assert.equal(institutionLabel({ name: 'CEM B', city: null }), 'CEM B');
    assert.equal(institutionLabel({ name: 'CEM B', city: '' }), 'CEM B');
});

test('institutions of the year level come first, each group by name', () => {
    const list = [
        { id: 1, name: 'Lycée B', city: 'Alger', type: 'secondary' },
        { id: 2, name: 'CEM A', city: null, type: 'middle' },
        { id: 3, name: 'Lycée A', city: 'Oran', type: 'secondary' },
        { id: 4, name: 'Annexe', city: null, type: null },
    ];

    assert.deepEqual(institutionOptions(list, 'secondary').map((o) => o.value), [3, 1, 4, 2]);
    assert.deepEqual(institutionOptions(list, '').map((o) => o.value), [4, 2, 3, 1]);
    assert.deepEqual(institutionOptions(list, 'secondary')[0], { value: 3, label: 'Lycée A — Oran', keywords: 'Oran' });
    assert.equal(institutionOptions(list, 'middle')[1].keywords, '');
});

test('a same name and city is a duplicate, whatever the case and spaces', () => {
    const list = [
        { id: 1, name: 'Lycée Ibn Khaldoun', city: 'Béjaïa' },
        { id: 2, name: 'CEM 1', city: null },
    ];

    assert.equal(findDuplicate(list, '  lycée ibn khaldoun ', 'béjaïa')?.id, 1);
    assert.equal(findDuplicate(list, 'Lycée Ibn Khaldoun', 'Alger'), null);
    assert.equal(findDuplicate(list, 'cem 1', '')?.id, 2);
    assert.equal(findDuplicate(list, 'Lycée Ibn Khaldoun', 'Béjaïa', 1), null);
    assert.equal(findDuplicate(list, '  ', ''), null);
});
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `cd /d/irnb-p1 && node --test tests/js/institutions.test.mjs`
Expected: FAIL — `Cannot find module '.../resources/js/lib/institutions.js'`.

- [ ] **Step 3: Write the module**

Create `resources/js/lib/institutions.js`:

```js
// Shared rules of the institutions list and the academic-form picker.
// INSTITUTION_TYPES mirrors App\Models\Institution::TYPES.

export const INSTITUTION_TYPES = ['primary', 'middle', 'secondary', 'university', 'vocational'];

// Education level of a school year → the institution type that teaches it.
const LEVEL_TYPE = {
    primary: 'primary',
    middle: 'middle',
    secondary: 'secondary',
    vocational: 'vocational',
    licence: 'university',
    master: 'university',
    doctorate: 'university',
};

export const levelToInstitutionType = (level) => (Object.hasOwn(LEVEL_TYPE, level) ? LEVEL_TYPE[level] : null);

// Picker label: "Name — City" (the rest of the app prints "Name (City)").
export const institutionLabel = (institution) => (institution?.city
    ? `${institution.name} — ${institution.city}`
    : (institution?.name ?? ''));

// SearchableSelect options: the year level's institutions first, each group by name.
export function institutionOptions(list, level) {
    const wanted = levelToInstitutionType(level);
    const group = (institution) => (wanted !== null && institution.type === wanted ? 0 : 1);

    return [...list]
        .sort((a, b) => group(a) - group(b) || String(a.name).localeCompare(String(b.name)))
        .map((institution) => ({
            value: institution.id,
            label: institutionLabel(institution),
            keywords: institution.city ?? '',
        }));
}

const norm = (text) => String(text ?? '').trim().toLowerCase();

// Same name and city as another institution: the form warns, it does not block.
export function findDuplicate(list, name, city, ignoreId = null) {
    const key = norm(name);
    if (key === '') return null;

    return list.find((institution) => institution.id !== ignoreId
        && norm(institution.name) === key
        && norm(institution.city) === norm(city)) ?? null;
}
```

- [ ] **Step 4: Run the tests to verify they pass**

Run: `cd /d/irnb-p1 && npm run test:js`
Expected: all JS tests PASS, including the 5 new ones.

- [ ] **Step 5: Commit**

```bash
cd /d/irnb-p1 && git add resources/js/lib/institutions.js tests/js/institutions.test.mjs
git commit -m "feat(institutions): picker order, labels and duplicate rule for the screens

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 5: Institutions list — right, routes, controller, JSON endpoints

**Files:**
- Create: `database/migrations/2026_12_18_100002_grant_institution_permissions.php`
- Create: `app/Http/Requests/Institution/SaveInstitutionRequest.php`
- Create: `app/Http/Controllers/InstitutionController.php`
- Modify: `routes/web.php` (import + routes next to `Route::resource('suppliers', …)`)
- Modify: `config/permissions.php` (`modules` and `overrides`)
- Modify: `app/Models/Role.php` (`MODULE_GROUPS['config']`, `MODULES`)
- Modify: `config/activity.php` (`$settingLists` + one route)
- Modify: `resources/js/i18n/{ar,en,fr}.json` (via `scripts/i18n-add.mjs`)
- Test: `tests/Feature/InstitutionListTest.php`

**Interfaces:**
- Consumes: `App\Models\Institution` (Task 1: `TYPES`, `isInUse()`, `wilaya()`, `academicYears()`), `App\Support\AlgeriaGeo::lists()` (Task 3), query macros `whereFolded` / `orWhereFolded` (Arabic hamza-insensitive LIKE, registered in `AppServiceProvider`).
- Produces:
  - Permission module `institutions` (view/add/edit/delete), in the role editor under App Configuration; granted to `is_system` roles by migration.
  - Routes (inside the `auth` + `approved` + `permission` group): `institutions.index` GET `/institutions`, `institutions.store` POST, `institutions.update` PUT `/institutions/{institution}`, `institutions.destroy` DELETE, `institutions.quick.store` POST `/institutions/quick` (needs add), `institutions.geo` GET `/institutions/geo` (needs add; override).
  - `institutions.index` renders `Settings/Institutions` with props `institutions` (rows with `wilaya` and `academic_years_count`, filtered by `search`), `known` (all rows, `id, name, city`), `wilayas`, `communes`, `filters.search`. (Page created in Task 6.)
  - `institutions.quick.store` → 201 JSON `{ institution: { id, name, city, type } }`; 422 JSON on validation errors.
  - `institutions.geo` → 200 JSON `{ wilayas: [...], communes: { id: [names] } }`.
  - Flash keys `flash.institution_created|updated|deleted|in_use`; i18n keys `institutions`, `activity.kind.institutions`.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/InstitutionListTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\CountryState;
use App\Models\Institution;
use App\Models\Player;
use App\Models\Role;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class InstitutionListTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function userWith(array $permissions): User
    {
        $role = Role::factory()->create(['permissions' => $permissions]);

        return User::factory()->create(['privileges' => ['user'], 'role_id' => $role->id]);
    }

    private function wilaya(string $code): CountryState
    {
        return CountryState::query()->where('code', $code)->firstOrFail();
    }

    private function usedBy(Institution $institution): void
    {
        $player = Player::create([
            'membership_id' => '6100000001',
            'firstname' => 'U',
            'lastname' => 'Sed',
            'is_student' => true,
            'outstanding_debt' => 0,
        ]);
        $player->academicYears()->create([
            'academic_year' => 2025,
            'education_level' => 'secondary',
            'institution_id' => $institution->id,
        ]);
    }

    #[Test]
    public function an_institution_is_created_with_its_place(): void
    {
        $this->actingAs($this->admin())->post(route('institutions.store'), [
            'name' => '  Lycée Moufdi Zakaria ',
            'type' => 'secondary',
            'wilaya_id' => $this->wilaya('47')->id,
            'city' => 'Ghardaïa',
            'address' => 'Rue des Palmiers',
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.institution_created');

        $this->assertDatabaseHas('institutions', [
            'name' => 'Lycée Moufdi Zakaria',
            'type' => 'secondary',
            'wilaya_id' => $this->wilaya('47')->id,
            'city' => 'Ghardaïa',
            'address' => 'Rue des Palmiers',
        ]);
    }

    #[Test]
    public function only_the_name_is_required_and_the_type_comes_from_the_list(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('institutions.store'), ['name' => '   '])->assertSessionHasErrors('name');
        $this->actingAs($admin)->post(route('institutions.store'), ['name' => 'X', 'type' => 'kindergarten'])->assertSessionHasErrors('type');
        $this->actingAs($admin)->post(route('institutions.store'), ['name' => str_repeat('a', 256)])->assertSessionHasErrors('name');

        $this->actingAs($admin)->post(route('institutions.store'), ['name' => 'CEM El Feth'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('institutions', ['name' => 'CEM El Feth', 'type' => null, 'wilaya_id' => null, 'city' => null]);
    }

    #[Test]
    public function an_uncoded_wilaya_row_is_refused(): void
    {
        $stray = CountryState::query()->create([
            'country_id' => $this->wilaya('01')->country_id,
            'external_id' => null,
            'code' => null,
            'name' => 'Stray Legacy Row',
            'ar_name' => null,
        ]);

        $this->actingAs($this->admin())->post(route('institutions.store'), ['name' => 'X', 'wilaya_id' => $stray->id])
            ->assertSessionHasErrors('wilaya_id');
    }

    #[Test]
    public function the_same_name_and_city_is_allowed_twice(): void
    {
        // The form warns; the server never blocks (owner, 2026-12-18).
        Institution::create(['name' => 'CEM 1', 'city' => 'Alger']);

        $this->actingAs($this->admin())->post(route('institutions.store'), ['name' => 'CEM 1', 'city' => 'Alger'])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, Institution::count());
    }

    #[Test]
    public function an_institution_is_updated(): void
    {
        $institution = Institution::create(['name' => 'Old', 'city' => 'Alger']);

        $this->actingAs($this->admin())->put(route('institutions.update', $institution), [
            'name' => 'New', 'type' => 'university', 'city' => null,
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.institution_updated');

        $institution->refresh();
        $this->assertSame('New', $institution->name);
        $this->assertSame('university', $institution->type);
        $this->assertNull($institution->city);
    }

    #[Test]
    public function an_unused_institution_is_deleted(): void
    {
        $institution = Institution::create(['name' => 'Unused']);

        $this->actingAs($this->admin())->delete(route('institutions.destroy', $institution))
            ->assertSessionHas('success', 'flash.institution_deleted');

        $this->assertModelMissing($institution);
    }

    #[Test]
    public function an_institution_used_by_a_school_year_is_not_deleted(): void
    {
        $institution = Institution::create(['name' => 'Used']);
        $this->usedBy($institution);

        $this->actingAs($this->admin())->delete(route('institutions.destroy', $institution))
            ->assertSessionHas('error', 'flash.institution_in_use');

        $this->assertModelExists($institution);
    }

    #[Test]
    public function the_quick_add_answers_with_the_slim_institution(): void
    {
        $response = $this->actingAs($this->admin())->postJson(route('institutions.quick.store'), [
            'name' => 'Université de Béjaïa', 'type' => 'university', 'city' => 'Béjaïa',
        ]);

        $id = Institution::where('name', 'Université de Béjaïa')->value('id');
        $response->assertCreated()->assertExactJson(['institution' => [
            'id' => $id, 'name' => 'Université de Béjaïa', 'city' => 'Béjaïa', 'type' => 'university',
        ]]);
    }

    #[Test]
    public function the_quick_add_reports_validation_errors_as_json(): void
    {
        $this->actingAs($this->admin())->postJson(route('institutions.quick.store'), ['name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    #[Test]
    public function the_geo_lists_come_as_json(): void
    {
        $response = $this->actingAs($this->admin())->getJson(route('institutions.geo'))->assertOk();

        $this->assertCount(58, $response->json('wilayas'));
        $this->assertArrayHasKey((string) $this->wilaya('47')->id, $response->json('communes'));
    }

    #[Test]
    public function the_list_needs_the_institutions_right(): void
    {
        $user = $this->userWith(['venues' => ['view', 'add']]);

        $this->actingAs($user)->get(route('institutions.index'))->assertForbidden();
        $this->actingAs($user)->post(route('institutions.store'), ['name' => 'X'])->assertForbidden();
    }

    #[Test]
    public function the_quick_add_and_the_geo_lists_need_institutions_add(): void
    {
        $viewer = $this->userWith(['institutions' => ['view']]);
        $this->actingAs($viewer)->postJson(route('institutions.quick.store'), ['name' => 'X'])->assertForbidden();
        $this->actingAs($viewer)->getJson(route('institutions.geo'))->assertForbidden();

        $adder = $this->userWith(['institutions' => ['view', 'add']]);
        $this->actingAs($adder)->postJson(route('institutions.quick.store'), ['name' => 'X'])->assertCreated();
        $this->actingAs($adder)->getJson(route('institutions.geo'))->assertOk();
    }

    #[Test]
    public function adding_is_recorded_in_the_activity_log_under_the_institutions_list(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('institutions.store'), ['name' => 'A'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->postJson(route('institutions.quick.store'), ['name' => 'B'])->assertCreated();

        $rows = DB::table('activity_logs')->where('user_id', $admin->id)
            ->where('action', ActivityAction::SETTING_ITEM_CREATED)->get();

        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame('institutions', json_decode((string) $row->properties, true)['kind'] ?? null);
        }
    }

    #[Test]
    public function the_role_editor_lists_institutions_with_the_config_lists(): void
    {
        $this->assertContains('institutions', Role::MODULE_GROUPS['config']);
        $this->assertSame(['view', 'add', 'edit', 'delete'], Role::allPermissions()['institutions']);
    }

    #[Test]
    public function the_grant_migration_gives_system_roles_the_institutions_right_only(): void
    {
        $system = Role::factory()->create(['is_system' => true, 'permissions' => ['players' => ['view']]]);
        $other = Role::factory()->create(['is_system' => false, 'permissions' => ['players' => ['view']]]);
        $kept = Role::factory()->create(['is_system' => true, 'permissions' => ['institutions' => ['view']]]);

        (require database_path('migrations/2026_12_18_100002_grant_institution_permissions.php'))->up();

        $this->assertSame(['view', 'add', 'edit', 'delete'], $system->fresh()->permissions['institutions']);
        $this->assertSame(['view'], $system->fresh()->permissions['players']);
        $this->assertArrayNotHasKey('institutions', $other->fresh()->permissions);
        $this->assertSame(['view'], $kept->fresh()->permissions['institutions'], 'a right already set is left alone');
    }
}
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=InstitutionListTest`
Expected: FAIL — `Route [institutions.store] not defined.` (and the grant migration file is missing).

- [ ] **Step 3: Grant migration**

Create `database/migrations/2026_12_18_100002_grant_institution_permissions.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The institutions list (2026-12-18). Owner's rule for new rights: they start
 * empty except the system roles (full access). A migration because the
 * desktop build never seeds. Idempotent: a module a role already has is left
 * alone.
 */
return new class extends Migration
{
    private const GRANT = [
        'institutions' => ['view', 'add', 'edit', 'delete'],
    ];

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

- [ ] **Step 4: Form request**

Create `app/Http/Requests/Institution/SaveInstitutionRequest.php`:

```php
<?php

namespace App\Http\Requests\Institution;

use App\Models\Institution;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * One institution, from the App Configuration page or the academic form's
 * quick add. A same name + city is allowed (the form only warns).
 */
class SaveInstitutionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // gated by the route-name `permission` middleware
    }

    protected function prepareForValidation(): void
    {
        $trim = fn (string $key) => $this->filled($key) ? trim((string) $this->input($key)) : null;

        $this->merge([
            'name' => trim((string) $this->input('name')),
            'city' => $trim('city'),
            'address' => $trim('address'),
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['nullable', Rule::in(Institution::TYPES)],
            // Only the 58 coded wilayas (stray legacy rows have no code).
            'wilaya_id' => ['nullable', 'integer', Rule::exists('country_states', 'id')->whereNotNull('code')],
            'city' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
        ];
    }
}
```

- [ ] **Step 5: Controller**

Create `app/Http/Controllers/InstitutionController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Http\Requests\Institution\SaveInstitutionRequest;
use App\Models\Institution;
use App\Support\AlgeriaGeo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Schools, lycées, universities and training centres the players attend
 * (App Configuration). Picked on each school year of the academic section.
 * See docs/superpowers/specs/2026-12-18-player-batch-dec-design.md (P2).
 */
class InstitutionController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));

        return Inertia::render('Settings/Institutions', [
            'institutions' => Institution::query()
                ->with('wilaya')
                ->withCount('academicYears')
                ->when($search !== '', fn (Builder $q) => $q->where(
                    fn (Builder $w) => $w->whereFolded('name', $search)->orWhereFolded('city', $search)
                ))
                ->orderBy('name')
                ->get(),
            // Every institution, slim: the form's "same name and city" warning
            // must see past the search box.
            'known' => fn () => Institution::query()->orderBy('name')->get(['id', 'name', 'city']),
            'wilayas' => fn () => AlgeriaGeo::lists()['wilayas'],
            'communes' => fn () => AlgeriaGeo::lists()['communes'],
            'filters' => ['search' => $search],
        ]);
    }

    public function store(SaveInstitutionRequest $request): RedirectResponse
    {
        Institution::create($request->validated());

        return back()->with('success', 'flash.institution_created');
    }

    public function update(SaveInstitutionRequest $request, Institution $institution): RedirectResponse
    {
        $institution->update($request->validated());

        return back()->with('success', 'flash.institution_updated');
    }

    /** A school year points at it: it stays (same rule as venues). */
    public function destroy(Institution $institution): RedirectResponse
    {
        if ($institution->isInUse()) {
            return back()->with('error', 'flash.institution_in_use');
        }
        $institution->delete();

        return back()->with('success', 'flash.institution_deleted');
    }

    /**
     * Quick add from the academic form. JSON, not an Inertia visit: a visit
     * would throw away the half-filled school-year form behind the modal.
     */
    public function quickStore(SaveInstitutionRequest $request): JsonResponse
    {
        $institution = Institution::create($request->validated());

        return response()->json(['institution' => $institution->only(['id', 'name', 'city', 'type'])], 201);
    }

    /** Wilayas and their communes for the quick add (the player page does not carry them). */
    public function geo(): JsonResponse
    {
        return response()->json(AlgeriaGeo::lists());
    }
}
```

- [ ] **Step 6: Routes**

In `routes/web.php`, add the import between `use App\Http\Controllers\ImpersonationController;` and `use App\Http\Controllers\InventoryController;` (the block is alphabetical, Pint checks it):

```php
use App\Http\Controllers\InstitutionController;
```

and right after the line `Route::resource('suppliers', SupplierController::class)->except(['show', 'create', 'edit']);` add:

```php
        // Schools and universities the players attend (academic section of the player page).
        Route::get('/institutions/geo', [InstitutionController::class, 'geo'])->name('institutions.geo');
        Route::post('/institutions/quick', [InstitutionController::class, 'quickStore'])->name('institutions.quick.store');
        Route::resource('institutions', InstitutionController::class)->except(['show', 'create', 'edit']);
```

- [ ] **Step 7: Permission module, role editor, activity log**

`config/permissions.php`, in `modules`, after `'suppliers' => 'suppliers',` add:

```php
        'institutions' => 'institutions',
```

and in `overrides`, after the `'games.stats' => ['games', 'view'],` line add:

```php
        // The wilaya/commune lists only serve the institutions quick add.
        'institutions.geo' => ['institutions', 'add'],
```

`app/Models/Role.php`: in `MODULE_GROUPS['config']` and in `MODULES`, replace `'game_formats', 'opponents', 'venues', 'activity_types', 'suppliers',` with `'game_formats', 'opponents', 'venues', 'activity_types', 'suppliers', 'institutions',` (both occurrences).

`config/activity.php`: in `$settingLists`, after `'suppliers' => 'suppliers',` add `'institutions' => 'institutions',`. Then, just before the final `return ['routes' => $routes];`, add:

```php
// The academic form's quick add creates an item of the institutions list too.
$routes['institutions.quick.store'] = [ActivityAction::SETTING_ITEM_CREATED, 'kind' => 'institutions'];
```

- [ ] **Step 8: i18n keys**

Create `i18n-p2-task5.json` in the worktree root:

```json
{
    "institutions": { "ar": "المؤسسات التعليمية", "fr": "Établissements", "en": "Institutions" },
    "activity.kind.institutions": { "ar": "المؤسسات التعليمية", "fr": "Établissements", "en": "Institutions" },
    "flash.institution_created": { "ar": "تمت إضافة المؤسسة التعليمية.", "fr": "Établissement ajouté.", "en": "Institution added." },
    "flash.institution_updated": { "ar": "تم تعديل المؤسسة التعليمية.", "fr": "Établissement modifié.", "en": "Institution updated." },
    "flash.institution_deleted": { "ar": "تم حذف المؤسسة التعليمية.", "fr": "Établissement supprimé.", "en": "Institution deleted." },
    "flash.institution_in_use": { "ar": "هذه المؤسسة مستعملة في سنوات دراسية ولا يمكن حذفها.", "fr": "Cet établissement est utilisé par des années scolaires : suppression impossible.", "en": "This institution is used by school years and cannot be deleted." }
}
```

Run: `cd /d/irnb-p1 && node scripts/i18n-add.mjs i18n-p2-task5.json && rm i18n-p2-task5.json`
Expected: `✓ 6 key(s) written to ar/en/fr`.

- [ ] **Step 9: Run the tests to verify they pass**

Run: `cd /d/irnb-p1 && php artisan config:clear && php artisan test --filter=InstitutionListTest`
Expected: PASS (15 tests).

Run: `cd /d/irnb-p1 && php artisan test --filter="UsersBatchTest|FlashTranslationTest|RoleExtraActionsTest|SupplierListTest"`
Expected: PASS (activity routes exist, flash keys translated, other lists unchanged).

Run: `cd /d/irnb-p1 && npm run i18n:check`
Expected: no failures.

- [ ] **Step 10: Commit**

```bash
cd /d/irnb-p1 && git add database/migrations/2026_12_18_100002_grant_institution_permissions.php app/Http/Requests/Institution/SaveInstitutionRequest.php app/Http/Controllers/InstitutionController.php routes/web.php config/permissions.php app/Models/Role.php config/activity.php resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json tests/Feature/InstitutionListTest.php
git commit -m "feat(institutions): own right, routes and controller of the list

Resource routes plus a JSON quick add and the wilaya/commune lists for the
academic form (both need institutions -> add). Delete refused while a school
year uses it. System roles get the right by migration.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 6: Institutions page in App Configuration

**Files:**
- Create: `resources/js/Components/InstitutionFields.vue`
- Create: `resources/js/Pages/Settings/Institutions.vue`
- Modify: `resources/js/Composables/useNavigation.js` (config group, after the Suppliers item)
- Modify: `resources/js/i18n/{ar,en,fr}.json` (via `scripts/i18n-add.mjs`)
- Test: `tests/Feature/InstitutionListTest.php` (add two tests)

**Interfaces:**
- Consumes: route `institutions.index` and its props `institutions` (each `{ id, name, type, wilaya_id, wilaya: { code, localized_name, name } | null, city, address, academic_years_count }`), `known` (`[{ id, name, city }]`), `wilayas` (`[{ id, code, name, ar_name, localized_name }]`), `communes` (`{ [wilayaId]: string[] }`), `filters.search`; routes `institutions.store|update|destroy` (Task 5); `INSTITUTION_TYPES`, `findDuplicate`, `institutionLabel` from `@/lib/institutions` (Task 4); existing components `SearchableSelect` (props `modelValue`, `options: [{ value, label, keywords }]`, `placeholder`; emits `update:modelValue`), `PhoneCardList`, `IconButton`, `Modal`, `ConfirmModal`; composables `useCan`, `useIsPhone`, `useListFilters(routeName, getParams, { only })`.
- Produces: `resources/js/Components/InstitutionFields.vue` — props `form` (object with `name, type, wilaya_id, city, address`, mutated in place), `errors` (object), `wilayas`, `communes`, `known`, `ignoreId` (Number|null). Renders the five fields: wilaya picker; city = commune list of the wilaya or free text when it has none; picking another wilaya clears the city (done in the pick handler, not a watch, so opening a row for edit keeps its city); amber warning on an exact name+city duplicate (`inst.duplicate`). Reused by the quick add in Task 8. i18n keys `inst.add`, `inst.edit`, `inst.filter_placeholder`, `inst.years_count`, `inst.duplicate`, `inst.no_type`, `inst.empty`, `inst.type.{primary,middle,secondary,university,vocational}`.

- [ ] **Step 1: Write the failing tests**

In `tests/Feature/InstitutionListTest.php` add the import `use Inertia\Testing\AssertableInertia as Assert;` (alphabetically after `use Illuminate\Support\Facades\DB;`) and add these two tests to the class:

```php
    #[Test]
    public function the_list_shows_institutions_by_name_with_their_use_and_place(): void
    {
        $lycee = Institution::create([
            'name' => 'Lycée Moufdi Zakaria', 'type' => 'secondary',
            'wilaya_id' => $this->wilaya('47')->id, 'city' => 'Ghardaïa',
        ]);
        Institution::create(['name' => 'CEM El Feth']);
        $this->usedBy($lycee);

        $this->actingAs($this->admin())->get(route('institutions.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Settings/Institutions')
                ->where('institutions.0.name', 'CEM El Feth')
                ->where('institutions.0.academic_years_count', 0)
                ->where('institutions.1.name', 'Lycée Moufdi Zakaria')
                ->where('institutions.1.academic_years_count', 1)
                ->where('institutions.1.wilaya.code', '47')
                ->has('known', 2)
                ->has('wilayas', 58)
                ->where('filters.search', ''));
    }

    #[Test]
    public function the_search_ignores_hamza_and_also_matches_the_city(): void
    {
        Institution::create(['name' => 'ثانوية الإخوة عمارة', 'city' => 'Béjaïa']);
        Institution::create(['name' => 'CEM El Feth', 'city' => 'Ghardaïa']);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('institutions.index', ['search' => 'الاخوة']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('institutions', 1)
                ->where('institutions.0.name', 'ثانوية الإخوة عمارة')
                ->has('known', 2));

        $this->actingAs($admin)->get(route('institutions.index', ['search' => 'Ghard']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('institutions', 1)
                ->where('institutions.0.name', 'CEM El Feth'));
    }
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cd /d/irnb-p1 && php artisan test --filter="the_list_shows_institutions_by_name|the_search_ignores_hamza"`
Expected: FAIL — the page component `Settings/Institutions` does not exist (Inertia testing checks page files) / is not in the Vite manifest.

- [ ] **Step 3: Shared fields component**

Create `resources/js/Components/InstitutionFields.vue`:

```vue
<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import TextInput from '@/Components/TextInput.vue';
import { INSTITUTION_TYPES, findDuplicate, institutionLabel } from '@/lib/institutions';

// The fields of one institution, shared by the App Configuration page and the
// academic form's quick add. Wilaya → city works like the player form: the
// wilaya's commune list when it has one, free text otherwise.
const props = defineProps({
    // { name, type, wilaya_id, city, address } — filled in place.
    form: { type: Object, required: true },
    errors: { type: Object, default: () => ({}) },
    wilayas: { type: Array, default: () => [] },
    communes: { type: Object, default: () => ({}) },
    // [{ id, name, city }] for the "same name and city" warning.
    known: { type: Array, default: () => [] },
    // The institution being edited: not its own duplicate.
    ignoreId: { type: Number, default: null },
});

const { t } = useI18n();

// The label follows the app language; the code is searchable ("47" finds Ghardaïa).
const wilayaOptions = computed(() => props.wilayas.map((w) => ({
    value: w.id,
    label: `${w.code} · ${w.localized_name || w.name}`,
    keywords: [w.name, w.ar_name, w.code].filter(Boolean).join(' '),
})));
const cityList = computed(() => (props.form.wilaya_id ? (props.communes[props.form.wilaya_id] || []) : []));
const cityOptions = computed(() => {
    const options = cityList.value.map((c) => ({ value: c, label: c }));
    if (props.form.city && !options.some((o) => o.value === props.form.city)) {
        options.unshift({ value: props.form.city, label: props.form.city });
    }
    return options;
});

// The city is cleared here, on the user's pick, not in a watch: opening a row
// for edit sets wilaya and city together and must keep the city.
function pickWilaya(id) {
    if (String(id) === String(props.form.wilaya_id)) return;
    props.form.wilaya_id = id;
    props.form.city = '';
}

const duplicate = computed(() => findDuplicate(props.known, props.form.name, props.form.city, props.ignoreId));

const selectClass = 'mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500';
</script>

<template>
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div class="sm:col-span-2">
            <InputLabel :value="t('name')" />
            <TextInput v-model="form.name" type="text" maxlength="255" required class="mt-1 w-full" />
            <InputError :message="errors.name" class="mt-1" />
            <p v-if="duplicate" class="mt-1 text-xs text-amber-600 dark:text-amber-400">{{ t('inst.duplicate', { name: institutionLabel(duplicate) }) }}</p>
        </div>
        <div>
            <InputLabel :value="t('type')" />
            <select v-model="form.type" :class="selectClass">
                <option value="">{{ t('inst.no_type') }}</option>
                <option v-for="type in INSTITUTION_TYPES" :key="type" :value="type">{{ t(`inst.type.${type}`) }}</option>
            </select>
            <InputError :message="errors.type" class="mt-1" />
        </div>
        <div>
            <InputLabel :value="t('state')" />
            <SearchableSelect :model-value="form.wilaya_id" :options="wilayaOptions" :placeholder="t('search_wilaya')" @update:model-value="pickWilaya" />
            <InputError :message="errors.wilaya_id" class="mt-1" />
        </div>
        <div>
            <InputLabel :value="t('city')" />
            <SearchableSelect v-if="cityList.length" v-model="form.city" :options="cityOptions" :placeholder="t('search_city')" />
            <TextInput v-else v-model="form.city" type="text" maxlength="255" class="mt-1 w-full" />
            <InputError :message="errors.city" class="mt-1" />
        </div>
        <div>
            <InputLabel :value="t('address')" />
            <TextInput v-model="form.address" type="text" maxlength="255" class="mt-1 w-full" />
            <InputError :message="errors.address" class="mt-1" />
        </div>
    </div>
</template>
```

- [ ] **Step 4: The page**

Create `resources/js/Pages/Settings/Institutions.vue`:

```vue
<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import InstitutionFields from '@/Components/InstitutionFields.vue';
import Modal from '@/Components/Modal.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan';
import { useIsPhone } from '@/Composables/useIsPhone';
import { useListFilters } from '@/Composables/useListFilters';

// Schools, lycées, universities and training centres the players attend,
// picked in the academic section of the player page (owner, 2026-12-18).
const props = defineProps({
    institutions: { type: Array, default: () => [] },
    known: { type: Array, default: () => [] },
    wilayas: { type: Array, default: () => [] },
    communes: { type: Object, default: () => ({}) },
    filters: { type: Object, default: () => ({}) },
});

const { t } = useI18n();
const { can } = useCan();
const isPhone = useIsPhone();

// Server-side, Arabic-spelling-insensitive search (name or city).
const search = ref(props.filters?.search ?? '');
const { loading } = useListFilters('institutions.index', () => ({ search: search.value }), {
    only: ['institutions', 'filters'],
});

const blank = () => ({ name: '', type: '', wilaya_id: '', city: '', address: '' });
const form = useForm(blank());
const open = ref(false);
const editingId = ref(null); // null = adding

function openAdd() {
    editingId.value = null;
    form.defaults(blank());
    form.reset();
    form.clearErrors();
    open.value = true;
}

function openEdit(institution) {
    editingId.value = institution.id;
    form.clearErrors();
    form.name = institution.name;
    form.type = institution.type ?? '';
    form.wilaya_id = institution.wilaya_id ?? '';
    form.city = institution.city ?? '';
    form.address = institution.address ?? '';
    open.value = true;
}

function submit() {
    form.transform((data) => ({
        name: data.name,
        type: data.type || null,
        wilaya_id: data.wilaya_id || null,
        city: data.city || null,
        address: data.address || null,
    }));
    const options = { preserveScroll: true, onSuccess: () => { open.value = false; } };
    if (editingId.value) {
        form.put(route('institutions.update', editingId.value), options);
    } else {
        form.post(route('institutions.store'), options);
    }
}

const deleteId = ref(null);
function destroy() {
    router.delete(route('institutions.destroy', deleteId.value), {
        preserveScroll: true,
        onFinish: () => { deleteId.value = null; },
    });
}

const wilayaName = (institution) => (institution.wilaya
    ? `${institution.wilaya.code} · ${institution.wilaya.localized_name || institution.wilaya.name}`
    : '');
</script>

<template>
    <Head :title="t('institutions')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between gap-2">
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('institutions') }}</h1>
                <IconButton v-if="can('institutions', 'add')" icon="plus" :label="t('inst.add')" variant="primary" @click="openAdd" />
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4" :class="{ 'opacity-60': loading }">
            <input :value="search" @input="search = $event.target.value" type="search" :placeholder="t('inst.filter_placeholder')" :aria-label="t('search')"
                class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm shadow-sm focus:border-primary-500 focus:outline-none focus:ring-1 focus:ring-primary-500 sm:w-72 dark:border-slate-700 dark:bg-slate-900" />

            <!-- Phones: one card per institution (PhoneCardList) -->
            <PhoneCardList v-if="isPhone" :items="institutions" :empty-text="search ? t('no_results') : t('inst.empty')">
                <template #title="{ item }">{{ item.name }}</template>
                <template #meta="{ item }">
                    <span v-if="item.type">{{ t(`inst.type.${item.type}`) }}</span>
                    <span v-if="item.city">{{ item.city }}</span>
                    <span v-if="item.wilaya">{{ wilayaName(item) }}</span>
                    <span>{{ t('inst.years_count') }}: <bdi dir="ltr" class="tabular-nums">{{ item.academic_years_count }}</bdi></span>
                </template>
                <template #below="{ item }">
                    <span v-if="item.address" class="break-words">{{ item.address }}</span>
                </template>
                <template #actions="{ item }">
                    <IconButton v-if="can('institutions', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="openEdit(item)" />
                    <IconButton v-if="can('institutions', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = item.id" />
                </template>
            </PhoneCardList>
            <div v-else class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                    <thead class="bg-slate-50 dark:bg-slate-950">
                        <tr class="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
                            <th class="px-4 py-3 text-start">{{ t('name') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('type') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('state') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('city') }}</th>
                            <th class="hidden px-4 py-3 text-start xl:table-cell">{{ t('address') }}</th>
                            <th class="px-4 py-3 text-center">{{ t('inst.years_count') }}</th>
                            <th class="px-4 py-3 text-end">{{ t('actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="institution in institutions" :key="institution.id">
                            <td class="px-4 py-3 font-medium text-slate-900 dark:text-slate-100">{{ institution.name }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-slate-600 dark:text-slate-300">{{ institution.type ? t(`inst.type.${institution.type}`) : '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-slate-600 dark:text-slate-300">{{ wilayaName(institution) || '—' }}</td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300">{{ institution.city || '—' }}</td>
                            <td class="hidden px-4 py-3 text-slate-600 xl:table-cell dark:text-slate-300">{{ institution.address || '—' }}</td>
                            <td class="px-4 py-3 text-center tabular-nums text-slate-600 dark:text-slate-300">{{ institution.academic_years_count }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-end">
                                <div class="inline-flex items-center gap-1">
                                    <IconButton v-if="can('institutions', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="openEdit(institution)" />
                                    <IconButton v-if="can('institutions', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = institution.id" />
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!institutions.length">
                            <td colspan="7" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">{{ search ? t('no_results') : t('inst.empty') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Modal :show="open" max-width="lg" @close="open = false">
            <form class="p-6" @submit.prevent="submit">
                <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ editingId ? t('inst.edit') : t('inst.add') }}</h2>
                <div class="mt-4">
                    <InstitutionFields :form="form" :errors="form.errors" :wilayas="wilayas" :communes="communes" :known="known" :ignore-id="editingId" />
                </div>
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="open = false">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="form.processing">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <ConfirmModal :show="!!deleteId" :message="t('are_you_sure')" @confirm="destroy" @cancel="deleteId = null" />
    </AuthenticatedLayout>
</template>
```

- [ ] **Step 5: Menu entry**

In `resources/js/Composables/useNavigation.js`, right after the line

```js
                { label: t('suppliers'), href: '/suppliers', icon: 'transactions', prefix: '/suppliers', module: 'suppliers' },
```

add:

```js
                { label: t('institutions'), href: '/institutions', icon: 'home', prefix: '/institutions', module: 'institutions' },
```

- [ ] **Step 6: i18n keys**

Create `i18n-p2-task6.json` in the worktree root:

```json
{
    "inst.add": { "ar": "إضافة مؤسسة", "fr": "Ajouter un établissement", "en": "Add institution" },
    "inst.edit": { "ar": "تعديل المؤسسة", "fr": "Modifier l'établissement", "en": "Edit institution" },
    "inst.filter_placeholder": { "ar": "ابحث بالاسم أو المدينة", "fr": "Rechercher par nom ou ville", "en": "Search by name or city" },
    "inst.years_count": { "ar": "السنوات الدراسية", "fr": "Années scolaires", "en": "School years" },
    "inst.duplicate": { "ar": "توجد مؤسسة بنفس الاسم والمدينة: {name}", "fr": "Un établissement porte déjà ce nom dans cette ville : {name}", "en": "An institution with this name and city already exists: {name}" },
    "inst.no_type": { "ar": "— بدون نوع —", "fr": "— Sans type —", "en": "— No type —" },
    "inst.empty": { "ar": "لا توجد مؤسسات بعد.", "fr": "Aucun établissement pour l'instant.", "en": "No institutions yet." },
    "inst.type.primary": { "ar": "مدرسة ابتدائية", "fr": "École primaire", "en": "Primary school" },
    "inst.type.middle": { "ar": "متوسطة", "fr": "CEM (moyen)", "en": "Middle school" },
    "inst.type.secondary": { "ar": "ثانوية", "fr": "Lycée", "en": "Secondary school" },
    "inst.type.university": { "ar": "جامعة", "fr": "Université", "en": "University" },
    "inst.type.vocational": { "ar": "مركز تكوين مهني", "fr": "Formation professionnelle", "en": "Vocational training" }
}
```

Run: `cd /d/irnb-p1 && node scripts/i18n-add.mjs i18n-p2-task6.json && rm i18n-p2-task6.json`
Expected: `✓ 12 key(s) written to ar/en/fr`.

- [ ] **Step 7: Build, then run the tests**

Run: `cd /d/irnb-p1 && npm run test:js && npm run i18n:check && npm run build`
Expected: JS tests PASS, i18n check clean, Vite build succeeds.

Run: `cd /d/irnb-p1 && php artisan test --filter=InstitutionListTest`
Expected: PASS (17 tests).

- [ ] **Step 8: Commit**

```bash
cd /d/irnb-p1 && git add resources/js/Components/InstitutionFields.vue resources/js/Pages/Settings/Institutions.vue resources/js/Composables/useNavigation.js resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json tests/Feature/InstitutionListTest.php
git commit -m "feat(institutions): Institutions page in App Configuration

Name, type, wilaya, city (commune list or free text), address; school years
using each one; hamza-insensitive search on name or city; warning on an
exact name and city duplicate. Cards on phones.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 7: Academic records use institutions (server, display, PDFs)

**Files:**
- Modify: `app/Http/Requests/Player/SaveAcademicRecordRequest.php` (`rules()`)
- Modify: `app/Http/Requests/Player/UpdateAcademicYearRequest.php` (`rules()` + docblock)
- Modify: `app/Http/Controllers/PlayerAcademicRecordController.php` (`store()`)
- Modify: `app/Http/Controllers/PlayerController.php` (`show()`; import)
- Modify: `app/Http/Controllers/ReportController.php` (`academicReport()`)
- Modify: `app/Services/Player/AcademicResultsSheet.php` (`build()`)
- Modify: `resources/views/pdf/academic-report.blade.php`, `resources/views/pdf/academic-results.blade.php`
- Modify: `app/Support/ValidationAttributes.php` (`LABELS`)
- Modify: `tests/Feature/PlayerAcademicRecordTest.php`, `tests/Feature/PlayerAcademicYearTest.php`
- Test: `tests/Feature/AcademicInstitutionTest.php`

**Interfaces:**
- Consumes: `App\Models\Institution` (`options()`, `label()`), `PlayerAcademicYear::school()` and appended `institution_label` (Task 1); table `institutions` (Task 1). Routes `players.academic-records.store` (POST `players/{player}/academic-records`), `players.academic-years.update` (PUT `players/{player}/academic-years/{academicYear}`), `players.show`, `players.academic-report`, `players.academic-results`.
- Produces:
  - Both academic requests validate `institution_id` (`nullable|integer|exists:institutions,id`; excluded on store when the year already exists); the old `institution` text is no longer accepted or written.
  - `players.show` Inertia props: `institutions` = `Institution::options()` (`[{ id, name, city, type }]`) for a student, `[]` otherwise; each `player.academic_years[]` carries `institution_id`, `school` and `institution_label`.
  - PDFs `academic-report` and `academic-results` print `institution_label` ("Name (City)" or the old text).

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/AcademicInstitutionTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\Player;
use App\Models\PlayerAcademicYear;
use App\Models\User;
use App\Services\Pdf\PdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AcademicInstitutionTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private ?Institution $lycee = null;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function student(bool $isStudent = true): Player
    {
        return Player::create([
            'membership_id' => '63'.str_pad((string) ++$this->seq, 8, '0', STR_PAD_LEFT),
            'firstname' => 'I'.$this->seq,
            'lastname' => 'Nstitution',
            'is_student' => $isStudent,
            'outstanding_debt' => 0,
        ]);
    }

    private function lycee(): Institution
    {
        return $this->lycee ??= Institution::create(['name' => 'Lycée Ibn Khaldoun', 'city' => 'Béjaïa', 'type' => 'secondary']);
    }

    /** The HTML a PDF route hands to the PDF engine. */
    private function pdfHtml(string $url): string
    {
        $seen = new \ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('stream')->once()->andReturnUsing(function (string $html) use ($seen) {
                $seen['html'] = $html;

                return response('%PDF-spy', 200, ['Content-Type' => 'application/pdf']);
            });
        });

        $this->actingAs($this->admin())->get($url)->assertOk();

        return $seen['html'];
    }

    #[Test]
    public function a_new_year_takes_the_picked_institution_and_no_longer_the_typed_text(): void
    {
        $player = $this->student();

        $this->actingAs($this->admin())->post(route('players.academic-records.store', $player), [
            'academic_year' => 2025, 'period' => 'T1', 'gpa' => 12,
            'education_level' => 'secondary',
            'institution_id' => $this->lycee()->id,
            'institution' => 'Typed by an old screen',
        ])->assertSessionHasNoErrors();

        $year = PlayerAcademicYear::sole();
        $this->assertSame($this->lycee()->id, $year->institution_id);
        $this->assertNull($year->institution);
    }

    #[Test]
    public function an_unknown_institution_is_refused(): void
    {
        $player = $this->student();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('players.academic-records.store', $player), [
            'academic_year' => 2025, 'period' => 'T1', 'gpa' => 12,
            'education_level' => 'secondary', 'institution_id' => 999999,
        ])->assertSessionHasErrors('institution_id');

        $year = $player->academicYears()->create(['academic_year' => 2024, 'education_level' => 'secondary']);
        $this->actingAs($admin)->put(route('players.academic-years.update', [$player, $year]), [
            'education_level' => 'secondary', 'institution_id' => 999999,
        ])->assertSessionHasErrors('institution_id');
    }

    #[Test]
    public function editing_a_year_picks_an_institution_and_keeps_the_old_text(): void
    {
        $player = $this->student();
        $year = $player->academicYears()->create([
            'academic_year' => 2025, 'education_level' => 'secondary', 'institution' => 'Old typed school',
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('players.academic-years.update', [$player, $year]), [
            'education_level' => 'secondary', 'institution_id' => $this->lycee()->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->lycee()->id, $year->fresh()->institution_id);
        $this->assertSame('Old typed school', $year->fresh()->institution);
        $this->assertSame('Lycée Ibn Khaldoun (Béjaïa)', $year->fresh()->institution_label);

        $this->actingAs($admin)->put(route('players.academic-years.update', [$player, $year]), [
            'education_level' => 'secondary', 'institution_id' => null,
        ])->assertSessionHasNoErrors();

        $this->assertNull($year->fresh()->institution_id);
        $this->assertSame('Old typed school', $year->fresh()->institution_label);
    }

    #[Test]
    public function the_player_page_sends_the_slim_list_and_the_labels_to_students_only(): void
    {
        Institution::create(['name' => 'CEM Ibn Badis', 'type' => 'middle', 'address' => 'Rue 1']);
        $student = $this->student();
        $student->academicYears()->create(['academic_year' => 2024, 'education_level' => 'middle', 'institution' => 'Old typed school']);
        $student->academicYears()->create(['academic_year' => 2025, 'education_level' => 'secondary', 'institution_id' => $this->lycee()->id]);

        $this->actingAs($this->admin())->get(route('players.show', $student))
            ->assertInertia(fn (Assert $page) => $page
                ->has('institutions', 2)
                ->has('institutions.0', fn (Assert $i) => $i
                    ->where('name', 'CEM Ibn Badis')
                    ->where('city', null)
                    ->where('type', 'middle')
                    ->has('id'))
                ->where('institutions.1.name', 'Lycée Ibn Khaldoun')
                ->where('player.academic_years.0.institution_label', 'Old typed school')
                ->where('player.academic_years.1.institution_label', 'Lycée Ibn Khaldoun (Béjaïa)')
                ->where('player.academic_years.1.institution_id', $this->lycee()->id));

        $this->actingAs($this->admin())->get(route('players.show', $this->student(isStudent: false)))
            ->assertInertia(fn (Assert $page) => $page->where('institutions', []));
    }

    #[Test]
    public function the_academic_report_prints_name_and_city_or_the_old_text(): void
    {
        $player = $this->student();
        $player->academicYears()->create(['academic_year' => 2024, 'education_level' => 'middle', 'institution' => 'Old typed school']);
        $player->academicYears()->create([
            'academic_year' => 2025, 'education_level' => 'secondary',
            'institution' => 'hidden old text', 'institution_id' => $this->lycee()->id,
        ]);

        $html = $this->pdfHtml(route('players.academic-report', $player));

        $this->assertStringContainsString('Lycée Ibn Khaldoun (Béjaïa)', $html);
        $this->assertStringContainsString('Old typed school', $html);
        $this->assertStringNotContainsString('hidden old text', $html);
    }

    #[Test]
    public function the_results_sheet_prints_the_institution_label(): void
    {
        $year = $this->student()->academicYears()->create([
            'academic_year' => 2025, 'education_level' => 'secondary', 'institution_id' => $this->lycee()->id,
        ]);
        $year->records()->create(['period' => 'T1', 'gpa' => 12]);

        $html = $this->pdfHtml(route('players.academic-results', ['school_year' => 2025]));

        $this->assertStringContainsString('Lycée Ibn Khaldoun (Béjaïa)', $html);
    }
}
```

Update the existing tests that still send the typed name.

In `tests/Feature/PlayerAcademicRecordTest.php`:
- add `use App\Models\Institution;` just before `use App\Models\Player;` (imports stay alphabetical);
- add after `private int $seq = 0;`:

```php
    private ?Institution $school = null;

    private function school(): Institution
    {
        return $this->school ??= Institution::create(['name' => 'Lycée El Khansa', 'type' => 'secondary']);
    }
```

- in `payload()`, replace `'institution' => 'Lycée El Khansa',` with `'institution_id' => $this->school()->id,`;
- in `the_first_grade_of_a_new_year_creates_the_year_with_its_school_info`, replace `$this->assertSame('Lycée El Khansa', $year->institution);` with `$this->assertSame($this->school()->id, $year->institution_id);`;
- in `a_later_grade_of_the_same_year_reuses_the_year_without_school_info`, replace `'period' => 'T3', 'education_level' => 'licence', 'institution' => 'Other',` with `'period' => 'T3', 'education_level' => 'licence', 'institution_id' => Institution::create(['name' => 'Other'])->id,` and replace `$this->assertSame('Lycée El Khansa', $year->institution);` with `$this->assertSame($this->school()->id, $year->institution_id);`.

In `tests/Feature/PlayerAcademicYearTest.php`:
- add `use App\Models\Institution;` just before `use App\Models\Player;` (imports stay alphabetical);
- in `school_info_of_a_year_is_updated`, add `$school = Institution::create(['name' => 'Lycée El Khansa']);` as the first line of the method, replace `'institution' => 'Lycée El Khansa',` with `'institution_id' => $school->id,` and replace `$this->assertSame('Lycée El Khansa', $year->institution);` with `$this->assertSame($school->id, $year->institution_id);`.

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cd /d/irnb-p1 && php artisan test --filter="AcademicInstitutionTest|PlayerAcademicRecordTest|PlayerAcademicYearTest"`
Expected: FAIL — `institution_id` is not saved (null), the unknown id is not refused, the `institutions` prop is missing.

- [ ] **Step 3: Requests and controller**

`app/Http/Requests/Player/SaveAcademicRecordRequest.php`, in `rules()` replace:

```php
        // School info describes a new year; for an existing one it is ignored.
        $school = $year ? ['exclude'] : ['nullable', 'string', 'max:255'];

        return [
            'academic_year' => ['required', 'integer', 'min:1990', 'max:2100'],
            ...$rules,
            'education_level' => $year ? ['exclude'] : ['required', Rule::in(EducationLevel::values())],
            'institution' => $school,
            'field_of_study' => $school,
        ];
```

with:

```php
        // School info describes a new year; for an existing one it is ignored.
        // The institution is picked from the list; the old typed name is no longer written.
        return [
            'academic_year' => ['required', 'integer', 'min:1990', 'max:2100'],
            ...$rules,
            'education_level' => $year ? ['exclude'] : ['required', Rule::in(EducationLevel::values())],
            'institution_id' => $year ? ['exclude'] : ['nullable', 'integer', Rule::exists('institutions', 'id')],
            'field_of_study' => $year ? ['exclude'] : ['nullable', 'string', 'max:255'],
        ];
```

`app/Http/Requests/Player/UpdateAcademicYearRequest.php`: replace the class docblock

```php
/**
 * School info of one year, and the year itself (owner, 2026-12-18). Its
 * trimesters hang off the row, so they follow a new number. Omitted = kept.
 */
```

with

```php
/**
 * School info of one year, and the year itself (owner, 2026-12-18). Its
 * trimesters hang off the row, so they follow a new number. Omitted = kept.
 * The institution is picked from the list; the old typed name stays as it
 * was (read-only fallback) and is no longer written.
 */
```

and in `rules()` replace `'institution' => ['nullable', 'string', 'max:255'],` with:

```php
            'institution_id' => ['nullable', 'integer', Rule::exists('institutions', 'id')],
```

`app/Http/Controllers/PlayerAcademicRecordController.php`, in `store()` replace `Arr::only($data, ['education_level', 'institution', 'field_of_study']),` with `Arr::only($data, ['education_level', 'institution_id', 'field_of_study']),`.

`app/Support/ValidationAttributes.php`, in `LABELS` after `'institution' => 'institution',` add:

```php
        'institution_id' => 'institution',
```

- [ ] **Step 4: Player page props**

In `app/Http/Controllers/PlayerController.php`:
- add `use App\Models\Institution;` after `use App\Models\FinanceAccount;`;
- in `show()` replace

```php
        if ($player->is_student) {
            $player->load('academicYears.records');
        }
```

with

```php
        if ($player->is_student) {
            $player->load(['academicYears.records', 'academicYears.school']);
        }
```

- in the `Inertia::render('Players/Show', [...])` array, right after `'currentSchoolYear' => Season::current()->startYear,` add:

```php
            // The school-year forms' institution picker: slim, and only where the
            // academic section shows (students).
            'institutions' => $player->is_student ? Institution::options() : [],
```

- [ ] **Step 5: PDFs**

`app/Http/Controllers/ReportController.php`, in `academicReport()` replace `$player->load(['category', 'academicYears.records', 'registrations.category']);` with:

```php
        $player->load(['category', 'academicYears.records', 'academicYears.school', 'registrations.category']);
```

`app/Services/Player/AcademicResultsSheet.php`, in `build()` replace `'academicYears' => fn ($query) => $query->where('academic_year', $schoolYear)->with('records'),` with:

```php
                'academicYears' => fn ($query) => $query->where('academic_year', $schoolYear)->with(['records', 'school']),
```

`resources/views/pdf/academic-report.blade.php`, replace

```blade
                    @if ($currentYear->institution)
                        &middot; {{ $currentYear->institution }}
                    @endif
```

with

```blade
                    @if ($currentYear->institution_label)
                        &middot; {{ $currentYear->institution_label }}
                    @endif
```

and replace `<td>{{ $year->institution ?: '—' }}</td>` with `<td>{{ $year->institution_label ?: '—' }}</td>`.

`resources/views/pdf/academic-results.blade.php`, replace `{{ $year?->institution ?: '—' }}` with `{{ $year?->institution_label ?: '—' }}`.

- [ ] **Step 6: Run the tests to verify they pass**

Run: `cd /d/irnb-p1 && php artisan test --filter="AcademicInstitutionTest|PlayerAcademicRecordTest|PlayerAcademicYearTest|AcademicResultsPrintTest|ReportPdfTest"`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
cd /d/irnb-p1 && git add app/Http/Requests/Player/SaveAcademicRecordRequest.php app/Http/Requests/Player/UpdateAcademicYearRequest.php app/Http/Controllers/PlayerAcademicRecordController.php app/Http/Controllers/PlayerController.php app/Http/Controllers/ReportController.php app/Services/Player/AcademicResultsSheet.php resources/views/pdf/academic-report.blade.php resources/views/pdf/academic-results.blade.php app/Support/ValidationAttributes.php tests/Feature/AcademicInstitutionTest.php tests/Feature/PlayerAcademicRecordTest.php tests/Feature/PlayerAcademicYearTest.php
git commit -m "feat(academic): school years point at an institution of the list

Requests take institution_id (must exist); the old typed name is kept but no
longer written. The player page gets the slim list for students, and the
academic report and results sheet print 'Name (City)' or the old text.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 8: Institution picker and quick add in the academic forms

**Files:**
- Create: `resources/js/Components/InstitutionPicker.vue`
- Create: `resources/js/Components/InstitutionQuickAddModal.vue`
- Modify: `resources/js/Pages/Players/Partials/AcademicYearModal.vue` (whole file below)
- Modify: `resources/js/Pages/Players/Partials/AcademicGradeModal.vue`
- Modify: `resources/js/Pages/Players/Partials/AcademicSection.vue`
- Modify: `resources/js/Pages/Players/Show.vue`
- Modify: `resources/js/i18n/{ar,en,fr}.json` (via `scripts/i18n-add.mjs`)

**Interfaces:**
- Consumes:
  - `players.show` prop `institutions: [{ id, name, city, type }]` and `player.academic_years[]` with `institution_id`, `institution` (old text), `institution_label` (Task 7).
  - JSON routes `institutions.quick.store` (POST `{ name, type, wilaya_id, city, address }` → 201 `{ institution: { id, name, city, type } }`, 422 `{ errors: { field: [msg] } }`) and `institutions.geo` (GET → `{ wilayas, communes }`) (Task 5); both need `institutions` → add.
  - `resources/js/Components/InstitutionFields.vue` (Task 6): props `form`, `errors`, `wilayas`, `communes`, `known`, `ignoreId`.
  - `@/lib/institutions` (Task 4): `institutionOptions(list, level)`, `levelToInstitutionType(level)`.
  - Requests accept `institution_id` (Task 7).
  - `Modal.vue` prop `closeable` (when false, Escape/backdrop do not emit `close`); Modal renders a plain `<dialog>` (no Teleport), so a modal holding a `<form>` must be mounted outside any other `<form>`.
- Produces: `InstitutionPicker.vue` (props `modelValue`, `institutions`, `level`, `legacy`; emits `update:modelValue`, `add`); `InstitutionQuickAddModal.vue` (props `show`, `known`, `defaultType`; emits `close`, `created(institution)`); `AcademicYearModal` / `AcademicGradeModal` take prop `institutions` and emit `institution-added(institution)`; `AcademicSection` takes prop `institutions`. i18n keys `inst.pick`, `inst.new`, `inst.legacy`.

- [ ] **Step 1: Picker component**

Create `resources/js/Components/InstitutionPicker.vue`:

```vue
<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan';
import IconButton from '@/Components/IconButton.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { institutionOptions } from '@/lib/institutions';

// The institution of a school year: "Name — City", the year level's
// institutions first. "+ New" (institutions → add) asks the parent to open
// the quick add, which must live outside the parent's <form>.
const props = defineProps({
    modelValue: { type: [String, Number], default: '' },
    institutions: { type: Array, default: () => [] },
    // The year's education level: its institution type is listed first.
    level: { type: String, default: '' },
    // The old typed name of a year with no institution yet, shown as a hint.
    legacy: { type: String, default: '' },
});
const emit = defineEmits(['update:modelValue', 'add']);
const { t } = useI18n();
const { can } = useCan();

const options = computed(() => institutionOptions(props.institutions, props.level));
</script>

<template>
    <div>
        <div class="flex items-start gap-2">
            <SearchableSelect class="min-w-0 flex-1" :model-value="modelValue ?? ''" :options="options" :placeholder="t('inst.pick')"
                @update:model-value="emit('update:modelValue', $event)" />
            <IconButton v-if="can('institutions', 'add')" icon="plus" :label="t('inst.new')" size="sm" class="mt-1 shrink-0" @click="emit('add')" />
        </div>
        <p v-if="legacy && !modelValue" class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('inst.legacy', { text: legacy }) }}</p>
    </div>
</template>
```

- [ ] **Step 2: Quick add modal**

Create `resources/js/Components/InstitutionQuickAddModal.vue`:

```vue
<script setup>
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import InputError from '@/Components/InputError.vue';
import InstitutionFields from '@/Components/InstitutionFields.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';

/**
 * Add an institution from inside the academic form. It posts to the JSON
 * endpoint rather than making an Inertia visit, because a visit would throw
 * away the half-filled school-year form behind it.
 *
 * Mount it OUTSIDE any other <form>: Modal.vue renders a plain <dialog> (no
 * Teleport), so a nested <form> would also submit the outer one.
 */
const props = defineProps({
    show: { type: Boolean, default: false },
    // [{ id, name, city }] for the "same name and city" warning.
    known: { type: Array, default: () => [] },
    // Prefilled type, from the school year's level.
    defaultType: { type: String, default: '' },
});
const emit = defineEmits(['close', 'created']);
const { t } = useI18n();

const blank = () => ({ name: '', type: props.defaultType || '', wilaya_id: '', city: '', address: '' });
const form = ref(blank());
const errors = ref({});
const failure = ref('');
const saving = ref(false);

// Wilayas and communes: fetched on the first open only (the player page does not carry them).
const geo = ref({ wilayas: [], communes: {} });
let geoRequest = null;
function loadGeo() {
    geoRequest ??= window.axios.get(route('institutions.geo')).then((response) => response.data);
    geoRequest
        .then((data) => { geo.value = data; })
        .catch(() => { geoRequest = null; failure.value = t('save_failed'); });
}

watch(() => props.show, (open) => {
    if (!open) return;
    form.value = blank();
    errors.value = {};
    failure.value = '';
    loadGeo();
});

async function submit() {
    saving.value = true;
    errors.value = {};
    failure.value = '';
    try {
        // window.axios (resources/js/bootstrap.js) sends the XSRF token and marks
        // the request as XMLHttpRequest, so Laravel answers in JSON.
        const response = await window.axios.post(route('institutions.quick.store'), {
            name: form.value.name,
            type: form.value.type || null,
            wilaya_id: form.value.wilaya_id || null,
            city: form.value.city || null,
            address: form.value.address || null,
        });
        emit('created', response.data.institution);
        emit('close');
    } catch (e) {
        if (e.response?.status === 422) {
            errors.value = Object.fromEntries(Object.entries(e.response.data?.errors ?? {}).map(([field, messages]) => [field, messages[0]]));
        } else {
            // 403, 419 (expired session) and anything unexpected.
            failure.value = t('save_failed');
        }
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <Modal :show="show" max-width="lg" @close="emit('close')">
        <form class="p-6" @submit.prevent="submit">
            <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('inst.new') }}</h3>
            <div class="mt-4">
                <InstitutionFields :form="form" :errors="errors" :wilayas="geo.wilayas" :communes="geo.communes" :known="known" />
            </div>
            <InputError :message="failure" class="mt-3" />
            <div class="mt-6 flex justify-end gap-3">
                <SecondaryButton type="button" @click="emit('close')">{{ t('cancel') }}</SecondaryButton>
                <PrimaryButton type="submit" :disabled="saving">{{ t('save') }}</PrimaryButton>
            </div>
        </form>
    </Modal>
</template>
```

- [ ] **Step 3: Edit-year modal**

Replace the whole content of `resources/js/Pages/Players/Partials/AcademicYearModal.vue` with:

```vue
<script setup>
import { computed, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InstitutionPicker from '@/Components/InstitutionPicker.vue';
import InstitutionQuickAddModal from '@/Components/InstitutionQuickAddModal.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { EDUCATION_LEVELS, academicYearOptions, yearLabel } from '@/lib/academic';
import { levelToInstitutionType } from '@/lib/institutions';

// One school year: its number, level, institution, class. Its trimesters follow a new number.
const props = defineProps({
    show: { type: Boolean, default: false },
    player: { type: Object, required: true },
    year: { type: Object, default: null },
    years: { type: Array, default: () => [] },
    // Slim institution list [{ id, name, city, type }] for the picker.
    institutions: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'institution-added']);
const { t } = useI18n();

const form = useForm({ academic_year: '', education_level: '', institution_id: '', field_of_study: '' });

// The player's other years are taken: shown, but not pickable.
const taken = computed(() => new Set(props.years
    .filter((y) => y.id !== props.year?.id)
    .map((y) => Number(y.academic_year))));
const yearOptions = computed(() => academicYearOptions(props.years, form.academic_year));

// The quick add opens on top. While it is open, Escape and the backdrop close
// only it (Modal listens on the whole document), not this form behind it.
const quickOpen = ref(false);
function onInstitutionCreated(institution) {
    emit('institution-added', institution);
    form.institution_id = institution.id;
}

watch(() => props.show, (open) => {
    if (!open || !props.year) return;
    form.clearErrors();
    quickOpen.value = false;
    form.academic_year = Number(props.year.academic_year);
    form.education_level = props.year.education_level ?? '';
    form.institution_id = props.year.institution_id ?? '';
    form.field_of_study = props.year.field_of_study ?? '';
});

function submit() {
    // Always send all four: an omitted field is kept as-is server-side.
    form.transform((data) => ({
        academic_year: Number(data.academic_year),
        education_level: data.education_level,
        institution_id: data.institution_id || null,
        field_of_study: data.field_of_study || null,
    })).put(route('players.academic-years.update', [props.player.id, props.year.id]), {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}
</script>

<template>
    <Modal :show="show" :closeable="!quickOpen" @close="emit('close')" max-width="md">
        <form v-if="year" @submit.prevent="submit" class="p-6">
            <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">
                {{ t('edit_year') }} <bdi dir="ltr" class="tabular-nums">{{ yearLabel(year.academic_year) }}</bdi>
            </h3>
            <InputError :message="form.errors.student" class="mt-2" />
            <div class="mt-4 grid gap-4">
                <div>
                    <InputLabel :value="t('academic_year')" />
                    <select v-model.number="form.academic_year" required data-help="academic-year-number" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option v-for="y in yearOptions" :key="y" :value="y" :disabled="taken.has(y)">{{ yearLabel(y) }}</option>
                    </select>
                    <InputError :message="form.errors.academic_year" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('education_level')" />
                    <select v-model="form.education_level" required class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option v-for="level in EDUCATION_LEVELS" :key="level" :value="level">{{ t(`education_level_${level}`) }}</option>
                    </select>
                    <InputError :message="form.errors.education_level" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('institution')" />
                    <InstitutionPicker v-model="form.institution_id" :institutions="institutions" :level="form.education_level"
                        :legacy="year.institution_id ? '' : (year.institution || '')" @add="quickOpen = true" />
                    <InputError :message="form.errors.institution_id" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('field_of_study')" />
                    <TextInput v-model="form.field_of_study" type="text" maxlength="255" class="mt-1 w-full" />
                    <InputError :message="form.errors.field_of_study" class="mt-1" />
                </div>
            </div>
            <div class="mt-6 flex justify-end gap-3">
                <SecondaryButton type="button" @click="emit('close')">{{ t('cancel') }}</SecondaryButton>
                <PrimaryButton :disabled="form.processing">{{ t('save') }}</PrimaryButton>
            </div>
        </form>
    </Modal>
    <InstitutionQuickAddModal :show="quickOpen" :known="institutions" :default-type="levelToInstitutionType(form.education_level) ?? ''"
        @close="quickOpen = false" @created="onInstitutionCreated" />
</template>
```

- [ ] **Step 4: Grade modal (new-year fields)**

In `resources/js/Pages/Players/Partials/AcademicGradeModal.vue`:

1. After `import InputLabel from '@/Components/InputLabel.vue';` add:

```js
import InstitutionPicker from '@/Components/InstitutionPicker.vue';
import InstitutionQuickAddModal from '@/Components/InstitutionQuickAddModal.vue';
```

and after the `import { CERTIFICATES, … } from '@/lib/academic';` line add:

```js
import { levelToInstitutionType } from '@/lib/institutions';
```

2. In `defineProps`, after `currentSchoolYear: { type: Number, default: null },` add:

```js
    // Slim institution list [{ id, name, city, type }] for the picker.
    institutions: { type: Array, default: () => [] },
```

3. Replace `const emit = defineEmits(['close']);` with `const emit = defineEmits(['close', 'institution-added']);`.

4. In `blank()`, replace `    institution: '',` with `    institution_id: '',`.

5. After `const form = useForm(blank());` add:

```js
// The quick add opens on top. While it is open, Escape and the backdrop close
// only it (Modal listens on the whole document), not this form behind it.
const quickOpen = ref(false);
function onInstitutionCreated(institution) {
    emit('institution-added', institution);
    form.institution_id = institution.id;
}
```

6. In the `watch(() => props.show, …)` callback, replace

```js
    confirmingDelete.value = false;
    deleteError.value = '';
    const { record, academicYear, period } = props.preset ?? {};
```

with

```js
    confirmingDelete.value = false;
    deleteError.value = '';
    quickOpen.value = false;
    const { record, academicYear, period } = props.preset ?? {};
```

7. In `submit()`, replace `                institution: data.institution || null,` with `                institution_id: data.institution_id || null,`.

8. In the template, replace `    <Modal :show="show" @close="emit('close')" max-width="lg">` with `    <Modal :show="show" :closeable="!quickOpen" @close="emit('close')" max-width="lg">`, and replace

```vue
                    <div>
                        <InputLabel :value="t('institution')" />
                        <TextInput v-model="form.institution" type="text" maxlength="255" class="mt-1 w-full" />
                        <InputError :message="form.errors.institution" class="mt-1" />
                    </div>
```

with

```vue
                    <div class="sm:col-span-2">
                        <InputLabel :value="t('institution')" />
                        <InstitutionPicker v-model="form.institution_id" :institutions="institutions" :level="form.education_level" @add="quickOpen = true" />
                        <InputError :message="form.errors.institution_id" class="mt-1" />
                    </div>
```

9. At the end of the template replace

```vue
    </Modal>
</template>
```

with

```vue
    </Modal>
    <InstitutionQuickAddModal :show="quickOpen" :known="institutions" :default-type="levelToInstitutionType(form.education_level) ?? ''"
        @close="quickOpen = false" @created="onInstitutionCreated" />
</template>
```

- [ ] **Step 5: Academic section and player page**

In `resources/js/Pages/Players/Partials/AcademicSection.vue`:

1. In `defineProps`, after `currentSchoolYear: { type: Number, default: null },` add:

```js
    // Slim institution list for the school-year forms (sent for students only).
    institutions: { type: Array, default: () => [] },
```

2. After `const hasRecords = computed(() => years.value.some((y) => y.records?.length));` add:

```js
// Institutions for the pickers: the server's list plus any quick-added since
// the page loaded (the next page visit brings them from the server anyway).
const addedInstitutions = ref([]);
const institutionList = computed(() => {
    const known = new Set(props.institutions.map((i) => i.id));
    return [...props.institutions, ...addedInstitutions.value.filter((i) => !known.has(i.id))];
});
function onInstitutionAdded(institution) {
    addedInstitutions.value.push(institution);
}
```

3. In `currentSchool`, replace `y.institution, y.field_of_study]` with `y.institution_label, y.field_of_study]`.

4. Replace `<span v-if="item.year.institution">{{ item.year.institution }}</span>` with `<span v-if="item.year.institution_label">{{ item.year.institution_label }}</span>`.

5. Replace `<td class="px-3 py-3 text-sm text-slate-600 dark:text-slate-300">{{ y.institution || '—' }}</td>` with `<td class="px-3 py-3 text-sm text-slate-600 dark:text-slate-300">{{ y.institution_label || '—' }}</td>`.

6. Replace

```vue
            :current-school-year="currentSchoolYear"
            @close="gradeOpen = false"
        />
        <AcademicYearModal :show="yearOpen" :player="player" :year="editingYear" :years="years" @close="yearOpen = false" />
```

with

```vue
            :current-school-year="currentSchoolYear"
            :institutions="institutionList"
            @close="gradeOpen = false"
            @institution-added="onInstitutionAdded"
        />
        <AcademicYearModal :show="yearOpen" :player="player" :year="editingYear" :years="years" :institutions="institutionList"
            @close="yearOpen = false" @institution-added="onInstitutionAdded" />
```

In `resources/js/Pages/Players/Show.vue`:

1. In `defineProps`, after `currentSchoolYear: { type: Number, default: null },` add:

```js
    // Institutions for the academic section's pickers; [] for non-students.
    institutions: { type: Array, default: () => [] },
```

2. Replace `<AcademicSection v-if="player.is_student" :player="player" :branch-id="shownBranchId" :certificate-thresholds="certificateThresholds" :current-school-year="currentSchoolYear" />` with:

```vue
            <AcademicSection v-if="player.is_student" :player="player" :branch-id="shownBranchId" :certificate-thresholds="certificateThresholds" :current-school-year="currentSchoolYear" :institutions="institutions" />
```

- [ ] **Step 6: i18n keys**

Create `i18n-p2-task8.json` in the worktree root:

```json
{
    "inst.pick": { "ar": "اختر المؤسسة…", "fr": "Choisir l'établissement…", "en": "Pick an institution…" },
    "inst.new": { "ar": "مؤسسة جديدة", "fr": "Nouvel établissement", "en": "New institution" },
    "inst.legacy": { "ar": "النص القديم: {text}. اختر المؤسسة أو أضفها.", "fr": "Ancien texte : {text}. Choisissez ou ajoutez l'établissement.", "en": "Old text: {text}. Pick or add the institution." }
}
```

Run: `cd /d/irnb-p1 && node scripts/i18n-add.mjs i18n-p2-task8.json && rm i18n-p2-task8.json`
Expected: `✓ 3 key(s) written to ar/en/fr`.

- [ ] **Step 7: Verify JS, i18n, build and the player page**

Run: `cd /d/irnb-p1 && npm run test:js && npm run i18n:check && npm run build`
Expected: all JS tests PASS, i18n check clean, Vite build succeeds (no compile error in the two-root modals).

Run: `cd /d/irnb-p1 && php artisan test --filter="AcademicInstitutionTest|PlayerAcademicRecordTest"`
Expected: PASS (the player page still renders with the rebuilt assets).

- [ ] **Step 8: Commit**

```bash
cd /d/irnb-p1 && git add resources/js/Components/InstitutionPicker.vue resources/js/Components/InstitutionQuickAddModal.vue resources/js/Pages/Players/Partials/AcademicYearModal.vue resources/js/Pages/Players/Partials/AcademicGradeModal.vue resources/js/Pages/Players/Partials/AcademicSection.vue resources/js/Pages/Players/Show.vue resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json
git commit -m "feat(academic): pick the institution from the list, or add one on the spot

Searchable 'Name — City' select, the year level's institutions first; '+ New'
(institutions -> add) opens a quick add with the same fields and selects the
new one. A year still on its old typed name shows it as a hint. The section
prints 'Name (City)'.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 9: Full verification and browser check

**Files:** none changed unless a check fails.

- [ ] **Step 1: Full PHP suite**

Run: `cd /d/irnb-p1 && php artisan config:clear && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`
Expected: all green. If exactly the login tests fail because the worktree `.env` has `TWO_FACTOR_ENABLED=true`, re-run with `TWO_FACTOR_ENABLED=false php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`.

- [ ] **Step 2: Lint, JS, i18n**

Run: `cd /d/irnb-p1 && vendor/bin/pint --test app/Models/Institution.php app/Models/PlayerAcademicYear.php app/Support/AlgeriaGeo.php app/Http/Controllers/InstitutionController.php app/Http/Requests/Institution/SaveInstitutionRequest.php app/Http/Controllers/PlayerController.php app/Http/Controllers/PlayerAcademicRecordController.php app/Http/Controllers/ReportController.php app/Http/Requests/Player/SaveAcademicRecordRequest.php app/Http/Requests/Player/UpdateAcademicYearRequest.php app/Services/Player/AcademicResultsSheet.php app/Support/ValidationAttributes.php app/Models/Role.php config/permissions.php config/activity.php routes/web.php database/migrations/2026_12_18_100000_create_institutions_table.php database/migrations/2026_12_18_100001_link_academic_years_to_institutions.php database/migrations/2026_12_18_100002_grant_institution_permissions.php tests/Feature/InstitutionModelTest.php tests/Feature/InstitutionBackfillTest.php tests/Feature/AlgeriaGeoTest.php tests/Feature/InstitutionListTest.php tests/Feature/AcademicInstitutionTest.php tests/Feature/PlayerAcademicRecordTest.php tests/Feature/PlayerAcademicYearTest.php`
Expected: no style issues. If any, run the same command without `--test`, re-run the affected tests, commit as `style: pint` (explicit files, with the Co-Authored-By line).

Run: `cd /d/irnb-p1 && npm run test:js && npm run i18n:check`
Expected: PASS.

- [ ] **Step 3: Migrations on real-shaped data (worktree database only)**

Only if the worktree has its own SQLite copy of the dev data (never the `D:\irnb-laravel` database): `cd /d/irnb-p1 && php artisan migrate && php artisan tinker --execute="echo App\Models\Institution::count().' institutions, '.App\Models\PlayerAcademicYear::whereNull('institution_id')->whereNotNull('institution')->where('institution','<>','')->count().' typed years left unlinked';"`
Expected: one institution per distinct typed name; `0 typed years left unlinked` (except names made only of spaces). Run `php artisan migrate` a second time: `Nothing to migrate`.

- [ ] **Step 4: Browser check (worktree server, media copied per the worktree-test-server-media note)**

App Configuration → **المؤسسات التعليمية** (menu entry visible with the right, hidden without it):
- add an institution with wilaya 47 → the city becomes the commune list; pick another wilaya → city clears; a wilaya without a list → free text; save → row shows type, wilaya, city, address, 0 school years;
- type the name and city of an existing one → amber duplicate warning, save still allowed;
- search «الاخوة» finds «الإخوة …»; search a city finds its institutions;
- delete an institution used by a year → refused with the message; an unused one → deleted;
- phone width 320 px: cards, no horizontal scroll; dark mode readable.

Player page of a student:
- edit a year → institution picker; set the level to «ثانوي» → lycées listed first; a year with only old text shows the "Old text: …" hint; pick one → saved, the table shows "Name (City)";
- **+ New** (user with institutions → add) opens the quick add on top; Escape closes only the quick add; save → the new institution is selected in the year form; without the right the button is absent;
- add a grade for a new year → the same picker and quick add in the new-year fields;
- print the academic report and the academic results sheet: "Name (City)" or the old text;
- check Arabic (RTL), French, English; phone width ≤ 400 px (picker and "+" button fit); dark mode.

- [ ] **Step 5: Report**

Tell the owner P2 is ready for merge, with what was checked (suite count, browser points, number of institutions the data migration created from the typed names). Merge, push, deploy (`php artisan migrate` on web and in the next desktop build) happen only on the owner's go.
