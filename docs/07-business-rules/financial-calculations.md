# Financial Calculations — The Complete Formula Reference

Every money formula in the system, with its single authoritative implementation. If you need one of these numbers, **call the listed method** — reimplementing any formula below is the project's cardinal sin (it shipped a production bug once; see [ADR-003](../01-architecture/decisions/ADR-003-ledger-single-source-of-truth.md)).

## Precision ([ADR-011](../01-architecture/decisions/ADR-011-money-precision.md))

Prices and costs keep **4 decimals** (`unit_price`, product prices, `cost_price`, `last_purchase_price`). Everything charged, paid or owed is in **piasters (2 decimals)**: order and purchase totals, discount, `manual_total`, payments, refunds, ledger entries, expenses, supplier payments. A total is computed from unrounded line amounts, then rounded **once to the nearest piaster**; the fraction is dropped and never becomes a credit or a debt. Example: 3 × 1.2345 = 3.7035 → total **3.70**; paying 3.70 settles it with balance 0.

## Balances (implementation: `LedgerService`)

| Number | Formula | Method |
|---|---|---|
| Customer balance | `Σ(ORDER_CHARGE + CREDIT_CONSUMED + REFUND) − Σ(PAYMENT + CREDIT_APPLY + REVERSAL)` | `getBalance` / batch `getBalancesForCustomers` |
| Customer credit | `max(0, Σ CREDIT_APPLY − Σ CREDIT_CONSUMED)` | `getCreditBalance` |
| Supplier balance | `Σ direction=debit − Σ direction=credit` (entity_type=supplier) | `getSupplierBalance` / batch `getBalancesForSuppliers` |

Sign convention: **positive customer balance = customer owes the store**; negative = store owes the customer (available credit line). Positive supplier balance = tenant owes the supplier. All balances `round(…, 2)`.

## Order money (implementations: `OrderService`, `PaymentService`, `Order` model)

| Number | Formula | Where |
|---|---|---|
| Items subtotal | `Σ(unit_price × quantity)` over order_items — not rounded (up to 4 decimals) | `OrderService` / SQL `SUM(unit_price * quantity)` |
| Effective discount | `max(0, min(discount, subtotal))`; forced to `0` when `manual_total` is set | `OrderService::createOrder` / `updateOrder` |
| Charge amount (order total) | `manual_total` if set, else `round(subtotal − discount, 2)` | `OrderService::createOrder` / `updateOrder`; later changes only via `adjustOrderCharge` |
| Payment net value | `amount − COALESCE(refunded_amount, 0)` | everywhere payments are summed |
| Settled amount | `Σ net value` of ALL payments (incl. credit) | `Order::settledAmount()` |
| Is settled | `settledAmount ≥ total` | `Order::isSettled()` |
| Cash received | `Σ net value` where `is_auto_reversible = false` | `Order::cashReceived()` |
| Order owed | `max(0, orderTotal − alreadyPaid)` where orderTotal recomputed from items − discount | `PaymentService` (all three paths) |
| Unpaid order filter | `total > Σ net payments` (SQL subquery) | `Order::scopeWhereUnpaid` |

**`manual_total` and `discount` are mutually exclusive.** Setting `manual_total` (create or `PATCH /orders/{o}`) stores `discount = 0` and charges exactly `manual_total`. Setting a discount later, adding an item, or adjusting an item clears `manual_total` (`null`) and recomputes `subtotal − discount`.

**Settled vs cash received are different questions.** An order fully paid by store credit is settled but produced zero cash. Dashboards/reports about cash flow use `cashReceived`; debt logic uses `settledAmount`.

## Allocation rules

- **FIFO everywhere**: excess direct payments, auto-payments, and whole-order refunds all distribute oldest-first (`created_at asc` for orders, `id asc` for an order's payments). No proportional splitting anywhere.
- **Credit auto-consumption at order creation**: `applyAmount = min(creditAvailable, chargeAmount)` where `creditAvailable = max(0, −balanceBefore)`. Writes a `credit`-method Payment (+`PAYMENT` entry) **and** a `CREDIT_CONSUMED` entry of the same amount.
- **Overpayment**: direct-payment excess first cascades FIFO to other unpaid orders; the true leftover becomes `CREDIT_APPLY` (overpayment credit). Auto-payment leftover becomes `CREDIT_APPLY` (manual credit).

## Refund caps

- Per payment: `amount ≤ payment.amount − refunded_amount`; credit payments never cash-refundable.
- Per order: `amount ≤ Σ net cash payments` on the order.

## Costing

Weighted average per PO line, base units, running per-product chain within a PO:
`new_avg = (stock × current_cost + purchased_qty × line_price) / (stock + purchased_qty)`; zero-denominator fallback → `line_price`; stored `round(new_avg, 4)`. Purchase line totals and the PO total (what the supplier is owed) are rounded to piasters. Details + rejected alternatives: [ADR-008](../01-architecture/decisions/ADR-008-weighted-average-costing.md). **Profit** is therefore as-of-now (`price − cost_price`); historical per-order profit is not yet computable (cost isn't snapshotted on order items — known limitation).

## Expenses & Net Profit (implementations: `ExpenseService`, `ReportController`)

| Number | Formula | Method |
|---|---|---|
| Total expenses (period) | `Σ amount WHERE expense_date BETWEEN from,to` | `ExpenseService::getTotalForPeriod` |
| Expenses by category | same, grouped by `category` | `ExpenseService::getCategoryBreakdownForPeriod` |
| Gross profit | `sales_gross_profit − returns_profit_reversed` | `ReportController::buildSummary` |
| Net profit | `gross_profit − total_expenses` | `ReportController::buildSummary` |

## Returns in reports (`CustomerReturnService::reportTotals`)

A return is its own event on its `return_date`; a reversal is another event on the shop day of `reversed_at`, with the opposite sign. The period a return was posted in keeps showing it after a reversal; old invoices are never touched.

| Number | Formula |
|---|---|
| `returns_value` | Σ `customer_return_items.line_value` of returns posted in the period |
| `returns_reversed_value` | same, for returns reversed in the period |
| `net_revenue` | `total_revenue − returns_value + returns_reversed_value` |
| `returns_original_cost` | Σ `base_quantity × order_items.unit_cost_at_sale`, posted − reversed |
| `returns_profit_reversed` | Σ `(line_value − original cost)`, posted − reversed |
| `returns_cost_difference` | Σ `base_quantity × (customer_return_items.unit_cost − unit_cost_at_sale)`, posted − reversed. Information only, never in profit |
| `returns_excluded_from_profit` / `_count` | returns whose invoice has a line of unknown cost: they lower revenue only |

`sales_gross_profit` is the old `gross_profit` and still equals Σ `profit_by_order`. Settlement (cash, credit, offsets) never changes these numbers.

Net profit inherits gross_profit's known limitation: uses **current** `product.cost_price`, not a historical snapshot, so past-period net profit will drift if costs change later. Expenses are **not** ledger entries — they intentionally live outside `LedgerService`/`ledger_entries` (they're operating costs, not customer/supplier debt), so this is the one place their totals get aggregated.

## Taxes

There are none. No VAT/tax fields exist anywhere. If taxes ever enter scope, they must be snapshotted per line (rate at sale time) — see [ADR-005](../01-architecture/decisions/ADR-005-snapshot-pricing.md) reasoning.

---
**Related documents**: [Ledger](../06-domain/ledger.md), [Payments & Credit](../06-domain/payments-and-credit.md), [Order Lifecycle](order-lifecycle.md).
**Future improvements**: snapshot cost on order items → true profit reports; reconciliation command (`orders.total` vs `ORDER_CHARGE`).
**Open questions**: none the code doesn't already answer.
**Last review checklist**: [ ] every formula spot-checked against its listed method. Last reviewed: 2026-07-08.
