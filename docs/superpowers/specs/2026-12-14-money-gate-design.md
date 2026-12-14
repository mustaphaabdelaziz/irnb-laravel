# Money gate: no money outside Finance

Date: 2026-12-14. Owner request: "for the non financial roles hide any info about money like coaches can't see any piece of info about money, no debts, no expenses, no incomes".

## Rule

One key: **Finance → view** (`App\Support\Money::canSee($user)`, the same check the dashboard and coach pay already use).

- Without it, no figure about money and no money status reaches the browser from a non-money page: not in the HTML, not in the Inertia props (page JSON), not in exports, PDFs or reports.
- Money modules keep their own rights. They are money by nature: Subscriptions, Transactions, Payment orders, Purchase orders and Finance. A role that holds one of them sees that module's money as today.
- The server enforces every rule. Hiding things in Vue is not enough, because props can be read in the page source.

## Owner decisions (2026-12-14)

| # | Question | Decision |
|---|---|---|
| D1 | Key for money inside non-money pages | Finance → view (not a new right) |
| D2 | Payments, previous debts and discounts on the player page | Money module rights. Payments need Transactions add/edit/delete. Assigning a subscription, editing it (discount, owed amount) or removing it, and previous debts need Subscriptions edit. Players-only users see no money block. |
| D3 | Status signals with no amount | Hide all four without Finance → view: the "unpaid" badge (teams, competitions, matches); the coach "already paid" warning in attendance (the change is refused with a neutral message instead); the payment help articles; the paid/volunteer coach tag and filter. |
| D4 | Receiving equipment stock | Equipment users can still receive stock. Without Finance → view, the unit price and "record as expense" are hidden, and the server refuses or ignores them. Import with `record_expense` behaves the same. |

## Surfaces to change

### Players
- `ModuleStats::players()`: drop `players_with_debt` and `players_debt_total` without money.
- Players list: drop `total_debt` / `outstanding_debt` from the rows, and hide the column, the card line and the header.
- `players.export`: no debt column without money.
- Player show:
  - Without money, the server sends no `transactions`, `totalDebt`, `availableSubscriptions` money, `player_subscriptions` money, or `financeAccounts`.
  - The page hides the debt card, the subscriptions/payments sections and the money modals.
  - Each money action follows the module rights from D2, with the matching buttons: payment needs `transactions` add, sub assign/edit needs `subscriptions` edit.
  - Simplest is to show the block when Finance → view holds, and its buttons per D2.
- `outstanding_debt` is no longer in the player JSON anywhere without money (Show, Edit, rentals on equipment pages): make the attribute hidden or strip it.
- Route overrides:
  - `players.transactions.store` → `transactions, add`
  - `players.transactions.update` → `transactions, edit`
  - `players.transactions.destroy` → `transactions, delete`
  - `players.subscriptions.store`, `.update` and `.destroy` → `subscriptions, edit`
  - `players.subscriptions.*` also has a previous-debt path; it follows the same override.

### Equipment
- `ModuleStats::equipment()`: drop `equip_value` without money.
- Catalog index and show: no `purchase_price` or price column. No unit prices in items or history.
- Inventory page: no asset value or value per branch.
- `equipment.catalogs.export`: no price column.
- Receive stock and import (D4): price and expense only with Finance → view. The server ignores the price and refuses `record_expense` without it. Also, no `financeAccounts` in props.

### Reports center
- `reports.financial` (season P&L PDF): override becomes `finance, view`, and the link card follows the same rule.
- EquipmentInventory, EquipmentValuation, StocktakeLosses: without money, drop the money columns, KPIs and charts, or hide the report when money is its point. EquipmentValuation is all money, so it is hidden. In the other two, the value columns and value KPI are dropped.
- Unchanged:
  - OutstandingPayments and SubscriptionCollection stay on Subscriptions.
  - FinanceSummary and the other finance reports are already gated.

### Others
- Activities: `cost` only with money (Show, Index, Form field).
- Board calendar: no `amount` in the "subscription due" payload without money. The due items themselves are a money status, so they are dropped too.
- Users activity (`users.activity.*`, `profile.activity`):
  - Without money: no per-user payment totals, no amount chips, no amounts in summaries.
  - `properties` with money keys (amount, gross, net, rate_from, rate_to, withheld…) are stripped from entries.
- Teams, competitions and matches: `PlayerFlags` gives no `unpaid` flag without money (D3).
- Attendance (D3): `PresenceRecorder` no longer asks the "already paid" confirmation of a user without money. The change is refused with a neutral message.
- Coaches (D3): `is_paid` tag and filter only with money (list, attendance coach lines, legacy names page).
- Help: the `take-payment`, `fix-payment` and `previous-debt` articles move from `module: players` to the right module (`transactions` / `subscriptions`), and stay visible to finance.

## Tests

- One feature test per surface: an actor holding the module right but not Finance → view receives no money key or value in the props, export or report.
- An actor with Finance → view still receives them.
- The route override tests cover D2.

## Out of scope

- The money modules' own pages.
- The dashboard (already gated).
- Coach money (already gated).
