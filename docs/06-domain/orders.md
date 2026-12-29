# Orders & Order Items

An order is a **sale event**: an immutable-ish snapshot of what was sold, to whom, at what price, plus a charge on the customer's ledger. Full step-by-step flows live in [order-lifecycle.md](../07-business-rules/order-lifecycle.md); this doc is the entity reference.

## Orders — schema highlights

| Column | Meaning | Rules |
|---|---|---|
| `invoice_number` | `YYYY-NNN` per tenant/year | Generated in `OrderService::generateInvoiceNumber` (counts cancelled orders too, so a number is never used twice) |
| `customer_name_snapshot` | Name at sale time | Survives customer edits/deletes |
| `discount` | Order-level absolute discount | Clamped to `[0, items_total]`. Always `0` while `manual_total` is set |
| `manual_total` | Owner's override of the charge, nullable | `null` = no override. Mutually exclusive with `discount`: setting it zeroes the discount. Set at creation only |
| `total` | **Stored** final charge | Written once at creation, never changed ([ADR-004](../01-architecture/decisions/ADR-004-stored-order-total.md)). Equals `manual_total` when one is set — the owner can charge any amount regardless of computed items total |
| `order_date` | The date on the invoice, can be backdated | A calendar date; `created_at` stays the real moment it was entered. Reports and the order list use `order_date`. Payments use `created_at` (oldest entered first), so a backdated invoice does not jump the queue |
| `created_by` | User who made the sale | |
| `deleted_at` | Soft delete = **cancelled** | Cancellation ≠ removal; see lifecycle doc |

**Status is never stored.** `Order::isSettled()` (all payments incl. store-credit ≥ total) and `Order::cashReceived()` (real money only, `counts_as_cash = true`: no store credit, no return offsets) are the two distinct questions — don't conflate them. "Unpaid" queries use `scopeWhereUnpaid` (SQL subquery on payments net of refunds).

## Order items — schema highlights

`product_id` (FK for analytics) + `product_name` (snapshot), `quantity`, `unit_type` (`base`|`secondary`), `unit_price` (snapshot, tier-resolved or overridden, already converted for secondary units), `warehouse_id` (NOT NULL — the location the line's stock left from, always the store's shelf for new sales; the API prohibits it in payloads, [ADR-010](../01-architecture/decisions/ADR-010-stock-locations-and-shelf-fulfillment.md)).

**Line merging**: at creation, lines with identical (`product_id`, `unit_type`, `conversion_factor`, `unit_price`) merge into one row by summing quantity. Different unit types stay separate rows, and so do different prices: a typed price starts a new line instead of silently replacing the other line's snapshot (MUL2-26, [ADR-005](../01-architecture/decisions/ADR-005-snapshot-pricing.md)). Prices are compared to 4 decimals, the price scale (`OrderService::priceKey`, [ADR-011](../01-architecture/decisions/ADR-011-money-precision.md)). Stock need is summed **per product** across lines (1 box + 5 pcs = one need of 17).

## Mutation surface (all in `OrderService`)

| Action | Endpoint | Money effect | Stock effect |
|---|---|---|---|
| Create | `POST /orders` | `ORDER_CHARGE`; auto credit-consume; optional `pay_immediately` cash payment | `StockFulfillmentService::fulfill` at the shelf: refill from storage if short (replenishment transfer), then `SALE` |
| Update notes or date | `PATCH /orders/{order}` | none. A discount or `manual_total` is refused (422, the invoice is final) | none |
| Change or add an item | `PATCH /orders/{order}/items/{item}`, `POST /orders/{order}/items` | Always refused (422, the invoice is final) | none |
| Cancel | `POST /orders/{order}/cancel` | Restores credit; `REVERSAL` for the rest. If something was paid, the user chooses cash back or customer credit ([rules](../07-business-rules/order-lifecycle.md#cancellation-cancelorder--soft-delete--full-unwind)) | Restore every line to its recorded location; replenishments stay |

---
**Related documents**: [Order Lifecycle](../07-business-rules/order-lifecycle.md), [Payments & Credit](payments-and-credit.md), [Ledger](ledger.md).
**Future improvements**: consider `manual_total` audit trail (who overrode, from what).
**Last review checklist**: [ ] mutation table matches `OrderService` + routes, [ ] status helpers unchanged. Last reviewed: 2026-07-08.
