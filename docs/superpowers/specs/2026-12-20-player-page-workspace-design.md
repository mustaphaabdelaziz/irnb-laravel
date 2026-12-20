# Player page: player panel + workspaces

Date: 2026-12-20 · Status: design approved by the owner, spec under review
Mockup: [2026-12-20-player-page-mockup.html](2026-12-20-player-page-mockup.html) (open in a browser; switch computer / tablet / phone at the top)

## Problem

`/players/{id}` (`resources/js/Pages/Players/Show.vue`, 1,118 lines) stacks about 12 blocks in one column: personal info, debt + actions, change owed, family, studies, attendance, matches, handouts, documents, subscriptions, transactions, equipment. Every role scrolls past the others' blocks: the treasurer past family and attendance to reach payments, the coach past money to reach attendance. On a phone the page is many screens long, and the player's identity scrolls away.

## Goal

Less scrolling and less hunting, without adding clicks for the common visits:

- who the player is, and whether something needs doing, is visible at once;
- each role reaches its block in one tap;
- the page works on computer, tablet and phone.

## Owner decisions (2026-12-19/20)

1. Not "tabs for their own sake": the best layout. Chosen: **player panel + overview + focused workspaces** (option 1, refined).
2. The mockup is approved as shown, including the **recent-activity feed** (built last, phase 3).

## Design

### 1. Player panel (always visible)

**Computer (≥ xl, 1280 px):** a column on the start side (right in Arabic), about 280 px wide, `position: sticky` while the workspace scrolls. It holds, top to bottom:

- photo, full name (`Player::fullname`), membership ID of the shown branch, age;
- chips: status, branch · category; the branch switch (today's `BranchSwitch`) when the player has several registrations;
- debt (red when > 0), only with money access (same gate as today's `canSeeMoney`);
- actions: «دفعة» (primary, money only), edit (pencil), «⋯» menu (member card, delete; and any other one-off action of today's actions card);
- medical alert box when `health_medical_conditions` or a blood group is set;
- key facts: birthdate, player phone and the first parent / emergency phone (both with WhatsApp), branches, studies line for students.

**Tablet and small computer (< xl):** the same panel becomes a compact header above the tabs. Identity and chips on one side; debt and the actions on the other. The facts list and the medical box are not shown there; the medical alert becomes a chip («⚠ ربو») next to the other alert chips. The full facts live in the Overview and Profile tabs.

**Phone:** compact header: photo 48 px, name, ID · age, chips (status, branch · category, alert chips), and one row with the debt and «دفعة» / ✎ / ⋯. The header scrolls away; the tab bar stays.

### 2. Tabs (workspaces)

A tab bar heads the workspace. On computer it sits above the content; on tablet and phone it is `sticky` at the top of the scroll area, scrolls sideways, keeps the active tab in view, and shows a fade on the edge where more tabs hide. No swiping between tabs: charts and wide tables already scroll sideways.

| Key | Label (ar) | Shown when | Badge | Content (today's blocks moved, not rebuilt) |
|---|---|---|---|---|
| `overview` | نظرة عامة | always | — | new, see §3 |
| `money` | المالية | money access | debt amount, red, when > 0 | debt summary, `ChangeOwedCard`, subscriptions (assign, manual debt, statement print), transaction history |
| `attendance` | الحضور | attendance → view or games → view | 30-day attendance %, green; amber when `AtRisk` flags the player | `AttendanceSection` (with injuries), `MatchesSection` |
| `documents` | الوثائق | documents → view | missing count, amber, hidden at 0 | `PlayerDocumentsCard` of the shown branch |
| `studies` | الدراسة | player is a student | — | `AcademicSection` |
| `equipment` | المعدات | the player has rentals, or handouts → view | items not returned, hidden at 0 | equipment card, `HandoutsSection` |
| `profile` | الملف الشخصي | always | — | full personal info, `RegistrationsSection` (status and category history), `FamilySection`, emergency contacts, medical notes |

Order is the table's order. A tab the user may not see is not drawn, and its data is not sent (the money gate and the per-module rights stay exactly as today).

Accessibility: WAI-ARIA tabs pattern (`role="tablist"`, `tab`, `tabpanel`, `aria-selected`, `aria-controls`), arrow keys move between tabs, Home/End, focus ring visible. Labels come from i18n (ar/fr/en).

### 3. Overview tab (default)

**«يحتاج انتباهك» (needs your attention):** a short list of what calls for action. Each line says what and since when, and ends with a link that opens its tab. The box is hidden when the list is empty. Items, each only with the right that owns it:

| Item | Condition | Opens |
|---|---|---|
| Debt | total debt > 0; text names the oldest unpaid subscription and since when | `money` |
| Change owed to the player | change ledger balance > 0 | `money` |
| Missing documents | required documents not received in the shown branch; text lists up to 3 names | `documents` |
| Equipment | rentals not returned, overdue ones first | `equipment` |
| Attendance alert | the player is flagged by `AtRisk`, the club's own alert rules (score under the minimum, or unexcused absences in a row) | `attendance` |
| Injury | an open injury spell (attendance marks, `InjurySpells`, main branch; the note gives the body part) | `attendance` |

Red for money, amber for documents / attendance / injury, grey for equipment (as in the mockup).

**Tiles (up to 4, each only with its right):** debt + last payment date; attendance 30 days (% + bar); documents received / required (+ bar); matches this season (+ goals). Four in a row on computer, two by two on tablet and phone.

**Recent activity (phase 3):** the last 10 events in date order, newest first: payments, absences and late arrivals, documents received, status / category changes, equipment out and returned. Each line: date, icon, one sentence, who did it when known. Every event type is filtered by its own right (no payment lines without money access). «المزيد» loads 10 more.

The overview reads from one new prop, `overview`, built by a new `App\Services\Players\PlayerOverview` service, so the overview never needs the heavy blocks' data.

### 4. URL, redirects and links

- The active tab is in the query string: `/players/12?tab=money`. Unknown, missing or forbidden values mean `overview`.
- Switching tabs updates the URL with a history *replace* (no new history entry per click, no server visit). Reload keeps the tab; Back from another page returns to the tab the user left.
- **Redirects keep the user where they were.** Every server redirect to `players.show` (about 10 today: payments, payment edits and removal, change owed, status changes, edits, merge…) names its tab, e.g. `route('players.show', [$player, 'tab' => 'money'])`. Edit-player and merge return to `overview`.
- **Deep links open the right tab.** Links into the player page from elsewhere (about 46 in the Vue pages, plus `ActivitySubjectLink` and `MailSources`) pass the tab that matches their context: subscription and transaction pages → `money`; attendance alerts, absence letters, sessions → `attendance`; missing-documents report → `documents`; equipment pages → `equipment`. Links with no clear context open `overview`.

### 5. Inside the workspaces

- Contextual actions move into their tab: «تعيين اشتراك», manual debt and statement print in `money`; attendance report print in `attendance`; academic report in `studies`; document receipt in `documents`. «دفعة» stays in the panel too, because it is the page's main action.
- **Latest 10, then «عرض الكل (N)».** The transaction history shows the 10 newest rows and a button that reveals the rest in place (phase 2). Same rule for any list in a tab that grows past 10 rows.
- Phones keep today's card lists (`PhoneCardList`) inside each tab.

### 6. Loading (phase 2)

Today the page loads every block's data on each visit. With tabs:

- The server always sends the panel, the `overview` prop and the data of the **requested** tab (`?tab=`).
- The other tabs' data are `Inertia::optional(...)` props, fetched with `router.reload({ only: [...] })` the first time their tab opens, with a skeleton while loading. They stay loaded for the rest of the visit.
- The attendance block already fetches its own data after paint; it keeps doing so.

This should make the player page noticeably lighter, which matters most on the slow desktop PC.

## Phases

| Phase | Content | Ships alone? |
|---|---|---|
| **P1: layout** | panel (3 layouts), tab bar, blocks moved into tabs, overview to-do + tiles (`PlayerOverview`), `?tab=` URL, redirects and deep links name their tab, i18n ar/fr/en, Help Center articles and shots updated | yes |
| **P2: lighter** | per-tab lazy data (`Inertia::optional`), «عرض الكل» on long lists, skeletons | yes |
| **P3: activity feed** | `PlayerActivityFeed` service + overview block + «المزيد» | yes |

## Help Center

13 articles show this page (`players/player-page`, `players/documents`, `players/edit-player`, `players/branch-registrations`, `players/status-history`, `subscriptions/take-payment`, `subscriptions/fix-payment`, `subscriptions/previous-debt`, `subscriptions/receipts`, `finance/transaction-history`, `attendance/alerts-injuries`, `attendance/training-groups`, `competitions/statistics`). Their steps change from "scroll down to «…»" to "open the «…» tab", in ar/fr/en. The 32 shots on `/players/{id}` move to `?tab=` URLs and are retaken in the 3 languages. Existing `data-help` anchors stay on the same elements; the panel, tab bar and each tab get new anchors (`player-panel`, `player-tabs-bar`, `player-tab-<key>`, `player-todo`, `player-tiles`).

## Tests

- **Feature:** `overview` prop per permission set. Without money access it holds no debt, change or payment data (money gate). Without documents / attendance / equipment rights, their items and tiles are absent. To-do conditions as in §3.
- **Feature:** the requested tab's props are sent and the others are not (P2); a forbidden `?tab=` falls back to overview without leaking its data.
- **Feature:** each redirect to the player page names the expected tab.
- **JS unit:** tab resolution (`resolveTab(requested, visibleTabs)`), badge rules.
- **Browser (Playwright):** computer / tablet / phone; light and dark; keyboard on the tab bar; deep link `?tab=money` lands on money; a payment from the money tab returns to money; no page errors.

## Out of scope

- Other pages' layouts.
- New data: every block shows what it shows today (only the overview, its to-do and the activity feed are new).
- Remembering each user's last tab: the default stays the overview; links and redirects carry the tab instead.
- The desktop app build (done separately when the owner asks).
