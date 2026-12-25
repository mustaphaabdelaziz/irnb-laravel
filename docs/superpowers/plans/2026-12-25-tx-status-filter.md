# Transactions Payment-Status Filter Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give the Transactions list a Payment status menu (Paid / Partial / Unpaid / Exempt, multi-select) in place of the hidden status chip.

**Architecture:** The server already filters by `status` (`TransactionController::LIST_FILTER_COLUMNS` / `LIST_FILTER_SPECS`). The list, the stat strip, the category and caisse stats, and the export all go through `applyFilters()`, so the server code does not change. Task 1 locks that behaviour in with tests. Task 2 swaps the chip for a `MultiSelectFilter`, the component the type, category and caisse filters already use. Task 3 updates the Help Center article and its screenshot in three languages.

**Tech Stack:** Laravel 13, PHPUnit (`#[Test]` attributes), Inertia + Vue 3 `<script setup>`, vue-i18n flat dotted keys (`resources/js/i18n/{ar,fr,en}.json`), Help Center markdown (`resources/help/{ar,fr,en}/…`), Playwright help shots (`npm run help:shots`).

Spec: `docs/superpowers/specs/2026-12-25-recurring-services-design.md`, package P0 (decision D1).

## Global Constraints

- Statuses offered, in this order: `Paid`, `Partial`, `Unpaid`, `Exempt`. These are the stored values, already accepted by `LIST_FILTER_SPECS['status']`.
- Labels come from `statusLabel('payment', value)` (`resources/js/Composables/useStatusLabel.js`). Don't make new status labels.
- The Active / Cancelled select (`stateFilter`, `data-help="tx-filter-state"`) stays as it is and is a different control.
- vue-i18n keys are flat dotted keys. Use `t()` directly, never `te()`. A key segment that comes after a message must not be a String method name (for example `link` or `search`). Run `npm run i18n:check`.
- Arabic is the main language. Every ar help change needs its fr and en twins.
- Stage files explicitly (`git add <path>`). Never `git add -A` or `.`, because the main folder holds untracked owner files.
- Work on branch `feat/tx-status-filter` in a worktree `D:\irnb-tx-status`, created with superpowers:using-git-worktrees. Copy `vendor` and `node_modules` in; don't use junctions. Run `npm run build` once before the PHP tests, because Inertia page tests need the manifest.
- PHP test command: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit <path>`. Never run two test runs in parallel.

## File map

| File | Change |
|------|--------|
| `tests/Feature/TransactionsIndexTest.php` | Add 2 tests: several statuses at once, and stats + export follow the status filter. |
| `app/Http/Controllers/TransactionController.php` | Comment only: status now has a menu, not a chip. |
| `resources/js/Pages/Transactions/Index.vue` | Add the status `MultiSelectFilter` and `statusOptions`; remove the chip block and the `useStatusLabel` comment above `statusFilter`. |
| `resources/js/i18n/{ar,fr,en}.json` | Add `tx.payment_status`; remove the now-unused `tx.status_chip` and `tx.remove_filter`. |
| `resources/help/{ar,fr,en}/finance/find-export-import.md` | Step "narrow the list": mention the status menu and ring it. |
| `resources/help/shots.js` | Add `tx-filter-status` to the `fin-tx-list` targets. |
| `public/help-shots/{ar,fr,en}/fin-tx-list*.png` (whatever the script writes) | Retaken. |

---

### Task 1: Lock in server behaviour for the status filter

**Files:**
- Modify: `tests/Feature/TransactionsIndexTest.php` (add 2 tests after `a_payment_status_from_a_link_filters_and_shows_and_the_old_slug_filter_is_gone`, around line 159)
- Modify: `app/Http/Controllers/TransactionController.php:57-61` (comment only)

**Interfaces:**
- Consumes: the existing helpers in `TransactionsIndexTest`: `props(array $query)`, `tx(string $description, string $date, array $extra)`, `listed(array $query)` and `tile(array $props, string $key)` (strip keys `tx_income`, `tx_expense`, `tx_net`). Also the route `transactions.export`.
- Produces: no new code. This guards the query parameter `status[]=…` that Task 2 sends.

- [ ] **Step 1: Write the tests**

Add these tests to `tests/Feature/TransactionsIndexTest.php` just after the existing status test:

```php
    #[Test]
    public function several_payment_statuses_filter_together(): void
    {
        $this->tx('paid', '2026-10-01');
        $this->tx('partial', '2026-10-02', ['status' => 'Partial']);
        $this->tx('unpaid', '2026-10-03', ['status' => 'Unpaid']);
        $this->tx('exempt', '2026-10-04', ['status' => 'Exempt']);

        $this->assertSame(['partial', 'unpaid'], $this->listed(['status' => ['Partial', 'Unpaid']]));
        $this->assertSame(['Partial', 'Unpaid'], $this->props(['status' => ['Partial', 'Unpaid']])['filters']['status']);
        // A value outside the four is ignored, never an error.
        $this->assertSame(['exempt', 'paid', 'partial', 'unpaid'], $this->listed(['status' => ['Bogus']]));
    }

    #[Test]
    public function the_totals_and_the_export_follow_the_payment_status(): void
    {
        $this->tx('paid', '2026-10-01', ['amount' => 300]);
        $this->tx('partial', '2026-10-02', ['status' => 'Partial', 'amount' => 120]);

        $props = $this->props(['status' => ['Partial']]);
        $this->assertSame(120.0, $this->tile($props, 'tx_income'));

        $response = $this->actingAs($this->admin)
            ->get(route('transactions.export', ['status' => ['Partial'], 'format' => 'csv']))
            ->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('120', $csv);
        $this->assertStringNotContainsString('300', $csv);
    }
```

- [ ] **Step 2: Run the tests**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/TransactionsIndexTest.php`
Expected: all PASS. The server already supports this, so these are guard tests, not red-first tests.

Why they pass:
- `ListFilter::get` drops values outside the spec list, so `Bogus` applies no filter.
- `Export::format()` reads `?format=csv` and streams through `response()->streamDownload`, so `streamedContent()` returns the CSV text. `AttendanceAlertsPageTest` does the same.

If a test fails, the filter is broken: debug it (superpowers:systematic-debugging), don't loosen the test.

- [ ] **Step 3: Update the controller comment**

In `app/Http/Controllers/TransactionController.php`, replace:

```php
    /**
     * Select filters (query parameter => column); each takes several values.
     * Every one has a control on the page (status: a removable chip). The old
     * `category` slug filter is gone — it had no control and no caller.
     */
```

with:

```php
    /**
     * Select filters (query parameter => column); each takes several values.
     * Every one has a menu on the page. The old `category` slug filter is
     * gone — it had no control and no caller.
     */
```

- [ ] **Step 4: Run the tests again**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/TransactionsIndexTest.php tests/Feature/Finance/TransactionStateFilterTest.php`
Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/TransactionsIndexTest.php app/Http/Controllers/TransactionController.php
git commit -m "test(transactions): several payment statuses, totals and export follow the status filter

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Payment status menu on the Transactions page

**Files:**
- Modify: `resources/js/Pages/Transactions/Index.vue` (script ~lines 47, 55-57, 128-135; template ~lines 292-294 and 321-331)
- Modify: `resources/js/i18n/ar.json`, `resources/js/i18n/fr.json`, `resources/js/i18n/en.json`

**Interfaces:**
- Consumes: `MultiSelectFilter` (props `v-model`, `options: {value,label}[]`, `label`, `placeholder`; `collapse-all` as on the type filter), `statusLabel('payment', value)`, and the existing `statusFilter` ref, which is already sent as `status` by `useListFilters`, counted in `activeFilterCount` and cleared in `clearFilters()`.
- Produces: the DOM hook `data-help="tx-filter-status"`, used by Task 3, and the i18n key `tx.payment_status`.

- [ ] **Step 1: Add the i18n key and remove the chip keys**

In each language file, next to the other `tx.*` keys (keep them in alphabetical order with the neighbours, around line 3920), add:
- `ar.json`: `"tx.payment_status": "حالة الدفع",`
- `fr.json`: `"tx.payment_status": "Statut du paiement",`
- `en.json`: `"tx.payment_status": "Payment status",`

Then check that nothing else uses the chip keys:

Run: `grep -rn "tx.status_chip\|tx.remove_filter" resources/js --include=*.vue --include=*.js`
Expected: only matches in `resources/js/Pages/Transactions/Index.vue`.

If that's true, delete the `"tx.remove_filter": …` and `"tx.status_chip": …` lines from all three JSON files. If anything else uses them, keep them.

- [ ] **Step 2: Add the options and fix the comment in the script**

In `resources/js/Pages/Transactions/Index.vue`, replace:

```js
// Payment status has no menu — nearly every entry is Paid — but a link may
// carry it; it then shows as a removable chip below the filters.
const statusFilter = ref(asList(props.filters?.status));
```

with:

```js
// Payment status: Partial = income from a partly paid subscription.
const statusFilter = ref(asList(props.filters?.status));
```

Then, just after `typeOptions` (around line 131), add:

```js
// The stored values, in the order the menu lists them.
const STATUSES = ['Paid', 'Partial', 'Unpaid', 'Exempt'];
const statusOptions = computed(() => STATUSES.map((value) => ({ value, label: statusLabel('payment', value) })));
```

- [ ] **Step 3: Add the menu to the filter bar**

In the template, right after the caisse filter line:

```html
                <MultiSelectFilter v-model="accountFilter" data-help="tx-filter-caisse" :options="accountOptions" :label="t('cash_register')" :placeholder="t('all_cash_registers')" class="min-w-0 flex-1 sm:w-52 sm:flex-none" />
```

add:

```html
                <MultiSelectFilter v-model="statusFilter" data-help="tx-filter-status" collapse-all :options="statusOptions" :label="t('tx.payment_status')" :placeholder="`${t('tx.payment_status')}: ${t('all')}`" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
```

`FilterBar` moves its slot contents into the phone sheet on its own, so no separate phone change is needed. Check it in Step 6.

- [ ] **Step 4: Remove the chip block**

Delete the whole block, from the comment through the closing `</div>`:

```html
            <!-- A filter with no menu here (payment status, from a link) shows as a chip: nothing filters out of sight. -->
            <div v-if="statusFilter.length" class="flex flex-wrap items-center gap-2">
                <button v-for="s in statusFilter" :key="s" type="button"
                    :aria-label="`${t('tx.remove_filter')}: ${t('tx.status_chip', { status: statusLabel('payment', s) })}`"
                    class="inline-flex items-center gap-1.5 rounded-full bg-primary-50 px-3 py-1 text-xs font-semibold text-primary-700 ring-1 ring-primary-200 transition-colors hover:bg-primary-100 dark:bg-primary-500/10 dark:text-primary-300 dark:ring-primary-500/30 dark:hover:bg-primary-500/20"
                    @click="statusFilter = statusFilter.filter((v) => v !== s)">
                    {{ t('tx.status_chip', { status: statusLabel('payment', s) }) }}
                    <Icon name="close" class="text-sm" />
                </button>
            </div>
```

Keep the `Icon` import, because other places in the file use `Icon`. Check with `grep -n "<Icon" resources/js/Pages/Transactions/Index.vue`. Keep `useStatusLabel`, which `statusOptions` now uses, and check whether the row badges use it too.

- [ ] **Step 5: Run the checks and the build**

Run: `npm run i18n:check`
Expected: no missing or extra keys, exit 0.

Run: `npm run test:js`
Expected: all pass.

Run: `npm run build`
Expected: build succeeds, with no Vue compile warnings about `statusOptions` or `tx.status_chip`.

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit tests/Feature/TransactionsIndexTest.php`
Expected: all PASS.

- [ ] **Step 6: Check it in the browser**

Serve the worktree on a free port (check first that nobody already listens on it) against a migrated copy of the dev DB, with `php artisan serve --port=2031 --no-reload` and `DB_DATABASE` pointing at the copy. Then open `/transactions` and check each of these:
1. Desktop width: the "حالة الدفع: الكل" menu sits after the caisse filter. Ticking «جزئي» leaves only the Partial rows, the stat strip changes with them, and the URL carries `status[]=Partial`.
2. Opening `/transactions?status=Partial` (an old single-value link) shows the menu with «جزئي» ticked. No chip appears anywhere.
3. The red "clear filters" button clears the status as well.
4. Phone width (390 px, then 320 px): the menu sits in the filter sheet, the filter count goes up by one with a status ticked, and nothing overflows sideways.
5. Dark mode: the menu is readable.
6. Export → Excel with Partial ticked: the file holds only the Partial rows.
7. Switch the app to French and to English: the label reads "Statut du paiement" / "Payment status" and the options are translated.

- [ ] **Step 7: Commit**

```bash
git add resources/js/Pages/Transactions/Index.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json
git commit -m "feat(transactions): payment status filter menu replaces the hidden chip

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: Help Center: the status menu in ar, fr and en

**Files:**
- Modify: `resources/help/ar/finance/find-export-import.md` (step «ضيّق القائمة بالنوع والصندوق والموسم», lines 24-27)
- Modify: `resources/help/fr/finance/find-export-import.md` (the twin step)
- Modify: `resources/help/en/finance/find-export-import.md` (step "Narrow the list by type, caisse and season", lines 25-27)
- Modify: `resources/help/shots.js:906` (`fin-tx-list` targets)
- Retake: the `fin-tx-list` shot in ar, fr and en

**Interfaces:**
- Consumes: `data-help="tx-filter-status"` (Task 2).
- Produces: nothing for later tasks.

- [ ] **Step 1: Add the shot target**

In `resources/help/shots.js`, replace:

```js
    { name: 'fin-tx-list', url: '/transactions', targets: ['nav-transactions', 'tx-add', 'tx-search', 'tx-filter-type', 'tx-filter-caisse', 'tx-filter-season', 'tx-more'] },
```

with:

```js
    { name: 'fin-tx-list', url: '/transactions', targets: ['nav-transactions', 'tx-add', 'tx-search', 'tx-filter-type', 'tx-filter-caisse', 'tx-filter-status', 'tx-filter-season', 'tx-more'] },
```

- [ ] **Step 2: Arabic step**

In `resources/help/ar/finance/find-export-import.md`, replace the step heading and body:

```markdown
:::step ضيّق القائمة بالنوع والصندوق والموسم
تعرض القائمة الموسم الحالي وحده. لموسم آخر، افتح خانة الموسم واختره، أو اختر «كل المواسم». وخانتا «النوع» و«كل الصناديق» تضيّقان القائمة أكثر. وخانة الحالة تعرض «سارية»، أي المعاملات التي تُحتسب. اختر «ملغاة» لترى المعاملات الملغاة، مشطوبة وعليها شارة «ملغاة». المجاميع في الأعلى والتصدير يتبعان الحالة المختارة.
::figure fin-tx-list ring=tx-filter-type,tx-filter-caisse,tx-filter-season
:::
```

with:

```markdown
:::step ضيّق القائمة بالنوع والصندوق وحالة الدفع والموسم
تعرض القائمة الموسم الحالي وحده. لموسم آخر، افتح خانة الموسم واختره، أو اختر «كل المواسم». وخانتا «النوع» و«كل الصناديق» تضيّقان القائمة أكثر. وخانة «حالة الدفع» تعرض «مدفوع» أو «جزئي» أو «غير مدفوع» أو «معفى». يمكنك أن تختار أكثر من حالة. «جزئي» دفعة اشتراك لم يُدفع كاملًا. وخانة الحالة تعرض «سارية»، أي المعاملات التي تُحتسب. اختر «ملغاة» لترى المعاملات الملغاة، مشطوبة وعليها شارة «ملغاة». المجاميع في الأعلى والتصدير يتبعان كل ما تختاره.
::figure fin-tx-list ring=tx-filter-type,tx-filter-caisse,tx-filter-status,tx-filter-season
:::
```

Also add `حالة الدفع` to the `keywords:` list in the front matter.

- [ ] **Step 3: English step**

In `resources/help/en/finance/find-export-import.md`, replace:

```markdown
:::step Narrow the list by type, caisse and season
The list shows the current season only. For another season, open the season list and choose it, or choose “All seasons”. The “Type” and “All cash registers” lists narrow it further. The state box shows “Active”, the transactions that count. Choose “Cancelled” to see the cancelled ones, struck through and marked with a “Cancelled” badge. The totals at the top and the export follow the state you choose.
::figure fin-tx-list ring=tx-filter-type,tx-filter-caisse,tx-filter-season
:::
```

with:

```markdown
:::step Narrow the list by type, caisse, payment status and season
The list shows the current season only. For another season, open the season list and choose it, or choose “All seasons”. The “Type” and “All cash registers” lists narrow it further. The “Payment status” list shows “Paid”, “Partial”, “Unpaid” or “Exempt”. You can choose more than one. “Partial” is a payment for a subscription that is not paid in full. The state box shows “Active”, the transactions that count. Choose “Cancelled” to see the cancelled ones, struck through and marked with a “Cancelled” badge. The totals at the top and the export follow everything you choose.
::figure fin-tx-list ring=tx-filter-type,tx-filter-caisse,tx-filter-status,tx-filter-season
:::
```

Add `payment status` to `keywords:`.

- [ ] **Step 4: French step**

In `resources/help/fr/finance/find-export-import.md`, replace:

```markdown
:::step Réduisez la liste par type, caisse et saison
La liste montre seulement la saison actuelle. Pour une autre saison, ouvrez la liste des saisons et choisissez-la, ou choisissez « Toutes les saisons ». Les listes « Type » et « Toutes les caisses » réduisent encore la liste. La zone d'état affiche « Actives », les transactions qui comptent. Choisissez « Annulées » pour voir les annulées, barrées et marquées d'un badge « Annulée ». Les totaux du haut et l'export suivent l'état choisi.
::figure fin-tx-list ring=tx-filter-type,tx-filter-caisse,tx-filter-season
:::
```

with:

```markdown
:::step Réduisez la liste par type, caisse, statut du paiement et saison
La liste montre seulement la saison actuelle. Pour une autre saison, ouvrez la liste des saisons et choisissez-la, ou choisissez « Toutes les saisons ». Les listes « Type » et « Toutes les caisses » réduisent encore la liste. La liste « Statut du paiement » propose « Payé », « Partiel », « Impayé » ou « Exempté ». Vous pouvez en choisir plusieurs. « Partiel » est un paiement d'abonnement qui n'est pas réglé en entier. La zone d'état affiche « Actives », les transactions qui comptent. Choisissez « Annulées » pour voir les annulées, barrées et marquées d'un badge « Annulée ». Les totaux du haut et l'export suivent tout ce que vous choisissez.
::figure fin-tx-list ring=tx-filter-type,tx-filter-caisse,tx-filter-status,tx-filter-season
:::
```

Add `statut du paiement` to `keywords:`. The option labels match `fr.json` ("Payé", "Partiel", "Impayé", "Exempté").

- [ ] **Step 5: Check the help files**

Run: `npm run help:check`
Expected: no errors, in particular no unknown ring target `tx-filter-status`.

- [ ] **Step 6: Retake the shot in 3 languages**

Read the header of `scripts/help-shots.mjs` for the server and database it expects. Then run, one after another (never in parallel):

```bash
npm run help:shots -- fin-tx-list
npm run help:shots -- fin-tx-list --locale=fr
npm run help:shots -- fin-tx-list --locale=en
```

Expected: each run writes its `fin-tx-list` image(s) under `public/help-shots/<locale>/`. Open each image and check that the new menu shows and is ringed, and that the Arabic text is not reversed (fullPage shots taken before fonts load can show it reversed; if so, retake).

- [ ] **Step 7: Commit**

Stage only the help files and the images the script changed (list them with `git status --short public/help-shots`):

```bash
git add resources/help/shots.js resources/help/ar/finance/find-export-import.md resources/help/fr/finance/find-export-import.md resources/help/en/finance/find-export-import.md
git add public/help-shots/ar/<changed fin-tx-list files> public/help-shots/fr/<changed fin-tx-list files> public/help-shots/en/<changed fin-tx-list files>
git commit -m "docs(help): payment status filter on the transactions list (ar, fr, en)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Full verification and hand-off

**Files:** none changed.

- [ ] **Step 1: Run the full suite**

Run: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`
Expected: all green. The last count was 4230+ tests. If login tests fail because of `TWO_FACTOR_ENABLED=true` in the worktree `.env`, that is the known env leak: set it to false in the worktree `.env` and rerun.

- [ ] **Step 2: Check the branch diff**

Run: `git diff --stat main...feat/tx-status-filter`
Expected: only the files in the File map, plus the help-shot images.

- [ ] **Step 3: Report to the owner**

Report the commits, the test counts and the browser checks. Merge, push and tag only when the owner says so. Before pushing, check the main tip and `origin/main..main`, because other sessions move main. Deploy needs only `npm run build`: no migration, no `config:cache`.
