# Coach fees (honoraires) — design

Date: 2026-12-14. Status: approved by the owner, three phases (P1 → P2 → P3), one branch and one plan per phase.

## Goal

Track which coach ran each training session, compute what each paid coach earned
(sessions where they were present × price per session, plus adjustments), pay them
partly or fully against expenses, show what the club still owes, and print it.

Owner example: كربوع وليد coaches Swimming · Senior, two sessions a week. Earned for
any date range = sessions held with him present × his price. A cancelled session or a
session he missed earns nothing.

## What exists today (2026-12-14)

- `training_sessions` are generated from the weekly plan (`training_schedules`:
  branch, category, group, weekday, times, valid from/to) by
  `App\Services\Attendance\SessionGenerator`, one month at a time. State is
  `planned | held | cancelled` (`App\Enums\SessionState`). Saving player marks makes
  a session held (`MarkRecorder`). A match cancels training (`TrainingCanceller`).
  Reset (`TrainingSessionController::reset`) erases marks and makes the session planned.
- The coach of a session is free text (`training_sessions.coach`, 100 chars),
  pre-filled from the last session of that branch + category. The Reports-center
  report `SessionsOverview` counts held sessions per typed name.
- `team_coaches` links a **user account** to a team for a season (role
  `head | assistant`, `App\Enums\CoachRole`). It drives `TeamAccess` (a coach
  login manages only its own teams) and is read by the team pages, call-ups, match
  sheets, mission-order travelers and the literary report.
- Payment orders (`payment_orders`, `PaymentOrderService`) go draft → approved →
  paid; paid creates the expense and links `transaction_id`. Beneficiary types:
  `supplier | user | board_member`.
- Expense category "Salaries / Wages" with code `SAL` is seeded. Cash boxes are
  `finance_accounts`. Fiscal years are seasons; closed years refuse new transactions.
- The subscription tarification forecast has free-text coach cost lines. It stays
  a forecast and is not touched by this feature.
- No coach file, no coach presence, no payables (money the club owes a person).

## Owner decisions (2026-12-14)

| Topic | Decision |
|---|---|
| Coach file | New Coaches list. A coach is an outside person, a club player, a board member or an app user; the owner picks the kind. |
| Paid or volunteer | Per coach. A volunteer's presence is tracked; no money is computed or shown. |
| Who coaches a session | Coaches are set on the weekly-plan slot; each generated session copies them; a day can be changed (replacement). |
| Presence | Recorded on the session page: Present / Absent / Replaced by. |
| Price | Per session. Default on the coach, optional price per slot (per assignment, e.g. Senior vs Minime, assistants their own). The price is frozen on each session line. |
| Period | Free date range (no fixed month). |
| Payment | Chosen in the Pay dialog: direct expense or payment order. |
| Balance | Running: all earned − all paid. Payments cover the oldest unpaid sessions first; overpayment is an advance. |
| Paid periods | Still editable: warning, balance recomputed, change logged. |
| When a session counts | Marking the coach present on a past planned session makes it held, even before player marks. |
| Replacement price | The replacement coach's own price (0 for a volunteer), editable on that session. The usual coach earns nothing for it. |
| Prints | Coach statement, payment slip, all-coaches summary, monthly coach presence sheet. |
| Access | New `coaches` right (view/add/edit/delete); money also needs Finance rights. |
| Extras | Manual adjustments (bonus / deduction), withholding %, hand-added extra/pre-season sessions take coaches. Match days are NOT paid. |
| Old typed names | One-time linking screen; then the free-text box leaves the session page; text kept as history. |
| Team coaches | Merged into the Coaches list (team coach picker uses coaches; a login is an optional link). |
| Expense amount | The expense is the **net** cash paid; the withheld amount is stored on the payment. |
| Payment orders | A coach payment made through a payment order counts only once the order is paid. |

## Data model

Dates are `Y-m-d` strings and times `H:i` strings where the attendance tables already
use them; money is `decimal(12,2)`. No SQL that only SQLite understands (the web app
runs MySQL). No SQLite rebuild of `training_sessions` or any table with cascading
children: add plain nullable columns or new tables instead.

### `coaches` (P1)

| Column | Notes |
|---|---|
| `id` | |
| `kind` | `external | player | board_member | user` (enum `App\Enums\CoachKind`). |
| `player_id` | nullable FK players, `nullOnDelete`, unique when set. Kind `player`. |
| `board_member_id` | nullable FK board_members, `nullOnDelete`. Kind `board_member`. |
| `user_id` | nullable FK users, `nullOnDelete`, unique when set. Required for kind `user`; optional login link for any other kind (it is what `TeamAccess` matches). |
| `name` | string 200. Typed for `external`; for the other kinds a stored copy kept in step on save (same pattern as `BoardMember::name`), so the name survives the link being deleted. |
| `phone` | string 50, nullable. Typed for `external`; others read the linked person live. |
| `is_paid` | bool, default false. |
| `default_rate` | decimal nullable. Price per session. Ignored when not paid. |
| `withholding_rate` | decimal(5,2) default 0. Percent proposed in the Pay dialog. |
| `bank_name`, `rib` | nullable; offered to payment orders. |
| `notes` | text nullable. |
| `is_active` | bool default true. A coach in use is deactivated, never deleted. |

Identity: `Coach::displayName()` reads the linked player's `fullname` (player name
format rule), the board member's name, or the user's `fullname`, falling back to `name`.

### `team_coaches` merge (P1)

`team_coaches.user_id` becomes `coach_id` (FK coaches, `restrictOnDelete`), unique
`(team_id, season_start_year, coach_id)`. Migration, idempotent:

1. Create `coaches`.
2. For each distinct `team_coaches.user_id`: create (or reuse) a coach with
   `kind=user`, `user_id`, `name` = the user's full name, `is_paid=false`, no price.
3. Rebuild `team_coaches` with `coach_id` (it has no child tables, so the rebuild is
   safe), copying rows.

Consumers switch to coaches: `Team::coaches()` / `coachesFor()` (BelongsToMany
Coach), `TeamCoachController` (validates `coaches.*.coach_id` exists and is active),
`TeamController` (index head-coach names, edit picker = active coaches of any kind),
`GameCallUpController`, `MatchSheets`, `MissionTravelers` (new traveler type `coach`
in `MissionOrderTraveler::TYPES`; existing traveler rows keep their type),
`LiteraryReport\Sections\MembersSection`, `TeamAccess` (join coaches where
`coaches.user_id = ?`), `HelpDemoCompetitionsSeeder`, `tests/Support/CompetitionFixtures.php`.

### `schedule_coaches` (P2)

`training_schedule_id` (FK, cascade), `coach_id` (FK, restrict), `role`
(`CoachRole`), `rate` decimal nullable (blank = coach's `default_rate`), unique
`(training_schedule_id, coach_id)`.

### `session_coaches` (P2)

| Column | Notes |
|---|---|
| `training_session_id` | FK, cascade. |
| `coach_id` | FK, restrict. Unique with the session. |
| `role` | `CoachRole`. |
| `presence` | nullable = not answered; `present | absent`. |
| `replaces_id` | nullable self FK, `nullOnDelete`: this line is a replacement for the (absent) line it points to. |
| `rate` | decimal nullable. Frozen when presence becomes `present`: slot rate ?? coach `default_rate` ?? 0; always 0 for a volunteer. Editable afterwards (Finance edit). |
| `recorded_by`, `recorded_at` | who answered, when. |

Lines are written:
- by `SessionGenerator` when it creates a session (one line per slot coach, presence null);
- when slot coaches change: future planned sessions (date ≥ today) whose lines are all
  unanswered get the new set;
- by the hand-add dialog (extra / pre-season sessions pick their coaches);
- by the session page (presence, replacement, extra coach).

Cancel keeps lines (they count 0). Reset clears presence and `rate` on every line,
like it erases player marks, and deletes replacement lines.

### `coach_adjustments` (P3)

`coach_id`, `date`, `amount` (signed: + bonus, − deduction), `reason` string 255,
`created_by`, timestamps. Paid coaches only.

### `coach_payments` (P3)

| Column | Notes |
|---|---|
| `coach_id` | |
| `payment_date` | |
| `gross`, `withholding_rate`, `withheld`, `net` | `withheld = round(gross × rate / 100, 2)`, `net = gross − withheld`. |
| `period_from`, `period_to` | nullable dates, printed on the slip. |
| `method` | `expense | payment_order`. |
| `transaction_id` | nullable unique FK transactions, `nullOnDelete`. |
| `payment_order_id` | nullable unique FK payment_orders, `nullOnDelete`. |
| `note`, `created_by`, timestamps | |

A payment **counts** when its expense exists and is not archived; for
`payment_order`, when the order is `paid` and its expense is not archived. A cancelled
order or archived expense makes the payment void (shown struck through, not counted).

## Rules

**Earned items** of a coach: session lines with `presence=present` on a session whose
state is `held`, valued at the line's `rate`; plus positive adjustments.
Deductions (negative adjustments) and counted payments (gross) form the **paid pool**.

**Balance** = earned − deductions − counted gross payments. Negative = advance.

**Status per item:** order earned items by date (session date + start time; adjustment
date), spend the paid pool oldest first → Paid / Partial / Unpaid. Done in one service
(`App\Services\Coaches\CoachLedger`) used by the coach page, statement and summary so
they never disagree.

**Statement for a range:** opening balance (everything before `from`), items in the range
with their status, adjustments and payments in the range, closing balance.

**Held rule:** setting a line to `present` on a planned session dated today or earlier
makes the session `held`. Presence cannot be set on a future session or a cancelled one.
`absent` alone does not change the state.

**Replacement:** "Replaced by" marks the usual line `absent` and adds a line for the
chosen coach with `replaces_id`, presence `present`, rate = that coach's own default
(0 for a volunteer), editable.

**Editing a paid item:** if a change touches an item whose status is Paid or Partial,
the UI asks to confirm; the change is saved, the ledger recomputes, and
`ActivityRecorder` logs it (coach, session, old → new presence/rate).

**Pay dialog** (paid coaches, Finance add):
- Amount (gross, prefilled with the balance), withholding % (prefilled from the coach),
  net shown, date, optional period from–to, note.
- **Direct expense:** cash box (required), payment method; creates a `Transaction`
  (`expense`, `finance_category` = code `SAL`, amount = net, status Paid,
  `related_entity_type='Coach'`, `related_entity_id`, title "Coach fees — name
  (from–to)"). Closed fiscal year → the existing exception is shown.
- **Payment order:** creates a draft payment order (beneficiary type `coach`, name /
  bank / RIB from the coach, subject as above, amount = net, category SAL). Approval
  and payment happen on the existing payment-order pages.

**Volunteers:** presence lines are tracked and printed (sessions count), no price,
balance, payment or adjustment UI.

## Screens

- **Coaches** (sidebar, next to Attendance): list with search, kind, active, paid/volunteer
  filters; add/edit dialog with kind picker (outside person: name + phone; player /
  board member / user: searchable pick), paid toggle, default price, withholding %,
  bank/RIB, login link, notes.
- **Coach page:** identity; assignments (weekly slots + teams this season); date-range
  picker (default current season) with sessions table (date, branch · category · group,
  presence, price, status); "past sessions with no answer" list with links; with Finance
  view: balance card, payments, adjustments; buttons Pay, Add adjustment, Print statement.
- **Attendance settings → weekly plan:** each slot gets a coaches picker (role, price
  shown only with Finance view).
- **Session page:** a coaches block replaces the free-text coach input: one row per line
  with Present / Absent / Replaced by, "add coach"; price visible with Finance view.
  Sessions with no lines but an old typed name show that text read-only.
- **Team page:** coaches picker lists active coaches (any kind) instead of users.
- **Link old names** (Coaches page, one-time tool): each distinct typed name with
  session count and date span → pick a coach or skip. Linking creates a `present` line
  on its held sessions (rate 0 unless a price is entered in the tool). After linking, the
  name shows as handled.
- `SessionsOverview` report: coach filter uses coaches (unlinked typed names still listed
  for old sessions). `MarkRecorder` stops saving the `coach` log field;
  `AttendanceController` stops pre-filling it.

## Prints

All through `PdfService` (mPDF, RTL by locale, `ClubHeader`, `BoardSignatories`,
`AmountInWords`, `PdfText::ltrIfLatin` for Latin text in Arabic).

1. **Coach statement** — one coach + date range: header, opening balance, sessions table
   with status, adjustments, payments, totals, closing balance, signature lines
   (coach, treasurer, president).
2. **Payment slip** — one payment: coach, gross, withheld, net, net in words, period,
   method and reference (expense / payment order number), balance after, signatures.
3. **All coaches summary** — `App\Reports\Finance\CoachFeesSummary` in the Reports
   center (module `finance`): date range + branch filter; per coach sessions counted,
   earned, deductions, paid gross, withheld, net paid, balance; totals; PDF + spreadsheet.
4. **Coach presence sheet** — month + branch: coaches × days grid (P present, A absent,
   R replacement, — cancelled), totals per coach. Visible with the `coaches` right; no money.

## Access

- New module `coaches` in `Role::MODULES`, route prefix `coaches.` in
  `config/permissions.php`, grant migration giving system roles the same rights they
  have on attendance (desktop builds never seed), sidebar entry in `navigation.js`.
- Money routes (`coaches.payments.*`, `coaches.adjustments.*`, statement, slip) are
  mapped by override to `finance` (`add` to pay/adjust, `view` to print); their
  controllers also require `coaches` view.
- Prices, balances and statuses are left out of Inertia props unless the user has
  Finance view. Slot/line price edits need Finance edit.
- Weekly-plan coach assignment uses the attendance settings right; session presence uses
  the attendance marking right (same as player marks).

## Phases

**P1 — Coaches list + team coaches merge.** `coaches` table and model, `CoachKind`,
Coaches page (list + form), `coaches` right + grant migration + sidebar, `team_coaches`
migration and every consumer listed above, mission traveler type `coach`, i18n
(ar/fr/en, prefix `coaches.`). Deploy: `php artisan migrate`.

**P2 — Presence.** `schedule_coaches`, `session_coaches`, generator copy + slot change
propagation, hand-add coaches, session page coaches block, held rule, replacement,
frozen rate, reset/cancel behaviour, old-names linking tool, `SessionsOverview` switch,
coach page (assignments, sessions, unanswered list), presence sheet PDF.

**P3 — Money.** `coach_adjustments`, `coach_payments`, `CoachLedger`, payment-order
beneficiary type `coach`, Pay and adjustment dialogs, paid-item warning + activity log,
statement PDF, payment slip PDF, `CoachFeesSummary` report, Help Center articles
(ar + fr + en twins).

Each phase: worktree + branch, plan in `docs/superpowers/plans/`, TDD, full suite
(`php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`), `npm run i18n:check`,
browser check on a database copy, owner QA, then merge and push the verified tip.

## Testing

- P1: migration converts existing team coaches (rows kept, one coach per user, logins
  still scoped by `TeamAccess`); coach CRUD per kind; name follows a renamed player;
  coach in use cannot be deleted; permission checks; call-up / match sheet / mission
  traveler / literary report still list coaches, including an outside coach.
- P2: generator copies slot coaches; slot change updates only unanswered future
  sessions; present on a past planned session makes it held; future/cancelled refused;
  replacement lines and rates; volunteer rate 0; reset clears lines; linking tool creates
  lines once (re-run is a no-op).
- P3: ledger balance and oldest-first statuses (partial, advance, deduction); payment
  counts only when expense live / order paid; void on archive or cancel; withholding
  rounding; expense amount = net, category SAL; closed fiscal year refused; props hide
  money without Finance view; statement opening/closing balances across ranges; PDFs
  render in ar/fr/en.

## Out of scope

- Paying coaches for match days.
- Monthly fixed salaries or hourly pay.
- Linking coach cost lines of the subscription tarification forecast to real fees.
- Coaches seeing their own statement through their login.
