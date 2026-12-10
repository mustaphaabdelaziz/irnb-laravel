# Phone layout + installable app — design

Date: 2026-12-10. Owner decisions recorded in the brainstorm on that day.

## Why

After the move to Hostinger (irnb.asiremsport.com), the owner opened the app on a phone
and found it hard to use. Two causes:

1. **A real bug (fixed, part of this work):** grids with only `sm:grid-cols-*` got one
   implicit `auto` column on phones, sized to the widest unwrapped text. In the players
   Grid view a long name made the column 439 px in a 361 px box; the page grew wider than
   the screen and the off-screen RTL sidebar showed as a ~64 px strip over the content.
   The chosen view is kept in `localStorage` (`players.view`), so the page stayed broken.
   Fix: one base rule in `resources/css/app.css` — every `.grid` gets
   `grid-template-columns: minmax(0, 1fr)`; any `grid-cols-*` utility still overrides it.
   This covers ~120 grids at once. Verified at 393 px (page 393 wide, sidebar hidden) and
   1440 px (players grid still 4 columns).
2. **Desktop-first screens:** 7 header buttons in one row squeeze the title to "Pl...",
   8 filters share one row (~40 px each, labels gone), lists are tables up to 1 208 px wide.

## Phases

| Phase | What | Ships as |
|---|---|---|
| 0 | Grid fix (done, above) | web + desktop |
| 1 | Phone layout: tab bar, action sheet, filter sheet, card rows | web + desktop |
| 2 | Installable web app from the Hostinger site, phones **and** computers, with a shareable install link | web only |

## Phase 1 — phone layout

**Phone = viewport below 768 px** (`md`). Tablets and desktop keep today's layout. A
composable `useIsPhone()` (matchMedia `(min-width: 768px)`, module-scoped ref, same pattern
as `isLg` in `useSidebarState.js`) lets components render *either* the phone or the desktop
version with `v-if`, never both: DOM volume is the app's known performance cost.

### 1.1 Bottom tab bar — `Components/MobileTabBar.vue`

- Mounted in `Layouts/AppShell.vue`, rendered only when `useIsPhone()` is true.
- Fixed set (owner choice): Dashboard · Players · Attendance · Transactions · Menu.
- Items come from `useNavigation()` by href, so permission filtering is the sidebar's:
  a tab whose page the role cannot open is dropped. Dashboard and Menu always show.
- Menu opens the existing drawer (`mobileMenuOpen`).
- Active tab: same prefix/match rules the sidebar uses.
- `position: fixed; bottom: 0`, padding `env(safe-area-inset-bottom)`, `print:hidden`.
  The main column gets matching bottom padding on phones so nothing hides behind it.
- Labels short and translated (ar/fr/en); icon above label; each tab ≥ 44 px tall.

### 1.2 `Components/BottomSheet.vue`

- Built on native `<dialog>` + `showModal()` like `Components/Modal.vue`: Esc, focus trap
  and backdrop come from the browser.
- Anchored to the bottom, full width, rounded top, max height 85 vh, inner scroll,
  safe-area bottom padding. Closes on backdrop tap and on a ✕ button.
- Props: `show`, `title`. Slots: default (body), `footer`. Emits `close`.

### 1.3 Page actions — `Components/PageActions.vue`

- Slots: `primary` (main action, e.g. "+ New player") and default (the rest).
- Desktop: renders both slots inline exactly as today.
- Phone: renders `primary` + a "⋯" button; "⋯" opens a `BottomSheet` holding the default
  slot.
- The sheet `provide`s an `actionSheet` key. `IconButton` and `ExportMenu` `inject` it and,
  inside the sheet, render as full-width rows: icon + full label, ≥ 44 px tall. ExportMenu's
  formats show as indented sub-rows instead of a dropdown. Existing `Dropdown` "more" menus
  on these pages (e.g. players `xl:hidden` menu) are folded into the same slot.
- Applied to every page with 4+ header buttons: Players/Index, Attendance/Stats,
  Attendance/Index, Attendance/Session, Subscriptions/Show, Transactions/Show,
  PurchaseOrders/Show, PaymentOrders/Show, Equipment/Catalog/Index,
  Equipment/Catalog/Show, Mail/Show.

### 1.4 Filters — `Components/FilterBar.vue`

- Slots: `search` and default (the filters). Props: `activeCount`. Emits `clear`.
- Desktop: renders both inline as today (the page keeps its current classes).
- Phone: search stays visible; beside it a "Filters (n)" button (n = `activeCount`, hidden
  when 0) opens a `BottomSheet` with the filters stacked full width, labels visible.
  Footer: "Clear" (emits `clear`) and "Show results" (closes; filters already apply live).
- The sheet `provide`s `filterSheet`; `MultiSelectFilter` injects it and opens its option
  list inline (static, pushes content down) instead of `absolute`, so the sheet's scroll
  box cannot clip it.
- Applied to: Players/Index, Transactions/Index, Subscriptions/Show, Users/Index,
  Activities/Index. (Equipment/Catalog/Index dropped while planning: one filter plus
  search already fit a phone.)

### 1.5 Card rows on phone

Each page renders `v-if="isPhone"` a card list, `v-else` the existing table. Same data,
same actions, no new requests.

| Page | Card shows | Tap |
|---|---|---|
| Players/Index | photo or initial, `fullname`, membership ID, category, status badge, debt (rose/emerald), select checkbox (bulk actions keep working), archive/restore/delete icons | opens player |
| Transactions/Index | already has phone cards (found while planning) — re-checked only | — |
| Subscriptions/Show (assignees) | player name, ID, category, owed / paid / remaining, status (the table has no pay action, so neither does the card) | opens player |
| Attendance sessions list (`Partials/AgendaView.vue`) | date + time, category/group, attendance rate | opens session |

On phones the players List/Grid toggle is hidden: cards replace both views.

### 1.6 Out of scope (phase 1)

Forms (they stack once the grid fix is in), dashboard charts, other tables (they keep
their horizontal scroll).

## Phase 2 — installable web app (phones and computers)

Goal: from the browser, "Install app" / "Add to Home Screen" puts the club's icon on the
phone home screen or the computer's Start menu / desktop; it opens in its own window with
no address bar.

- **Manifest** — route `GET /manifest.webmanifest`, built from the club identity
  (`useClubIdentity` data on the server: name, short name, theme colour). `display:
  standalone`, `start_url: /dashboard`, `scope: /`, `dir`/`lang` from the club locale.
  One subdomain per club, so each club installs as its own app.
- **Icons** — 192 and 512 px PNG (+ maskable 512) generated from the club logo with GD and
  cached in `storage`; fallback the ASIREM mark. Linked from `app.blade.php` along with
  the existing `apple-touch-icon` / `theme-color`.
- **Service worker** — `public/sw.js`, scope `/`:
  - `/build/assets/*` (hashed): cache-first.
  - pages, Inertia requests, API, media: network-only, never cached (club data stays on
    the server, shared phones keep nothing).
  - navigation while offline: a small self-contained offline page ("No connection —
    try again"), no CDN (offline-only-resources rule).
  - new deploy: new asset hashes; old cache entries dropped on `activate`.
- **Registration** — only on the web: skipped when the Inertia shared prop `isDesktop`
  is true (NativePHP).
- **Install link — `/install`** (the link the club shares with its staff):
  - A public page (no login needed, so the link works before signing in) showing the club
    logo and name, one big "Install app" button, and below it short steps for the
    device it detects: Android, iPhone/iPad, Windows/Mac (Chrome or Edge).
  - A QR code of the same link (generated server-side with the existing `mpdf/qrcode`
    package, inline SVG, no remote service), so a computer screen can hand the app to a
    phone in one scan.
  - Already installed (`display-mode: standalone`): the page says so and offers
    "Open the app" (`/dashboard`).
  - Settings → General shows the link with a copy button and the QR code.
  - Desktop app (`isDesktop`): the page and the Settings block are hidden; the desktop
    app is installed from its own installer.
- **Install button** — also in the user menu, "Install app":
  - Chrome / Edge / Brave on Android, Windows, macOS: uses the captured
    `beforeinstallprompt` event; hidden once installed (`display-mode: standalone`).
  - iPhone / iPad Safari: no prompt API; the button opens a short how-to sheet
    (Share → Add to Home Screen).
- **Standalone polish** — safe-area insets (notch, home bar) on top bar and tab bar.
- **Help Center** — one article (ar/fr/en): installing on Android, iPhone, Windows/Mac.
- Requires HTTPS — live site already has it.

## Not in this work

- A new NativePHP desktop installer build. Phase 0–1 changes reach the desktop app with
  its next regular build (a narrow window below 768 px then gets the phone layout, same
  as the web); phase 2 is web-only.

## Testing

- Playwright phone probe (Chromium mobile emulation, 360 and 393 px, RTL Arabic and LTR
  English), on every page touched:
  - `documentElement.scrollWidth === innerWidth` (no sideways scroll; mobile emulation
    reports overflow as `innerWidth` > viewport);
  - tab bar visible, correct tabs for a role without Transactions;
  - action sheet and filter sheet open, act, close; multi-select opens inline in the sheet;
  - players cards: select + bulk action works.
- Desktop 1440 px: same pages unchanged (header row, inline filters, tables).
- `npm run i18n:check` for new keys (ar/fr/en).
- Phase 2: Lighthouse-style checks by hand — manifest valid, icons load, SW registered on
  web, not registered with `isDesktop`; offline navigation shows the offline page.
- Help Center screenshots that show changed headers are re-captured.
- PHP tests: manifest route (name, icons, standalone), icon generation fallback,
  `/install` reachable without login and hidden on desktop, QR code present.
