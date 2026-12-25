# Transactions status filter + recurring services (transport trips)

Date: 2026-12-25. Owner approved the design in conversation the same day.

## Why

1. The Transactions list can filter by payment status on the server, but the page has no control for it. A filter only appears as a chip when a link carries it.
2. The club pays per trip for recurring services, for example a bus for Swimming: 2 sessions a week, 1 trip each, paid to the driver at the end of a period. Today this is typed by hand as a one-off expense (e.g. «مصاريف النقل…» 7 070 DA), with no record of which trips were made or what is still owed. Transport is also used for matches and activities, and those prices vary with distance.

Finance stays cash-basis: money owed never becomes a transaction until it is paid. Trips are what is owed; only payments write transactions.

## Owner decisions (2026-12-25)

| # | Question | Decision |
|---|----------|----------|
| D1 | Status menu | Payment status menu: Paid / Partial / Unpaid / Exempt, multi-select. Replaces the hidden chip. The Active / Cancelled select stays as it is. |
| D2 | How trips are counted | Recorded **by hand**. Each trip can optionally be linked to a training session, a match or an activity, **as information only**. |
| D3 | Who is paid | An existing **Supplier**. |
| D4 | Price | Each service has a default price per trip; **each trip's price is editable** (matches vary by distance) and frozen once saved. |
| D5 | Structure | A **Services** page. A service = supplier + name + default price. One supplier can have several services. |
| D6 | Paying | Same as coach fees: pay any amount by a direct expense or a payment order; payments cover the oldest trips first; advances are allowed. |
| D7 | Rights | A new `services` right (view / add / edit / delete), plus the money gate: prices, balances and payments need Finance → view. |
| D8 | Trip tags | Branch + category + group, optional. They are auto-filled from the linked item and stay editable. |
| D9 | Bulk entry | **Both** helpers: pick from sessions/matches, and repeat by weekdays. |
| D10 | Expense category | Each service has a default category, prefilled at payment and still changeable. The caisse is chosen at payment time. |
| D11 | Paperwork | Optional invoice number, invoice date and an uploaded scan on the payment's expense. No tax withholding. |
| D12 | Reports | A statement PDF per service; on the Services list, the amount owed per service and the season cost by branch and category. |

Naming: menu «الخدمات» / «Services» / «Services». The owner may rename it at review.

## Package P0: Transactions status filter

- `resources/js/Pages/Transactions/Index.vue`: add a multi-select menu bound to `statusFilter`, built like the type / category / account menus. It goes in the desktop filter bar and in the phone filter sheet, counts in `activeFilterCount`, and is cleared by `clearFilters()`. Remove the chip block (the "a filter with no menu" comment, lines ~321–327) and its now-dead i18n key if nothing else uses it.
- Labels come from `statusLabel('payment', s)`.
- Server: no change. `LIST_FILTER_COLUMNS` / `LIST_FILTER_SPECS` already accept `status`, and the export and the stats (`strip`, by category, by account) already go through `applyFilters`.
- Update the controller comment that says status is a chip.
- Help: the Transactions filters article gets the new menu in ar, fr and en. A `data-help` hook on the new select.
- Tests: a feature test that `status[]=Partial` lists only Partial rows (add it if no current test covers it) and a Vue/i18n check (`npm run i18n:check`).

## Package P1: Services and trips

### Data

`services`
- `id`
- `supplier_id`: FK suppliers, restrictOnDelete
- `name` (150)
- `default_price` decimal(12,2)
- `finance_category_id`: FK finance_categories, nullable, nullOnDelete (expense type only, validated)
- `branch_id`, `category_id`, `group_id`: nullable default tags (FKs, nullOnDelete)
- `is_active`: bool, default true
- `notes`: text, nullable
- timestamps

`service_trips`
- `id`
- `service_id`: FK services, restrictOnDelete
- `date`: string(10), like the coach tables
- `price` decimal(12,2): frozen when saved, prefilled from `default_price`
- `linked_type`: nullable string; one of `training_session` | `game` | `activity`
- `linked_id`: nullable unsignedBigInteger; no FK, because the linked item can be deleted
- `branch_id`, `category_id`, `group_id`: nullable, nullOnDelete
- `note` (500), nullable
- `created_by`: FK users, nullable, nullOnDelete
- timestamps
- Indexes: `(service_id, date)` and `(linked_type, linked_id)`.
- Unique `(service_id, linked_type, linked_id)`: the same service can't log the same session, match or activity twice. Unlinked trips (NULLs) are not limited by it. Two buses on one session = two services.

Name FKs explicitly in the migrations (MySQL lesson in coach-fees).

### Behaviour

- **Link picker:** the add-trip form offers a training session, a match or an activity, picked by date. Choosing one fills the date (editable) and the tags: a session gives branch / category / group; a match gives the team's category and branch; an activity gives its branch.
- **Changed links:** a trip whose linked session was later cancelled, or whose linked item no longer exists, keeps its row. It shows a warning badge ("session cancelled" / "linked item removed"). Nothing is removed automatically.
- **Who sees prices:**
  - Without Finance → view (`App\Support\Money::canSee`), the server strips `price`, `default_price`, balances and payments from every prop, export and PDF.
  - Such a user can still add a trip; it gets the service's default price, which they never see.
  - Editing a trip's price needs Finance → view.
- **Services list:** name, supplier, default tags, number of trips this season, and the amount owed (with Finance → view). Filters: active / inactive, supplier, branch. A service with trips can't be deleted, only made inactive.
- **Service page:** header (supplier, default price, category, tags) and a list of trips with filters (period, link type, tags) and add / edit / delete trip. Deleting a trip needs `services` → delete and is refused once it is covered by a payment (P3).

### Rights

- New module `services` in `config/permissions.php`. Routes are named `services.*` so the route-name-derived `permission` middleware applies.
- New rights start empty; the god role short-circuits. Run `config:cache` after deploy.
- The menu entry sits in the Finance group of the sidebar.

## Package P2: bulk entry

Both helpers sit on the service page and open from an "Add several trips" button. Both end on a preview table where each row's price, tags and note can be edited and any row can be unticked before saving. Saving happens in one transaction; rows already logged are skipped, never duplicated.

**From sessions and matches**
- Inputs: a period, plus branch / category / group (prefilled from the service's default tags).
- The list shows, inside the period:
  - **held** training sessions of that scope;
  - **away and neutral** matches of that scope's teams (`games.side` = `away` or `neutral`; home matches are left out).
- Rows already logged for this service are greyed and can't be ticked.
- Each ticked row makes one linked, tagged trip at the default price.

**By weekdays**
- Inputs: a period and weekdays (multi-select).
- Each matching date makes one unlinked trip at the default price, with the service's default tags.
- Dates that already have an unlinked trip for this service are shown as already logged.

Cap: 200 rows per save, as for serial receive.

## Package P3: money

### Ledger

- `service_payments`, mirroring `coach_payments` without withholding: `service_id`, `payment_date`, `amount`, `period_from`, `period_to`, `method` (`expense` | `payment_order`), `transaction_id` (unique, nullOnDelete), `payment_order_id` (unique, nullOnDelete), `note`, `created_by`, timestamps.
- `App\Services\Services\ServiceLedger`, with the same rules as `CoachLedger`:
  - Owed = the sum of trip prices.
  - Counted payments are a non-cancelled expense, or a payment order once paid.
  - Payments cover trips oldest first (date, then id), so each trip is Paid / Partial / Unpaid.
  - Balance = owed − counted. A negative balance is an advance.
  - Integer cents inside, 2-decimal strings outside.
- Extract the oldest-first cover loop from `CoachLedger` into one shared helper used by both ledgers. `CoachLedger`'s tests must stay green unchanged.

### Paying (from the service page only)

**Direct expense**
- Writes an expense transaction with:
  - `supplier_id` = the service's supplier;
  - the category from the service default, still changeable;
  - the caisse chosen;
  - optional `invoice_number`, `invoice_date` and a receipt scan (the existing private receipt storage);
  - the title from the service name and period.
- Needs Finance → add and `services` → view.

**Payment order**
- Beneficiary type `supplier` = the service's supplier.
- It counts only once paid. Creating, approving and paying go through `PaymentOrderService`.
- An order linked to a service payment refuses a beneficiary change in `SavePaymentOrderRequest`, as coach orders do.
- Needs Payment orders → add.

**Locks**
- The linked transaction joins `Transaction::copyLockedIds`, so its money can't be edited or copied; it can only be cancelled.
- Cancelling it makes the payment stop counting; the ledger re-covers trips.
- Never delete `transactions` rows.

**Finance reset:** not applicable; the reset was removed.

### Reports

- **Statement PDF per service:** trips with their status, then payments, then the balance. Over a free date range, through `PdfService`, RTL-aware.
- **Services list (Finance → view):**
  - the amount owed per service;
  - a season block with transport cost by branch and by category (the sum of trip prices in the season, whatever their paid state).

## Out of scope

- Reports center report.
- Comparing the real cost with the subscription tarification forecast.
- Automatic trips from attendance.
- Tax withholding.
- Several trips on one row (a quantity).

These can be a later phase if the owner asks.

## Testing

- Feature tests per package on SQLite. The MariaDB run covers the migrations (up and down), the ledger queries and the bulk duplicate guard.
- Money-gate tests: a user without Finance → view gets no price, balance or payment in props, exports or PDFs.
- Full suite with `php -d memory_limit=-1 vendor/phpunit/phpunit/phpunit`.
- Browser QA at desktop width and 320 px, light and dark.
- `npm run i18n:check`, including ar, fr and en help twins.

## Deploy

- P0: `npm run build`.
- P1 to P3: `php artisan migrate`, `config:cache` (new permission module) and `npm run build`.
- Desktop build afterwards.
