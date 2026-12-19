# Player batch (Dec 2026): photo document, academic year + institutions, parents status, payments statement, change owed

Date: 2026-12-18 · Status: approved by the owner in chat, awaiting spec review

Six owner notes from testing `/players/:id`, grouped into five packages. Each package gets
its own plan, branch and merge. Order: P1 → P5 (smallest and most urgent first).

## Owner notes (2026-12-18, verbatim intent)

1. Print all payments in one receipt ticket, even partial ones, with the choice of printing
   each payment alone or several together. Clarified: *several subscriptions' payments on
   one ticket*.
2. "Why can't I edit this reception of photo? Several players, old in the system."
3. Academic progress: a managed institution list (wilaya, city, address); the city shows
   with its name; used in the academic form.
4. Academic progress: when editing a year, the year itself must be editable.
5. Player form: a family-status section, to see the player's social situation.
6. Paying a subscription without change: track the change the club owes the player and
   give it back later. Not a donation.

## Owner decisions (2026-12-18)

| Question | Answer |
|---|---|
| Combined ticket: how to choose | **Tick subscriptions** on the player page (all ticked by default) + one print button |
| Combined ticket: log + verify code | **No**: a plain statement (كشف الدفعات), not a receipt |
| Photo doc with a profile picture | **Picture still counts, but always editable**; copies < required → incomplete |
| Old free-text institution names | **Auto-create one institution per distinct name and link** |
| Where institutions are managed | **Own App Configuration list + quick add from the academic form** |
| Institution fields | **Name, type, wilaya, city, address** |
| Family fields | **Parents status only**: father alive/deceased, mother alive/deceased, parents married/divorced/separated |
| Where parents status shows | **Player form + player page + players-list filter** |
| Change: how cash is recorded | **Full cash enters the caisse**; the change part is recorded as owed to the player |
| Surplus choice in payment form | **Change owed / Donation, default change owed** |
| Settling change owed | **Give cash back, or use it to pay a debt of the same player** |

## Current state (2026-12-18, main `a15a2d71`)

- **Receipts.** `ReceiptController@ticket` (80 mm, mPDF `streamRoll`) prints one
  transaction, or its whole `payment_group` (`Transaction::receiptLines()`). A group exists
  only when one hand-over of money was split (`PlayerPaymentRecorder` subscription +
  surplus donation, or `group()` over several subscriptions). Partial payments made on
  different days never share a group. Every print is logged (`ReceiptPrinter`, verify code).
  The subscriptions card on `Players/Show.vue` (≈579-656) has no print button; the
  transaction history card has a per-transaction ticket button.
- **Photo document.** `DocumentChecklist::evaluate()` returns `received_scanned` for
  `DocumentType::PHOTO` as soon as `players.picture_url` is non-empty, before looking at the
  document row (SQL twins: `missingRowsSql`, `requiredTypeSql`, `expiringTypeSql`,
  `expiringSoonSql`). In `PlayerDocumentsCard.vue` (87-98), `settledByPicture()` hides
  Receive and Exempt; with no row, Renew/Upload/Unreceive are hidden too → **no button at
  all**. Old and imported players have a picture (sometimes a dead legacy path) and no Photo
  row on their registration, hence "can't edit". Nothing server-side blocks it.
- **Academic.** `player_academic_years`: `academic_year` (start year), `education_level`,
  `institution` (free text), `field_of_study`; unique `(player_id, academic_year)`. Records
  (T1-T3) hang off `player_academic_year_id`. The year is locked on purpose:
  `AcademicYearModal.vue` has no year field, `UpdateAcademicYearRequest` omits it,
  `PlayerAcademicYearTest` asserts it cannot change, `AcademicGradeModal.vue` disables the
  year select when editing.
- **Geo.** Wilayas in `country_states`; the player form gets communes from
  `PlayerController::algeriaGeo()` (JSON file, keyed by wilaya id), with free text when a
  wilaya has no list.
- **Config lists.** One resource controller + `Settings/*.vue` page + permission module per
  list. Suppliers is the latest template (migration, grant migration for system roles,
  model, controller, route, `config/permissions.php`, `Role::MODULE_GROUPS`/`MODULES`,
  `config/activity.php`, `useNavigation.js`, page, i18n, test).
- **Family.** Only `father` and `grandfather` names and one emergency contact.
- **Surplus.** `PlayerPaymentRecorder::subscription()` / `group()` / `debt()` turn any
  amount above what is due into a `donation` income in the same `payment_group`. No concept
  of the club owing a player anything.

---

## P1 — Photo document fix + editable academic year

### Photo document

- `PlayerDocumentsCard.vue`: remove the `settledByPicture` condition from `canReceive` and
  `canExempt`. With a picture and no row the user sees **Mark received** and **Exempt**; once
  a row exists, the normal Renew / Upload / Unreceive buttons.
- The hint `doc_photo_hint` stays, reworded: the profile picture counts as received; record
  the paper copies here.
- `DocumentChecklist::evaluate()` for PHOTO:
  - picture and **no row** → `received_scanned` (unchanged: old players do not turn red);
  - picture and a row in state `received` → evaluate the row normally (so
    `copies_received` < `copies_required` → `incomplete`);
  - picture and an `exempt` row → `exempt`;
  - no picture → unchanged.
- Same rule in the SQL twins so lists, counts and the missing-documents print agree with
  the card.
- Rows with `branch_registration_id = NULL` stay as they are (out of scope); the new
  receive creates a row for the registration on screen.

### Editable academic year

- `AcademicYearModal.vue`: add a year select (same options as the grade modal: last 12
  years + the player's years + the current one), showing `YYYY/YYYY+1`.
- `UpdateAcademicYearRequest`: accept `academic_year` (integer 1990-2100,
  `Rule::unique('player_academic_years')->where('player_id', …)->ignore($year)`), message
  "This player already has the year X/X+1".
- Trimesters move with the row (FK on the row id). No merge of two years.
- Invert the `PlayerAcademicYearTest` case that asserts the year stays fixed; update the
  request docblock.

## P2 — Institutions list

### Data

- New table `institutions`: `id`, `name` (string 255), `type` (string 20, nullable:
  `primary`, `middle`, `secondary`, `university`, `vocational`), `wilaya_id` (FK
  `country_states`, nullable, nullOnDelete), `city` (nullable string), `address` (nullable
  string), timestamps. Unique on folded name + city is not enforced (same name can exist
  in two cities); the form warns on an exact name+city duplicate.
- `player_academic_years.institution_id` (FK, nullable, nullOnDelete).
- Data migration: for each distinct trimmed non-empty `institution` text, create one
  institution (name only, type guessed from the most common `education_level` of its
  years, else null) and set `institution_id` on those years. The `institution` text column
  stays as a read-only fallback for now (not shown when `institution_id` is set).

### Management

- App Configuration list **Institutions** (المؤسسات التعليمية), own `institutions` right,
  following the Suppliers template (all 12 files). Columns: name, type, wilaya, city,
  address, number of academic years using it. Delete refused while used (Venue rule).
  Search uses `whereFolded`.
- Form: name, type, wilaya (SearchableSelect), city (commune list for the wilaya, free text
  otherwise, reset on wilaya change: same component logic as `PlayerForm.vue`), address.
  Geo lists from `PlayerController::algeriaGeo()` moved to a small shared helper.

### Use in the academic form

- `AcademicYearModal.vue` and `AcademicGradeModal.vue` (new-year fields): the institution
  TextInput becomes a SearchableSelect labelled `Name — City`; institutions whose type
  matches the year's education level are listed first.
- **+ New** next to the select opens a quick-add modal (same fields), allowed with
  `institutions` → add; the new institution is selected on save.
- Requests validate `institution_id` (exists). The player Show page receives a slim
  institutions list (id, name, city, type) only when the academic section is visible.
- Display (`AcademicSection.vue`, `academic-report` and `academic-results` PDFs):
  `Name (City)`, falling back to the old text.

## P3 — Parents status

- Player columns (nullable strings): `father_status` (`alive`/`deceased`),
  `mother_status` (`alive`/`deceased`), `parents_status`
  (`married`/`divorced`/`separated`). Null = not filled.
- `PlayerForm.vue`: new card **Family situation** (الوضعية العائلية) after Basic info, three
  selects with an empty option. Store/Update requests validate `in:` lists.
- `Players/Show.vue`: a small **FamilySection** partial; shows nothing-filled state with a
  link to edit. Badge "orphan" (يتيم) when either parent is deceased.
- Players list: filter **Family situation** with options *orphan of father*, *orphan of
  mother*, *orphan (any)*, *parents divorced or separated*. Remembered like the other filters.
- Not added to prints (owner did not ask).

## P4 — Payments statement (several subscriptions, one ticket)

- Subscriptions card on `Players/Show.vue`: a checkbox per subscription row (phone cards
  too), all ticked on load, a "select all" box, and an icon button **Print payments**
  (`print` icon) shown with `transactions` → view. Disabled when nothing is ticked.
- Route `GET players/{player}/payments-statement?subs[]=…` → controller renders
  `pdf/payments-statement-ticket.blade.php` with `PdfService::streamRoll()` (80 mm, RTL by
  locale, same header as the ticket: club identity, player name, membership id, date).
- Content, per ticked subscription: label, season, amount due (`net_owed`, exempt shown as
  exempt), then each non-archived, non-cancelled payment (`PlayerSubscription::payments()`)
  in date order: date, amount, method; then paid and remaining. Footer: total paid, total
  remaining, printed by, printed at.
- Title **كشف الدفعات** / Relevé des paiements / Payments statement, with the line "not a
  receipt". **No** `ReceiptPrinter` log, no verify code, no ORIGINAL/DUPLICATA.
- Subscription ids not belonging to the player → 404. Same money gate as the rest of the
  player finance card (Transactions → view, as for the per-payment ticket).
- Per-payment tickets in the transaction history stay unchanged.

## P5 — Change owed to the player

### Data

- New table `player_change_owed`: `id`, `player_id`, `amount` (decimal), `settled_amount`
  (decimal, default 0), `source_transaction_id` (the `change_owed` income line),
  `payment_group` (uuid), `status` (`open`/`settled`/`cancelled`), timestamps. Remaining =
  amount − settled.
- New table `player_change_settlements`: `id`, `player_change_owed_id`, `kind`
  (`cash_back`/`applied`), `amount`, `transaction_id` (the expense line), `applied_transaction_id`
  (the subscription/debt payment, for `applied`), `user_id`, timestamps.
- New system transaction category slugs (mapped in `LegacyFinanceCategory` and
  `TransactionTitle`): `change_owed` (income), `change_returned` (expense), `change_applied`
  (expense).
- `players.change_owed` cached column (sum of open remainders), recomputed next to
  `outstanding_debt`.

### Recording

- Payment form (`Players/Show.vue` modal): when the amount exceeds what is due, the amber
  line becomes a choice: **(•) Change owed to the player ( ) Donation**, default change
  owed. Same choice for single subscription, several subscriptions and debt payment.
  Category *donation* (pure gift) unchanged.
- `PlayerTransactionController@store` takes `surplus_mode` (`change`|`donation`, default
  `change`). `PlayerPaymentRecorder` subscription/group/debt: with `change`, the surplus is
  an income `change_owed` line in the same caisse and `payment_group`, plus a
  `player_change_owed` row. Full cash is in the caisse.
- Receipt ticket and A4 receipt of the group show "Change owed to you: X".

### Settling

- Player page, next to the debt card: **Club owes the player: X** (only when > 0), with
  two actions (Finance → add):
  - **Give back**: amount (≤ remaining), caisse (default register) → expense
    `change_returned`; settlement `cash_back`.
  - **Use for payment**: pick the player's open subscriptions/debts (same payable picker as
    the payment form), amount (≤ remaining and ≤ due) → subscription/debt payment income +
    `change_applied` expense of the same amount, same caisse, same `payment_group`, payment
    method "change owed". Net cash zero. Settlement `applied`.
- A small list of open/settled change lines with their settlements in the player finance
  card (date, amount, remaining, how settled).

### Cancel and stats

- Cancelling the source payment group cancels the `change_owed` row only while nothing is
  settled; otherwise the cancel is refused with a message (cancel the settlements first).
- Cancelling a `change_returned` / `change_applied` transaction (or the applied payment)
  removes its settlement and reopens the remainder.
- `change_owed`, `change_returned` and `change_applied` are **excluded from revenue and
  expense KPIs** (dashboard, stats, reports center, literary/financial reports) but count in
  caisse balances and the transactions list.
- A **Change owed** report line in the Reports center: players with open change, total.

## Cross-cutting

- i18n in ar/fr/en for every new key; flat dotted keys; `npm run i18n:check`.
- Help Center: update the player documents, academic, player form and payment articles
  (ar + fr/en twins); new screenshots where the screen changes.
- Phone layout: checkboxes and new cards work in `PhoneCardList`.
- Migrations must be desktop-safe (no seeding; grant migration for the new
  `institutions` right; data migration idempotent).
- Each package: feature tests first (TDD), full suite green before merge.

## Out of scope

- Mother's name, guardian, parents' jobs, siblings, social level, housing.
- Photo document rows stored without a registration.
- Merging two academic years into one.
- Refunding change by bank transfer or any method other than cash/apply.
