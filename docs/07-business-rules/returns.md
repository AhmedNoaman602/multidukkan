# Returns — Customer & Supplier

**Status:** customer returns and supplier (purchase-order) returns are implemented, see [Supplier returns](#supplier-returns). Undoing a return of either kind is **not implemented**: once posted, a return stays.

This document describes returns as they are shipped and tested. Anything not listed here does not exist yet.

## What a customer return is

A return takes whole selling units back from **one invoice**: some or all of a line, in the line's own unit (a box comes back as a box). The returned goods go back into stock and their value goes back to the customer, first against what they still owe, then as cash or store credit.

- Endpoint: `POST /api/orders/{order}/returns` with `items: [{order_item_id, quantity}]`, `settlement` (`cash` | `credit`) and `notes`. Service: `CustomerReturnService::create`.
- Preview: `POST /api/orders/{order}/returns/preview` with the same body. Same checks and money math (`CustomerReturnService::plan`), writes nothing and holds no lock. The screen uses it to show the value before confirming; the real return decides again under its locks.
- List: `GET /api/returns` — one row per return (its own document, like a credit note), newest first, with its invoice, customer, lines and settlement, plus totals for the filtered period. Filters: search (return number, invoice number, customer name), the same period filters as the orders list, and the store (owner only).
- One return: `GET /api/returns/{return}` — the return with its invoice, customer, store, lines, settlement and `offsets` (each invoice its value was taken off). Its own page and its own printed return invoice use it.
- Who: every role, on invoices of their own store (`CustomerReturnPolicy`); the owner on every store.

## Rules

| Rule | Where it is enforced |
|---|---|
| Not from a cancelled invoice | `CustomerReturnService::plan` |
| Only lines of this invoice | `plan` |
| Whole units only, at most *sold − already returned* (active returns) per line | `StoreCustomerReturnRequest` (integer ≥ 1), `plan` |
| An invoice whose lines are all free but whose total is above 0 can't take a return — cancel it instead | `plan` |
| Every returned product needs a current cost | `plan` (422 asks to set the cost) |
| When money is left after paying debts, `settlement` is required | `createAttempt` |
| Staff can give cash only while the owner allows it | `give-cash-refund` gate ([ADR-009](../01-architecture/decisions/ADR-009-capability-gates.md)) |

Every check runs before the first write; a refused return writes nothing.

## The value of a return

A line is worth its share of **what the invoice charged** (`orders.total`, after discount or manual total), not of what was paid. Shares are split in whole piasters (largest remainder). Partial returns of one line use cumulative rounding, so returning 3 units one at a time adds up exactly to the line's share (e.g. 33.33 + 33.34 + 33.33 = 100.00). Code: `App\Support\ReturnValue`.

## Where the value goes

1. **Debts first, its own invoice first.** The value pays what is still owed on the returned invoice, then the customer's other unpaid invoices, oldest first (`LedgerService::allocateInvoiceFirst`) — the same order as a payment made against a chosen invoice. For the shared **walk-in** account it pays only the returned invoice itself (`allocateToInvoice`): the account belongs to many people, so one person's return never pays another's invoice.
2. **The rest** is either **cash** given back or **kept as store credit** — the whole leftover one way, chosen with `settlement`. A walk-in return is always cash.

| Part | Rows written |
|---|---|
| Taken off debt | one `payments` row per invoice paid (`method = return_offset`, `counts_as_cash = false`, `customer_return_id` set) + its `PAYMENT` ledger entry |
| Kept as credit | `CREDIT_APPLY` (`reference_type = customer_return`) |
| Cash given back | `CREDIT_APPLY` + `CREDIT_PAYOUT`, both referencing the return |

The return row stores the summary once: `total_value = offset_amount + cash_amount + credit_amount` (database CHECK). The summary always matches the payment and ledger rows above.

Stock goes back to the location each line was sold from, at **today's average cost**, so the average does not move. One `CUSTOMER_RETURN` inventory transaction per line (`InventoryService::restoreAtCost`).

Each return gets a number per shop and business year (`R2026-001`), the shop's business date (no backdating) and the user who made it.

## The invoice after a return

While an invoice has an active (posted) return:
- it **can't be cancelled** (`cancellationSummary.blocked_reason = has_returns`);
- its **date can't change** (`date_editable` is false); notes still can;
- an invoice that received a return offset can't be cancelled either (`return_offset`).

## Staff cash refunds switch

`tenants.staff_cash_refunds_enabled` (default on). The owner turns it off in Settings → Users & Permissions (`PATCH /api/tenant/settings`; `/api/me` returns it). While off, store staff:
- can't give cash on a return (credit still works; a walk-in return, which can only be cash, is refused);
- can't use `POST /customers/{c}/refund` at all;
- can't pay out cash through a cancel (staff can't cancel anyway; the check is a backstop).

Owners and managers are never affected. Payments are never affected.

## Concurrency

A return locks in the same order as every other money operation: customer → invoices → payments → stock rows → products, the customer lock being its first read. Two returns of one line can't exceed what was sold; a return and a payment, a cancel or a sale for the same customer queue instead of double-counting. Race tests: `tests/Concurrency/ConcurrencyTest.php`.

## Supplier returns

The owner sends goods back to a supplier from **one purchase order**. The goods leave stock and their value comes off what we owe the supplier, then becomes credit with him or cash back.

- Endpoint: `POST /api/purchase-orders/{purchaseOrder}/returns` with `items: [{purchase_order_item_id, quantity, warehouse_id?, amount?}]`, `settlement` (`credit` default | `cash`) and `notes`. Service: `SupplierReturnService::create`.
- Preview: `POST /api/purchase-orders/{purchaseOrder}/returns/preview`, same body, same checks and split (`SupplierReturnService::plan`), writes nothing.
- Options for the screen: `GET /api/purchase-orders/{purchaseOrder}/returns/options` — per line: bought, still returnable, the location it was received into, and the same store's locations with their stock.
- One return: `GET /api/supplier-returns/{supplierReturn}`. The purchase order detail lists its returns and each line's `returned_quantity`; the supplier summary lists returns, pay-backs and `available_credit`.
- Who: the owner (`tenant_admin`) only.

| Rule | Where it is enforced |
|---|---|
| Not from a cancelled purchase order (404) | route binding |
| Only lines of this purchase order | `SupplierReturnService::plan` |
| Whole units only, at most *bought − already returned* per line | `StoreSupplierReturnRequest`, `plan` (`returnedQuantities`) |
| Goods leave from the location picked, default the one the line was received into; it must be in the same store | `resolveLocations` |
| The location must hold the stock | `ensureStock` |
| Value per line: the amount typed, else *quantity × price paid*. It may be **above** the price paid (the supplier sometimes credits today's price) | `plan` |

**Where the value goes:** its own purchase order first, then the supplier's other unpaid purchase orders, oldest first (`SupplierPaymentService::allocatePurchaseOrderFirst`). The rest is kept as **credit** with the supplier (used automatically on the next purchase order) or taken as **cash**.

| Part | Rows written |
|---|---|
| Taken off a purchase order | one `supplier_payments` row per purchase order (`method = return_offset`, `supplier_return_id` set) + a `SUPPLIER_RETURN` credit ledger entry |
| Kept as credit | `SUPPLIER_RETURN` credit (`reference_type = supplier_return`) |
| Cash back | `SUPPLIER_RETURN` credit + `SUPPLIER_REFUND` debit, both referencing the return |

Stock leaves at the product's **current average cost** (saved as `unit_cost`), so the average does not move; one `PURCHASE_OUT` inventory transaction per line. Each return gets a number per shop and year (`SR2026-001`) and the business date.

After a return, the purchase order **can't be cancelled**, and its `return_offset` payments can't be reversed by hand. Its paid/unpaid status still comes from payments: a paid purchase stays "paid", and the return shows next to it.

**Supplier paid back:** `POST /api/suppliers/{supplier}/refunds` (`amount`, `method` cash | bank_transfer | check, `notes`) records money the supplier hands back from our credit, at most `available_credit`: one `supplier_refunds` row + a `SUPPLIER_REFUND` debit. A mistake is undone with `POST /api/supplier-refunds/{supplierRefund}/reverse` (`reason`, at least 3 characters): the original is kept and marked reversed, a `SUPPLIER_REFUND_REVERSAL` credit is appended, and a second reversal is refused. Both lock the supplier first.

**Concurrency:** supplier → purchase order → other purchase orders → payments → stock rows → products, the supplier lock first. Race tests: `tests/Concurrency/ConcurrencyTest.php`.

## Not implemented

- Undoing a return (customer or supplier).
- Supplier returns in reports, and the gain or loss between a return's value and its average cost.
- Returned items as extra rows at the end of an invoice (as in the old program).
- Returns on the dashboard: `today_sales` still counts gross sales. The daily report counts returns on their return date ([Financial Calculations](financial-calculations.md#returns-in-reports-customerreturnservicereporttotals)); the per-invoice profit does not deduct them.

---
**Related documents**: [Payments & Credit](../06-domain/payments-and-credit.md), [Ledger](../06-domain/ledger.md), [Financial Calculations](financial-calculations.md), [Order Lifecycle](order-lifecycle.md), [Inventory](../06-domain/inventory-and-warehouses.md), [ADR-009](../01-architecture/decisions/ADR-009-capability-gates.md).
**Future improvements**: undo, supplier returns in reports, returned rows on the invoice, returns on the dashboard.
**Open questions**: none recorded here.
**Last review checklist**: [x] every statement matches shipped code, [x] nothing planned is described as built. Last reviewed: 2026-12-03.
