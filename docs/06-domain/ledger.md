# The Ledger — Financial Source of Truth

`ledger_entries` is the single record of every financial event between the tenant and its customers **and** suppliers. All balance math flows from it, through `LedgerService` only ([ADR-003](../01-architecture/decisions/ADR-003-ledger-single-source-of-truth.md)). If the ledger and any other number disagree, the ledger wins and the other number is the bug.

## Two schemas in one table (important!)

The table serves two generations of design:

| | Customer entries (original) | Supplier entries (newer) |
|---|---|---|
| Identified by | `customer_id` set | `entity_type='supplier'`, `entity_id`, (`supplier_id` also set) |
| Debit/credit determined by | **`type` whitelist** (see below) | **`direction` column** (`debit`/`credit`) |
| Balance method | `getBalance` / `getBalancesForCustomers` | `getSupplierBalance` / `getBalancesForSuppliers` |

Do not mix idioms: customer entries don't use `direction`; supplier math doesn't inspect `type`. A future unification (moving customers to `entity_type`/`direction`) would be welcome but is a deliberate migration project, not a drive-by refactor.

## Entry types (`LedgerEntry::TYPES` + DB enum — both must be updated to add one)

| Type | Side (customer) | Created by | Meaning |
|---|---|---|---|
| `ORDER_CHARGE` | debit | `chargeOrder` | Customer owes for an order |
| `PAYMENT` | credit | `applyAmount` | Money (or applied credit) reduced the debt |
| `CREDIT_APPLY` | credit | `applyCreditOverPayment`, `addCredit` (auto-payment leftover only), `restoreCredit`, `openingCredit` | Store now owes customer (overpayment / restored on cancel / credit from the previous program; older rows may be the removed manual credit, D23) |
| `CREDIT_CONSUMED` | debit | `consumeCredit` | Customer's credit was spent on an order (pairs with a `PAYMENT` of equal amount) |
| `REVERSAL` | credit | `reverseOrder` | Order cancelled — cash portion of the charge undone |
| `REFUND` | debit | `issueRefund` | Cash handed back to the customer |
| `CREDIT_PAYOUT` | debit | `payOutCredit` (cash cancel), `payOutReturn` (cash return) | Customer credit paid out in cash; no `payments` row |
| `RECEIPT_REVERSAL` | debit | `reverseReceipt` | A wrong payment undone in full, before the corrected one is written |

Opening balances (moving in from a previous program) write only existing types: an old debt is an item-less `orders` row (`kind = opening`, `OB-NNN`) charged with `ORDER_CHARGE`; an old credit is one `CREDIT_APPLY` with `reference_type = opening`, `created_at` = the eve of go-live. A customer gets one or the other, and only before any real activity (`OpeningBalanceService`). Suppliers follow the same rule: an old debt is an item-less `purchase_orders` row (`kind = opening`, `POB-NNN`) charged with `PURCHASE_CHARGE`; an old credit is one `SUPPLIER_OPENING_CREDIT` (credit side, `reference_type = opening`, written by `supplierOpeningCredit`), the only opening that needed a new type, because no existing supplier type means "credit with no money moved".

Customer returns write only existing types: `PAYMENT` for each invoice a return pays (with a `return_offset` payment), `CREDIT_APPLY` for the leftover, and `CREDIT_PAYOUT` when that leftover is given back in cash; the last two carry `reference_type = customer_return`. See [returns.md](../07-business-rules/returns.md).

| `PURCHASE_CHARGE` | debit (supplier dir.) | `purchaseCharge` | Tenant owes supplier for a PO |
| `SUPPLIER_PAYMENT` | credit (supplier dir.) | `applySupplierPayment` | Tenant paid the supplier |
| `PURCHASE_REVERSAL` | credit (supplier dir.) | `reversePurchaseOrder` | PO cancelled |

## The balance formulas (documented; the code in `LedgerService` is authoritative)

```
customer_balance = Σ(ORDER_CHARGE, CREDIT_CONSUMED, REFUND, CREDIT_PAYOUT, RECEIPT_REVERSAL)
                   − Σ(PAYMENT, CREDIT_APPLY, REVERSAL)
                   > 0 → customer owes store; < 0 → store owes customer (credit line)

customer_credit  = max(0, Σ CREDIT_APPLY of receipts not replaced − Σ(CREDIT_CONSUMED, CREDIT_PAYOUT))

supplier_balance = Σ(direction=debit) − Σ(direction=credit)   > 0 → tenant owes supplier
```

Why `REFUND` is a debit: refunding cash reduces what the store owes the customer — it moves the balance back toward "customer owes". Why `CREDIT_CONSUMED` exists at all when a `PAYMENT` is also written: `PAYMENT` settles the *order*; `CREDIT_CONSUMED` decrements the *credit pool*. Removing either breaks a different formula.

## Mutability

Append-only. No edits, no soft deletes, no hard deletes, ever ([ADR-012](../01-architecture/decisions/ADR-012-replace-a-receipt-to-correct-it.md)). A wrong payment is undone with one `RECEIPT_REVERSAL` and written again.

- The replaced receipt's entries stay in the ledger. `getBalance` counts them and their reversal, which cancel out.
- A query that lists entries or sums one type must skip them with `whereNotExists(LedgerEntry::receiptReplaced())`, as the statement and `getCreditBalance` do.
- **Until the old edit is removed:** `adjustPayment` still overwrites a `PAYMENT` entry in place. It goes when the balance page moves to receipts. Don't extend it.

## Reference columns

`reference_type` + `reference_id` point at the causing record. **Known inconsistency**: values mix conventions — `'order'`, `'payment'`, `'manual'`, `'opening'`, `'supplier_payment'` (strings) vs `PurchaseOrder::class` (FQCN). The `reference()` morphTo only resolves FQCN entries. Standardize when next touched; until then, query by the string each writer actually used.

`receipt_id` (nullable, 2026-12) groups the `PAYMENT` and `CREDIT_APPLY` rows written for the same money received. It is a separate column, not a new `reference_type`, because the customer statement groups its rows by `reference_type`. See [Receipts](payments-and-credit.md#receipts-customer_receipts-added-2026-12).

---
**Related documents**: [Financial Calculations](../07-business-rules/financial-calculations.md), [Payments & Credit](payments-and-credit.md), ADRs [003](../01-architecture/decisions/ADR-003-ledger-single-source-of-truth.md)/[004](../01-architecture/decisions/ADR-004-stored-order-total.md)/[012](../01-architecture/decisions/ADR-012-replace-a-receipt-to-correct-it.md).
**Future improvements**: unify customer entries onto `entity_type`/`direction`; standardize `reference_type` to FQCN morphs.
**Open questions**: store-level ledger filtering (`store_id` nullable since 2026-03-28) — is per-store P&L a requirement?
**Last review checklist**: [ ] type table matches `LedgerEntry::TYPES` and enum migrations, [ ] formulas match `LedgerService`. Last reviewed: 2026-12-25.
