# Player batch P1 — Photo document fix + editable academic year — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let the club record paper copies of the Photo document even when the player has a profile picture, and let a school year be renumbered when editing it.

**Architecture:** The Photo rule lives in `App\Services\Player\DocumentChecklist` in two forms that must agree: `evaluate()` (PHP, player page) and SQL twins (lists, counts, reports). The picture now settles the Photo **only when no record exists**; a record on top of it is read like any other document. The Vue card's button rules move to a small pure module so they can be unit-tested with `node --test`. The academic year request accepts `academic_year`, refusing a number the same player already uses.

**Tech Stack:** Laravel 13, PHPUnit 11 (`#[Test]` attributes, `RefreshDatabase`), Inertia + Vue 3 `<script setup>`, vue-i18n flat dotted keys in `resources/js/i18n/{ar,en,fr}.json`, JS unit tests via `node --test tests/js/*.mjs`.

**Spec:** `docs/superpowers/specs/2026-12-18-player-batch-dec-design.md` (section P1).

## Global Constraints

- Work on a branch `feat/player-batch-p1` in a git worktree (superpowers:using-git-worktrees); copy `vendor/` and `node_modules/` into it, no junctions; run `npm run build` once in a fresh worktree before PHP feature tests.
- Stage explicit files only (`git add <path>`); the main working tree holds unrelated untracked files.
- Never run two PHPUnit processes at once. Full suite: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`.
- i18n: add keys only (insert, never rename/remove); the three locales get the same keys; `npm run i18n:check` must pass.
- No CDN or remote resources.
- The picture rule must stay identical between `evaluate()` and every SQL twin; `DocumentChecklistTest` asserts agreement — keep it green.
- Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

---

### Task 1: Photo rule — a record on top of the profile picture is read like any other

**Files:**
- Modify: `app/Services/Player/DocumentChecklist.php` (evaluate() 161-201, missingRowsSql() 257-273, expiringSoonSql() 282-307, requiredTypeSql() 318-334, expiringTypeSql() 345-369)
- Test: `tests/Feature/DocumentChecklistTest.php`

**Interfaces:**
- Consumes: nothing new.
- Produces: unchanged public signatures. New behaviour of `DocumentChecklist::evaluate()` for `DocumentType::PHOTO`:
  - picture and **no record** → `received_scanned` (unchanged);
  - picture and a record → the record decides (`not_required`/`exempt`, `expired`, `incomplete`, `expires_soon`, `received_*`);
  - no picture → unchanged.

- [ ] **Step 1: Write the failing tests**

In `tests/Feature/DocumentChecklistTest.php`, give the `received()` helper an optional copies count. Replace the helper (lines 52-72) with:

```php
    private function received(Player $player, string $code, ?string $validUntil = null, int $files = 0, ?int $copies = null): PlayerDocument
    {
        $document = PlayerDocument::create([
            'player_id' => $player->id,
            'document_type_id' => $this->type($code)->id,
            'state' => PlayerDocument::RECEIVED,
            'received_at' => '2026-09-01',
            'valid_until' => $validUntil,
            'copies_received' => $copies,
        ]);

        for ($i = 1; $i <= $files; $i++) {
            $document->files()->create([
                'path' => "player-documents/{$player->id}/scan-{$i}.pdf",
                'original_name' => "scan-{$i}.pdf",
                'mime' => 'application/pdf',
                'size' => 2048,
            ]);
        }

        return $document;
    }
```

After the test `a_photo_handed_in_on_paper_counts_without_a_profile_picture` (ends line 194), add:

```php
    #[Test]
    public function paper_copies_recorded_on_top_of_the_profile_picture_count(): void
    {
        // Owner, 2026-12-18: old players have a picture, yet the paper copies
        // must still be recorded. Too few copies = still missing.
        $this->type('photo')->update(['copies' => 3]);
        $player = $this->player(['picture_url' => '/media/players/old.jpg']);
        $document = $this->received($player, 'photo', null, 0, 1);

        $item = $this->item($player, 'photo');
        $this->assertSame('incomplete', $item['state']);
        $this->assertTrue($item['counts_missing']);
        $this->assertSame(3, $this->missing($player));

        $document->update(['copies_received' => 3]);

        $this->assertSame('received_paper', $this->states($player)['photo']);
        $this->assertSame(2, $this->missing($player));
    }

    #[Test]
    public function an_exemption_beats_the_profile_picture(): void
    {
        $player = $this->player(['picture_url' => '/media/players/old.jpg']);
        $this->exempt($player, 'photo');

        $this->assertSame('not_required', $this->states($player)['photo']);
        $this->assertSame('exempt', $this->item($player, 'photo')['reason']);
    }

    #[Test]
    public function a_photo_record_on_top_of_the_picture_can_expire(): void
    {
        $player = $this->player(['picture_url' => '/media/players/old.jpg']);
        $this->received($player, 'photo', '2026-10-20');

        $this->assertSame('expires_soon', $this->states($player)['photo']);
        $this->assertSame(1, DocumentChecklist::for($player->fresh())['expiring_count']);
    }
```

In `fixtures()` (line 335), so the SQL twins are checked against the new rule, make the Photo ask for two copies and add three players. Replace the start of the method body up to and including the `$players = [ ... ];` array with:

```php
        // Two copies, so a record can be incomplete. A blank count stays complete.
        $this->type('photo')->update(['copies' => 2]);

        $players = [
            'adult, nothing' => $this->player(),
            'minor, nothing' => $this->player(['birthdate' => '2012-03-01']),
            'no birth date' => $this->player(['birthdate' => null]),
            '18 tomorrow' => $this->player(['birthdate' => '2008-10-06']),
            '18 today' => $this->player(['birthdate' => '2008-10-05']),
            'picture' => $this->player(['picture_url' => '/media/players/a.jpg']),
            'empty picture string' => $this->player(['picture_url' => '']),
            'scanned' => $this->player(),
            'expires soon' => $this->player(),
            'valid today' => $this->player(),
            'expired yesterday' => $this->player(),
            'expired optional' => $this->player(),
            'exempt' => $this->player(),
            'exempt photo' => $this->player(),
            'paper photo' => $this->player(),
            'paper photo and picture' => $this->player(['picture_url' => '/media/players/d.jpg']),
            'picture, one photo copy of two' => $this->player(['picture_url' => '/media/players/g.jpg']),
            'picture, exempt photo' => $this->player(['picture_url' => '/media/players/h.jpg']),
            'picture, photo expires soon' => $this->player(['picture_url' => '/media/players/i.jpg']),
            'complete adult' => $this->player(['picture_url' => '/media/players/b.jpg']),
            'complete minor' => $this->player(['birthdate' => '2013-05-05', 'picture_url' => '/media/players/c.jpg']),
            'minor, expired parental' => $this->player(['birthdate' => '2011-01-01']),
        ];
```

and after `$this->received($players['paper photo and picture'], 'photo');` add:

```php
        $this->received($players['picture, one photo copy of two'], 'photo', null, 0, 1);
        $this->exempt($players['picture, exempt photo'], 'photo');
        $this->received($players['picture, photo expires soon'], 'photo', '2026-10-20');
```

- [ ] **Step 2: Run the new tests to verify they fail**

Run: `php artisan test --filter="paper_copies_recorded_on_top_of_the_profile_picture_count|an_exemption_beats_the_profile_picture|a_photo_record_on_top_of_the_picture_can_expire"`
Expected: 3 FAIL — each gets `received_scanned` where `incomplete` / `not_required` / `expires_soon` is expected.

- [ ] **Step 3: Change `evaluate()`**

In `app/Services/Player/DocumentChecklist.php`, replace lines 167-176:

```php
        // Owner decision: the profile picture counts as the Photo, on every
        // registration, whatever its record says. Without a picture the Photo is
        // a document like any other, so a paper photo can be marked received by hand.
        if ($type->isPhoto()) {
            $picture = $player->getAttributes()['picture_url'] ?? null;

            if ($picture !== null && $picture !== '') {
                return self::result(self::RECEIVED_SCANNED);
            }
        }
```

with:

```php
        // Owner decisions: the profile picture counts as the Photo, on every
        // registration, while no record exists. A record on top of it (paper
        // copies, an exemption, an expiry) is read like any other (2026-12-18).
        if ($type->isPhoto() && $document === null) {
            $picture = $player->getAttributes()['picture_url'] ?? null;

            if ($picture !== null && $picture !== '') {
                return self::result(self::RECEIVED_SCANNED);
            }
        }
```

- [ ] **Step 4: Run the new tests and the agreement tests**

Run: `php artisan test --filter=DocumentChecklistTest`
Expected: the 3 new tests PASS; `the_sql_count_agrees_with_the_checklist_for_every_situation` and `the_per_type_required_and_expiring_sql_agree_with_the_checklist` FAIL (e.g. `missing count: picture, one photo copy of two`, `required photo: exempt photo and picture`, `expiring photo: expiring photo and picture`). This proves the fixtures reach the SQL twins.

- [ ] **Step 5: Change the SQL twins**

`missingRowsSql()` — replace lines 259-272:

```php
        $today = self::today($today);
        [$conditions, $bindings] = self::ageConditions($type, $today);

        if ($type->isPhoto()) {
            $conditions[] = "(players.picture_url IS NULL OR players.picture_url = '')";
        }

        $unsettled = 'NOT EXISTS (SELECT 1 FROM player_documents pd'
            .' WHERE {owner} AND pd.document_type_id = ?'
            ." AND (pd.state = 'exempt' OR (pd.state = 'received'"
            .' AND (pd.valid_until IS NULL OR pd.valid_until >= ?)'
            .' AND (pd.copies_received IS NULL OR pd.copies_received >= ?))))';

        return self::whenPlayer($conditions, $bindings, self::rowsSql($unsettled, [$type->id, $today->toDateString(), (int) $type->copies], $type->id, $branchId, $joinedRow));
```

with:

```php
        $today = self::today($today);
        [$conditions, $bindings] = self::ageConditions($type, $today);

        $unsettled = 'NOT EXISTS (SELECT 1 FROM player_documents pd'
            .' WHERE {owner} AND pd.document_type_id = ?'
            ." AND (pd.state = 'exempt' OR (pd.state = 'received'"
            .' AND (pd.valid_until IS NULL OR pd.valid_until >= ?)'
            .' AND (pd.copies_received IS NULL OR pd.copies_received >= ?))))';
        $unsettledBindings = [$type->id, $today->toDateString(), (int) $type->copies];

        if ($type->isPhoto()) {
            // A picture settles the Photo only where no record says otherwise.
            $unsettled = "({$unsettled} AND ((players.picture_url IS NULL OR players.picture_url = '')"
                .' OR EXISTS (SELECT 1 FROM player_documents pd WHERE {owner} AND pd.document_type_id = ?)))';
            $unsettledBindings[] = $type->id;
        }

        return self::whenPlayer($conditions, $bindings, self::rowsSql($unsettled, $unsettledBindings, $type->id, $branchId, $joinedRow));
```

`expiringSoonSql()` — delete the picture clause and its binding. Replace lines 286-306:

```php
        return [
            'EXISTS (SELECT 1 FROM player_documents pd'
                .' INNER JOIN document_types dt ON dt.id = pd.document_type_id'
                .' WHERE pd.player_id = players.id AND dt.is_active IS TRUE'
                // A profile picture settles the Photo, so its record cannot expire.
                ." AND (dt.code <> ? OR players.picture_url IS NULL OR players.picture_url = '')"
                ." AND pd.state = 'received' AND pd.valid_until >= ? AND pd.valid_until < ?"
```

(first 7 lines of the return) with:

```php
        return [
            'EXISTS (SELECT 1 FROM player_documents pd'
                .' INNER JOIN document_types dt ON dt.id = pd.document_type_id'
                .' WHERE pd.player_id = players.id AND dt.is_active IS TRUE'
                // A Photo record expires like any other, picture or not (2026-12-18).
                ." AND pd.state = 'received' AND pd.valid_until >= ? AND pd.valid_until < ?"
```

and in its bindings array remove the line `DocumentType::PHOTO,` so it starts with `$today->toDateString(),`.

`requiredTypeSql()` — replace the docblock sentence and test. Change lines 312-313 of the docblock from

```php
     * evaluate(): active, required, applies to the player's age, and not exempted.
     * A profile picture settles the Photo whatever its record says, so a picture
     * beats an exempt record (the age limit still applies). Inactive and optional
     * types are never required.
```

to

```php
     * evaluate(): active, required, applies to the player's age, and not exempted.
     * An exempt Photo record beats a profile picture (2026-12-18). Inactive and
     * optional types are never required.
```

and replace lines 329-331:

```php
        $test = $type->isPhoto()
            ? "((players.picture_url IS NOT NULL AND players.picture_url <> '') OR {$notExempt})"
            : $notExempt;

        return self::whenPlayer($conditions, $bindings, self::rowsSql($test, [$type->id], $type->id, $branchId, $joinedRow));
```

with:

```php
        return self::whenPlayer($conditions, $bindings, self::rowsSql($notExempt, [$type->id], $type->id, $branchId, $joinedRow));
```

`expiringTypeSql()` — in the docblock change `registration and type means it is not exempt either. A Photo settled by a\n     * picture never expires.` to `registration and type means it is not exempt either.`, and delete lines 354-356:

```php
        if ($type->isPhoto()) {
            $conditions[] = "(players.picture_url IS NULL OR players.picture_url = '')";
        }
```

After these edits, `DocumentType` is still used in the file (`DocumentType $type` parameters, `DocumentType::query()`), so keep the import.

- [ ] **Step 6: Run the document test files**

Run: `php artisan test --filter="DocumentChecklistTest|DocumentChecklistRegistrationTest|MissingDocumentsPrintTest|DocumentStats|PlayerDocument"`
Expected: all PASS. `one_picture_settles_photo_on_every_registration` still passes (picture, no record).

- [ ] **Step 7: Commit**

```bash
git add app/Services/Player/DocumentChecklist.php tests/Feature/DocumentChecklistTest.php
git commit -m "fix(documents): a Photo record on top of the profile picture counts

The picture settled the Photo whatever its record said, so old players with a
picture could never get their paper copies recorded. The picture now settles
it only while no record exists; a record is read like any other (copies,
exemption, expiry). SQL twins follow.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Photo row always shows its buttons

**Files:**
- Create: `resources/js/lib/documentActions.js`
- Create: `tests/js/documentActions.test.mjs`
- Modify: `resources/js/Components/PlayerDocumentsCard.vue:87-98`
- Modify: `resources/js/i18n/ar.json:2192`, `resources/js/i18n/en.json:2192`, `resources/js/i18n/fr.json:2192` (`doc_photo_hint`)
- Modify: `resources/help/ar/players/documents.md:48`, `resources/help/en/players/documents.md:48`, `resources/help/fr/players/documents.md:48`

**Interfaces:**
- Consumes: Task 1 (a Photo record on top of a picture is now meaningful).
- Produces: `documentActions(item, can)` → `{ receive, renew, upload, unreceive, exempt, unexempt }` (booleans). `item` is one checklist item from `DocumentChecklist::item()` (`item.type.is_active`, `item.document?.state`); `can(module, action)` is `useCan().can`.

- [ ] **Step 1: Write the failing JS test**

Create `tests/js/documentActions.test.mjs`:

```js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { documentActions } from '../../resources/js/lib/documentActions.js';

const all = () => true;
const none = () => false;
const photo = (extra = {}) => ({ type: { is_active: true, is_photo: true }, document: null, state: 'received_scanned', ...extra });

test('a Photo settled by the profile picture can still be received or exempted', () => {
    const actions = documentActions(photo(), all);
    assert.equal(actions.receive, true);
    assert.equal(actions.exempt, true);
    assert.equal(actions.renew, false);
    assert.equal(actions.unreceive, false);
});

test('a received record offers renew, upload, unreceive and exempt', () => {
    const actions = documentActions(photo({ document: { state: 'received' } }), all);
    assert.deepEqual(actions, { receive: false, renew: true, upload: true, unreceive: true, exempt: true, unexempt: false });
});

test('an exempt record only offers to undo the exemption', () => {
    const actions = documentActions(photo({ document: { state: 'exempt' } }), all);
    assert.deepEqual(actions, { receive: false, renew: false, upload: false, unreceive: false, exempt: false, unexempt: true });
});

test('an inactive type cannot be received nor exempted', () => {
    const actions = documentActions({ type: { is_active: false }, document: null }, all);
    assert.equal(actions.receive, false);
    assert.equal(actions.exempt, false);
});

test('each button follows its right', () => {
    const only = (wanted) => (module, action) => module === 'documents' && action === wanted;
    assert.equal(documentActions(photo(), only('add')).receive, true);
    assert.equal(documentActions(photo(), only('add')).exempt, false);
    assert.equal(documentActions(photo({ document: { state: 'received' } }), only('delete')).unreceive, true);
    assert.deepEqual(Object.values(documentActions(photo({ document: { state: 'received' } }), none)), [false, false, false, false, false, false]);
});
```

- [ ] **Step 2: Run it to verify it fails**

Run: `node --test tests/js/documentActions.test.mjs`
Expected: FAIL with `Cannot find module` for `resources/js/lib/documentActions.js`.

- [ ] **Step 3: Create the module**

Create `resources/js/lib/documentActions.js`:

```js
// Which buttons one checklist item offers. `can(module, action)` is useCan().can.
// A profile picture settles the Photo, but its paper copies can still be
// recorded, so the Photo gets the same buttons as any document (owner, 2026-12-18).
export function documentActions(item, can) {
    const state = item.document?.state ?? null;
    const active = Boolean(item.type?.is_active);

    return {
        receive: !item.document && active && can('documents', 'add'),
        renew: state === 'received' && can('documents', 'edit'),
        upload: state === 'received' && can('documents', 'add'),
        // Recorded by mistake: back to missing. Gated as delete, since its files go too.
        unreceive: state === 'received' && can('documents', 'delete'),
        exempt: active && state !== 'exempt' && can('documents', 'edit'),
        unexempt: state === 'exempt' && can('documents', 'edit'),
    };
}
```

- [ ] **Step 4: Run the JS test to verify it passes**

Run: `node --test tests/js/documentActions.test.mjs`
Expected: 5 tests PASS.

- [ ] **Step 5: Use it in the card**

In `resources/js/Components/PlayerDocumentsCard.vue`, add after line 16 (`import { ageRangeLabel } from '@/lib/documentAge';`):

```js
import { documentActions } from '@/lib/documentActions';
```

Replace lines 87-98 (from `// The profile picture already settles the Photo: nothing left to receive or exempt.` through the `canUnexempt` line) with:

```js
const canReceive = (item) => documentActions(item, can).receive;
const canRenew = (item) => documentActions(item, can).renew;
const canUpload = (item) => documentActions(item, can).upload;
const canUnreceive = (item) => documentActions(item, can).unreceive;
const canExempt = (item) => documentActions(item, can).exempt;
const canUnexempt = (item) => documentActions(item, can).unexempt;
```

The template (lines 262-269) keeps using `canReceive(item)` etc. unchanged.

- [ ] **Step 6: Reword the hint (insert-only: same key, new text)**

`resources/js/i18n/ar.json` line 2192:
```json
    "doc_photo_hint": "صورة الملف الشخصي تُحتسب كوثيقة مستلمة. سجّل هنا النسخ الورقية عند استلامها.",
```
`resources/js/i18n/en.json` line 2192:
```json
    "doc_photo_hint": "The profile picture counts as received. Record the paper copies here when they come in.",
```
`resources/js/i18n/fr.json` line 2192:
```json
    "doc_photo_hint": "La photo de profil vaut réception. Enregistrez ici les copies papier à leur arrivée.",
```

- [ ] **Step 7: Update the Help Center line (ar + fr/en twins)**

Line 48 of each `resources/help/*/players/documents.md`:

ar:
```
إن وضعت صورة اللاعب في ملفه، تُحسب «صورة شمسية» مستلمة وحدها. ويبقى زر الاستلام ظاهراً لتسجيل النسخ الورقية: إن سجّلتها، يُحسب عددها كأي وثيقة أخرى.
```
en:
```
If you put the player's picture in their file, “Photo” counts as received on its own. The receive button stays, so you can still record the paper copies: once recorded, their count matters like any other document.
```
fr:
```
Si vous mettez la photo du joueur dans sa fiche, « Photo » compte tout seul comme reçu. Le bouton de réception reste là pour enregistrer les copies papier : une fois enregistrées, leur nombre compte comme pour tout autre document.
```

- [ ] **Step 8: Verify JS, i18n and build**

Run: `npm run test:js && npm run i18n:check && npm run build`
Expected: all JS tests PASS, i18n check prints no missing/extra keys, Vite build succeeds.

- [ ] **Step 9: Commit**

```bash
git add resources/js/lib/documentActions.js tests/js/documentActions.test.mjs resources/js/Components/PlayerDocumentsCard.vue resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json resources/help/ar/players/documents.md resources/help/en/players/documents.md resources/help/fr/players/documents.md
git commit -m "fix(documents): the Photo row keeps its buttons when a picture exists

Old players with a profile picture had no button at all on the Photo row, so
their paper copies could not be recorded. Button rules move to
lib/documentActions.js (unit-tested); hint and help reworded.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: The school year itself can be changed when editing a year

**Files:**
- Modify: `app/Http/Requests/Player/UpdateAcademicYearRequest.php`
- Modify: `tests/Feature/PlayerAcademicYearTest.php`
- Modify: `resources/js/lib/academic.js` (add `academicYearOptions`)
- Create: `tests/js/academicYearOptions.test.mjs`
- Modify: `resources/js/Pages/Players/Partials/AcademicGradeModal.vue:56-62`
- Modify: `resources/js/Pages/Players/Partials/AcademicYearModal.vue`
- Modify: `resources/js/Pages/Players/Partials/AcademicSection.vue:310`
- Modify: `resources/js/i18n/{ar,en,fr}.json` (new key `academic_year_taken`)

**Interfaces:**
- Consumes: nothing from earlier tasks.
- Produces:
  - `PUT players/{player}/academic-years/{academicYear}` accepts optional `academic_year` (integer 1990-2100). Omitted = unchanged. A number another year of the same player uses → validation error on `academic_year` with `UiLang::get('academic_year_taken')`.
  - `academicYearOptions(playerYears, picked = null, top = new Date().getFullYear())` → `number[]`, newest first: the 12 years `top … top-11`, every `playerYears[i].academic_year`, and `picked`.

- [ ] **Step 1: Write the failing PHP tests**

In `tests/Feature/PlayerAcademicYearTest.php`, in `school_info_of_a_year_is_updated` replace the line

```php
                'academic_year' => 1999, // the year itself cannot be changed
```

with

```php
                'academic_year' => 2025, // its own number: no clash with itself
```

Then add these tests after it:

```php
    #[Test]
    public function the_year_itself_can_be_changed_and_its_trimesters_follow(): void
    {
        $player = $this->makePlayer();
        $year = $this->year($player, 2025);
        $year->records()->create(['period' => 'T1', 'gpa' => 12]);

        $this->actingAs($this->admin())
            ->put(route('players.academic-years.update', [$player, $year]), [
                'education_level' => 'secondary',
                'academic_year' => 2023,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'flash.academic_year_updated');

        $year->refresh();
        $this->assertSame(2023, $year->academic_year);
        $this->assertSame(1, $year->records()->count());
    }

    #[Test]
    public function a_year_cannot_take_the_number_of_another_year_of_the_player(): void
    {
        $player = $this->makePlayer();
        $year = $this->year($player, 2025);
        $this->year($player, 2024);

        $this->actingAs($this->admin())
            ->put(route('players.academic-years.update', [$player, $year]), [
                'education_level' => 'secondary',
                'academic_year' => 2024,
            ])
            ->assertSessionHasErrors('academic_year');

        $this->assertSame(2025, $year->fresh()->academic_year);
    }

    #[Test]
    public function another_players_year_does_not_block_the_change(): void
    {
        $player = $this->makePlayer();
        $year = $this->year($player, 2025);
        $this->year($this->makePlayer(), 2023);

        $this->actingAs($this->admin())
            ->put(route('players.academic-years.update', [$player, $year]), [
                'education_level' => 'secondary',
                'academic_year' => 2023,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(2023, $year->fresh()->academic_year);
    }

    #[Test]
    public function the_year_stays_within_range(): void
    {
        $player = $this->makePlayer();
        $year = $this->year($player, 2025);
        $admin = $this->admin();

        foreach ([1989, 2101, 'abc'] as $bad) {
            $this->actingAs($admin)
                ->put(route('players.academic-years.update', [$player, $year]), [
                    'education_level' => 'secondary',
                    'academic_year' => $bad,
                ])
                ->assertSessionHasErrors('academic_year');
        }

        $this->assertSame(2025, $year->fresh()->academic_year);
    }
```

- [ ] **Step 2: Run them to verify they fail**

Run: `php artisan test --filter=PlayerAcademicYearTest`
Expected: `the_year_itself_can_be_changed_and_its_trimesters_follow` and `another_players_year_does_not_block_the_change` FAIL (year stays 2025), `a_year_cannot_take_the_number_of_another_year_of_the_player` and `the_year_stays_within_range` FAIL (no `academic_year` error). The other tests PASS.

- [ ] **Step 3: Add the message key (all three locales, after `"academic_year_complete"`)**

`resources/js/i18n/ar.json`:
```json
    "academic_year_taken": "لهذا اللاعب سنة دراسية بهذا الرقم من قبل.",
```
`resources/js/i18n/en.json`:
```json
    "academic_year_taken": "This player already has this school year.",
```
`resources/js/i18n/fr.json`:
```json
    "academic_year_taken": "Ce joueur a déjà cette année scolaire.",
```

- [ ] **Step 4: Accept the year in the request**

Replace the whole of `app/Http/Requests/Player/UpdateAcademicYearRequest.php` with:

```php
<?php

namespace App\Http\Requests\Player;

use App\Enums\EducationLevel;
use App\Models\PlayerAcademicYear;
use App\Support\UiLang;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * School info of one year, and the year itself (owner, 2026-12-18). Its
 * trimesters hang off the row, so they follow a new number. Omitted = kept.
 */
class UpdateAcademicYearRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // gated by the route-name `permission` middleware
    }

    public function rules(): array
    {
        return [
            'academic_year' => ['sometimes', 'required', 'integer', 'min:1990', 'max:2100'],
            'education_level' => ['required', Rule::in(EducationLevel::values())],
            'institution' => ['nullable', 'string', 'max:255'],
            'field_of_study' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $player = $this->route('player');
            /** @var PlayerAcademicYear $year */
            $year = $this->route('academicYear');

            if (! $player->is_student) {
                $validator->errors()->add('student', UiLang::get('academic_not_student'));
            }

            // A new level may shrink the scale (/20 → /10 for primary): refuse
            // it while a grade of the year would no longer fit.
            $level = EducationLevel::tryFrom((string) $this->input('education_level'));

            if ($level && $year->records()->where('gpa', '>', $level->scale())->exists()) {
                $validator->errors()->add('education_level', UiLang::get('academic_level_scale_conflict'));
            }

            // One row per player and year (unique key): say so instead of failing.
            if ($this->has('academic_year') && ! $validator->errors()->has('academic_year')
                && $player->academicYears()
                    ->where('academic_year', (int) $this->input('academic_year'))
                    ->whereKeyNot($year->id)
                    ->exists()) {
                $validator->errors()->add('academic_year', UiLang::get('academic_year_taken'));
            }
        });
    }
}
```

`PlayerAcademicYearController::update` already does `$academicYear->update($request->validated())`, and `academic_year` is fillable and cast to integer: no controller change. Update its class docblock (line 10 of `app/Http/Controllers/PlayerAcademicYearController.php`) from `/** School years are created by their first grade; here they are corrected or removed. */` to `/** School years are created by their first grade; here they are corrected (number included) or removed. */`.

- [ ] **Step 5: Run the PHP tests to verify they pass**

Run: `php artisan test --filter="PlayerAcademicYearTest|PlayerAcademicRecord|AcademicResults|AcademicReport"`
Expected: all PASS.

- [ ] **Step 6: Write the failing JS test for the year options**

Create `tests/js/academicYearOptions.test.mjs`:

```js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { academicYearOptions } from '../../resources/js/lib/academic.js';

test('the last twelve years, newest first', () => {
    const years = academicYearOptions([], null, 2026);
    assert.equal(years.length, 12);
    assert.equal(years[0], 2026);
    assert.equal(years.at(-1), 2015);
});

test("the player's older years and the picked one are added once", () => {
    const years = academicYearOptions([{ academic_year: 2010 }, { academic_year: 2025 }], '2008', 2026);
    assert.deepEqual(years.slice(-2), [2010, 2008]);
    assert.equal(years.filter((y) => y === 2025).length, 1);
});
```

Run: `node --test tests/js/academicYearOptions.test.mjs`
Expected: FAIL — `academicYearOptions` is not exported.

- [ ] **Step 7: Add the helper and use it in the grade modal**

In `resources/js/lib/academic.js`, after the `yearLabel` export (line 13), add:

```js
// Years a school-year select offers: the last 12, the player's own, and the picked one.
export function academicYearOptions(playerYears, picked = null, top = new Date().getFullYear()) {
    const years = new Set(Array.from({ length: 12 }, (_, i) => top - i));
    playerYears.forEach((y) => years.add(Number(y.academic_year)));
    if (picked) years.add(Number(picked));
    return [...years].sort((a, b) => b - a);
}
```

In `resources/js/Pages/Players/Partials/AcademicGradeModal.vue`, add `academicYearOptions` to the existing import from `@/lib/academic`, and replace lines 56-62:

```js
const yearOptions = computed(() => {
    const top = new Date().getFullYear();
    const years = new Set(Array.from({ length: 12 }, (_, i) => top - i));
    props.years.forEach((y) => years.add(Number(y.academic_year)));
    if (form.academic_year) years.add(Number(form.academic_year));
    return [...years].sort((a, b) => b - a);
});
```

with:

```js
const yearOptions = computed(() => academicYearOptions(props.years, form.academic_year));
```

Run: `node --test tests/js/academicYearOptions.test.mjs`
Expected: 2 tests PASS.

- [ ] **Step 8: Year select in the edit-year modal**

Replace the whole of `resources/js/Pages/Players/Partials/AcademicYearModal.vue` with:

```vue
<script setup>
import { computed, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { EDUCATION_LEVELS, academicYearOptions, yearLabel } from '@/lib/academic';

// One school year: its number, level, institution, class. Its trimesters follow a new number.
const props = defineProps({
    show: { type: Boolean, default: false },
    player: { type: Object, required: true },
    year: { type: Object, default: null },
    years: { type: Array, default: () => [] },
});

const emit = defineEmits(['close']);
const { t } = useI18n();

const form = useForm({ academic_year: '', education_level: '', institution: '', field_of_study: '' });

// The player's other years are taken: shown, but not pickable.
const taken = computed(() => new Set(props.years
    .filter((y) => y.id !== props.year?.id)
    .map((y) => Number(y.academic_year))));
const yearOptions = computed(() => academicYearOptions(props.years, form.academic_year));

watch(() => props.show, (open) => {
    if (!open || !props.year) return;
    form.clearErrors();
    form.academic_year = Number(props.year.academic_year);
    form.education_level = props.year.education_level ?? '';
    form.institution = props.year.institution ?? '';
    form.field_of_study = props.year.field_of_study ?? '';
});

function submit() {
    // Always send all four: an omitted field is kept as-is server-side.
    form.transform((data) => ({
        academic_year: Number(data.academic_year),
        education_level: data.education_level,
        institution: data.institution || null,
        field_of_study: data.field_of_study || null,
    })).put(route('players.academic-years.update', [props.player.id, props.year.id]), {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}
</script>

<template>
    <Modal :show="show" @close="emit('close')" max-width="md">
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
                    <TextInput v-model="form.institution" type="text" maxlength="255" class="mt-1 w-full" />
                    <InputError :message="form.errors.institution" class="mt-1" />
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
</template>
```

In `resources/js/Pages/Players/Partials/AcademicSection.vue` line 310, pass the years:

```vue
        <AcademicYearModal :show="yearOpen" :player="player" :year="editingYear" :years="years" @close="yearOpen = false" />
```

- [ ] **Step 9: Verify JS, i18n and build**

Run: `npm run test:js && npm run i18n:check && npm run build`
Expected: all PASS, build succeeds.

- [ ] **Step 10: Commit**

```bash
git add app/Http/Requests/Player/UpdateAcademicYearRequest.php app/Http/Controllers/PlayerAcademicYearController.php tests/Feature/PlayerAcademicYearTest.php resources/js/lib/academic.js tests/js/academicYearOptions.test.mjs resources/js/Pages/Players/Partials/AcademicGradeModal.vue resources/js/Pages/Players/Partials/AcademicYearModal.vue resources/js/Pages/Players/Partials/AcademicSection.vue resources/js/i18n/ar.json resources/js/i18n/en.json resources/js/i18n/fr.json
git commit -m "feat(academic): the school year itself can be changed when editing a year

Year select in the edit-year modal; the player's other years are shown but
disabled. The request refuses a number the player already uses with a clear
message. Trimesters follow the row.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Full verification and browser check

**Files:** none changed unless a check fails.

- [ ] **Step 1: Full PHP suite**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`
Expected: all green (no failures, no errors).

- [ ] **Step 2: Lint**

Run: `vendor/bin/pint --test app/Services/Player/DocumentChecklist.php app/Http/Requests/Player/UpdateAcademicYearRequest.php app/Http/Controllers/PlayerAcademicYearController.php tests/Feature/DocumentChecklistTest.php tests/Feature/PlayerAcademicYearTest.php`
Expected: no style issues (if any, run without `--test`, re-run tests, commit as `style: pint`).

- [ ] **Step 3: Browser check (worktree server, media copied per worktree-test-server-media)**

Start the worktree app and open a player that has a profile picture and no Photo record:
- the Photo row shows **Mark received** and **Exempt**; mark it received with 1 copy of 3 → badge *incomplete* "1/3"; **Renew** to 3 → received.
- Academic section → edit a year → pick another year → saved, trimesters still under it; pick a year the player already has → option is disabled; check RTL (ar) and phone width (≤ 400 px).

- [ ] **Step 4: Report**

Tell the owner P1 is ready for merge, with what was checked. Merge, push and desktop build happen only on the owner's go.
