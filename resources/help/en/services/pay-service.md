---
title: How do I pay a service's supplier
summary: Pay from the service's page, as a direct expense or a payment order, with the invoice number and scan, and print the statement.
module: finance
pages: [services.show, payment-orders.show]
keywords: [pay, service, supplier, transport, invoice, payment order, direct expense, advance, statement, amount owed]
related: [services/record-trips, services/add-service]
---

You pay from the service's page. A payment covers the oldest trips first. If you pay more than is owed, the rest stays as an advance.

:::example
**حافلة السباحة** has 8 trips at 1500, so 12000 is owed. We pay 6000: the 4 oldest trips become “Paid”.
:::

:::step Open the service's page
The “Amount owed” and the payments show. Paying needs the “View” and “Add” permissions for “Finance”, and “View” for “Services”.
::figure svc-money ring=svc-pay zoom=svc-money
:::

:::step Click “Pay”
The payment window opens. “Amount” is already filled with what is owed. Change it to pay only a part.
::figure svc-pay-modal ring=svc-pay-amount zoom=svc-pay-category
:::

:::step Set the date and the period
“Payment date” holds today's date. “From” and “To” take the page's period.
:::

:::step Choose the category and the payment
“Expense category” is the service's own, and you can change it. “Direct expense” records the expense at once: choose the “Cash register” and the “Payment method”. “Payment order” creates a draft, which counts once it is approved and paid in “Payment orders”. This option shows only with the “Add” permission for “Payment orders”.
:::

:::step Add the invoice if you have it
Type the “Invoice number” and the “Invoice date”. With a direct expense, attach the “Invoice scan (optional)”.
::figure svc-pay-modal ring=svc-pay-invoice
:::

:::step Click “Record the payment”
The payment appears under “Payments”. The trips become “Paid” or “Partly paid”.
::figure svc-pay-modal ring=svc-pay-submit
:::

:::step Print the statement
“Print statement” prints the period's trips, its payments and the balance.
:::

:::warning
A closed season refuses the payment and nothing is saved. Reopen the season, then pay.
:::

Cancelling the expense, or the payment order before it is paid, voids the payment: “Cancelled” shows and the amount goes back into what is owed. A paid order can't be cancelled: cancel its expense instead. The payment keeps its amount and its supplier, on the expense and on the order. To change them, cancel and pay again.
