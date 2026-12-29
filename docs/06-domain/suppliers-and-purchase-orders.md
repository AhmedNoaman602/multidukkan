# Suppliers, Purchase Orders & Supplier Payments

The purchasing side mirrors the sales side: PO ≈ order, supplier payment ≈ payment, supplier ledger balance ≈ customer balance — but with **direction-based** ledger entries and **cost averaging** as the extra responsibility.

## Suppliers

Tenant-scoped, soft-deletable. Financial position via `LedgerService::getSupplierBalance()` (positive = tenant owes supplier); lists batch with `getBalancesForSuppliers()`. Sub-resources: `/suppliers/{s}/balance`, `/ledger`, `/summary`, `/receipts`, `/statement`, `/refunds`, `/products`. A supplier with purchase orders, payments or ledger entries can't be deleted (`SupplierObserver::deleting`).

`GET /suppliers/{s}/statement?from=&to=` — the account statement (كشف حساب مورد): opening balance, one row per document with a running balance, totals, summary and closing balance (= `getSupplierBalance()` when `to` is today). `SupplierStatementService` only groups and labels; every amount and date rule comes from `LedgerService`. `debit` / `credit` keep the ledger's direction (a purchase is a debit); the page prints debit as له. Purchases are dated by their invoice date, everything else by the shop day it was entered. Dates default to 1 January → today. Tenant admin only (`SupplierPolicy::view`; managers and staff get 403).

**`supplier_products` pivot** (managed via `SupplierProductController` attach/bulk/update/detach, and auto-updated by every PO): `cost_price`, `last_purchase_price`, `last_purchased_at`, `is_preferred`, `notes`. This is purchasing intelligence per supplier — distinct from the product's blended `cost_price`.

## Purchase orders (`PurchaseOrderService::createPurchaseOrder`)

One transaction, in order:
1. **Tenant guard**: supplier + all products fetched scoped to the tenant; any miss → reject the whole PO (`InvalidArgumentException`). No silent line-dropping.
2. **Unit normalization**: secondary-unit lines converted to base quantity and base-equivalent unit price.
3. PO header created with `supplier_name_snapshot` and its own `YYYY-NNN` invoice sequence (separate from orders).
4. Per line: item row created (snapshot columns) → **weighted-average `cost_price` recomputed** with the running per-product map ([ADR-008](../01-architecture/decisions/ADR-008-weighted-average-costing.md)) → stock received into the line's location (required), logged as `PURCHASE_IN`.
5. Pivot `syncWithoutDetaching` with `last_purchase_price`/`last_purchased_at` (single batched call).
6. `PURCHASE_CHARGE` ledger entry for the PO total (direction: debit).
7. **Our credit with the supplier is spent on it** (`applyCreditToPurchaseOrder`): up to the PO total, see [Credit](#credit-with-the-supplier).

```mermaid
sequenceDiagram
    participant Ctrl as PurchaseOrderController
    participant Svc as PurchaseOrderService
    participant Inv as InventoryService
    participant Led as LedgerService
    participant Pay as SupplierPaymentService
    Ctrl->>Svc: createPurchaseOrder(validated)
    Svc->>Svc: tenant guard + unit normalization
    Svc->>Svc: create PO + items, update cost_price per line
    Svc->>Inv: restoreStock per line → PURCHASE_IN
    Svc->>Led: purchaseCharge(total) → PURCHASE_CHARGE
    Svc->>Pay: applyCreditToPurchaseOrder
    Svc-->>Ctrl: PurchaseOrder (all-or-nothing)
```

**Cancellation** (`cancelPurchaseOrder`): take the received stock back out (`PURCHASE_OUT`), `PURCHASE_REVERSAL` for the PO total, give back the credit that paid it, soft-delete. **`cost_price` is not rewound** — accepted imprecision (ADR-008). Refused when:
- the PO has a return;
- the received stock is no longer in its location;
- a payment is still on it (`PurchaseOrderObserver::deleting`): cancel that payment first. An offset from another purchase's return can't be cancelled.

Only a PO's `notes` can be edited (`PATCH /purchase-orders/{id}`). A wrong line or price: cancel and recreate.

## Supplier payments

The same model as customer payments: a **receipt** (`supplier_receipts`) is the money we handed over once, and its payments say where it went. All in `SupplierPaymentService`; the split and every ledger entry are in `LedgerService`. Owner only.

```
We owe 200 (purchase 031) + 150 (purchase 032) and pay 500 cash

supplier_receipts   500
supplier_payments   200 -> purchase 031
                    150 -> purchase 032
                    150 -> no purchase (our credit with the supplier)
ledger_entries      one SUPPLIER_PAYMENT per payment
```

**Rule:** a receipt's payments always add up to its amount.

### Paying (`POST /supplier-payments`)

- `purchase_order_id` given: that purchase first, then the oldest unpaid ones (`source = purchase`). Without it: oldest first (`source = balance`). "Oldest" is `created_at`, then id. The rest is kept as credit.
- `paid_on`: the day the money was paid. Same rule and same saved time as customers ([The payment day](payments-and-credit.md#the-payment-day-paid_on-added-2026-12)). The receipt, its payments and its ledger entries all get that day.
- `Idempotency-Key` header: the same key and details again return the first payment; other details answer 409.
- **No receipt** when no money is handed over: credit used on a purchase (`method = credit`) and a return offset (`method = return_offset`).

### Correcting (`PATCH /supplier-receipts/{id}`)

Amount and method. `editReceipt` undoes the whole receipt and writes a new one, as [ADR-012](../01-architecture/decisions/ADR-012-replace-a-receipt-to-correct-it.md) says:

```
before   receipt A 500   200 -> 031, 150 -> 032, 150 credit
edit     500 to 300
after    receipt A       soft-deleted with its payments, SUPPLIER_RECEIPT_REVERSAL 500
         receipt B 300   200 -> 031, 100 -> 032   (replaces_receipt_id = A)
```

- The day, the `source` and the chosen purchase stay. If only the method changes, the same pieces are copied.
- **Used credit stays:** if 50 of the receipt's credit already paid another purchase, those 50 stay credit and the rest is split. An amount below 50 is refused.
- A cancelled payment can't be corrected. A different correction of an already replaced receipt answers 409.
- A sheet's line points to the new receipt, and the sheet's total changes by the difference.
- One `audit_logs` row keeps the old and new values.
- Later payments stay where they are, so a paid purchase can owe money again. The supplier summary marks it with `unpaid_after_correction` (`LedgerService::purchasesLostToCorrections`).

### Cancelling (`DELETE /supplier-receipts/{id}`)

For a payment that never happened. `cancelReceipt` takes back the **whole** payment, never one purchase or only the credit:

- One `SUPPLIER_PAYMENT_REVERSAL` per payment, dated the day of the cancel. The payments are soft-deleted, the receipt stays, so it still shows as cancelled.
- **Refused if any of its credit was used.**
- On a sheet the line stays, and the sheet's total no longer counts it.

Corrected or cancelled? Both leave soft-deleted payments. Only a corrected receipt is soft-deleted itself.

A payment saved before receipts existed has none, so it can't be corrected or cancelled.

### Reading

`GET /suppliers/{s}/receipts`: ten per page, newest first, one row per receipt with the purchases it paid, its credit, its sheet, its last change and `can_edit`. `search` matches a purchase number or the exact amount. `GET /supplier-payments` (date filters, not used by the app today) lists the single payments with their sum, without `credit` and `return_offset`.

## Credit with the supplier

Money the supplier holds for us. It comes from paying too much, from a [return](../07-business-rules/returns.md#supplier-returns), or from the previous program (opening credit). It is one total per supplier, not tied to the payment it came from.

- **Used** by the next purchase automatically: a `credit` payment on it, with `SUPPLIER_PAYMENT` and `SUPPLIER_CREDIT_CONSUMED` for the same amount, so the balance doesn't move twice. Cancelling that purchase gives it back (`restoreCreditOf`).
- **Paid back** by the supplier in money: `POST /suppliers/{s}/refunds`, see [returns.md](../07-business-rules/returns.md#supplier-returns).

Two numbers, both in `LedgerService`:

| Method | Answers | Where |
|---|---|---|
| `supplierAvailableCredit` | How much credit is left after our debts? (the balance below zero) | A new purchase, a refund, the supplier summary |
| `unspentSupplierCredit` | How much credit was not used yet, even while we owe on another purchase? | Correcting or cancelling a payment |

## Supplier sheets (`POST /supplier-sheets`, added 2026-12)

Many suppliers' payments typed on one screen and saved as one record. The supplier side of the [cash sheet](payments-and-credit.md#cash-sheets-post-cash-sheets-added-2026-12).

- One request, one transaction, one Idempotency-Key (`SupplierSheetService`): every line is saved or none is. Suppliers are locked first, in id order. A refused line answers 422 on `lines.N.*`.
- `sheet_date` is the payment day of every line. Up to 200 lines; a supplier may appear twice.
- Each line pays like `POST /supplier-payments` without a chosen purchase (`source = sheet`).
- **Tables:** `supplier_sheets` (user, `sheet_date`, `total`) and `supplier_sheet_lines` (position and `supplier_receipt_id`). Unlike `cash_sheet_lines`, a line stores no supplier, amount or method: they are read from its receipt.
- `GET /supplier-sheets` (ten per page, newest first) counts only payments that were not cancelled. `GET /supplier-sheets/{id}` returns every line, the cancelled ones too.
- No edit or delete of its own: correct or cancel a line's receipt.
- Owner only (`SupplierSheetPolicy`). A supplier sheet has no store.

---
**Related documents**: [Ledger](ledger.md) (supplier schema half), [Payments & Credit](payments-and-credit.md) (the customer side), [Returns](../07-business-rules/returns.md#supplier-returns), [Costing Rules](../07-business-rules/costing-and-inventory-rules.md), [ADR-008](../01-architecture/decisions/ADR-008-weighted-average-costing.md), [ADR-012](../01-architecture/decisions/ADR-012-replace-a-receipt-to-correct-it.md).
**Future improvements**: PO receiving as a separate step from creation (ordered ≠ received) if the business starts ordering ahead.
**Open questions**: PO update/partial-receive requirements — none yet; whether managers may enter supplier sheets.
**Last review checklist**: [ ] flow matches `PurchaseOrderService` and `SupplierPaymentService`, [ ] pivot columns current. Last reviewed: 2026-12-29.
