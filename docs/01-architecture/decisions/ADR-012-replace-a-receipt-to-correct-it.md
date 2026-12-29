# ADR-012: A wrong payment is undone and replaced, never edited in place

**Status**: Accepted **Date**: 2026-12-25 (decided 2026-12-23) **Supersedes**: [ADR-006](ADR-006-ledger-mutability-boundaries.md)

> **Transition finished (2026-12-25):** the balance page corrects receipts, and `LedgerService::adjustPayment` and `PATCH /payments/{payment}` are removed. A payment saved before receipts existed has no receipt, so it can't be corrected.

> **Suppliers too (2026-12-27):** a supplier payment is corrected the same way, with `supplier_receipts`, `SupplierPaymentService::editReceipt` (`PATCH /supplier-receipts/{supplierReceipt}`) and `SUPPLIER_RECEIPT_REVERSAL`. Owner only. Details: [Suppliers](../../06-domain/suppliers-and-purchase-orders.md#supplier-payments). The decision below does not change.

## Context
A customer hands over 500 once. The system splits it: 200 to invoice 12, 250 to invoice 15, 50 kept as credit. If the cashier meant 300, the mistake is in the 500, not in one of the pieces.

ADR-006 allowed `adjustPayment` to overwrite one piece and its ledger entry. That left the other pieces and the credit as they were, so the parts no longer added up to what the customer paid. It also made the ledger only "append-only, except".

Since 2026-12 a **receipt** (`customer_receipts`) records what was handed over, and links its payments, ledger entries and cash sheet line. A whole receipt can now be corrected at once.

## Decision
**Ledger entries are append-only, with no exceptions.** No `update()` or `delete()` on `LedgerEntry`, anywhere.

A payment is corrected through its receipt, with `PaymentService::editReceipt` (`PATCH /receipts/{receipt}`), in one transaction:

1. **Undo:** append one `RECEIPT_REVERSAL` (customer debit) for the old receipt's full amount, then soft-delete the old receipt and its payments. The invoices owe again.
2. **Replace:** save a new receipt (`replaces_receipt_id` points to the old one) and split the new amount as if it had been right from the start.

```
500 corrected to 300   RECEIPT_REVERSAL 500       balance up 500
                       PAYMENT 200 (invoice 12)   balance down 200
                       PAYMENT 100 (invoice 15)   balance down 100
                                                  the customer owes 200 more
```

Rules that come with it:

- **Same day:** the reversal and the new entries are dated when the money was received, so the old receipt and its reversal always fall in the same period.
- **Hidden, not lost:** the statement and the credit total skip a replaced receipt's entries together with their reversal (`LedgerEntry::receiptReplaced()`). `getBalance` counts all of them, and they cancel out.
- **Only the amount moves money:** if just the method or the reference changes, the new receipt copies the same pieces to the same invoices.
- **Refused** when a piece was refunded, when its invoice was cancelled, or when the new amount is below the credit already spent from it. A receipt that someone else already replaced answers 409.
- **History:** one `audit_logs` row with the old and new values, and who changed them.
- **Who** (changed 2026-12-26, before it was tenant admins only): the owner, any payment; a manager, their store's payments except what the owner recorded or corrected; staff, only their own, on the day it was received. A cashier could record 500, lower it to 300 later and keep the difference, so staff get only the time to fix a typing mistake.

Other corrections already append and do not change: cancelling an order (`REVERSAL`), cancelling a purchase (`PURCHASE_REVERSAL`), refunds (`REFUND`).

## Alternatives rejected
- **Keep editing in place (ADR-006)**: can't correct a payment that was split over several invoices, and destroys the first version.
- **Edit every piece of the receipt in place**: the parts would add up, but a lower amount means deleting ledger entries, and the original split would be lost.
- **Show the reversal on the statement**: ADR-006 was right that a typo should not give the customer three lines. The rows are kept and hidden instead.
- **Negative payment rows**: every payment list, refund check and report would have to handle them.
- **Date the correction on the day it is made**: Monday's total would stay wrong and Wednesday's would include money nobody received.

## Consequences
- The ledger holds the full history. A disputed balance can be explained row by row.
- **New queries must skip replaced payments.** `Payment` and `CustomerReceipt` do it through `SoftDeletes`; raw SQL needs `payments.deleted_at IS NULL`, and a query that lists ledger entries or sums one type needs `receiptReplaced()`.
- A report printed before a correction can differ from the same report on screen afterwards. The history explains why.
- One refunded or cancelled invoice blocks the correction of its whole receipt. Accepted for now, to keep the rule simple.
- **For AI sessions**: do not add an edit path to the ledger or bring back `adjustPayment`. A new in-place edit needs a superseding ADR.

---
**Related**: [Ledger](../../06-domain/ledger.md), [Payments & Credit](../../06-domain/payments-and-credit.md), [ADR-003](ADR-003-ledger-single-source-of-truth.md). **Last reviewed**: 2026-12-25.
