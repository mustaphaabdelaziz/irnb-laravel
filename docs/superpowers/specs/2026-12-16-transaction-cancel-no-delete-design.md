# Transactions are never deleted, only cancelled

Date: 2026-12-16 · Status: approved by the owner in chat, awaiting spec review

## Goal

No user, the superadmin included, can delete a financial transaction. Where a user
used to delete one, they now cancel it, with a reason. They can also enter a corrected
transaction that replaces it. Every cancelled transaction stays in the database and in
the app, and it can be found and traced.

## Current state (2026-12-16, main `029023fc`)

- `TransactionController::destroy`, `bulkDestroy` and `PlayerTransactionController::destroy`
  already only archive (`archived = true`) and log `TRANSACTION_CANCELLED`. The row then
  disappears from the list (`where('archived', false)`), so to users it looks like a deletion.
- `PlayerTransactionController::update` already does "cancel + recreate" and links the new
  rows with `replaces_transaction_id`.
- `TransactionController::update` edits the row in place and writes a `TransactionRevision`.
- Real deletions that still exist:
  - `FinanceResetService` (`finance:reset` command, `FinanceResetController`, danger-zone
    card on `Finance/Settings.vue`) runs `DB::table('transactions')->delete()`.
  - `FiscalYearController::destroy` purges the season's archived transactions.
  - `PlayerController::forceDelete` / `bulkForceDelete` delete the player and leave their
    archived payments pointing at a player who no longer exists.

## Owner decisions (2026-12-16)

| Question | Answer |
|---|---|
| What does cancelling create? | A **corrected copy** that the user fills in (not an automatic reverse entry) |
| Is the copy required? | **Optional**: a duplicate can be cancelled without making a new one |
| Where do cancelled rows show? | **Status filter + badge** in the list, hidden by default |
| Edits | **Amount/type/category edits cancel** the original and create the copy; other fields still edit in place |
| Hard deletes to block | **Fiscal-year delete, Finance reset, player permanent delete** |

## Design

### 1. Cancel replaces delete

- Routes: remove `transactions.destroy` (the resource uses `->except(['destroy'])`) and
  `players.transactions.destroy`. Add:
  - `POST /transactions/{transaction}/cancel` → `transactions.cancel`
  - `POST /transactions/bulk-cancel` → `transactions.bulkCancel` (replaces `bulkDestroy`)
  - `POST /players/{player}/transactions/{transaction}/cancel` → `players.transactions.cancel`
- The routes stay in the permission middleware's `delete` action for the `transactions`
  module, so the existing role rights carry over. In the roles UI, the right's label
  becomes «إلغاء» / «Annuler» / «Cancel».
- **Cancel form** (one modal component, used by the list, the transaction page and the
  player page):
  - `reason`: required, at most 500 characters.
  - "Enter the corrected transaction" checkbox: optional. When ticked, the modal shows
    the transaction fields, pre-filled from the original: amount, type, category, caisse,
    date, player, payment method and description.
- **On save**, in one DB transaction:
  1. Refuse if the transaction is already cancelled. A double submit therefore creates
     nothing twice (this also closes the open follow-up on
     `PlayerTransactionController::update`).
  2. Refuse if its season is closed (`ClosedFiscalYearException`, the existing flash).
  3. Set `archived = true`, `cancelled_at = now()`, `cancelled_by = user`,
     `cancel_reason = reason`.
  4. If a copy was entered, create it. A player payment goes through
     `PlayerPaymentRecorder` (subscription split, debt payment or player-level), exactly as
     `PlayerTransactionController::update` does today. Any other transaction goes through
     the same path as `TransactionController::store`. The new rows get
     `replaces_transaction_id` = original, and the original's `payment_group` if it has one.
  5. Log `TRANSACTION_CANCELLED` (with `reason` in the properties). Log `PAYMENT_EDITED`
     instead when a copy was made for a player payment, as the edit path does now.
  6. Recompute player debt, caisse balances and the season figures, as the archive paths
     do now.
- The copy may change the date but must stay in an open season. A date in a closed season
  is refused by the existing observer lock.
- **Bulk cancel**: the same modal asks for one reason, with no copy option. Rows in a
  closed season are skipped and counted, as `bulkDestroy` does today. Every row gets the
  `cancelled_*` columns.

### 2. Edits

`TransactionController::update` compares the request with the stored row:

- When `amount`, `transaction_type` or `finance_category_id` changes, it runs the cancel
  path (step 1.3–1.6) with the edited values as the copy, and the reason
  «تعديل المبلغ/النوع/الفئة» (key `tx.cancel_reason_edit`, in the app's language at the
  time). It then redirects to the new transaction's page with a flash saying the original
  was cancelled and replaced.
- Any other change (description, title, caisse, date, payment method, receipt file,
  player link) keeps the in-place update with its `TransactionRevision`, unchanged.
- `PlayerTransactionController::update` already cancels and recreates. It gains the
  `cancelled_*` columns and the reason «تعديل».

### 3. Seeing cancelled transactions

- Transactions list: new `status` filter, «سارية» (active, default) and «ملغاة»
  (cancelled), using the list's existing `ListFilter` pattern. Cancelled rows show
  struck through with a «ملغاة» badge and a link to the replacement, if there is one.
  The cancel and bulk-select controls are hidden on cancelled rows.
- The list totals/statistics and the export follow the filter. With «ملغاة» selected,
  totals show the cancelled amounts, under a clear "cancelled" label, never mixed with
  active ones. Dashboards, caisse balances, season figures and debts never count
  cancelled rows (unchanged).
- Transaction page: the existing cancel/correction banner shows «ملغاة بواسطة X في Y —
  السبب: …» from the new columns, and falls back to the activity log for older rows.
  The replacement keeps its «تصحيح لـ #N» link.
- Player page: cancelled payments keep their current behaviour (hidden from the payments
  table). The player's transaction-history link reaches them through the list filter.

### 4. No real deletion for anyone

- **Finance reset**: delete `FinanceResetService`, `FinanceResetController`, the
  `finance:reset` command (`ResetFinance`), the route, the danger-zone card in
  `Finance/Settings.vue`, its i18n keys, its tests and its Help Center mentions.
- **Fiscal-year delete**: `FiscalYear::isDeletable()` also requires **no transaction at
  all**, cancelled ones included. The purge line goes. A season with only cancelled rows
  gets the `flash.fiscal_year_not_empty` message, reworded to mention cancelled
  transactions.
- **Player permanent delete** (`forceDelete`, `bulkForceDelete`): refused when the player
  has any transaction, cancelled ones included (new flash
  `flash.player_has_transactions`). Bulk is all-or-nothing, like the closed-season rule.
  Archiving the player still works. The UI disables the permanent-delete button with a
  hover reason when the page already knows the player has transactions.
- `Transaction` model: a `deleting` hook throws `TransactionDeletionForbidden`, so code
  added later cannot delete one through Eloquent by mistake. Query-builder deletes are
  covered by a test that greps `app/` for `transactions` deletes.

### 5. Data

- Migration `2026_12_16_100001_add_cancellation_to_transactions`:
  `cancelled_at` timestamp nullable, `cancelled_by` FK users nullable nullOnDelete,
  `cancel_reason` string(500) nullable.
- Backfill, in the same migration: for every `archived = true` row, set `cancelled_at` and
  `cancelled_by` from its latest `TRANSACTION_CANCELLED` / `PAYMENT_EDITED` activity entry
  when one exists. Otherwise use `updated_at` and a null user, with reason «—».
- `down()` drops the three columns. Proven on SQLite plus private MariaDB and PostgreSQL,
  as in earlier finance migrations.

### 6. Testing

Feature tests (PHPUnit, existing finance test style):

- cancel without a copy: original archived, columns set, balances/debt recomputed, activity logged
- cancel with a copy, for a general transaction and for a player subscription payment: link, group, debt
- reason required; already-cancelled refused (no second copy); closed season refused
- bulk cancel: reason stored on every row, closed-season rows skipped
- general edit: changing the amount, type or category cancels and recreates; changing the description edits in place
- list status filter, totals and export for active vs cancelled
- no `DELETE` route resolves for transactions; the model `deleting` hook throws
- finance reset route and command are gone
- fiscal year holding only cancelled rows cannot be deleted
- player with a cancelled payment cannot be permanently deleted (single + bulk)
- migration backfill from the activity log

Also: JS tests, `npm run i18n:check`, `npm run build`, `help:check` for ar/fr/en,
Playwright QA at 1280 and 320 px, light and dark.

### 7. Help Center

Update `resources/help/{ar,fr,en}/finance/cancel-transaction.md` and
`transaction-history.md`, plus the Finance settings and player-delete articles that
mention the reset or permanent delete. Retake the affected shots in all three languages.

## Out of scope

Caisse transfers, payment orders and purchase orders (the last two already cancel), and
subscriptions (`player_subscriptions`). No change to who may view cancelled transactions:
the Transactions → view right covers it.

## Deploy

`php artisan migrate` (one migration), `npm run build`, `php artisan config:cache`.
The desktop app runs the migration at start. A desktop build is needed.
