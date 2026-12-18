# Player batch P3 — Parents status — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Record each player's family situation (father alive/deceased, mother alive/deceased, parents married/divorced/separated), edit it in the player form, show it on the player page with an "orphan" badge, and filter the players list by it.

**Architecture:** Three nullable string columns on `players` (`father_status`, `mother_status`, `parents_status`); null = not filled in. The Store/Update player requests validate them with `Rule::in` lists that live as constants on `App\Models\Player`. The players list gets one more multi-select filter, `family_situation`, read by `PlayerController::applyPlayerFilters()` through the same `ListFilter` spec mechanism as the other filters, and remembered through `resources/js/lib/playerListFilters.js`. On the front end, one pure module `resources/js/lib/familySituation.js` holds the values, the i18n keys and the orphan rule (unit-tested with `node --test`); the form card, the new `FamilySection.vue` partial, the list filter and the duplicate-merge page all read from it. The duplicate merge treats the three columns like the other player fields (`FieldMerge::FIELDS`).

**Tech Stack:** Laravel 13, PHPUnit 11 (`#[Test]` attributes, `RefreshDatabase`), Inertia + Vue 3 `<script setup>`, vue-i18n flat dotted keys in `resources/js/i18n/{ar,en,fr}.json`, JS unit tests via `node --test tests/js/*.mjs` (`npm run test:js`).

**Spec:** `docs/superpowers/specs/2026-12-18-player-batch-dec-design.md` (section "P3 — Parents status", plus "Owner decisions" and "Cross-cutting").

## Global Constraints

- Work on branch `feat/player-batch-p3` in the git worktree `D:\irnb-p1` (Git Bash: start every command with `cd /d/irnb-p1 && ...`). The branch is based on `main` after the P2 merge; line numbers may have moved, so edits are anchored on quoted text.
- Stage explicit files only (`git add <path>`); never `git add -A` / `git add .`.
- Never run two PHPUnit processes at once. Focused runs: `php artisan test --filter=<TestClass>`. Full suite once at the end: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`. Run `npm run build` before PHP feature tests that render pages if any asset changed and the test does not call `$this->withoutVite()`.
- Columns: `father_status` (`alive`|`deceased`), `mother_status` (`alive`|`deceased`), `parents_status` (`married`|`divorced`|`separated`), all nullable strings; null = not filled in. Validation `nullable` + `in:` list.
- Migrations desktop-safe: no seeding, guarded with `Schema::hasColumn`, SQLite + MySQL compatible.
- i18n: insert keys only (never rename/remove), the three locales get the same keys, flat dotted keys, `npm run i18n:check` must pass. Use `t()`, never `te()`. A key segment after an existing message key must not be a String method name (`link`, `search`, …). No `|`, `@`, `{`, `}` in new messages (vue-i18n syntax).
- No CDN or remote resources. Dark mode: text accents `primary-300` on dark. Everything must work at 320 px phone width.
- Player names: never touch the `Player::fullname` conventions.
- Not added to PDFs, prints or the spreadsheet export (owner did not ask).
- Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## File map

| File | Responsibility |
|---|---|
| `database/migrations/2026_12_18_300000_add_parents_status_to_players.php` (new) | the three columns |
| `app/Models/Player.php` | constants `PARENT_STATUSES`, `PARENTS_STATUSES`; fillable |
| `app/Http/Requests/Player/StorePlayerRequest.php`, `UpdatePlayerRequest.php` | validation |
| `app/Http/Controllers/PlayerController.php` | `family_situation` list filter |
| `app/Services/Player/Merge/FieldMerge.php` | three columns join the merge fields |
| `resources/js/lib/familySituation.js` (new) | values, i18n keys, orphan rule |
| `resources/js/lib/playerListFilters.js` | remember `family_situation` |
| `resources/js/Pages/Players/Partials/PlayerForm.vue` | "Family situation" card |
| `resources/js/Pages/Players/Partials/FamilySection.vue` (new) | player page card |
| `resources/js/Pages/Players/Show.vue` | mounts `FamilySection` |
| `resources/js/Pages/Players/Index.vue` | the filter |
| `resources/js/Pages/Players/MergeDuplicates.vue` | readable family values |
| `resources/js/i18n/{ar,en,fr}.json` | new keys |
| `resources/help/{ar,fr,en}/players/{add-player,player-page,find-player}.md` | Help Center tips |
| Tests: `tests/Feature/PlayerFamilySituationTest.php`, `tests/Feature/PlayerFamilyFilterTest.php`, `tests/Feature/PlayerMergeFamilyTest.php` (new), `tests/Feature/PlayerMergePageTest.php`, `tests/js/familySituation.test.mjs` (new), `tests/js/playerListFilters.test.mjs` | |

---

### Task 1: Columns, model, validation — the family situation is stored

**Files:**
- Create: `database/migrations/2026_12_18_300000_add_parents_status_to_players.php`
- Modify: `app/Models/Player.php` (constants after `SEARCH_NAME_COLUMNS`; `$fillable` after `'grandfather',`)
- Modify: `app/Http/Requests/Player/StorePlayerRequest.php`, `app/Http/Requests/Player/UpdatePlayerRequest.php` (rules after `'grandfather' => ...`)
- Test: `tests/Feature/PlayerFamilySituationTest.php` (new)

**Interfaces:**
- Consumes: nothing.
- Produces:
  - DB columns on `players`: `father_status` varchar(20) nullable, `mother_status` varchar(20) nullable, `parents_status` varchar(20) nullable.
  - `App\Models\Player::PARENT_STATUSES = ['alive', 'deceased']` (public const, list<string>).
  - `App\Models\Player::PARENTS_STATUSES = ['married', 'divorced', 'separated']` (public const, list<string>).
  - The three columns are mass-assignable; `players.store` / `players.update` accept them (absent key on update = untouched, `''`/null = cleared). `players.show` and `players.edit` send them on the `player` prop automatically (the model has no `$visible`).
  - `PlayerController::store/update` need no change: validated attributes flow into `Player::create()` / `$player->update()`.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/PlayerFamilySituationTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Parents status (owner 2026-12-18): father and mother alive or deceased, the
 * parents married, divorced or separated. Null = not filled in. The player
 * form posts multipart FormData: an emptied select arrives as '' (null after
 * ConvertEmptyStringsToNull).
 */
class PlayerFamilySituationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['email_verified_at' => now()]);
    }

    private function player(array $attributes = []): Player
    {
        return Player::create(array_merge([
            'membership_id' => '202600001',
            'firstname' => 'Ali',
            'lastname' => 'Benali',
        ], $attributes));
    }

    #[Test]
    public function a_new_player_is_saved_with_the_family_situation(): void
    {
        $this->actingAs($this->admin())->post(route('players.store'), [
            'firstname' => 'Ali',
            'lastname' => 'Brahimi',
            'father_status' => 'deceased',
            'mother_status' => 'alive',
            'parents_status' => 'married',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $player = Player::query()->sole();
        $this->assertSame('deceased', $player->father_status);
        $this->assertSame('alive', $player->mother_status);
        $this->assertSame('married', $player->parents_status);
    }

    #[Test]
    public function a_new_player_without_a_family_situation_keeps_it_empty(): void
    {
        $this->actingAs($this->admin())->post(route('players.store'), [
            'firstname' => 'Ali',
            'lastname' => 'Brahimi',
            'father_status' => '',
            'mother_status' => '',
            'parents_status' => '',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $player = Player::query()->sole();
        $this->assertNull($player->father_status);
        $this->assertNull($player->mother_status);
        $this->assertNull($player->parents_status);
    }

    #[Test]
    public function the_family_situation_is_changed_and_cleared_on_edit(): void
    {
        $player = $this->player(['father_status' => 'alive', 'mother_status' => 'alive', 'parents_status' => 'married']);

        $this->actingAs($this->admin())->put(route('players.update', $player), [
            'firstname' => 'Ali',
            'lastname' => 'Benali',
            'father_status' => 'deceased',
            'mother_status' => '',
            'parents_status' => 'divorced',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $player->refresh();
        $this->assertSame('deceased', $player->father_status);
        $this->assertNull($player->mother_status);
        $this->assertSame('divorced', $player->parents_status);
    }

    #[Test]
    public function an_update_that_never_mentions_the_family_situation_keeps_it(): void
    {
        $player = $this->player(['father_status' => 'deceased', 'parents_status' => 'separated']);

        $this->actingAs($this->admin())->put(route('players.update', $player), [
            'firstname' => 'Ali',
            'lastname' => 'Benali',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $player->refresh();
        $this->assertSame('deceased', $player->father_status);
        $this->assertSame('separated', $player->parents_status);
    }

    #[Test]
    public function unknown_values_are_refused(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('players.store'), [
            'firstname' => 'Ali',
            'lastname' => 'Brahimi',
            'father_status' => 'unknown',
            // A parent is alive or deceased; "divorced" belongs to the parents.
            'mother_status' => 'divorced',
            'parents_status' => 'deceased',
        ])->assertSessionHasErrors(['father_status', 'mother_status', 'parents_status']);
        $this->assertSame(0, Player::count());

        $player = $this->player();
        $this->actingAs($admin)->put(route('players.update', $player), [
            'firstname' => 'Ali',
            'lastname' => 'Benali',
            'parents_status' => 'widowed',
        ])->assertSessionHasErrors(['parents_status']);
        $this->assertNull($player->refresh()->parents_status);
    }

    #[Test]
    public function the_player_page_receives_the_family_situation(): void
    {
        $player = $this->player(['father_status' => 'deceased', 'parents_status' => 'separated']);

        $this->actingAs($this->admin())->get(route('players.show', $player))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Players/Show')
                ->where('player.father_status', 'deceased')
                ->where('player.mother_status', null)
                ->where('player.parents_status', 'separated'));
    }
}
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=PlayerFamilySituationTest`
Expected: FAIL — e.g. `Failed asserting that null is identical to 'deceased'` (unknown attributes are dropped by mass assignment), `Session is missing expected key [errors]` for `unknown_values_are_refused`, and the show test failing on `player.father_status`.

- [ ] **Step 3: Write the migration**

Create `database/migrations/2026_12_18_300000_add_parents_status_to_players.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parents status (owner 2026-12-18): father and mother alive | deceased, the
 * parents married | divorced | separated. Null = not filled in, so the players
 * on file need no data step. Guarded, so a desktop copy that already has a
 * column is left alone.
 */
return new class extends Migration
{
    private const COLUMNS = ['father_status', 'mother_status', 'parents_status'];

    public function up(): void
    {
        foreach (self::COLUMNS as $column) {
            if (! Schema::hasColumn('players', $column)) {
                Schema::table('players', function (Blueprint $table) use ($column) {
                    $table->string($column, 20)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('players', $column)) {
                Schema::table('players', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
```

- [ ] **Step 4: Model constants and fillable**

In `app/Models/Player.php`, after the line

```php
    public const SEARCH_NAME_COLUMNS = ['lastname', 'firstname', 'nickname', 'father', 'grandfather'];
```

insert:

```php

    /** father_status and mother_status (owner 2026-12-18); null = not filled in. */
    public const PARENT_STATUSES = ['alive', 'deceased'];

    /** parents_status, the parents together; null = not filled in. */
    public const PARENTS_STATUSES = ['married', 'divorced', 'separated'];
```

In the same file, in `protected $fillable = [`, replace

```php
        'father',
        'grandfather',
        'birthdate',
```

with

```php
        'father',
        'grandfather',
        'father_status',
        'mother_status',
        'parents_status',
        'birthdate',
```

- [ ] **Step 5: Validation in both requests**

In `app/Http/Requests/Player/StorePlayerRequest.php` **and** `app/Http/Requests/Player/UpdatePlayerRequest.php`:

Add the import after `namespace App\Http\Requests\Player;` block's first `use` line, so the imports read:

```php
use App\Models\Player;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
```

Then replace

```php
            'grandfather' => ['nullable', 'string', 'max:255'],
```

with

```php
            'grandfather' => ['nullable', 'string', 'max:255'],
            // Family situation (owner 2026-12-18); null = not filled in.
            'father_status' => ['nullable', 'string', Rule::in(Player::PARENT_STATUSES)],
            'mother_status' => ['nullable', 'string', Rule::in(Player::PARENT_STATUSES)],
            'parents_status' => ['nullable', 'string', Rule::in(Player::PARENTS_STATUSES)],
```

- [ ] **Step 6: Run the tests to verify they pass**

Run: `cd /d/irnb-p1 && php artisan test --filter=PlayerFamilySituationTest`
Expected: PASS, 6 tests.

Then the neighbouring player tests: `cd /d/irnb-p1 && php artisan test --filter=PlayerFormContactFieldsTest` → PASS; `cd /d/irnb-p1 && php artisan test --filter=PlayerPhotoUploadTest` → PASS.

- [ ] **Step 7: Format and commit**

```bash
cd /d/irnb-p1 && vendor/bin/pint database/migrations/2026_12_18_300000_add_parents_status_to_players.php app/Models/Player.php app/Http/Requests/Player/StorePlayerRequest.php app/Http/Requests/Player/UpdatePlayerRequest.php tests/Feature/PlayerFamilySituationTest.php
cd /d/irnb-p1 && git add database/migrations/2026_12_18_300000_add_parents_status_to_players.php app/Models/Player.php app/Http/Requests/Player/StorePlayerRequest.php app/Http/Requests/Player/UpdatePlayerRequest.php tests/Feature/PlayerFamilySituationTest.php
cd /d/irnb-p1 && git commit -m "feat(players): store the parents status (father, mother, parents)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Family situation in the player form and on the player page

**Files:**
- Create: `resources/js/lib/familySituation.js`
- Create: `resources/js/Pages/Players/Partials/FamilySection.vue`
- Modify: `resources/js/Pages/Players/Partials/PlayerForm.vue` (import, `useForm` state, `transform`, new card after "Basic info")
- Modify: `resources/js/Pages/Players/Show.vue` (import + mount before the Studies section)
- Modify: `resources/js/i18n/ar.json`, `resources/js/i18n/en.json`, `resources/js/i18n/fr.json`
- Test: `tests/js/familySituation.test.mjs` (new)

**Interfaces:**
- Consumes (Task 1): the player prop carries `father_status`, `mother_status`, `parents_status` (string or null); `players.store` / `players.update` accept them, `''`/null clears.
- Produces — `resources/js/lib/familySituation.js` exports:
  - `PARENT_STATES: string[]` = `['alive', 'deceased']`
  - `PARENTS_STATES: string[]` = `['married', 'divorced', 'separated']`
  - `FAMILY_FILTERS: string[]` = `['orphan_father', 'orphan_mother', 'orphan', 'parents_apart']` (the players-list filter values; same strings as the PHP filter in Task 3)
  - `FAMILY_I18N_KEYS: string[]` — every `family.*` key the module and its users need
  - `fatherStatusKey(value) → string|null`, `motherStatusKey(value) → string|null`, `parentsStatusKey(value) → string|null`, `familyFilterKey(value) → string|null` (i18n keys; null for unknown values)
  - `familyValueKey(field, value) → string|null` — for `field` in `father_status|mother_status|parents_status`, the label key of `value`; null otherwise
  - `isOrphan(player) → boolean` — either parent `deceased`
  - `hasFamilySituation(player) → boolean` — any of the three filled
  - `orphanKey(player) → 'family.orphan' | 'family.orphan_female'` (by `player.gender === 'Female'`)
- i18n keys added (all three locales): `family.title`, `family.father_status`, `family.mother_status`, `family.parents_status`, `family.father.alive`, `family.father.deceased`, `family.mother.alive`, `family.mother.deceased`, `family.parents.married`, `family.parents.divorced`, `family.parents.separated`, `family.orphan`, `family.orphan_female`, `family.empty`, `family.fill`, `family.filter_all`, `family.filter_orphan_father`, `family.filter_orphan_mother`, `family.filter_orphan`, `family.filter_parents_apart`.
- `data-help` anchors for future Help screenshots: `player-family-form` (form card), `player-family` (page card).

- [ ] **Step 1: Write the failing JS test**

Create `tests/js/familySituation.test.mjs`:

```js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    FAMILY_FILTERS, FAMILY_I18N_KEYS, PARENT_STATES, PARENTS_STATES,
    familyFilterKey, familyValueKey, fatherStatusKey, hasFamilySituation,
    isOrphan, motherStatusKey, orphanKey, parentsStatusKey,
} from '../../resources/js/lib/familySituation.js';

const load = (l) => JSON.parse(readFileSync(new URL(`../../resources/js/i18n/${l}.json`, import.meta.url)));

test('the stored values, in the order the selects show them', () => {
    assert.deepEqual(PARENT_STATES, ['alive', 'deceased']);
    assert.deepEqual(PARENTS_STATES, ['married', 'divorced', 'separated']);
    assert.deepEqual(FAMILY_FILTERS, ['orphan_father', 'orphan_mother', 'orphan', 'parents_apart']);
});

test('a player is an orphan when either parent is deceased', () => {
    assert.equal(isOrphan({ father_status: 'deceased', mother_status: 'alive' }), true);
    assert.equal(isOrphan({ father_status: null, mother_status: 'deceased' }), true);
    assert.equal(isOrphan({ father_status: 'alive', mother_status: 'alive', parents_status: 'divorced' }), false);
    assert.equal(isOrphan({}), false);
    assert.equal(isOrphan(null), false);
});

test('the situation counts as filled when any of the three is set', () => {
    assert.equal(hasFamilySituation({ parents_status: 'married' }), true);
    assert.equal(hasFamilySituation({ father_status: 'alive' }), true);
    assert.equal(hasFamilySituation({ father_status: null, mother_status: '', parents_status: null }), false);
    assert.equal(hasFamilySituation(undefined), false);
});

test('the orphan badge agrees with the player gender', () => {
    assert.equal(orphanKey({ gender: 'Female' }), 'family.orphan_female');
    assert.equal(orphanKey({ gender: 'Male' }), 'family.orphan');
    assert.equal(orphanKey({}), 'family.orphan');
});

test('each value has its own label key; anything else has none', () => {
    assert.equal(fatherStatusKey('deceased'), 'family.father.deceased');
    assert.equal(motherStatusKey('deceased'), 'family.mother.deceased');
    assert.equal(parentsStatusKey('separated'), 'family.parents.separated');
    assert.equal(familyFilterKey('parents_apart'), 'family.filter_parents_apart');
    assert.equal(fatherStatusKey('divorced'), null);
    assert.equal(parentsStatusKey('constructor'), null);
    assert.equal(fatherStatusKey(null), null);
});

test('familyValueKey labels the three family columns of the merge page only', () => {
    assert.equal(familyValueKey('father_status', 'alive'), 'family.father.alive');
    assert.equal(familyValueKey('mother_status', 'alive'), 'family.mother.alive');
    assert.equal(familyValueKey('parents_status', 'married'), 'family.parents.married');
    assert.equal(familyValueKey('gender', 'Male'), null);
});

test('every family key exists in ar, en and fr', () => {
    const used = [
        ...PARENT_STATES.flatMap((v) => [fatherStatusKey(v), motherStatusKey(v)]),
        ...PARENTS_STATES.map(parentsStatusKey),
        ...FAMILY_FILTERS.map(familyFilterKey),
        'family.orphan', 'family.orphan_female',
    ];
    for (const key of used) assert.ok(FAMILY_I18N_KEYS.includes(key), `${key} listed`);
    for (const locale of ['ar', 'en', 'fr']) {
        const messages = load(locale);
        for (const key of FAMILY_I18N_KEYS) {
            assert.equal(typeof messages[key], 'string', `[${locale}] ${key}`);
            assert.ok(messages[key].trim() !== '', `[${locale}] ${key} is empty`);
        }
    }
});
```

- [ ] **Step 2: Run it to verify it fails**

Run: `cd /d/irnb-p1 && node --test tests/js/familySituation.test.mjs`
Expected: FAIL with `ERR_MODULE_NOT_FOUND` (`resources/js/lib/familySituation.js` does not exist).

- [ ] **Step 3: Write the module**

Create `resources/js/lib/familySituation.js`:

```js
// Parents status of a player (owner 2026-12-18). Stored on the player as
// father_status / mother_status (alive | deceased) and parents_status
// (married | divorced | separated); null or '' = not filled in.

export const PARENT_STATES = ['alive', 'deceased'];
export const PARENTS_STATES = ['married', 'divorced', 'separated'];
// The players-list filter values, as PlayerController::applyPlayerFilters reads them.
export const FAMILY_FILTERS = ['orphan_father', 'orphan_mother', 'orphan', 'parents_apart'];

// Arabic and French agree the word with the parent (متوفى / متوفاة,
// décédé / décédée), so the father and the mother have their own keys.
const FATHER_KEYS = { alive: 'family.father.alive', deceased: 'family.father.deceased' };
const MOTHER_KEYS = { alive: 'family.mother.alive', deceased: 'family.mother.deceased' };
const PARENTS_KEYS = {
    married: 'family.parents.married',
    divorced: 'family.parents.divorced',
    separated: 'family.parents.separated',
};
const FILTER_KEYS = {
    orphan_father: 'family.filter_orphan_father',
    orphan_mother: 'family.filter_orphan_mother',
    orphan: 'family.filter_orphan',
    parents_apart: 'family.filter_parents_apart',
};

export const FAMILY_I18N_KEYS = [
    'family.title', 'family.father_status', 'family.mother_status', 'family.parents_status',
    ...Object.values(FATHER_KEYS), ...Object.values(MOTHER_KEYS), ...Object.values(PARENTS_KEYS),
    'family.orphan', 'family.orphan_female', 'family.empty', 'family.fill',
    'family.filter_all', ...Object.values(FILTER_KEYS),
];

// Own keys only: a stray value such as "constructor" must not find Object's.
const keyIn = (map, value) => (typeof value === 'string' && Object.hasOwn(map, value) ? map[value] : null);

export const fatherStatusKey = (value) => keyIn(FATHER_KEYS, value);
export const motherStatusKey = (value) => keyIn(MOTHER_KEYS, value);
export const parentsStatusKey = (value) => keyIn(PARENTS_KEYS, value);
export const familyFilterKey = (value) => keyIn(FILTER_KEYS, value);

/** The label key of a merge-page value, for the three family columns only. */
export function familyValueKey(field, value) {
    if (field === 'father_status') return fatherStatusKey(value);
    if (field === 'mother_status') return motherStatusKey(value);
    if (field === 'parents_status') return parentsStatusKey(value);
    return null;
}

/** Orphan (يتيم): either parent deceased. */
export function isOrphan(player) {
    return player?.father_status === 'deceased' || player?.mother_status === 'deceased';
}

export function hasFamilySituation(player) {
    return Boolean(player?.father_status || player?.mother_status || player?.parents_status);
}

/** «يتيم» or «يتيمة»: the badge agrees with the player's gender. */
export function orphanKey(player) {
    return player?.gender === 'Female' ? 'family.orphan_female' : 'family.orphan';
}
```

- [ ] **Step 4: Add the i18n keys**

In each catalog, insert the block right after the existing `"by_family_name": ...` line (the line ends with a comma; keep valid JSON). Same keys, same order, in all three files.

`resources/js/i18n/ar.json` — after `    "by_family_name": "حسب اللقب",` insert:

```json
    "family.title": "الوضعية العائلية",
    "family.father_status": "حالة الأب",
    "family.mother_status": "حالة الأم",
    "family.parents_status": "حالة الوالدين",
    "family.father.alive": "على قيد الحياة",
    "family.father.deceased": "متوفى",
    "family.mother.alive": "على قيد الحياة",
    "family.mother.deceased": "متوفاة",
    "family.parents.married": "متزوجان",
    "family.parents.divorced": "مطلقان",
    "family.parents.separated": "منفصلان",
    "family.orphan": "يتيم",
    "family.orphan_female": "يتيمة",
    "family.empty": "لم تُملأ الوضعية العائلية بعد.",
    "family.fill": "املأ الوضعية العائلية",
    "family.filter_all": "كل الأوضاع العائلية",
    "family.filter_orphan_father": "يتيم الأب",
    "family.filter_orphan_mother": "يتيم الأم",
    "family.filter_orphan": "يتيم (الأب أو الأم)",
    "family.filter_parents_apart": "الوالدان مطلقان أو منفصلان",
```

`resources/js/i18n/fr.json` — after `    "by_family_name": "Par nom de famille",` insert:

```json
    "family.title": "Situation familiale",
    "family.father_status": "Situation du père",
    "family.mother_status": "Situation de la mère",
    "family.parents_status": "Situation des parents",
    "family.father.alive": "Vivant",
    "family.father.deceased": "Décédé",
    "family.mother.alive": "Vivante",
    "family.mother.deceased": "Décédée",
    "family.parents.married": "Mariés",
    "family.parents.divorced": "Divorcés",
    "family.parents.separated": "Séparés",
    "family.orphan": "Orphelin",
    "family.orphan_female": "Orpheline",
    "family.empty": "La situation familiale n'est pas encore renseignée.",
    "family.fill": "Renseigner la situation familiale",
    "family.filter_all": "Toutes les situations familiales",
    "family.filter_orphan_father": "Orphelin de père",
    "family.filter_orphan_mother": "Orphelin de mère",
    "family.filter_orphan": "Orphelin (père ou mère)",
    "family.filter_parents_apart": "Parents divorcés ou séparés",
```

`resources/js/i18n/en.json` — after `    "by_family_name": "By family name",` insert:

```json
    "family.title": "Family situation",
    "family.father_status": "Father",
    "family.mother_status": "Mother",
    "family.parents_status": "Parents",
    "family.father.alive": "Alive",
    "family.father.deceased": "Deceased",
    "family.mother.alive": "Alive",
    "family.mother.deceased": "Deceased",
    "family.parents.married": "Married",
    "family.parents.divorced": "Divorced",
    "family.parents.separated": "Separated",
    "family.orphan": "Orphan",
    "family.orphan_female": "Orphan",
    "family.empty": "The family situation is not filled in yet.",
    "family.fill": "Fill in the family situation",
    "family.filter_all": "All family situations",
    "family.filter_orphan_father": "Orphan of father",
    "family.filter_orphan_mother": "Orphan of mother",
    "family.filter_orphan": "Orphan (father or mother)",
    "family.filter_parents_apart": "Parents divorced or separated",
```

Before inserting, confirm none of these keys exists yet: `cd /d/irnb-p1 && grep -c '"family\.' resources/js/i18n/ar.json` → `0`.

- [ ] **Step 5: Run the JS test to verify it passes**

Run: `cd /d/irnb-p1 && node --test tests/js/familySituation.test.mjs`
Expected: PASS, 7 tests, 0 fail.

- [ ] **Step 6: The form card**

In `resources/js/Pages/Players/Partials/PlayerForm.vue`:

a) After the import line

```js
import { cardFromRegistration, cardPayload, newCard, withFreshIds, withoutCard } from '@/lib/registrationCards';
```

add

```js
import { PARENT_STATES, PARENTS_STATES, fatherStatusKey, motherStatusKey, parentsStatusKey } from '@/lib/familySituation';
```

b) In `const form = useForm({`, replace

```js
    grandfather: p.grandfather || '',
```

with

```js
    grandfather: p.grandfather || '',
    // Family situation (owner 2026-12-18): '' = not filled in.
    father_status: p.father_status || '',
    mother_status: p.mother_status || '',
    parents_status: p.parents_status || '',
```

c) In `form.transform((data) => {`, replace

```js
        grandfather: data.grandfather,
```

with

```js
        grandfather: data.grandfather,
        // Always sent, so emptying a select clears the stored value.
        father_status: data.father_status || null,
        mother_status: data.mother_status || null,
        parents_status: data.parents_status || null,
```

d) In the template, replace the line

```html
        <!-- Club details -->
```

with

```html
        <!-- Family situation (owner 2026-12-18): optional, '-' = not filled in -->
        <div data-help="player-family-form" class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
            <h2 class="mb-4 text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('family.title') }}</h2>
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div>
                    <InputLabel :value="t('family.father_status')" />
                    <select v-model="form.father_status" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">-</option>
                        <option v-for="value in PARENT_STATES" :key="value" :value="value">{{ t(fatherStatusKey(value)) }}</option>
                    </select>
                    <InputError :message="form.errors.father_status" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('family.mother_status')" />
                    <select v-model="form.mother_status" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">-</option>
                        <option v-for="value in PARENT_STATES" :key="value" :value="value">{{ t(motherStatusKey(value)) }}</option>
                    </select>
                    <InputError :message="form.errors.mother_status" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('family.parents_status')" />
                    <select v-model="form.parents_status" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">-</option>
                        <option v-for="value in PARENTS_STATES" :key="value" :value="value">{{ t(parentsStatusKey(value)) }}</option>
                    </select>
                    <InputError :message="form.errors.parents_status" class="mt-1" />
                </div>
            </div>
        </div>

        <!-- Club details -->
```

- [ ] **Step 7: The player page card**

Create `resources/js/Pages/Players/Partials/FamilySection.vue`:

```vue
<script setup>
import Badge from '@/Components/Badge.vue';
import IconButton from '@/Components/IconButton.vue';
import PlayerFieldRow from '@/Components/PlayerFieldRow.vue';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan';
import { fatherStatusKey, hasFamilySituation, isOrphan, motherStatusKey, orphanKey, parentsStatusKey } from '@/lib/familySituation';

// Parents status (owner 2026-12-18): father, mother, the parents together.
// Not filled in: a short line, and a link to the form for whoever may edit.
const props = defineProps({
    player: { type: Object, required: true },
});

const { t } = useI18n();
const { can } = useCan();

const filled = computed(() => hasFamilySituation(props.player));
const orphan = computed(() => isOrphan(props.player));
const label = (key) => (key ? t(key) : '');
</script>

<template>
    <div data-help="player-family" class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('family.title') }}</h3>
                <Badge v-if="orphan" :label="t(orphanKey(player))" color="amber" />
            </div>
            <IconButton v-if="filled && can('players', 'edit')" :href="route('players.edit', player.id)" icon="pencil" :label="t('edit')" plain size="sm" />
        </div>

        <dl v-if="filled" class="mt-4 grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-3">
            <PlayerFieldRow icon="user" :label="t('family.father_status')" :value="label(fatherStatusKey(player.father_status))" />
            <PlayerFieldRow icon="user" :label="t('family.mother_status')" :value="label(motherStatusKey(player.mother_status))" />
            <PlayerFieldRow icon="home" :label="t('family.parents_status')" :value="label(parentsStatusKey(player.parents_status))" />
        </dl>

        <div v-else class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
            <p class="text-slate-500 dark:text-slate-400">{{ t('family.empty') }}</p>
            <Link v-if="can('players', 'edit')" :href="route('players.edit', player.id)" class="font-medium text-primary-600 hover:underline dark:text-primary-300">{{ t('family.fill') }}</Link>
        </div>
    </div>
</template>
```

In `resources/js/Pages/Players/Show.vue`:

a) After

```js
import HandoutsSection from '@/Pages/Players/Partials/HandoutsSection.vue';
```

add

```js
import FamilySection from '@/Pages/Players/Partials/FamilySection.vue';
```

b) Replace the line

```html
            <!-- Studies: only students carry an education section -->
```

with

```html
            <!-- Family situation: father, mother, parents (owner 2026-12-18) -->
            <FamilySection :player="player" />

            <!-- Studies: only students carry an education section -->
```

- [ ] **Step 8: Build and i18n check**

Run: `cd /d/irnb-p1 && npm run i18n:check`
Expected: exits 0, no `does not resolve` / `missing` lines.

Run: `cd /d/irnb-p1 && npm run build`
Expected: `✓ built in ...`, no errors.

Run: `cd /d/irnb-p1 && npm run test:js`
Expected: all tests pass (`# fail 0`).

Run: `cd /d/irnb-p1 && php artisan test --filter=PlayerFamilySituationTest`
Expected: PASS, 6 tests.

- [ ] **Step 9: Commit**

```bash
cd /d/irnb-p1 && git add resources/js/lib/familySituation.js tests/js/familySituation.test.mjs resources/js/Pages/Players/Partials/PlayerForm.vue resources/js/Pages/Players/Partials/FamilySection.vue resources/js/Pages/Players/Show.vue resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json
cd /d/irnb-p1 && git commit -m "feat(players): family situation card in the player form and on the player page

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: Players list filter "Family situation" (remembered)

**Files:**
- Modify: `app/Http/Controllers/PlayerController.php` (`applyPlayerFilters()` before the `age` block; `filterSpecs()`)
- Modify: `resources/js/lib/playerListFilters.js` (`PLAYER_KEYS`)
- Modify: `resources/js/Pages/Players/Index.vue` (import, ref, params, remembered refs, phone count, options, the `MultiSelectFilter`)
- Test: `tests/Feature/PlayerFamilyFilterTest.php` (new), `tests/js/playerListFilters.test.mjs`

**Interfaces:**
- Consumes (Task 1): columns `players.father_status`, `players.mother_status` (`alive|deceased|null`), `players.parents_status` (`married|divorced|separated|null`).
- Consumes (Task 2): from `@/lib/familySituation`: `FAMILY_FILTERS` (`['orphan_father', 'orphan_mother', 'orphan', 'parents_apart']`) and `familyFilterKey(value) → string|null`; i18n keys `family.title`, `family.filter_all`, `family.filter_*`.
- Produces: query parameter `family_situation` on `players.index` (and therefore on `players.export`, `players.print-list`/documents print and the charts, which all go through `applyPlayerFilters`). Multi-value, OR within the filter, AND with the other filters:
  - `orphan_father` → `father_status = 'deceased'`
  - `orphan_mother` → `mother_status = 'deceased'`
  - `orphan` → either is `deceased`
  - `parents_apart` → `parents_status IN ('divorced', 'separated')`
  - other values are ignored, and not echoed in the `filters` prop.

- [ ] **Step 1: Write the failing PHP tests**

Create `tests/Feature/PlayerFamilyFilterTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The players list filter "Family situation" (owner 2026-12-18): orphan of
 * father, orphan of mother, orphan (either), parents divorced or separated.
 * Several values = any of them; with other filters = all of them.
 */
class PlayerFamilyFilterTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->player('Fatherless', ['father_status' => 'deceased', 'mother_status' => 'alive']);
        $this->player('Motherless', ['father_status' => 'alive', 'mother_status' => 'deceased']);
        $this->player('Both', ['father_status' => 'deceased', 'mother_status' => 'deceased']);
        $this->player('Divorced', ['father_status' => 'alive', 'mother_status' => 'alive', 'parents_status' => 'divorced'], 'Other');
        $this->player('Separated', ['parents_status' => 'separated']);
        $this->player('Married', ['father_status' => 'alive', 'mother_status' => 'alive', 'parents_status' => 'married']);
        $this->player('Empty');
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['email_verified_at' => now()]);
    }

    private function player(string $firstname, array $attributes = [], string $lastname = 'Test'): Player
    {
        $this->sequence++;

        return Player::create([
            'membership_id' => '2024'.str_pad((string) $this->sequence, 5, '0', STR_PAD_LEFT),
            'join_year' => 2024,
            'firstname' => $firstname,
            'lastname' => $lastname,
            ...$attributes,
        ]);
    }

    /** @return list<string> the first names the list shows, sorted */
    private function names(array $query): array
    {
        $names = [];
        $this->actingAs($this->admin())
            ->get(route('players.index', $query))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('players.data', function ($rows) use (&$names) {
                $names = collect($rows)->pluck('firstname')->sort()->values()->all();

                return true;
            }));

        return $names;
    }

    #[Test]
    public function orphans_of_father_of_mother_or_either(): void
    {
        $this->assertSame(['Both', 'Fatherless'], $this->names(['family_situation' => ['orphan_father']]));
        $this->assertSame(['Both', 'Motherless'], $this->names(['family_situation' => ['orphan_mother']]));
        $this->assertSame(['Both', 'Fatherless', 'Motherless'], $this->names(['family_situation' => ['orphan']]));
    }

    #[Test]
    public function parents_divorced_or_separated(): void
    {
        $this->assertSame(['Divorced', 'Separated'], $this->names(['family_situation' => ['parents_apart']]));
    }

    #[Test]
    public function several_values_match_any_of_them(): void
    {
        $this->assertSame(
            ['Both', 'Divorced', 'Fatherless', 'Separated'],
            $this->names(['family_situation' => ['orphan_father', 'parents_apart']]),
        );
    }

    #[Test]
    public function it_combines_with_the_other_filters(): void
    {
        $this->assertSame(['Separated'], $this->names(['family_situation' => ['parents_apart'], 'lastname' => ['Test']]));
    }

    #[Test]
    public function the_filter_is_echoed_and_an_unknown_value_filters_nothing(): void
    {
        $this->actingAs($this->admin())
            ->get(route('players.index', ['family_situation' => ['orphan', 'junk']]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.family_situation', ['orphan'])
                ->has('players.data', 3));

        $this->actingAs($this->admin())
            ->get(route('players.index', ['family_situation' => ['junk']]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->missing('filters.family_situation')
                ->has('players.data', 7));
    }

    #[Test]
    public function a_single_value_link_still_filters(): void
    {
        // Old links and drill-downs send key=value, not key[]=value.
        $this->assertSame(['Divorced', 'Separated'], $this->names(['family_situation' => 'parents_apart']));
    }
}
```

- [ ] **Step 2: Run them to verify they fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=PlayerFamilyFilterTest`
Expected: FAIL — every list returns all 7 players (e.g. `Failed asserting that two arrays are identical` with `Both, Divorced, Empty, ...`), and `filters.family_situation` is missing.

- [ ] **Step 3: Implement the filter**

In `app/Http/Controllers/PlayerController.php`, method `applyPlayerFilters()`, replace

```php
        if ($ages = $pick('age')) {
```

with

```php
        if ($family = $pick('family_situation')) {
            // Parents status (owner 2026-12-18). Orphan = either parent deceased.
            $query->where(function ($q) use ($family) {
                foreach ($family as $situation) {
                    match ($situation) {
                        'orphan_father' => $q->orWhere('players.father_status', 'deceased'),
                        'orphan_mother' => $q->orWhere('players.mother_status', 'deceased'),
                        'orphan' => $q->orWhere(fn ($either) => $either
                            ->where('players.father_status', 'deceased')
                            ->orWhere('players.mother_status', 'deceased')),
                        'parents_apart' => $q->orWhereIn('players.parents_status', ['divorced', 'separated']),
                    };
                }
            });
        }

        if ($ages = $pick('age')) {
```

In the same file, method `filterSpecs()`, replace

```php
            'certificate' => AcademicCertificate::values(),
```

with

```php
            'certificate' => AcademicCertificate::values(),
            // Same values as resources/js/lib/familySituation.js FAMILY_FILTERS.
            'family_situation' => ['orphan_father', 'orphan_mother', 'orphan', 'parents_apart'],
```

- [ ] **Step 4: Run the PHP tests to verify they pass**

Run: `cd /d/irnb-p1 && php artisan test --filter=PlayerFamilyFilterTest`
Expected: PASS, 6 tests.

Run: `cd /d/irnb-p1 && php artisan test --filter=PlayerListFiltersTest`
Expected: PASS (no regression in the other filters).

- [ ] **Step 5: Write the failing JS test (remembered filter)**

In `tests/js/playerListFilters.test.mjs`, after the test `'savedPlayerFilters keeps the list parameters only'` (it ends with `});`), add:

```js
test('the family situation filter is remembered', () => {
    assert.deepEqual(
        savedPlayerFilters(storage('{"family_situation":["orphan","parents_apart"],"per_page":"50"}')),
        { family_situation: ['orphan', 'parents_apart'], per_page: '50' },
    );
});
```

Run: `cd /d/irnb-p1 && node --test tests/js/playerListFilters.test.mjs`
Expected: FAIL in `the family situation filter is remembered` (actual `{ per_page: '50' }`).

- [ ] **Step 6: Remember the key**

In `resources/js/lib/playerListFilters.js`, replace

```js
const PLAYER_KEYS = ['search', 'lastname', 'category_id', 'status', 'position_id', 'branch_id', 'age', 'blood_group', 'academic', 'certificate', 'documents', 'archived', 'per_page'];
```

with

```js
const PLAYER_KEYS = ['search', 'lastname', 'category_id', 'status', 'position_id', 'branch_id', 'age', 'blood_group', 'academic', 'certificate', 'documents', 'family_situation', 'archived', 'per_page'];
```

Run: `cd /d/irnb-p1 && node --test tests/js/playerListFilters.test.mjs`
Expected: PASS, `# fail 0`.

- [ ] **Step 7: The filter on the list page**

In `resources/js/Pages/Players/Index.vue` (the file starts with a BOM; keep it):

a) After

```js
import { PLAYER_FILTERS_KEY, savedPlayerFilters } from '@/lib/playerListFilters';
```

add

```js
import { FAMILY_FILTERS, familyFilterKey } from '@/lib/familySituation';
```

b) After

```js
const certificateFilter = ref(asList(props.filters?.certificate));
```

add

```js
// orphan_father | orphan_mother | orphan | parents_apart, mixable.
const familySituationFilter = ref(asList(props.filters?.family_situation));
```

c) In the `useListFilters('players.index', () => ({` params, replace

```js
    certificate: certificateFilter.value,
```

with

```js
    certificate: certificateFilter.value,
    family_situation: familySituationFilter.value,
```

d) In `const listFilterRefs = {`, replace

```js
    certificate: certificateFilter, documents: documentsFilter,
```

with

```js
    certificate: certificateFilter, documents: documentsFilter, family_situation: familySituationFilter,
```

e) In `const activeFilterCount = computed(() => [`, replace

```js
    bloodGroupFilter.value, academicFilter.value, certificateFilter.value, documentsFilter.value,
```

with

```js
    bloodGroupFilter.value, academicFilter.value, certificateFilter.value, documentsFilter.value,
    familySituationFilter.value,
```

f) After the two lines

```js
const certificateOptions = computed(() => ['excellence', 'congratulations', 'encouragement', 'honor_roll']
    .map((v) => ({ value: v, label: t(`certificate_${v}`) })));
```

add

```js
const familySituationOptions = computed(() => FAMILY_FILTERS.map((v) => ({ value: v, label: t(familyFilterKey(v)) })));
```

g) In the template, after the line

```html
                    <MultiSelectFilter v-model="documentsFilter" :options="documentOptions" :label="t('documents')" :placeholder="t('doc_filter_all')" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
```

add

```html
                    <MultiSelectFilter v-model="familySituationFilter" :options="familySituationOptions" :label="t('family.title')" :placeholder="t('family.filter_all')" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
```

- [ ] **Step 8: Build and checks**

Run: `cd /d/irnb-p1 && npm run i18n:check` → exits 0.
Run: `cd /d/irnb-p1 && npm run build` → `✓ built in ...`.
Run: `cd /d/irnb-p1 && npm run test:js` → `# fail 0`.

- [ ] **Step 9: Format and commit**

```bash
cd /d/irnb-p1 && vendor/bin/pint app/Http/Controllers/PlayerController.php tests/Feature/PlayerFamilyFilterTest.php
cd /d/irnb-p1 && git add app/Http/Controllers/PlayerController.php tests/Feature/PlayerFamilyFilterTest.php resources/js/lib/playerListFilters.js tests/js/playerListFilters.test.mjs resources/js/Pages/Players/Index.vue
cd /d/irnb-p1 && git commit -m "feat(players): list filter by family situation (orphans, parents apart)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Duplicate merge keeps the family situation

**Files:**
- Modify: `app/Services/Player/Merge/FieldMerge.php` (`FIELDS`)
- Modify: `resources/js/Pages/Players/MergeDuplicates.vue` (readable values)
- Modify: `resources/js/i18n/ar.json`, `resources/js/i18n/en.json`, `resources/js/i18n/fr.json` (`dup.field.*`)
- Modify: `tests/Feature/PlayerMergePageTest.php` (field count 15 → 18)
- Test: `tests/Feature/PlayerMergeFamilyTest.php` (new), `tests/js/familySituation.test.mjs` (one more test)

**Interfaces:**
- Consumes (Task 1): columns `father_status`, `mother_status`, `parents_status` on `players`.
- Consumes (Task 2): `familyValueKey(field, value) → string|null` from `@/lib/familySituation`.
- Consumes (existing): `App\Services\Player\Merge\FieldMerge::diff(Player $keeper, Player $duplicate): list<array{field, keeper, duplicate, mode}>` with `mode` in `same|auto|keep|choose`; `PlayerMerger::merge(Player $keeper, Player $duplicate, array $choices, User $user)`; trait `Tests\Support\BuildsDuplicatePlayers::player(array $attributes = []): Player`.
- Produces: the three columns follow the same rule as the other player fields: only the duplicate has a value → it fills in by itself; both differ → the user chooses (`choices[field] = 'keeper'|'duplicate'`, default keeper). i18n keys `dup.field.father_status`, `dup.field.mother_status`, `dup.field.parents_status`.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/PlayerMergeFamilyTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\User;
use App\Services\Player\Merge\FieldMerge;
use App\Services\Player\Merge\PlayerMerger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsDuplicatePlayers;
use Tests\TestCase;

/** The parents status merges like the other player fields (FieldMerge). */
class PlayerMergeFamilyTest extends TestCase
{
    use BuildsDuplicatePlayers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function merge(Player $keeper, Player $duplicate, array $choices = []): void
    {
        app(PlayerMerger::class)->merge($keeper, $duplicate, $choices, User::factory()->admin()->create());
    }

    #[Test]
    public function the_duplicate_fills_in_what_the_keeper_lacks(): void
    {
        $keeper = $this->player(['lastname' => 'بن علي', 'father_status' => 'alive']);
        $duplicate = $this->player(['lastname' => 'بن علي', 'mother_status' => 'deceased', 'parents_status' => 'divorced']);

        $this->merge($keeper, $duplicate);

        $keeper->refresh();
        $this->assertSame('alive', $keeper->father_status);
        $this->assertSame('deceased', $keeper->mother_status);
        $this->assertSame('divorced', $keeper->parents_status);
    }

    #[Test]
    public function differing_values_are_the_users_choice(): void
    {
        $keeper = $this->player(['lastname' => 'بن علي', 'father_status' => 'alive', 'mother_status' => 'alive', 'parents_status' => 'married']);
        $duplicate = $this->player(['lastname' => 'بن علي', 'father_status' => 'deceased', 'mother_status' => 'alive', 'parents_status' => 'separated']);

        $rows = collect(app(FieldMerge::class)->diff($keeper, $duplicate))->keyBy('field');
        $this->assertSame('choose', $rows['father_status']['mode']);
        $this->assertSame('same', $rows['mother_status']['mode']);
        $this->assertSame('choose', $rows['parents_status']['mode']);

        $this->merge($keeper, $duplicate, ['father_status' => 'duplicate']);

        $keeper->refresh();
        $this->assertSame('deceased', $keeper->father_status);
        $this->assertSame('alive', $keeper->mother_status);
        $this->assertSame('married', $keeper->parents_status);
    }
}
```

In `tests/Feature/PlayerMergePageTest.php`, replace

```php
                ->has('fields', 15)
```

with

```php
                ->has('fields', 18)
```

In `tests/js/familySituation.test.mjs`, append at the end of the file:

```js
test('the merge page names the three family fields in ar, en and fr', () => {
    for (const locale of ['ar', 'en', 'fr']) {
        const messages = load(locale);
        for (const field of ['father_status', 'mother_status', 'parents_status']) {
            assert.equal(typeof messages[`dup.field.${field}`], 'string', `[${locale}] dup.field.${field}`);
        }
    }
});
```

- [ ] **Step 2: Run them to verify they fail**

Run: `cd /d/irnb-p1 && php artisan test --filter=PlayerMergeFamilyTest`
Expected: FAIL — `Failed asserting that null is identical to 'deceased'` and `Undefined array key "father_status"`.

Run: `cd /d/irnb-p1 && php artisan test --filter=PlayerMergePageTest`
Expected: FAIL on `fields` count (15 instead of 18).

Run: `cd /d/irnb-p1 && node --test tests/js/familySituation.test.mjs`
Expected: FAIL in `the merge page names the three family fields` (`[ar] dup.field.father_status`).

- [ ] **Step 3: Add the fields**

In `app/Services/Player/Merge/FieldMerge.php`, replace

```php
        'health_medical_conditions', 'health_blood_group_rhesus',
    ];
```

with

```php
        'health_medical_conditions', 'health_blood_group_rhesus',
        'father_status', 'mother_status', 'parents_status',
    ];
```

- [ ] **Step 4: i18n field names**

Insert after the existing `"dup.field.wilaya_id": ...` line in each catalog (keep valid JSON):

`resources/js/i18n/ar.json` — after `    "dup.field.wilaya_id": "الولاية",`:

```json
    "dup.field.father_status": "حالة الأب",
    "dup.field.mother_status": "حالة الأم",
    "dup.field.parents_status": "حالة الوالدين",
```

`resources/js/i18n/fr.json` — after the `"dup.field.wilaya_id"` line:

```json
    "dup.field.father_status": "Situation du père",
    "dup.field.mother_status": "Situation de la mère",
    "dup.field.parents_status": "Situation des parents",
```

`resources/js/i18n/en.json` — after the `"dup.field.wilaya_id"` line:

```json
    "dup.field.father_status": "Father's status",
    "dup.field.mother_status": "Mother's status",
    "dup.field.parents_status": "Parents' status",
```

(Check first: `cd /d/irnb-p1 && grep -n '"dup.field.wilaya_id"' resources/js/i18n/*.json` shows one line per file.)

- [ ] **Step 5: Readable values on the merge page**

In `resources/js/Pages/Players/MergeDuplicates.vue`:

a) After

```js
import { useIsPhone } from '@/Composables/useIsPhone';
```

add

```js
import { familyValueKey } from '@/lib/familySituation';
```

b) Replace

```js
function rowClass(field) {
```

with

```js
// The family columns are stored as codes (deceased, divorced…): show their words.
function shown(field, side) {
    const value = field[side];
    if (value === null || value === undefined) return '—';
    const key = familyValueKey(field.field, value);
    return key ? t(key) : value;
}

function rowClass(field) {
```

c) Replace every occurrence (two: the phone cards and the table) of

```html
{{ field[side] ?? '—' }}
```

with

```html
{{ shown(field, side) }}
```

- [ ] **Step 6: Run the tests to verify they pass**

Run: `cd /d/irnb-p1 && php artisan test --filter=PlayerMergeFamilyTest` → PASS, 2 tests.
Run: `cd /d/irnb-p1 && php artisan test --filter=PlayerMergePageTest` → PASS.
Run: `cd /d/irnb-p1 && php artisan test --filter=PlayerMergerTest` → PASS.
Run: `cd /d/irnb-p1 && php artisan test --filter=PlayerMergeRulesTest` → PASS.
Run: `cd /d/irnb-p1 && npm run test:js` → `# fail 0`.
Run: `cd /d/irnb-p1 && npm run i18n:check` → exits 0.
Run: `cd /d/irnb-p1 && npm run build` → `✓ built in ...`.

- [ ] **Step 7: Format and commit**

```bash
cd /d/irnb-p1 && vendor/bin/pint app/Services/Player/Merge/FieldMerge.php tests/Feature/PlayerMergeFamilyTest.php tests/Feature/PlayerMergePageTest.php
cd /d/irnb-p1 && git add app/Services/Player/Merge/FieldMerge.php tests/Feature/PlayerMergeFamilyTest.php tests/Feature/PlayerMergePageTest.php resources/js/Pages/Players/MergeDuplicates.vue resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json tests/js/familySituation.test.mjs
cd /d/irnb-p1 && git commit -m "feat(duplicates): the parents status merges like the other player fields

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 5: Help Center tips + final verification

**Files:**
- Modify: `resources/help/ar/players/add-player.md`, `resources/help/fr/players/add-player.md`, `resources/help/en/players/add-player.md`
- Modify: `resources/help/ar/players/player-page.md`, `resources/help/fr/players/player-page.md`, `resources/help/en/players/player-page.md`
- Modify: `resources/help/ar/players/find-player.md`, `resources/help/fr/players/find-player.md`, `resources/help/en/players/find-player.md`

**Interfaces:**
- Consumes (Tasks 2–3): on-screen names, which the tips quote: card «الوضعية العائلية» / « Situation familiale » / "Family situation"; badge «يتيم» / « Orphelin » / "Orphan"; link «املأ الوضعية العائلية» / « Renseigner la situation familiale » / "Fill in the family situation"; filter options «يتيم الأب», «يتيم الأم», «يتيم (الأب أو الأم)», «الوالدان مطلقان أو منفصلان» (fr: « Orphelin de père », « Orphelin de mère », « Orphelin (père ou mère) », « Parents divorcés ou séparés »; en: "Orphan of father", "Orphan of mother", "Orphan (father or mother)", "Parents divorced or separated").
- Produces: text-only `:::tip` blocks (no new figures: screenshots are re-shot later with `npm run help:shots`, which can ring the new `data-help` anchors `player-family-form` and `player-family`).

- [ ] **Step 1: add-player — the form card**

In each file, insert the tip (followed by one blank line) immediately before the line `:::warning` that opens the last block of the article.

`resources/help/ar/players/add-player.md` — before the `:::warning` whose next line starts with `اكتب تاريخ الميلاد الصحيح.`:

```markdown
:::tip
تحت «المعلومات الأساسية» بطاقة «الوضعية العائلية»: اختر حالة الأب وحالة الأم (على قيد الحياة أو متوفى)، وحالة الوالدين (متزوجان أو مطلقان أو منفصلان). يمكنك تركها فارغة وملؤها لاحقًا من «تعديل اللاعب».
:::

```

`resources/help/fr/players/add-player.md` — before the `:::warning` whose next line starts with `Tapez la bonne date de naissance.`:

```markdown
:::tip
Sous « Informations de base », la carte « Situation familiale » : choisissez la situation du père et de la mère (vivant ou décédé) et celle des parents (mariés, divorcés ou séparés). Vous pouvez la laisser vide et la remplir plus tard depuis « Modifier le joueur ».
:::

```

`resources/help/en/players/add-player.md` — before the `:::warning` whose next line starts with `Type the correct date of birth.`:

```markdown
:::tip
Under “Basic Information”, the “Family situation” card: choose whether the father and the mother are alive or deceased, and whether the parents are married, divorced or separated. You can leave it empty and fill it in later from “Edit Player”.
:::

```

(The quoted button names match the `edit_player` key: «تعديل اللاعب» / « Modifier le joueur » / "Edit Player"; "Basic Information" matches `basic_info` in en.)

- [ ] **Step 2: player-page — the card and the badge**

Insert immediately before the last `:::tip` block of each file (the one about sections a colleague sees), followed by one blank line.

`resources/help/ar/players/player-page.md` — before the `:::tip` whose next line starts with `لا ترى قسمًا يراه زميلك؟`:

```markdown
:::tip
بطاقة «الوضعية العائلية» تعرض حالة الأب والأم والوالدين. إن كان أحد الوالدين متوفى، تظهر بجانب عنوانها علامة «يتيم». لم تُملأ بعد؟ اضغط «املأ الوضعية العائلية».
:::

```

`resources/help/fr/players/player-page.md` — before the `:::tip` whose next line starts with `Vous ne voyez pas une partie`:

```markdown
:::tip
La carte « Situation familiale » montre la situation du père, de la mère et des parents. Si l'un des parents est décédé, l'étiquette « Orphelin » s'affiche à côté de son titre. Pas encore remplie ? Cliquez sur « Renseigner la situation familiale ».
:::

```

`resources/help/en/players/player-page.md` — before the `:::tip` whose next line starts with `Can't see a section a colleague sees?`:

```markdown
:::tip
The “Family situation” card shows the father's, the mother's and the parents' status. If either parent is deceased, an “Orphan” label shows next to its title. Not filled in yet? Click “Fill in the family situation”.
:::

```

- [ ] **Step 3: find-player — the filter**

Insert immediately before the last `:::warning` block of each file (the remembered-filters one), followed by one blank line.

`resources/help/ar/players/find-player.md` — before the `:::warning` whose next line starts with `يحفظ التطبيق البحث والفلاتر`:

```markdown
:::tip
لتجد الأيتام، اختر في فلتر «الوضعية العائلية»: «يتيم الأب» أو «يتيم الأم» أو «يتيم (الأب أو الأم)». ولتجد من والداه مطلقان أو منفصلان، اختر «الوالدان مطلقان أو منفصلان».
:::

```

`resources/help/fr/players/find-player.md` — before the `:::warning` whose next line starts with `L'application garde la recherche et les filtres`:

```markdown
:::tip
Pour trouver les orphelins, choisissez dans le filtre « Situation familiale » : « Orphelin de père », « Orphelin de mère » ou « Orphelin (père ou mère) ». Pour les parents divorcés ou séparés, choisissez « Parents divorcés ou séparés ».
:::

```

`resources/help/en/players/find-player.md` — before the `:::warning` whose next line starts with `The app keeps your search and filters`:

```markdown
:::tip
To find orphans, pick in the “Family situation” filter: “Orphan of father”, “Orphan of mother” or “Orphan (father or mother)”. For parents who are divorced or separated, pick “Parents divorced or separated”.
:::

```

- [ ] **Step 4: Check the help content**

Run: `cd /d/irnb-p1 && php artisan help:check`
Expected: `0 problem(s) in N article(s).` (exit 0).
Run: `cd /d/irnb-p1 && php artisan help:check --locale=fr` → `0 problem(s) ...`.
Run: `cd /d/irnb-p1 && php artisan help:check --locale=en` → `0 problem(s) ...`.
Run: `cd /d/irnb-p1 && php artisan test --filter=HelpContentTest` → PASS.

- [ ] **Step 5: Commit**

```bash
cd /d/irnb-p1 && git add resources/help/ar/players/add-player.md resources/help/fr/players/add-player.md resources/help/en/players/add-player.md resources/help/ar/players/player-page.md resources/help/fr/players/player-page.md resources/help/en/players/player-page.md resources/help/ar/players/find-player.md resources/help/fr/players/find-player.md resources/help/en/players/find-player.md
cd /d/irnb-p1 && git commit -m "docs(help): family situation in the player form, page and list filter

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

- [ ] **Step 6: Final verification (whole branch)**

Run, one at a time:

```bash
cd /d/irnb-p1 && npm run i18n:check
cd /d/irnb-p1 && npm run test:js
cd /d/irnb-p1 && npm run build
cd /d/irnb-p1 && vendor/bin/pint --test app database tests
cd /d/irnb-p1 && php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit
```

Expected: i18n check exits 0; `# fail 0`; build succeeds; pint reports no file to fix; PHPUnit ends with `OK (... tests, ... assertions)` and no failures or errors. If anything fails, fix it in the task's files and commit the fix with an explicit `git add`.

- [ ] **Step 7: Manual QA notes for the controller (no commit)**

With the dev server at phone width 320 px and in dark mode: the form card shows three selects one under the other; the player page card shows the empty line + link (with `players → edit`) or the three rows + the amber «يتيم» / «يتيمة» badge; the list filter sits in the phone "Filters (n)" sheet and its count includes it; after leaving and returning to `/players` the filter is still applied. Deploy note: `php artisan migrate` (adds three nullable columns, no data step).

---

## Spec coverage (self-review)

| Spec item (P3 / cross-cutting) | Task |
|---|---|
| Columns `father_status`, `mother_status`, `parents_status`, nullable strings, null = not filled | 1 |
| Store/Update requests validate `in:` lists | 1 |
| `PlayerForm.vue` card «الوضعية العائلية» after Basic info, three selects with an empty option | 2 |
| `Players/Show.vue` FamilySection partial, nothing-filled state with an edit link (edit right respected) | 2 |
| Badge «يتيم» when either parent deceased | 2 (gender-agreeing «يتيمة» for girls) |
| Players-list filter: orphan of father / of mother / any / parents divorced or separated, remembered | 3 |
| Not added to prints | — (no change to PDFs or export) |
| i18n ar/fr/en, flat keys, `npm run i18n:check` | 2, 3, 4 |
| Help Center: player form article (ar + fr/en twins) | 5 (add-player, player-page, find-player tips) |
| Phone layout / new cards at 320 px | 2, 3 (grid-cols-1, FilterBar sheet count), 5 step 7 QA |
| Migrations desktop-safe | 1 (guarded, no data) |
| Feature tests first, full suite green | every task; 5 step 6 |
| Duplicate merge (existing feature) | 4 |
