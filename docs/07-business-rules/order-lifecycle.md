# Order Lifecycle — Create, Pay, Adjust, Cancel

The complete life of a sale. All flows in `OrderService`/`PaymentService`, all inside `DB::transaction` (one known gap noted below).

## Creation (`OrderService::createOrder`)

```mermaid
flowchart TD
    A[Validated input - no warehouse_id, it is prohibited] --> B[Prefetch customer + all products in 2 queries<br/>load the store's shelf - 422 if none]
    B --> C[Convert every line to base units<br/>sum the base need per product]
    C --> E[Resolve price per line:<br/>manual unit_price > tier a-e > base price<br/>secondary lines: price × conversion_factor]
    E --> F[Create order: invoice YYYY-NNN,<br/>customer_name_snapshot, optional backdated order_date]
    F --> G[Merge identical lines - product+unit_type+factor+unit price<br/>create order_items, all at the shelf]
    G --> S[StockFulfillmentService::fulfill<br/>lock shelf + storage rows in id order]
    S --> D{Shelf + store storage<br/>cover every product?}
    D -- no --> X[422 insufficient_store_stock - full rollback]
    D -- yes --> R[Shelf short? replenishment transfer per storage source<br/>fullest first, lowest id on ties<br/>then SALE from the shelf]
    R --> H[manual_total set? chargeAmount = manual_total, discount = 0<br/>else chargeAmount = round subtotal − clamped discount]
    H --> I[Store orders.total + manual_total + ORDER_CHARGE ledger entry]
    I --> J{Customer has credit?<br/>balanceBefore < 0}
    J -- yes --> K[Auto-apply min credit, charge:<br/>credit Payment is_auto_reversible=true<br/>+ PAYMENT + CREDIT_CONSUMED entries]
    J -- no --> L{pay_immediately?}
    K --> L
    L -- yes --> M[Cash payment for remaining charge − applied credit<br/>+ PAYMENT entry - QuickSale]
    L -- no --> N[Done - order carries debt on ledger]
    M --> N
```

Key subtleties:
- **Credit is consumed before cash, always, automatically.** The customer cannot owe-and-be-owed simultaneously after a new order (until credit runs out).
- `pay_immediately` pays `chargeAmount − appliedCredit` — never double-pays the credit-covered part.
- **The seller never picks a location.** Every line is sold from the store's shelf; a short shelf is refilled from the same store's storage in the same transaction, recorded as a `COMPLETED` replenishment transfer linked to the order, with no approval — `store_staff` sales use it too ([ADR-010](../01-architecture/decisions/ADR-010-stock-locations-and-shelf-fulfillment.md), [stock-transfers.md](../06-domain/stock-transfers.md)).
- Backdating (`order_date`) rewrites `created_at`, which FIFO payment allocation and reports sort by. Intended behavior for entering historical sales.

## Payment (see [payments-and-credit.md](../06-domain/payments-and-credit.md) for the three entry paths)

Status is always derived: **unpaid → partially paid → settled** is a spectrum computed from `Order::settledAmount()` vs `total`. There is no status column and there must never be one.

## Adjustment (post-creation edits)

| Edit | Path | Stock | Ledger |
|---|---|---|---|
| Item quantity/price | `adjustItem` | Increase: `fulfill` at the line's recorded location (a shelf line refills from storage) / decrease: restore to that location | Clear `manual_total`, recompute items − discount → `adjustOrderCharge` |
| Add item | `addItem` (merges into an existing identical shelf line if present) | `fulfill` at the shelf | same |
| Discount | `updateOrder` | none | same |
| Manual total | `updateOrder` | none | Set `discount = 0`, `adjustOrderCharge(manual_total)` |

Discount and manual total go through the same payment guard as item edits (fully paid → locked; partially paid → manager/admin only). A notes/`order_date`-only edit touches no money and skips the guard.
| Payment amount/method | `PaymentService::editReceipt` | none | `RECEIPT_REVERSAL`, then new `PAYMENT` / `CREDIT_APPLY` entries ([ADR-012](../01-architecture/decisions/ADR-012-replace-a-receipt-to-correct-it.md)); blocked after a refund or a cancel |

⚠️ `adjustItem` currently lacks a `DB::transaction` wrapper (unlike `addItem`) — a mid-flight failure can deduct stock without updating the ledger. Known gap; wrap it when next touched.

**After a customer return**: while an invoice has an active return it can't be cancelled and its date can't change (notes still can); an invoice that received a return offset can't be cancelled either. See [returns.md](returns.md).

## Cancellation (`cancelOrder` = soft delete + full unwind)

```mermaid
flowchart TD
    A[POST /orders/id/cancel] --> R{Active return on it,<br/>or paid by a return offset?}
    R -- yes --> X[422]
    R -- no --> B{Anything paid,<br/>not refunded yet?}
    B -- yes --> S[The user must choose:<br/>cash back, or customer credit]
    B -- no --> C
    S --> C[For each credit payment:<br/>CREDIT_APPLY restores the credit]
    C --> D[Restore each line's base quantity to its recorded warehouse_id<br/>replenishment transfers are not reversed]
    D --> E[REVERSAL entry for total − credit portion<br/>only if > 0]
    E --> G[Cash chosen:<br/>REFUND for the cash paid<br/>CREDIT_PAYOUT for the credit paid]
    G --> F[Soft-delete the order<br/>its payment rows stay]
```

**What was paid** goes back in the same step (`settlement`), so nobody has to refund first:

- `credit`: nothing more is written. The money becomes the customer's credit. Refused while the customer has other unpaid invoices.
- `cash`: refused when the credit that paid the invoice was already used elsewhere. Staff need the shop's staff cash refund setting.
- A walk-in customer can only get cash.

`GET /orders/{order}/cancellation` tells the screen the amounts and which choices are allowed (`LedgerService::cancellationSummary`). `DELETE /orders/{order}` is the older route and does the same.

The payment rows are not deleted: they stay with the cancelled order, and the ledger entries keep the balance exact.

Net ledger effect of create→cancel is always zero. Worked example, 100 EGP order paid 30 by credit: create → CHARGE 100 (d), PAYMENT 30 (c), CREDIT_CONSUMED 30 (d); cancel → CREDIT_APPLY 30 (c), REVERSAL 70 (c). Debits 130 = credits 130 ✓, and the 30 credit is available again ✓.

---
**Related documents**: [Orders](../06-domain/orders.md), [Payments & Credit](../06-domain/payments-and-credit.md), [Financial Calculations](financial-calculations.md).
**Future improvements**: transaction-wrap `adjustItem`; decide whether cancelling should be blocked or cascaded when items were partially adjusted after payments.
**Open questions**: is un-cancelling (restore) ever needed? Currently impossible (stock/ledger unwound).
**Last review checklist**: [ ] flowcharts match `OrderService` code paths, [ ] worked example still balances. Last reviewed: 2026-07-08.
