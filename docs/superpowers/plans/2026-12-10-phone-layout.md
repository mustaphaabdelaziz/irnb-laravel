# Phone Layout Implementation Plan (Plan A — spec phase 1)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make the signed-in app comfortable on phones: bottom tab bar, a "⋯" action sheet for busy page headers, a filter sheet, and card rows instead of wide tables.

**Architecture:** One composable `useIsPhone()` (matchMedia, below 768 px) decides per component whether the phone or the desktop version renders — `v-if`, never both. Two new building blocks (`BottomSheet`, `SheetScope`) back three components (`MobileTabBar`, `PageActions`, `FilterBar`); `IconButton`, `ExportMenu` and `MultiSelectFilter` learn to draw themselves as sheet rows through `inject('sheetScope')`. Pages adopt them by wrapping existing markup; desktop output stays the same.

**Tech Stack:** Vue 3 `<script setup>`, Inertia, Tailwind CSS 3, vue-i18n (flat dotted keys), `node --test` for pure helpers, Playwright (from `node_modules`) for the browser check.

Spec: `docs/superpowers/specs/2026-12-10-mobile-layout-and-install-design.md`.

## Global Constraints

- Phone = viewport **below 768 px** (`md`). Tablets and desktop keep today's layout pixel for pixel.
- Render the phone or the desktop version with `v-if`, never both (DOM volume is the app's known perf cost).
- No CDN / remote resources (app runs offline on desktop).
- New i18n keys in **ar, fr and en** at once with `node scripts/i18n-add.mjs keys.json`; never a key segment after a message that is a String method (`link`, `search`…); run `npm run i18n:check`.
- Touch targets in sheets and the tab bar: **at least 44 px** tall.
- RTL: use logical classes (`ms-`, `me-`, `ps-`, `pe-`, `start-`, `end-`, `text-start`), never `ml-`/`mr-`/`left-`/`right-`.
- Dark mode: text on dark uses `dark:text-slate-400` or lighter, accents `dark:text-primary-300` (not `-400`).
- Git: work in a worktree (`superpowers:using-git-worktrees`); stage explicit files only — `main`'s working tree holds the owner's uncommitted work (`WebsiteConfig.php`, `Settings/General.vue`, `i18n/*.json`).
- No parallel test runs. Whole PHP suite: `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`. A fresh worktree needs `npm ci` (or copied `node_modules`) and `npm run build` before PHP tests that render pages.
- Before any push: `git log origin/main..main` shows only this work, and `main` tip is the verified commit.

## Spec deviations found while planning (apply them, they are recorded here on purpose)

- **Transactions/Index already has phone cards** (`<ul class="… md:hidden">` + `hidden md:block` table, lines ~333–362). No card task for it; it is only re-checked in Task 9.
- **Equipment/Catalog/Index gets no FilterBar**: it has one filter plus search, which already fit a phone.
- **Subscriptions/Show cards show what its table shows** (name, ID, category, owed/paid/remaining, status, view). Its table has no pay action, so the card has none.

## File Structure

| File | Responsibility |
|---|---|
| `resources/js/Composables/useIsPhone.js` (new) | shared reactive "viewport below 768 px" flag |
| `resources/js/lib/mobileTabs.js` (new) | pure: pick the 4 tab items from the nav sections + active flag |
| `tests/js/mobileTabs.test.mjs` (new) | node tests for `mobileTabs` |
| `resources/js/Components/MobileTabBar.vue` (new) | fixed bottom tab bar |
| `resources/js/Components/BottomSheet.vue` (new) | native-`<dialog>` sheet anchored to the bottom |
| `resources/js/Components/SheetScope.vue` (new) | `provide('sheetScope', { kind, done })` for sheet content |
| `resources/js/Components/PageActions.vue` (new) | header actions: inline on desktop, primary + "⋯" sheet on phone |
| `resources/js/Components/FilterBar.vue` (new) | filters: inline on desktop, search + "Filters (n)" sheet on phone |
| `resources/js/Components/IconButton.vue` | row rendering inside an action sheet |
| `resources/js/Components/ExportMenu.vue` | label + format sub-rows inside an action sheet |
| `resources/js/Components/MultiSelectFilter.vue` | visible label + inline option list inside a filter sheet |
| `resources/js/Layouts/AppShell.vue` | mounts the tab bar, bottom padding on phones |
| `resources/js/Pages/**` (listed per task) | adopt PageActions / FilterBar / cards |

---

### Task 1: `useIsPhone` + `mobileTabs` + `MobileTabBar` in the shell

**Files:**
- Create: `resources/js/Composables/useIsPhone.js`
- Create: `resources/js/lib/mobileTabs.js`
- Create: `tests/js/mobileTabs.test.mjs`
- Create: `resources/js/Components/MobileTabBar.vue`
- Modify: `resources/js/Layouts/AppShell.vue` (imports ~line 30; main column div line 291; end of template ~line 350)
- Modify: `resources/js/i18n/{ar,fr,en}.json` via `scripts/i18n-add.mjs`

**Interfaces:**
- Produces: `useIsPhone(): Readonly<Ref<boolean>>` (true below 768 px) — used by every later task.
- Produces: `mobileTabs(sections, url) → Array<{ href, label, icon, active }>` and `TAB_HREFS`.
- Produces: i18n keys `phone_ui.menu`, `phone_ui.tab_bar`, `phone_ui.filters`, `phone_ui.show_results` (the last two used in Task 6).

- [ ] **Step 1: Write the failing test** — `tests/js/mobileTabs.test.mjs`

```js
import test from 'node:test';
import assert from 'node:assert/strict';
import { mobileTabs, TAB_HREFS } from '../../resources/js/lib/mobileTabs.js';

const item = (href, extra = {}) => ({ href, label: href.slice(1), icon: 'dot', prefix: href, ...extra });
const sections = [
    { key: 'dashboard', items: [item('/dashboard')] },
    { key: 'members', items: [item('/players'), item('/subscriptions'), item('/attendance')] },
    { key: 'finance', items: [item('/transactions'), item('/finance')] },
];

test('the four tabs come out in the fixed order', () => {
    assert.deepEqual(TAB_HREFS, ['/dashboard', '/players', '/attendance', '/transactions']);
    assert.deepEqual(mobileTabs(sections, '/dashboard').map((tab) => tab.href), TAB_HREFS);
});

test('a page the role cannot open is not in the sections, so its tab is dropped', () => {
    const noFinance = sections.filter((s) => s.key !== 'finance');
    assert.deepEqual(mobileTabs(noFinance, '/dashboard').map((tab) => tab.href), ['/dashboard', '/players', '/attendance']);
});

test('the current page tab is active, sub-pages included', () => {
    const tabs = mobileTabs(sections, '/players/12/edit');
    assert.equal(tabs.find((tab) => tab.href === '/players').active, true);
    assert.equal(tabs.filter((tab) => tab.active).length, 1);
});

test('a tab keeps label and icon from the menu item', () => {
    const [first] = mobileTabs([{ key: 'd', items: [item('/dashboard', { label: 'Tableau', icon: 'dashboard' })] }], '/');
    assert.deepEqual(first, { href: '/dashboard', label: 'Tableau', icon: 'dashboard', active: false });
});
```

- [ ] **Step 2: Run it — expect FAIL**

Run: `node --test tests/js/mobileTabs.test.mjs`
Expected: FAIL, `Cannot find module …/resources/js/lib/mobileTabs.js`.

- [ ] **Step 3: Implement `resources/js/lib/mobileTabs.js`**

```js
// The phone tab bar's four destinations (the fifth tab, Menu, opens the drawer).
// Pure — no Vue, no `@/` imports — so `node --test` loads it directly.
// Items are looked up in the already permission-filtered sidebar sections, so a
// page the role cannot open never gets a tab.
import { isActive } from './navigation.js';

export const TAB_HREFS = ['/dashboard', '/players', '/attendance', '/transactions'];

export function mobileTabs(sections, url) {
    const items = sections.flatMap((section) => section.items);
    return TAB_HREFS
        .map((href) => items.find((item) => item.href === href))
        .filter(Boolean)
        .map((item) => ({ href: item.href, label: item.label, icon: item.icon, active: isActive(item, url) }));
}
```

- [ ] **Step 4: Run it — expect PASS**

Run: `node --test tests/js/mobileTabs.test.mjs`
Expected: `# pass 4`, `# fail 0`.

- [ ] **Step 5: Create `resources/js/Composables/useIsPhone.js`**

```js
import { readonly, ref } from 'vue';

// "Phone" = viewport below Tailwind's `md` (768 px). Module scope: one listener
// for the whole app, and every component reads the same ref. Components use it
// to render either the phone or the desktop version (v-if), never both.
const query = typeof window !== 'undefined' && window.matchMedia
    ? window.matchMedia('(min-width: 768px)')
    : null;
const isPhone = ref(query ? !query.matches : false);
query?.addEventListener('change', (e) => { isPhone.value = !e.matches; });

export function useIsPhone() {
    return readonly(isPhone);
}
```

- [ ] **Step 6: Add the i18n keys**

Write `C:/Users/MUSTAPHA/AppData/Local/Temp/claude/s/354228567382/scratchpad/phone-keys.json` (any scratch path):

```json
{
    "phone_ui.menu": { "ar": "القائمة", "fr": "Menu", "en": "Menu" },
    "phone_ui.tab_bar": { "ar": "التنقل السريع", "fr": "Navigation rapide", "en": "Quick navigation" },
    "phone_ui.filters": { "ar": "التصفية", "fr": "Filtres", "en": "Filters" },
    "phone_ui.show_results": { "ar": "عرض النتائج", "fr": "Voir les résultats", "en": "Show results" }
}
```

Run: `node scripts/i18n-add.mjs C:/Users/MUSTAPHA/AppData/Local/Temp/claude/s/354228567382/scratchpad/phone-keys.json && npm run i18n:check`
Expected: keys added to the three catalogs; check passes.

- [ ] **Step 7: Create `resources/js/Components/MobileTabBar.vue`**

```vue
<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Icon.vue';
import { useNavigation } from '@/Composables/useNavigation';
import { mobileTabs } from '@/lib/mobileTabs';

// Phone-only bottom bar: Dashboard · Players · Attendance · Transactions · Menu.
// AppShell mounts it only when useIsPhone() is true.
defineProps({ menuOpen: { type: Boolean, default: false } });
const emit = defineEmits(['menu']);

const { t } = useI18n();
const { sections, url } = useNavigation();
const tabs = computed(() => mobileTabs(sections.value, url.value));

const tabClass = 'flex min-h-14 w-full flex-col items-center justify-center gap-0.5 px-1 text-[0.7rem] font-medium transition-colors';
</script>

<template>
    <nav
        :aria-label="t('phone_ui.tab_bar')"
        class="fixed inset-x-0 bottom-0 z-30 border-t border-slate-200 bg-white/95 pb-[env(safe-area-inset-bottom)] backdrop-blur-xl dark:border-slate-800 dark:bg-slate-900/95 print:hidden"
    >
        <ul class="flex">
            <li v-for="tab in tabs" :key="tab.href" class="min-w-0 flex-1">
                <Link
                    :href="tab.href"
                    :aria-current="tab.active ? 'page' : undefined"
                    :class="[tabClass, tab.active ? 'text-primary-700 dark:text-primary-300' : 'text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-200']"
                >
                    <Icon :name="tab.icon" class="text-xl" />
                    <span class="max-w-full truncate">{{ tab.label }}</span>
                </Link>
            </li>
            <li class="min-w-0 flex-1">
                <button
                    type="button"
                    :aria-expanded="menuOpen"
                    :class="[tabClass, menuOpen ? 'text-primary-700 dark:text-primary-300' : 'text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-200']"
                    @click="emit('menu')"
                >
                    <Icon name="menu" class="text-xl" />
                    <span class="max-w-full truncate">{{ t('phone_ui.menu') }}</span>
                </button>
            </li>
        </ul>
    </nav>
</template>
```

- [ ] **Step 8: Mount it in `resources/js/Layouts/AppShell.vue`**

Add imports next to the other component imports (after `import ThemeToggle …`):

```js
import MobileTabBar from '@/Components/MobileTabBar.vue';
import { useIsPhone } from '@/Composables/useIsPhone';
```

After `const mobileMenuOpen = ref(false);` add:

```js
const isPhone = useIsPhone();
```

Change the main column div (line 291) from

```html
<div class="transition-[margin] duration-200 ease-out motion-reduce:transition-none print:ms-0" :class="compact ? 'lg:ms-16' : 'lg:ms-64'">
```

to (bottom room for the tab bar on phones only):

```html
<div class="transition-[margin] duration-200 ease-out motion-reduce:transition-none max-md:pb-[calc(3.5rem+env(safe-area-inset-bottom))] print:ms-0 print:pb-0" :class="compact ? 'lg:ms-16' : 'lg:ms-64'">
```

Just before the shell's closing `</div>` (after the main column's closing `</div>`, ~line 351) add:

```html
<MobileTabBar v-if="isPhone" :menu-open="mobileMenuOpen" @menu="mobileMenuOpen = !mobileMenuOpen" />
```

- [ ] **Step 9: Build and check in a phone browser**

Run: `npm run build` — expected `✓ built`.
Then run the probe from Task 9 Step 1 for `dashboard` only at 393 px (start the server as in Task 9). Expected: `nav[aria-label]` visible at the bottom with 5 tabs; Dashboard tab has `aria-current="page"`; tapping Menu opens the drawer; at 1440 px no `nav[aria-label]` with that label exists.

- [ ] **Step 10: Commit**

```bash
git add resources/js/Composables/useIsPhone.js resources/js/lib/mobileTabs.js tests/js/mobileTabs.test.mjs resources/js/Components/MobileTabBar.vue resources/js/Layouts/AppShell.vue resources/js/i18n/ar.json resources/js/i18n/fr.json resources/js/i18n/en.json
git commit -m "feat(phone): bottom tab bar on phones"
```

---

### Task 2: `BottomSheet` + `SheetScope`

**Files:**
- Create: `resources/js/Components/BottomSheet.vue`
- Create: `resources/js/Components/SheetScope.vue`

**Interfaces:**
- Produces: `<BottomSheet :show="bool" :title="string" @close>` with default slot and optional `#footer` slot. Content stays mounted while closed (a child's own modal state must survive the sheet closing).
- Produces: `<SheetScope kind="action|filter" @done>` — provides `inject('sheetScope') → { kind: 'action'|'filter', done(): void }`.

- [ ] **Step 1: Create `resources/js/Components/SheetScope.vue`**

```vue
<script setup>
import { provide } from 'vue';

// Marks content as living in a bottom sheet. Buttons and filters inside inject
// `sheetScope` to draw themselves as full-width rows (`kind: 'action'`) or with a
// visible label and inline options (`kind: 'filter'`). `done()` asks the owner to
// close the sheet (after an action ran).
const props = defineProps({
    kind: { type: String, required: true }, // 'action' | 'filter'
});
const emit = defineEmits(['done']);

provide('sheetScope', { kind: props.kind, done: () => emit('done') });
</script>

<template>
    <slot />
</template>
```

- [ ] **Step 2: Create `resources/js/Components/BottomSheet.vue`**

```vue
<script setup>
import { onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Icon.vue';

// A panel that slides up from the bottom of a phone screen. Native <dialog> +
// showModal() (like Modal.vue): Esc, focus trap and the backdrop come from the
// browser. The content stays mounted while closed, so a child's own modal or
// state survives the sheet closing.
const props = defineProps({
    show: { type: Boolean, default: false },
    title: { type: String, default: '' },
});
const emit = defineEmits(['close']);
const { t } = useI18n();
const dialog = ref(null);

watch(() => props.show, (open) => {
    if (!dialog.value) return;
    if (open && !dialog.value.open) {
        document.body.style.overflow = 'hidden';
        dialog.value.showModal();
    } else if (!open && dialog.value.open) {
        document.body.style.overflow = '';
        dialog.value.close();
    }
}, { flush: 'post' });

onUnmounted(() => { document.body.style.overflow = ''; });

// Esc fires `cancel`: let the owner flip `show` instead of closing behind its back.
function onCancel(event) {
    event.preventDefault();
    emit('close');
}

// A click on the dialog element itself (not its panel) is a click on the backdrop.
function onClick(event) {
    if (event.target === dialog.value) emit('close');
}
</script>

<template>
    <Teleport to="body">
        <dialog
            ref="dialog"
            :aria-label="title || undefined"
            class="m-0 mt-auto max-h-none w-full max-w-none bg-transparent p-0 backdrop:bg-slate-900/60 backdrop:backdrop-blur-sm"
            @cancel="onCancel"
            @click="onClick"
        >
            <div class="flex max-h-[85vh] flex-col rounded-t-2xl bg-white pb-[env(safe-area-inset-bottom)] shadow-xl ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-700">
                <div class="flex items-center justify-between gap-3 border-b border-slate-200 px-4 py-1 dark:border-slate-800">
                    <h2 class="min-w-0 truncate text-base font-semibold text-slate-900 dark:text-slate-100">{{ title }}</h2>
                    <button
                        type="button"
                        :aria-label="t('close')"
                        class="-me-2 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-xl text-slate-500 hover:bg-slate-100 hover:text-slate-800 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-200"
                        @click="emit('close')"
                    >
                        <Icon name="close" />
                    </button>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto p-2">
                    <slot />
                </div>
                <div v-if="$slots.footer" class="border-t border-slate-200 px-4 py-3 dark:border-slate-800">
                    <slot name="footer" />
                </div>
            </div>
        </dialog>
    </Teleport>
</template>
```

- [ ] **Step 3: Build**

Run: `npm run build`
Expected: `✓ built` (components are verified in Tasks 3 and 6, which use them).

- [ ] **Step 4: Commit**

```bash
git add resources/js/Components/BottomSheet.vue resources/js/Components/SheetScope.vue
git commit -m "feat(phone): bottom sheet and sheet scope"
```

---

### Task 3: `PageActions` + sheet rows in `IconButton` / `ExportMenu`, applied to Players

**Files:**
- Create: `resources/js/Components/PageActions.vue`
- Modify: `resources/js/Components/IconButton.vue`
- Modify: `resources/js/Components/ExportMenu.vue`
- Modify: `resources/js/Pages/Players/Index.vue:319-386` (header)
- Modify: `resources/js/Pages/Players/Partials/AcademicResultsPrint.vue:45-74` (modal teleported)

**Interfaces:**
- Consumes: `useIsPhone()` (Task 1), `BottomSheet`, `SheetScope` (Task 2), i18n key `more_actions` (exists).
- Produces: `<PageActions :primary-first="bool">` with slots `#primary` and default. Root element takes the page's classes (`class="print:hidden"`).

- [ ] **Step 1: Create `resources/js/Components/PageActions.vue`**

```vue
<script setup>
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BottomSheet from '@/Components/BottomSheet.vue';
import Icon from '@/Components/Icon.vue';
import SheetScope from '@/Components/SheetScope.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

// A page header's buttons. Desktop: all inline, as before. Phone: only the
// `primary` slot stays in the bar; everything else moves into a "⋯" bottom
// sheet, where IconButton/ExportMenu draw themselves as full-width rows.
defineProps({
    primaryFirst: { type: Boolean, default: false }, // desktop order: primary before the rest
});

const { t } = useI18n();
const isPhone = useIsPhone();
const open = ref(false);
</script>

<template>
    <div v-if="!isPhone" class="flex flex-wrap items-center gap-2">
        <slot v-if="primaryFirst" name="primary" />
        <slot />
        <slot v-if="!primaryFirst" name="primary" />
    </div>
    <div v-else class="flex shrink-0 items-center gap-2">
        <button
            type="button"
            :aria-label="t('more_actions')"
            :title="t('more_actions')"
            aria-haspopup="dialog"
            class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-white text-lg text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 dark:bg-slate-900 dark:text-slate-300 dark:ring-slate-700 dark:hover:bg-slate-800"
            @click="open = true"
        >
            <Icon name="more" />
        </button>
        <slot name="primary" />
        <BottomSheet :show="open" :title="t('more_actions')" @close="open = false">
            <SheetScope kind="action" @done="open = false">
                <div class="flex flex-col gap-0.5">
                    <slot />
                </div>
            </SheetScope>
        </BottomSheet>
    </div>
</template>
```

Note: with `v-if/v-else` the component has one root at a time, so the page's `class` falls through to whichever renders.

- [ ] **Step 2: Teach `IconButton.vue` to render as a sheet row**

In `<script setup>`: change the first import line to

```js
import { computed, inject, onBeforeUnmount, ref } from 'vue';
```

After `const props = defineProps({...});` add:

```js
// Inside an action sheet (PageActions on a phone) the button is a full-width
// row: icon + full name, 44 px tall, no ring. A click also closes the sheet —
// on the next tick, so links still follow their href first.
const sheet = inject('sheetScope', null);
const asRow = computed(() => sheet?.kind === 'action');
function onRowClick() {
    if (asRow.value) setTimeout(() => sheet.done(), 0);
}
const BASE = 'group/ib inline-flex shrink-0 items-center justify-center whitespace-nowrap rounded-lg font-medium transition-colors duration-150 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-1 disabled:pointer-events-none disabled:cursor-not-allowed disabled:grayscale disabled:opacity-50 dark:focus-visible:ring-offset-slate-900';
const ROW = 'flex min-h-11 w-full items-center gap-3 rounded-lg px-3 text-start text-sm font-medium transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 disabled:pointer-events-none disabled:opacity-50';
```

In the template replace the `class="group/ib inline-flex … dark:focus-visible:ring-offset-slate-900"` attribute and the `:class` line with:

```html
        :class="asRow ? [ROW, PLAIN[variant] ?? PLAIN.neutral] : [BASE, SIZES[size] ?? SIZES.md, pressed ? pressedClass : colorClass]"
        @click="onRowClick"
```

(keep `@mouseenter="onEnter"`). Replace the label `<span v-if="!iconOnly && !locked" …>…</span>` block with:

```html
        <span v-if="asRow" class="min-w-0 truncate">{{ label }}</span>
        <span
            v-else-if="!iconOnly && !locked"
            class="grid grid-cols-[0fr] opacity-0 transition-all duration-200 ease-out group-hover/ib:grid-cols-[1fr] group-hover/ib:opacity-100 group-focus-visible/ib:grid-cols-[1fr] group-focus-visible/ib:opacity-100 motion-reduce:transition-none"
            aria-hidden="true"
        >
            <span class="overflow-hidden ps-0 transition-[padding] duration-200 group-hover/ib:ps-1.5 group-focus-visible/ib:ps-1.5">{{ label }}</span>
        </span>
```

Also guard the hover probe: first line of `onEnter()` becomes `if (asRow.value || props.iconOnly || locked.value) return;`.

- [ ] **Step 3: Teach `ExportMenu.vue` to render as label + format rows**

Change imports to

```js
import { computed, inject } from 'vue';
import { useI18n } from 'vue-i18n';
import Dropdown from '@/Components/Dropdown.vue';
import Icon from '@/Components/Icon.vue';
import IconButton from '@/Components/IconButton.vue';
```

After `const { t } = useI18n();` add:

```js
// In an action sheet: the label as a heading row, one indented row per format.
const sheet = inject('sheetScope', null);
const inSheet = computed(() => sheet?.kind === 'action');
const picked = () => setTimeout(() => sheet?.done(), 0);
```

Wrap the template:

```html
<template>
    <div v-if="inSheet" role="group" :aria-label="label">
        <p class="flex min-h-11 items-center gap-3 px-3 text-sm font-medium text-slate-700 dark:text-slate-200">
            <Icon :name="icon" class="text-[1.1em] text-slate-500 dark:text-slate-400" />
            {{ label }}
        </p>
        <a v-for="item in items" :key="item.format" :href="item.url"
           :target="item.format === 'pdf' ? '_blank' : null"
           :download="item.format === 'pdf' ? null : ''"
           class="flex min-h-11 items-center rounded-lg pe-3 ps-11 text-sm text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800"
           @click="picked">
            {{ item.label }}
        </a>
    </div>
    <Dropdown v-else :align="align" width="48">
        <!-- existing #trigger and #content templates, unchanged -->
    </Dropdown>
</template>
```

- [ ] **Step 4: Keep the academic-results modal alive when the sheet closes**

`AcademicResultsPrint`'s button sits in the sheet; its `<Modal>` must not live inside the (closed, hidden) sheet dialog. In `resources/js/Pages/Players/Partials/AcademicResultsPrint.vue` wrap the `<Modal …> … </Modal>` block (lines 45–74) in `<Teleport to="body"> … </Teleport>`. Its template then has two roots (IconButton + Teleport) — fine, it was already two roots.

- [ ] **Step 5: Adopt `PageActions` in `resources/js/Pages/Players/Index.vue`**

Add imports: `import PageActions from '@/Components/PageActions.vue';` and `import { useIsPhone } from '@/Composables/useIsPhone';`; in the script add `const isPhone = useIsPhone();`.

Replace the actions container — from `<div class="flex shrink-0 items-center gap-1 sm:gap-2">` (line 322) down to its closing `</div>` after the primary IconButton (line 384) — with:

```html
                <PageActions class="shrink-0">
                    <!-- Desktop: secondary actions inline on xl, folded into a menu below xl.
                         Phone (inside the ⋯ sheet): one row each. -->
                    <template v-if="isPhone">
                        <IconButton
                            v-for="action in secondaryActions"
                            :key="action.key"
                            :href="action.href || null"
                            external
                            :icon="action.icon"
                            :label="action.label"
                            @click="action.onClick?.()"
                        />
                    </template>
                    <template v-else>
                        <!-- the existing <div class="hidden items-center gap-2 xl:flex"> … </div> block, unchanged -->
                    </template>

                    <ExportMenu :href="route('players.import.template')" :label="t('template')" icon="document" />
                    <ExportMenu :href="exportHref" :label="t('export')" />
                    <IconButton :href="printListHref" external target="_blank" icon="print" :label="t('print_players_list')" />
                    <IconButton v-if="can('documents', 'view')" :href="printDocumentsHref" external target="_blank" icon="clipboard" :label="t('missing_docs.print')" />
                    <ExportMenu v-if="singleCategory" :href="route('players.board-table', { category_id: singleCategory })"
                        :label="t('print_board_table')" :formats="['pdf', 'xlsx', 'csv']" icon="print" />
                    <AcademicResultsPrint :categories="categories" :category-id="singleCategory" :current-school-year="currentSchoolYear" />

                    <!-- the existing <Dropdown align="right" width="48" class="xl:hidden"> … </Dropdown>, wrapped: -->
                    <template v-if="!isPhone">
                        <!-- Dropdown block, unchanged -->
                    </template>

                    <template #primary>
                        <IconButton :href="route('players.create')" icon="plus" :label="t('new_player')" variant="primary" data-help="add-player" />
                    </template>
                </PageActions>
```

Keep the two "unchanged" blocks byte-for-byte (move, do not retype). Desktop order is identical to today (rest, then primary).

- [ ] **Step 6: Build and check**

Run: `npm run build`. With the Task 9 probe at 393 px on `players`: header shows title (no "…" truncation to 2 letters), "⋯" and "+"; tapping "⋯" opens a sheet listing Join dates/Import rows, Template + its formats, Export + formats, print rows; tapping a format link downloads; tapping "Print academic results" closes the sheet and opens its modal. At 1440 px the header looks as before (compare with a screenshot taken before the change).

- [ ] **Step 7: Commit**

```bash
git add resources/js/Components/PageActions.vue resources/js/Components/IconButton.vue resources/js/Components/ExportMenu.vue resources/js/Pages/Players/Index.vue resources/js/Pages/Players/Partials/AcademicResultsPrint.vue
git commit -m "feat(phone): header actions move into a sheet on phones (players)"
```

---

### Task 4: `PageActions` on the other busy headers

**Files (each: replace the actions `<div …>` in `<template #header>` by `<PageActions>`, keep every button byte-for-byte):**
- Modify: `resources/js/Pages/Attendance/Stats.vue:143-150`
- Modify: `resources/js/Pages/Attendance/Index.vue:95-100`
- Modify: `resources/js/Pages/Attendance/Session.vue:197-205`
- Modify: `resources/js/Pages/Subscriptions/Show.vue:227-237`
- Modify: `resources/js/Pages/Transactions/Show.vue:72-79`
- Modify: `resources/js/Pages/PurchaseOrders/Show.vue:76-83`
- Modify: `resources/js/Pages/PaymentOrders/Show.vue:62-68`
- Modify: `resources/js/Pages/Equipment/Catalog/Index.vue:109-114`
- Modify: `resources/js/Pages/Equipment/Catalog/Show.vue:368-374`
- Modify: `resources/js/Pages/Mail/Show.vue:64-69`

**Interfaces:**
- Consumes: `<PageActions :primary-first>` with `#primary` (Task 3).

- [ ] **Step 1: Apply the pattern page by page**

Add `import PageActions from '@/Components/PageActions.vue';` to each page. Pattern (example Attendance/Stats):

```html
<!-- before -->
<div class="flex items-center gap-2 print:hidden">
    …buttons…
</div>
<!-- after -->
<PageActions class="print:hidden">
    …same buttons…
</PageActions>
```

Per page — what goes in `<template #primary>` and the flag (everything else stays in the default slot, in its current order; the container's non-layout classes `print:hidden` / `no-print` move onto `<PageActions>`):

| Page | `#primary` | `primary-first` |
|---|---|---|
| Attendance/Stats | — (none) | — |
| Attendance/Index | — | — |
| Attendance/Session | — | — |
| Subscriptions/Show | the `assign_subscription` IconButton (`variant="primary"`) | yes |
| Transactions/Show | the `receipts.print_ticket` IconButton | yes |
| PurchaseOrders/Show | the `pur.send`, `pur.receive`, `pur.create_payment_order` IconButtons (state shows at most two) | no |
| PaymentOrders/Show | the `perm_approve` and `po.mark_paid` IconButtons | no |
| Equipment/Catalog/Index | the `add_equipment` IconButton | yes |
| Equipment/Catalog/Show | the `equipment.receive_stock` IconButton | yes |
| Mail/Show | — | — |

On phones a page without a primary shows only "⋯". On Session, the `att.cancel` / `att.delete_session` buttons open page-level modals (state on the page, not in the sheet) — nothing to teleport. Check each page for a child component holding its own `<Modal>` inside the moved slot (like AcademicResultsPrint): run `grep -n "<Modal" <page>` and, if a modal sits inside a component placed in the header, teleport it as in Task 3 Step 4.

- [ ] **Step 2: Build and check**

Run: `npm run build`. Task 9 probe at 393 px over `attendance`, `attendance/stats`, one session, one subscription, one transaction, `equipment/catalogs`, one catalog, one purchase order, one payment order, one mail entry (IDs from the probe DB: `php artisan tinker --execute="echo App\Models\Transaction::value('id');"` etc.). Expected: no sideways scroll, "⋯" opens the sheet with every action. At 1440 px each header unchanged except primary position on the `primary-first: no` pages, where the primary buttons may move to the end of the row.

- [ ] **Step 3: Commit**

```bash
git add resources/js/Pages/Attendance/Stats.vue resources/js/Pages/Attendance/Index.vue resources/js/Pages/Attendance/Session.vue resources/js/Pages/Subscriptions/Show.vue resources/js/Pages/Transactions/Show.vue resources/js/Pages/PurchaseOrders/Show.vue resources/js/Pages/PaymentOrders/Show.vue resources/js/Pages/Equipment/Catalog/Index.vue resources/js/Pages/Equipment/Catalog/Show.vue resources/js/Pages/Mail/Show.vue
git commit -m "feat(phone): header action sheet on the busy pages"
```

---

### Task 5: `FilterBar` + `MultiSelectFilter` in a filter sheet, applied to Players

**Files:**
- Create: `resources/js/Components/FilterBar.vue`
- Modify: `resources/js/Components/MultiSelectFilter.vue` (script after `defineEmits`; template root ~line 192 and panel ~line 216)
- Modify: `resources/js/Pages/Players/Index.vue` (filters ~lines 409–437, script)

**Interfaces:**
- Consumes: `useIsPhone`, `BottomSheet`, `SheetScope`, keys `phone_ui.filters`, `phone_ui.show_results`, `clear_filters`.
- Produces: `<FilterBar :active-count="number" :search-last="bool" @clear>` with slots `#search` and default.

- [ ] **Step 1: Create `resources/js/Components/FilterBar.vue`**

```vue
<script setup>
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BottomSheet from '@/Components/BottomSheet.vue';
import SheetScope from '@/Components/SheetScope.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

// A list's filters. Desktop: `display: contents`, so search and filters stay
// items of the page's own flex row exactly as before. Phone: search stays, the
// filters move into a bottom sheet behind a "Filters (n)" button. Filters apply
// live, so "Show results" only closes the sheet.
defineProps({
    activeCount: { type: Number, default: 0 },
    searchLast: { type: Boolean, default: false }, // desktop order: filters before search
});
const emit = defineEmits(['clear']);

const { t } = useI18n();
const isPhone = useIsPhone();
const open = ref(false);
</script>

<template>
    <div v-if="!isPhone" class="contents">
        <slot v-if="!searchLast" name="search" />
        <slot />
        <slot v-if="searchLast" name="search" />
    </div>
    <div v-else class="flex w-full items-center gap-2">
        <div class="min-w-0 flex-1"><slot name="search" /></div>
        <button
            type="button"
            aria-haspopup="dialog"
            class="inline-flex h-10 shrink-0 items-center gap-1.5 rounded-lg border px-3 text-sm font-medium shadow-sm"
            :class="activeCount
                ? 'border-primary-400 bg-primary-50 text-primary-800 dark:border-primary-600 dark:bg-primary-500/10 dark:text-primary-200'
                : 'border-slate-300 bg-white text-slate-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200'"
            @click="open = true"
        >
            {{ t('phone_ui.filters') }}
            <span v-if="activeCount" class="rounded-full bg-primary-600 px-1.5 text-xs font-bold text-white">{{ activeCount }}</span>
        </button>
        <BottomSheet :show="open" :title="t('phone_ui.filters')" @close="open = false">
            <SheetScope kind="filter" @done="open = false">
                <div class="space-y-3 p-2 [&>*]:w-full">
                    <slot />
                </div>
            </SheetScope>
            <template #footer>
                <div class="flex gap-3">
                    <button type="button" :disabled="!activeCount"
                        class="min-h-11 flex-1 rounded-lg border border-slate-300 text-sm font-semibold text-slate-700 disabled:opacity-40 dark:border-slate-700 dark:text-slate-200"
                        @click="emit('clear')">{{ t('clear_filters') }}</button>
                    <button type="button"
                        class="min-h-11 flex-1 rounded-lg bg-primary-600 text-sm font-semibold text-white hover:bg-primary-700"
                        @click="open = false">{{ t('phone_ui.show_results') }}</button>
                </div>
            </template>
        </BottomSheet>
    </div>
</template>
```

- [ ] **Step 2: `MultiSelectFilter.vue` inside a filter sheet**

Change the vue import to `import { computed, inject, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';`. After `const emit = defineEmits(['update:modelValue']);` add:

```js
// In a phone filter sheet: show the label above the button, and open the
// options in the flow (pushing the next filters down) instead of floating —
// the sheet's scroll box would clip a floating panel.
const sheet = inject('sheetScope', null);
const inFilterSheet = computed(() => sheet?.kind === 'filter');
```

Template: right after `<div ref="root" class="relative min-w-0" @focusout="onFocusOut">` add

```html
        <span v-if="inFilterSheet && label" class="mb-1 block text-xs font-semibold text-slate-500 dark:text-slate-400">{{ label }}</span>
```

On the panel `<div v-if="open" :id="`${id}-panel`" …>` replace its static `class="absolute z-30 mt-1 w-max min-w-full max-w-[min(22rem,calc(100vw-2rem))] rounded-lg …"` and the `:class="alignEnd ? 'end-0' : 'start-0'"` with:

```html
            class="mt-1 rounded-lg border border-slate-200 bg-white shadow-lg dark:border-slate-700 dark:bg-slate-900"
            :class="inFilterSheet ? 'w-full' : ['absolute z-30 w-max min-w-full max-w-[min(22rem,calc(100vw-2rem))]', alignEnd ? 'end-0' : 'start-0']"
```

(Keep every other attribute of the panel.)

- [ ] **Step 3: Adopt in `resources/js/Pages/Players/Index.vue`**

Import `FilterBar`. In the script add, next to `hasActiveFilters`:

```js
// Filters behind the phone "Filters (n)" button (search stays outside).
const activeFilterCount = computed(() => [
    categoryFilter.value, branchFilter.value, lastnameFilter.value, statusFilter.value,
    bloodGroupFilter.value, academicFilter.value, certificateFilter.value, documentsFilter.value,
].filter((value) => Array.isArray(value) && value.length > 0).length);
```

In the filter row `<div ref="filterBar" class="flex flex-wrap items-center gap-3">`, wrap the search div and the eight `MultiSelectFilter`s:

```html
                <FilterBar :active-count="activeFilterCount" @clear="clearFilters">
                    <template #search>
                        <div class="w-full sm:w-64">
                            <SearchInput v-model="search" :loading="filtering" :placeholder="t('search_for_member')" data-help="players-search" />
                        </div>
                    </template>
                    <!-- the eight MultiSelectFilter lines, unchanged -->
                </FilterBar>
                <IconButton v-if="hasActiveFilters && !isPhone" icon="filteroff" :label="t('clear_filters')" variant="danger" @click="clearFilters" />
```

`clearFilters` also empties `search` today — on a phone the sheet's Clear then empties the search box too; that matches the desktop clear button, keep it.

Hide the List/Grid toggle on phones: on `<div class="inline-flex rounded-xl bg-slate-100 p-0.5 dark:bg-slate-800">` that holds the two view IconButtons (line ~431) add `v-if="!isPhone"`.

- [ ] **Step 4: Build and check**

Run: `npm run build`. Task 9 probe at 393 px, `players`: one row = search + "Filters"; the sheet lists 8 labeled full-width filters; open "Category", tick one, the list opens inline, the count shows "Filters 1", the list behind updates; "Clear" resets; Esc and backdrop close. At 1440 px the filter row is identical to before (screenshot compare).

- [ ] **Step 5: Commit**

```bash
git add resources/js/Components/FilterBar.vue resources/js/Components/MultiSelectFilter.vue resources/js/Pages/Players/Index.vue
git commit -m "feat(phone): filters move into a sheet on phones (players)"
```

---

### Task 6: `FilterBar` on Transactions, Activities, Users, Subscription page

**Files:**
- Modify: `resources/js/Pages/Transactions/Index.vue` (script ~line 91; filters 285–309)
- Modify: `resources/js/Pages/Activities/Index.vue` (script after `state`; filters 68–81)
- Modify: `resources/js/Pages/Users/Index.vue` (script after `useListFilters`; filters 125–132)
- Modify: `resources/js/Pages/Subscriptions/Show.vue` (script ~line 75; filters 323–330)

**Interfaces:**
- Consumes: `<FilterBar :active-count :search-last @clear>` (Task 5), `useIsPhone`.

- [ ] **Step 1: Transactions**

Import `FilterBar` and `useIsPhone`; `const isPhone = useIsPhone();`. After `hasActiveFilters` add:

```js
// `filterParams` already drops empty values; search stays outside the phone sheet.
const activeFilterCount = computed(() => Object.keys(filterParams.value).filter((key) => !['per_page', 'search'].includes(key)).length);
```

Inside `<div ref="filterBar" data-help="tx-filters" …>` wrap the search div (`data-help="tx-search"`) as `#search` and the three MultiSelectFilters, the season `<label>` and the two date `<label>`s as the default slot of `<FilterBar :active-count="activeFilterCount" @clear="clearFilters">`. The clear IconButton (line 308) stays after `</FilterBar>` with `v-if="hasActiveFilters && !isPhone"`. In the sheet the date labels keep their visible text; the season label's `sr-only` span stays (its select shows "All seasons").

- [ ] **Step 2: Activities**

Import `FilterBar`, add `computed` to the vue import if missing. After `const state = reactive({...});` add:

```js
const activeFilterCount = computed(() => ['types', 'branch', 'from', 'to']
    .filter((key) => (Array.isArray(state[key]) ? state[key].length : state[key] !== '')).length);
function clearFilters() {
    Object.assign(state, { types: [], branch: '', from: '', to: '' });
}
```

In `<div data-help="act-filters" class="flex flex-wrap items-end gap-3 …">` wrap: `#search` = the `<SearchInput … class="min-w-56 flex-1" />`; default slot = the MultiSelectFilter, the branch `<select>`, and both date `<label>`s; `<FilterBar :active-count="activeFilterCount" @clear="clearFilters">`. Give the branch `<select>` an accessible label for the sheet: wrap it as `<label class="text-sm text-slate-600 dark:text-slate-300">{{ t('activities.branch') }} <select …> … </select></label>` only if the key `activities.branch` exists (`grep '"activities.branch"' resources/js/i18n/en.json`); otherwise leave it (its first option reads "All branches").

- [ ] **Step 3: Users**

Import `FilterBar`. After `useListFilters(...)` add:

```js
const activeFilterCount = computed(() => [approvalFilter.value, activityFilter.value, roleFilter.value].filter((value) => value.length > 0).length);
function clearFilters() {
    approvalFilter.value = [];
    activityFilter.value = [];
    roleFilter.value = [];
}
```

In `<div class="flex flex-wrap items-center gap-3" data-help="users-filters">` wrap the search div as `#search` and the three MultiSelectFilters as default slot of `<FilterBar :active-count="activeFilterCount" @clear="clearFilters">`.

- [ ] **Step 4: Subscription page**

Import `FilterBar`. After `const paymentFilter = ref([]);` (line 75) add:

```js
const activeFilterCount = computed(() => [paymentFilter.value, categoryFilter.value, statusFilter.value].filter((value) => value.length > 0).length);
function clearFilters() {
    paymentFilter.value = [];
    categoryFilter.value = [];
    statusFilter.value = [];
}
```

In `<div class="no-print ml-auto flex flex-wrap items-center gap-2 px-4 py-2">` wrap the three MultiSelectFilters (default slot) and the search `<input type="search" …>` (`#search`) in `<FilterBar :active-count="activeFilterCount" search-last @clear="clearFilters">`; the ExportMenu and print IconButton stay after it. While there, change that container's `ml-auto` to `ms-auto` (RTL).

- [ ] **Step 5: Build and check**

Run: `npm run build`. Task 9 probe at 393 px on `transactions`, `activities`, `users`, one subscription page: search + "Filters" button, sheet works, counts right, lists update. 1440 px unchanged.

- [ ] **Step 6: Commit**

```bash
git add resources/js/Pages/Transactions/Index.vue resources/js/Pages/Activities/Index.vue resources/js/Pages/Users/Index.vue resources/js/Pages/Subscriptions/Show.vue
git commit -m "feat(phone): filter sheet on transactions, activities, users, subscription page"
```

---

### Task 7: Card rows — Players

**Files:**
- Modify: `resources/js/Pages/Players/Index.vue` (results area ~lines 446–575)

**Interfaces:**
- Consumes: `isPhone` (added in Task 3), existing `selected`, `toggleOne`, `players`, `perPage`, `archiveId`, `restoreId`, `forceId`, `formatMoney`, `Badge`, `Pagination`.

- [ ] **Step 1: Bulk bar also on phones**

Change `<div v-if="view === 'list' && selected.length" …>` (line ~448) to `<div v-if="(view === 'list' || isPhone) && selected.length" …>`.

- [ ] **Step 2: Add the card list before the grid view, and chain the views**

Insert just before `<!-- Grid view -->`:

```html
                <!-- Phones: one card per player (replaces both list and grid) -->
                <div v-if="isPhone" class="space-y-3 transition-opacity" :class="{ 'opacity-60': filtering }" :aria-busy="filtering">
                    <ul class="divide-y divide-slate-100 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:divide-slate-800 dark:bg-slate-900 dark:ring-slate-800">
                        <li v-for="player in players.data" :key="player.id" class="flex gap-3 px-4 py-3"
                            :class="selected.includes(player.id) ? 'bg-primary-50/50 dark:bg-primary-900/10' : ''">
                            <input type="checkbox" :checked="selected.includes(player.id)" :aria-label="t('select_row')" @change="toggleOne(player.id)"
                                class="mt-3 h-5 w-5 shrink-0 rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                            <Link :href="route('players.show', player.id)" class="flex min-w-0 flex-1 items-start gap-3">
                                <img v-if="player.picture_url" :src="player.picture_url" :alt="player.firstname" loading="lazy" class="h-11 w-11 shrink-0 rounded-xl object-cover ring-1 ring-slate-200 dark:ring-slate-700" />
                                <span v-else class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-primary-50 text-base font-bold text-primary-600 ring-1 ring-primary-100 dark:bg-primary-500/10 dark:text-primary-300 dark:ring-primary-500/20">
                                    {{ (player.lastname || player.firstname || '?').charAt(0).toUpperCase() }}
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm font-semibold text-slate-900 dark:text-slate-100">{{ player.fullname || `${player.lastname} ${player.firstname}` }}</span>
                                    <span class="block truncate font-mono text-xs text-slate-500 dark:text-slate-400">{{ player.membership_id }}</span>
                                    <span class="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400">
                                        <span>{{ player.category?.localized_name || player.category?.name || '-' }}</span>
                                        <Badge v-if="player.status" :label="player.status.localized_name || player.status.name" color="primary" />
                                        <Badge v-if="Number(player.missing_documents_count) > 0" :label="t('doc_missing_count', { count: Number(player.missing_documents_count) })" color="rose" />
                                    </span>
                                </span>
                            </Link>
                            <div class="flex shrink-0 flex-col items-end justify-between gap-1">
                                <span class="text-sm font-semibold tabular-nums" :class="player.total_debt > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300'">{{ formatMoney(player.total_debt || 0) }}</span>
                                <div class="flex items-center gap-1">
                                    <IconButton v-if="!player.archived" icon="trash" :label="t('delete')" variant="danger" plain size="sm" @click="archiveId = player.id" />
                                    <IconButton v-if="player.archived" icon="restore" :label="t('restore')" variant="success" plain size="sm" @click="restoreId = player.id" />
                                    <IconButton v-if="player.archived" icon="trash" :label="t('delete_permanently')" variant="danger" plain size="sm" @click="forceId = player.id" />
                                </div>
                            </div>
                        </li>
                        <li v-if="!players.data.length" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</li>
                    </ul>
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <label class="inline-flex items-center gap-2 text-sm text-slate-500 dark:text-slate-400">
                            <select v-model="perPage" class="rounded-lg border-slate-300 py-1 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700 dark:bg-slate-900">
                                <option value="">25</option>
                                <option v-for="n in [50, 100, 200]" :key="n" :value="String(n)">{{ n }}</option>
                            </select>
                            {{ t('per_page') }}
                        </label>
                        <Pagination :links="players" />
                    </div>
                </div>
```

Check `t('select_row')` exists: `grep '"select_row"' resources/js/i18n/en.json` (used in Transactions). Then change the grid container `<div v-if="view === 'grid'" …>` to `<div v-else-if="view === 'grid'" …>` and the table container `<div v-if="view === 'list'" …>` to `<div v-else …>` — they are siblings in that order, with only comments between them; if anything else sits between, move the card block so the three are adjacent.

- [ ] **Step 3: Build and check**

Run: `npm run build`. Task 9 probe 393 px `players` with `localStorage.players.view` set to `grid` and to `list`: both show cards, no sideways scroll; tick two cards → bulk bar appears; trash opens the archive confirm. 1440 px: list and grid views as before.

- [ ] **Step 4: Commit**

```bash
git add resources/js/Pages/Players/Index.vue
git commit -m "feat(phone): player cards on phones"
```

---

### Task 8: Card rows — Subscription page assignees + attendance agenda

**Files:**
- Modify: `resources/js/Pages/Subscriptions/Show.vue:341-392` (assignee table)
- Modify: `resources/js/Pages/Attendance/Partials/AgendaView.vue:54-85`

**Interfaces:**
- Consumes: `useIsPhone`; Subscriptions/Show existing `filteredList`, `formatMoney`, `statusLabel`, `paymentStatusColor`, `Badge`, `IconButton`; AgendaView existing `sessions`, `dayLabel`, `KIND_DOT`, `stateClass`, `summaryText`.

- [ ] **Step 1: Subscription page cards**

Import `useIsPhone` (`const isPhone = useIsPhone();`). The chain today is `<div v-if="!filteredList.length">` (empty message) → `<div v-else class="overflow-x-auto rounded-b-2xl">` (table, line 341). Insert the card list between them as `v-else-if="isPhone"`; the table div keeps its `v-else`:

```html
                <ul v-else-if="isPhone" class="divide-y divide-slate-100 dark:divide-slate-800">
                    <li v-for="ps in filteredList" :key="ps.id" class="px-4 py-3">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <Link :href="route('players.show', ps.player_id)" class="block truncate text-sm font-semibold text-primary-700 dark:text-primary-300">{{ ps.player?.fullname }}</Link>
                                <p class="truncate text-xs text-slate-500 dark:text-slate-400">
                                    <span class="font-mono">{{ ps.player?.membership_id }}</span> · {{ ps.player?.category?.localized_name || ps.player?.category?.name || '-' }}
                                </p>
                            </div>
                            <Badge :label="statusLabel('payment', ps.payment_status)" :color="paymentStatusColor(ps.payment_status)" />
                        </div>
                        <Badge v-if="ps.status_not_covered" :label="t('subscription_status_not_covered')" color="amber" class="mt-1" :title="t('subscription_status_not_covered_hint')" />
                        <dl class="mt-2 grid grid-cols-3 gap-2 text-xs">
                            <div><dt class="text-slate-500 dark:text-slate-400">{{ t('amount') }}</dt><dd class="font-medium tabular-nums text-slate-800 dark:text-slate-200">{{ formatMoney(ps.amount_owed) }}</dd></div>
                            <div><dt class="text-slate-500 dark:text-slate-400">{{ t('amount_paid') }}</dt><dd class="font-medium tabular-nums text-emerald-700 dark:text-emerald-300">{{ formatMoney(ps.amount_paid) }}</dd></div>
                            <div><dt class="text-slate-500 dark:text-slate-400">{{ t('remaining') }}</dt><dd class="font-semibold tabular-nums" :class="ps.remaining_amount > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-slate-500 dark:text-slate-400'">{{ formatMoney(ps.remaining_amount) }}</dd></div>
                        </dl>
                    </li>
                    <li class="flex flex-wrap justify-between gap-2 bg-slate-50 px-4 py-3 text-xs font-semibold text-slate-700 dark:bg-slate-950 dark:text-slate-200">
                        <span>{{ t('total') }} ({{ t('players_count_paren', { count: filteredList.length }) }})</span>
                        <span class="tabular-nums text-rose-700 dark:text-rose-300">{{ formatMoney(filteredList.reduce((s, ps) => s + parseFloat(ps.remaining_amount || 0), 0)) }}</span>
                    </li>
                </ul>
```

The `<dt>` keys `amount`, `amount_paid`, `remaining` are the table's own column keys.

- [ ] **Step 2: Agenda cards**

In `AgendaView.vue` import `useIsPhone` and add `const isPhone = useIsPhone();`. The chain today is `<p v-if="!sessions.length">` → `<div v-else class="overflow-x-auto rounded-xl …">` (table, line 54). Insert the card list between them as `v-else-if="isPhone"`; the table div keeps its `v-else`:

```html
            <ul v-else-if="isPhone" class="divide-y divide-slate-100 overflow-hidden rounded-xl bg-white ring-1 ring-slate-200 dark:divide-slate-800 dark:bg-slate-900 dark:ring-slate-800">
                <li v-for="s in sessions" :key="s.id" :class="{ 'text-slate-400 line-through': s.state === 'cancelled' }">
                    <Link :href="route('attendance.sessions.show', s.id)" class="flex min-h-14 items-start justify-between gap-3 px-4 py-3">
                        <span class="min-w-0">
                            <span class="block text-sm font-semibold capitalize text-primary-700 dark:text-primary-300">{{ dayLabel(s.date) }}</span>
                            <span class="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-slate-500 dark:text-slate-400">
                                <span dir="ltr">{{ s.start_time }}–{{ s.end_time }}</span>
                                <span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full" :class="KIND_DOT[s.kind]"></span>{{ t(`att.kind.${s.kind}`) }}</span>
                            </span>
                            <span class="mt-0.5 block truncate text-xs text-slate-600 dark:text-slate-300">{{ [s.categories.map((c) => c.name).join(' · '), s.group].filter(Boolean).join(' · ') }}</span>
                            <span v-if="s.title" class="block truncate text-xs text-slate-500 dark:text-slate-400">{{ s.title }}</span>
                        </span>
                        <span class="shrink-0 text-end text-xs">
                            <span class="block font-medium" :class="stateClass[s.state]">{{ t(`att.state.${s.state}`) }}</span>
                            <span class="block text-slate-500 dark:text-slate-400" :title="summaryText(s.summary)">{{ s.marked ? t('att.marked', { n: s.marked }) : '—' }}</span>
                        </span>
                    </Link>
                </li>
            </ul>
```

- [ ] **Step 3: Build and check**

Run: `npm run build`. Task 9 probe 393 px: one subscription page (cards, totals row), `attendance?view=agenda` or the agenda tab (cards link to sessions). 1440 px tables unchanged.

- [ ] **Step 4: Commit**

```bash
git add resources/js/Pages/Subscriptions/Show.vue resources/js/Pages/Attendance/Partials/AgendaView.vue
git commit -m "feat(phone): cards for subscription assignees and the attendance agenda"
```

---

### Task 9: Phone sweep, desktop regression, merge

**Files:**
- Create (scratch, not committed): `<scratchpad>/phone-sweep.mjs`

- [ ] **Step 1: Probe server + sweep script**

From the worktree root (copy `database/database.sqlite` to the scratchpad, never use the real one):

```bash
S=<scratchpad>
cp database/database.sqlite "$S/probe.sqlite"
export DB_DATABASE="$S/probe.sqlite" APP_CONFIG_CACHE="$S/nocache.php" APP_URL=http://127.0.0.1:8799
php artisan tinker --execute='$u = App\Models\User::orderBy("id")->first(); $u->password = bcrypt("probe-2026"); $u->save(); echo $u->username;'
php artisan serve --no-reload --host=127.0.0.1 --port=8799 &
```

`$S/phone-sweep.mjs` (import Playwright by absolute file URL of the worktree's `node_modules/playwright/index.mjs`; run with `MSYS_NO_PATHCONV=1` under Git Bash):

```js
import { chromium } from 'file:///D:/<worktree>/node_modules/playwright/index.mjs';
const base = 'http://127.0.0.1:8799';
const [user, pages] = [process.argv[2], process.argv.slice(3)];
const browser = await chromium.launch();
for (const width of [360, 393, 1440]) {
    const phone = width < 768;
    const ctx = await browser.newContext({ viewport: { width, height: 850 }, isMobile: phone, hasTouch: phone, deviceScaleFactor: 2 });
    const page = await ctx.newPage();
    await page.goto(base + '/login');
    await page.fill('#username', user); await page.fill('#password', 'probe-2026');
    await Promise.all([page.waitForURL((u) => !u.pathname.startsWith('/login')), page.press('#password', 'Enter')]);
    for (const p of pages) {
        for (const view of ['list', 'grid']) {
            await page.evaluate((v) => localStorage.setItem('players.view', v), view);
            await page.goto(`${base}/${p}`, { waitUntil: 'networkidle' });
            const r = await page.evaluate(() => ({
                inner: innerWidth, scroll: document.documentElement.scrollWidth,
                // The tab bar is the only nav holding a link to /dashboard as a direct tab.
                tabBar: !!document.querySelector('nav.fixed a[href$="/dashboard"]'),
            }));
            const ok = r.inner === width && r.scroll === width && r.tabBar === (width < 768);
            console.log(ok ? 'OK  ' : 'FAIL', width, p, view, JSON.stringify(r));
            await page.screenshot({ path: `${process.env.SHOTS}/${width}-${p.replace(/\W/g, '_')}-${view}.png` });
            if (p !== 'players') break;
        }
    }
    await ctx.close();
}
await browser.close();
```

Run: `SHOTS=$S node $S/phone-sweep.mjs <username> dashboard players transactions subscriptions/<id> attendance attendance/stats attendance/sessions/<id> activities users equipment/catalogs equipment/catalogs/<id> purchase-orders/<id> payment-orders/<id> mail/<id> transactions/<id>`
Expected: every line `OK` (tab bar present below 768 px, absent at 1440 px, no sideways scroll).

- [ ] **Step 2: Look at the screenshots**

Open the 393 px shots: no clipped title, "⋯" and filter button visible, cards readable, tab bar not covering the last card (scroll to bottom on one long list and screenshot again). Open the 1440 px shots next to `git stash`-free baselines taken from `main` with the same script before merging: headers, filter rows, tables identical except the documented primary-position change.

- [ ] **Step 3: Role without Transactions**

Make a probe role with players + attendance view only (tinker on the probe DB), log in as a user with it, load `dashboard` at 393 px: tab bar shows Dashboard · Players · Attendance · Menu.

- [ ] **Step 4: Tests**

Run: `npm run test:js` → all pass. Run: `npm run i18n:check` → pass. Run the PHP suite once (no parallel runs): `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit` → green (frontend-only change; this guards page rendering tests).

- [ ] **Step 5: Stop the probe server, delete the probe DB**

PowerShell: `$p = (Get-NetTCPConnection -LocalPort 8799 -State Listen).OwningProcess; taskkill /PID $p /T /F`; delete `$S/probe.sqlite`.

- [ ] **Step 6: Merge; push only when the owner says so**

Use `superpowers:finishing-a-development-branch`. Before any push: `git fetch && git log --oneline origin/main..main` shows only this plan's commits and `main` tip is the verified merge. Then ask the owner; on yes, `git push origin main`.
