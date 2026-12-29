# Costing & Inventory Rules

The rules that keep stock counts and cost numbers honest across units, warehouses, and purchase orders.

## Rule 1 — Base units are the only truth

`inventory.quantity`, `inventory_transactions.quantity`, and `products.cost_price` are **always in base units**. Secondary units (`unit_type = 'secondary'`) exist only at the input/display edge and are converted immediately on entry:

```
stock_qty  = input_qty  × conversion_factor
unit_price = input_price(or tier price) × conversion_factor   // price per secondary unit
```

Conversion currently lives in three places (`OrderService`, `PurchaseOrderService`, `InventoryService::adjustStock`). **Any change to conversion semantics must hit all three** — a partial change silently corrupts stock. (Standing refactor candidate: extract a `UnitConverter`.)

Edge case: a product with a secondary unit but `conversion_factor` null/0 falls back to base behavior everywhere (`&& $product->conversion_factor` guards). Don't remove those guards.

## Rule 2 — Every stock mutation writes a transaction row

State (`inventory.quantity`) and history (`inventory_transactions`) move together, via `InventoryService` only. Which event writes which type: see [inventory-and-warehouses.md](../06-domain/inventory-and-warehouses.md).

## Rule 3 — Stock movements per business event

| Event | Movement | Notes |
|---|---|---|
| Order created | take each product's need from the shelf, after refilling it from storage if it is short | needs are summed per product first, so two lines of one product can't take more than there is. Steps: [inventory-and-warehouses.md](../06-domain/inventory-and-warehouses.md#shelf-first-fulfillment-part-4) |
| Order cancelled | put every line back where it was taken from | in base units, using the line's own `conversion_factor` |
| PO created | receive every line at its chosen location | |
| PO cancelled | deduct what was received | refused when the received stock is no longer there, so it can't go below zero |
| Manual adjust | in/out with floor check on out | requires direction + optional secondary unit |

## Rule 4 — Weighted-average cost (full spec)

On **every PO line**, in input order:

```
current_stock = runningStock[product] ?? pre-PO total stock across ALL warehouses
current_cost  = runningCost[product]  ?? product.cost_price ?? line price
new_avg       = (current_stock × current_cost + line_qty × line_price) / (current_stock + line_qty)
              (fallback: line_price when denominator ≤ 0)
product.cost_price = round(new_avg, 4); update running maps     (4 decimals: ADR-011)
```

Consequences to remember:
- Cost is **tenant-global**, not per-warehouse (stock is summed across warehouses).
- Lines *without* a warehouse still move the average (they represent purchased goods even if untracked).
- PO cancellation does **not** rewind the average ([ADR-008](../01-architecture/decisions/ADR-008-weighted-average-costing.md)).
- Sales never change cost. Only purchases do.
- `supplier_products.last_purchase_price` records the per-supplier price per base unit separately (rounded to 4 decimals) — negotiation data, not costing input.
- The line price per base unit is `round(unit_price / conversion_factor, 4)`: a box of 1000 for 48.50 is 0.0485 a piece. With 2 decimals it was 0.05, and a piece under 0.005 became a cost of 0.

## Rule 5 — Profit

`unit_profit = sale unit_price − product.cost_price` (as-of-now cost). Reports computing margin must state this caveat until cost is snapshotted on order items at sale time (planned improvement — would make historical profit exact).

## Two requests at the same time

- **Stock:** a sale locks the shelf and storage rows before it checks them, so two sales of the last piece can't both go through ([Inventory](../06-domain/inventory-and-warehouses.md#invariants)).
- **Invoice numbers:** two orders can pick the same next number. The unique index refuses the second one, and the service tries again with a new number.

---
**Related documents**: [ADR-008](../01-architecture/decisions/ADR-008-weighted-average-costing.md), [Inventory & Warehouses](../06-domain/inventory-and-warehouses.md), [Suppliers & POs](../06-domain/suppliers-and-purchase-orders.md).
**Future improvements**: `UnitConverter` extraction; cost snapshot on order items.
**Open questions**: per-warehouse costing — no requirement yet, revisit only if warehouses get different acquisition costs systematically.
**Last review checklist**: [ ] conversion sites still exactly three, [ ] cost spec matches `PurchaseOrderService`. Last reviewed: 2026-07-08.
