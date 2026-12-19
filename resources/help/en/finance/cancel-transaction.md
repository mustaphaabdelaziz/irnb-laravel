---
title: How do I cancel one or several transactions
summary: Cancel a transaction entered twice or by mistake, with a reason, and enter the right one in its place if needed. No transaction is ever deleted.
pages: [transactions.index, transactions.show, transactions.correct]
keywords: [cancel transaction, delete transaction, duplicate transaction, duplicate, cancellation reason, cancelled transaction, cancelled, correct a transaction, cancel several transactions, entry mistake, never deleted, archive]
related: [finance/record-transaction, finance/find-export-import, finance/transaction-history, subscriptions/fix-payment]
---

Entered a transaction twice or by mistake? Cancel it from the “Transactions” list and give the reason. You don't need to recalculate anything.

No transaction is ever deleted from the app, not even by the administrator. A cancelled transaction stays on record with its reason, the name of who cancelled it and the date. It no longer counts in the totals or in the caisse balance.

:::example
The electricity bill was entered twice, with the same amount. We cancel the second row, the duplicate, and keep the first.
:::

:::step Open the “Transactions” page
On a phone, first open the menu with the ☰ button. In the menu, click “Transactions” under “Finance”. Can't see it? Click “Finance” to show it.
::figure fin-tx-list ring=nav-transactions
:::

:::step Type “كهرباء” in the search box
Type the word “كهرباء” (electricity) in the “Search” box. Two “فاتورة الكهرباء” (electricity bill) rows remain, with the same amount and caisse. Only the date differs. The top row is the newer one: it is the duplicate.
::figure fin-tx-search ring=tx-search,tx-row-first
:::

:::step Click “Cancel transaction” on the duplicate row
At the end of the row, click the red button with a circle and a ×. Hover over it to see its name: “Cancel transaction”. On a phone, the button is at the bottom of the transaction's card. You also find it on the transaction's own page, and in the payment's row on a player's page. Can't see the button? You need the “Delete” permission on “Transactions”.
::figure fin-tx-duplicate ring=tx-cancel-first zoom=tx-cancel-first
:::

:::step Write the reason for cancelling
The “Cancel the transaction” window opens. In the “Reason for cancelling” box, write a short reason, such as “duplicate”. The reason is required, up to 500 characters. The “Cancel transaction” button stays off until you write one. The window says: “A transaction is never deleted: it stays visible as cancelled, with the reason, your name and the date.”.
::figure fin-tx-cancel-modal ring=tx-cancel-reason
:::

:::step Click “Cancel transaction” to confirm
Click the red “Cancel transaction” button in the window. The message “Transaction cancelled.” appears. The transaction leaves the list, and the figures at the top change.
::figure fin-tx-cancel-modal ring=tx-cancel-confirm zoom=tx-cancel-confirm
:::

:::step Enter the right transaction in its place, if needed
Cancelling because the amount was wrong? Before you confirm, tick “Enter the corrected transaction instead”.
::figure fin-tx-cancel-modal ring=tx-cancel-with-copy zoom=tx-cancel-with-copy
:::

Is it a player's payment (a subscription, a donation or a debt payment)? The amount, payment method, caisse and description boxes appear in the same window. Fill in the right values, then click “Cancel transaction”. The first one is cancelled and the second recorded, together.

Any other transaction, such as an expense or a general income? The button becomes “Continue to the corrected transaction”. The “Correct transaction #…” page opens. It is the full transaction form with a “Reason for cancelling” box.

:::step Fix the fields and save
Change what is wrong, then click “Cancel the original and save the correction”. The original is cancelled and the correct one recorded, together.
::figure fin-tx-correct ring=txf-cancel-reason
:::

The new transaction shows “Corrects transaction #…”. The cancelled one shows “Replaced by #…”, with a link to the new one. You need the “Add” permission on “Transactions” to enter a correct one in its place.

:::step Cancel several transactions at once
Click the box at the start of each row to tick it. A coloured bar appears above the list. It shows how many are ticked, such as “1 selected”. The box in the column header ticks every row on the page. The × button in the bar clears the selection.
::figure fin-tx-bulk ring=tx-select-first,tx-bulk-bar
:::

:::step Click “Cancel transaction” in the bar
In the bar, click the red “Cancel transaction” button. The window opens with a title such as “Cancel 1 transactions”. Write the reason, which is the same for every ticked row, then click “Cancel transaction”. A message such as “1 transaction(s) cancelled.” appears. There is no corrected transaction here: bulk cancelling has no replacement.
::figure fin-tx-bulk-cancel-modal ring=tx-cancel-reason
:::

The limit is 500 transactions at a time. Transactions of a closed season are not cancelled.

If some are in the selection, the app skips them. It writes, for example: “3 transaction(s) cancelled, 2 skipped (closed fiscal year).”

Just one transaction from a closed season? The app refuses to cancel it. It writes: “Season … is closed. Reopen it to change its transactions.”. Reopen the season first from the “Finance” page, then cancel.

:::step Find the cancelled transactions
The list hides cancelled ones. In the state box, which shows “Active”, choose “Cancelled”. The rows appear struck through, with a “Cancelled” badge. The totals at the top and the Excel export follow what you see. In the “Cancelled” state, the figures cover cancelled transactions only, and none of them counts in a balance.
::figure fin-tx-state ring=tx-filter-state zoom=tx-filter-state
:::

:::tip
Editing a transaction's amount, type or category with the pencil button is saved as a cancellation and a replacement: the old one is cancelled and a new one recorded in its place. The other fields, such as the title, description and date, are edited in place, with no cancellation.
:::

:::tip
Two exceptions. A player's payment keeps its type and category: only its amount is corrected. An expense tied to a payment order or an equipment purchase keeps its amount, type and category, and gets no corrected transaction: it can only be cancelled. The app says so and points you to the payment order's or the equipment's page.
:::

:::tip
Is the transaction a subscription payment? It is easier to fix it from the player's page, as in “How do I fix a payment or give a discount”. Cancelling it here also recalculates the player's debt.
:::

:::tip
A player's payment that left change owed to him? Cancelling it cancels the change too, unless the change was already given back or used: then the app refuses. Several subscriptions paid together share one change: it goes only when the last of them is cancelled. A corrected payment keeps the change. Cancelling the change line itself takes its cash out of the caisse without recording a give-back: to hand the money back, use “Give back” on the player's page.
:::

:::warning
A transaction can't be deleted, and a cancelled one can't be brought back. Cancelled by mistake? Record a new transaction with the right value. For the same reason, a player can't be permanently deleted while they have any transaction, cancelled ones included. Archive them instead.
:::
