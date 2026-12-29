# Domain Overview

MultiDukkan models a small merchant's world: stores selling products to customers (often on credit), stocked from warehouses, replenished from suppliers, with every piastre tracked in one ledger.

## Entity relationship map

```mermaid
erDiagram
    TENANT ||--o{ STORE : has
    TENANT ||--o{ USER : has
    STORE o|--o{ USER : "employs (null = tenant_admin)"
    TENANT ||--o{ CUSTOMER : has
    TENANT ||--o{ PRODUCT : has
    TENANT ||--o{ SUPPLIER : has
    TENANT ||--o{ WAREHOUSE : has
    CUSTOMER ||--o{ ORDER : places
    ORDER ||--|{ ORDER_ITEM : contains
    ORDER ||--o{ PAYMENT : "settled by"
    PRODUCT ||--o{ ORDER_ITEM : "snapshotted into"
    WAREHOUSE o|--o{ ORDER_ITEM : "fulfills (nullable)"
    WAREHOUSE ||--o{ INVENTORY : holds
    PRODUCT ||--o{ INVENTORY : "stocked as"
    INVENTORY ||--o{ INVENTORY_TRANSACTION : "logged by"
    SUPPLIER ||--o{ PURCHASE_ORDER : fulfills
    PURCHASE_ORDER ||--|{ PURCHASE_ORDER_ITEM : contains
    SUPPLIER ||--o{ SUPPLIER_RECEIPT : "is handed"
    SUPPLIER_RECEIPT o|--o{ SUPPLIER_PAYMENT : "split into"
    PURCHASE_ORDER o|--o{ SUPPLIER_PAYMENT : "settled by (null = credit)"
    SUPPLIER_SHEET ||--|{ SUPPLIER_SHEET_LINE : contains
    SUPPLIER_RECEIPT ||--o| SUPPLIER_SHEET_LINE : "typed on"
    SUPPLIER }o--o{ PRODUCT : "supplier_products pivot"
    CUSTOMER ||--o{ LEDGER_ENTRY : "debits/credits"
    SUPPLIER ||--o{ LEDGER_ENTRY : "debits/credits"
    UNIT }o--|| TENANT : "custom units"
```

## Tenancy

`tenant_id` on every business table, filtered by the `ScopedToTenant` global scope on 15 models and scoped explicitly on top of it — the scope no-ops without an authenticated user, so it is a safety net rather than the only layer (see [backend-architecture.md](../01-architecture/backend-architecture.md#multi-tenancy-model)). A `Tenant` has many `Store`s; users belong to the tenant and optionally to one store (`store_id` null = `tenant_admin`).

## Entity index

| Entity | Doc | One-line identity |
|---|---|---|
| Customer | [customers.md](customers.md) | Who buys, at which price tier, with what debt |
| Product / Unit | [products-and-units.md](products-and-units.md) | What is sold, at five price tiers, in up to two units |
| Order / OrderItem | [orders.md](orders.md) | A sale: snapshot of what was sold at what price |
| Payment | [payments-and-credit.md](payments-and-credit.md) | Money in, credit applied, refunds out |
| CashSheet / CashSheetLine | [payments-and-credit.md](payments-and-credit.md#cash-sheets-post-cash-sheets-added-2026-12) | Many customers' payments for one day, saved as one record |
| CustomerReceipt | [payments-and-credit.md](payments-and-credit.md#receipts-customer_receipts-added-2026-12) | The full amount a customer handed over once, linked to the payments and credit it became |
| LedgerEntry | [ledger.md](ledger.md) | **The financial source of truth** |
| Inventory / Warehouse / InventoryTransaction | [inventory-and-warehouses.md](inventory-and-warehouses.md) | Where stock physically is, and every movement |
| StockTransfer / StockTransferItem | [stock-transfers.md](stock-transfers.md) | Moving stock between locations of one store |
| Supplier / PurchaseOrder / SupplierPayment | [suppliers-and-purchase-orders.md](suppliers-and-purchase-orders.md) | Who we buy from, at what cost, with what debt |
| SupplierReceipt | [suppliers-and-purchase-orders.md](suppliers-and-purchase-orders.md#supplier-payments) | The full amount we handed a supplier once, linked to the payments it became |
| SupplierSheet / SupplierSheetLine | [suppliers-and-purchase-orders.md](suppliers-and-purchase-orders.md#supplier-sheets-post-supplier-sheets-added-2026-12) | Many suppliers' payments for one day, saved as one record |
| SupplierReturn / SupplierRefund | [returns.md](../07-business-rules/returns.md#supplier-returns) | Goods sent back to a supplier; money he paid back |

Not yet built (Phase 3): **StockTransfer** — moving inventory between stores with request/approve workflow. Rules are pre-decided in `CLAUDE.md` (source store approves; staff request only; zero ledger entries; atomic `TRANSFER_OUT`/`TRANSFER_IN`).

## Cross-cutting schema notes

- `inventory` table name is **singular** (`protected $table = 'inventory'` on the model).
- `ledger_entries` and `inventory_transactions` have **no soft deletes** — they are history.
- Snapshot columns (`product_name`, `customer_name_snapshot`, `supplier_name_snapshot`, `unit_price`) exist so history survives edits/deletions ([ADR-005](../01-architecture/decisions/ADR-005-snapshot-pricing.md)).
- Invoice numbers: `YYYY-NNN` per tenant per year, generated in `OrderService`/`PurchaseOrderService` from the last invoice's number, read after the last dash, so it continues past 999.

---
**Related documents**: all entity docs above; [Business Rules](../07-business-rules/financial-calculations.md).
**Future improvements**: add `stock-transfers.md` when Phase 3 lands; ERD column-level detail if onboarding pain appears.
**Open questions**: none recorded here.
**Last review checklist**: [ ] ERD matches migrations, [ ] entity index complete. Last reviewed: 2026-07-08.
