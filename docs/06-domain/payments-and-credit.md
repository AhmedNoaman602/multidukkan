# Payments, Credit & Refunds

A `Payment` row means "value was applied to an order". It is either **real money** (cash/transfer/etc., `is_auto_reversible = false`) or **applied store credit** (`method = 'credit'`, `is_auto_reversible = true`). That flag is load-bearing everywhere: cash flow reports, refund eligibility, cancellation logic.

## Schema highlights

`order_id`, `customer_id`, `amount`, `method` (enum, extended 2026-06-19 — check the migration for the current list), `payment_reference` (external transfer/receipt ref), `refunded_amount` (running counter, never decremented in normal flow), `is_auto_reversible`, `counts_as_cash`, `customer_return_id`, `paid_at`.

**Return offsets**: a customer return that pays an invoice writes a `method = return_offset` payment (`counts_as_cash = false`, `is_auto_reversible = false`, `customer_return_id` set — a database CHECK ties the method and the link). It settles the invoice but is not money: it can't be refunded or edited, and it doesn't count as cash collected. See [returns.md](../07-business-rules/returns.md).

Effective value of a payment is always **`amount − COALESCE(refunded_amount, 0)`** — every sum in the codebase uses this net form.

## The three payment entry paths (`PaymentService`)

```mermaid
graph LR
    A[POST /payments<br/>direct payment] -->|applies to one order| B[Payment + PAYMENT entry]
    A -->|excess| C[FIFO across other unpaid orders]
    C -->|still left| D[CREDIT_APPLY - overpayment credit]
    E[POST /payments/auto<br/>customer hands over a lump sum] --> F[FIFO oldest-first across ALL unpaid orders]
    F -->|left over| G[CREDIT_APPLY - manual credit]
```

1. **Direct** (`processDirectPayment`): pay a specific order. Rejects if already fully paid. Excess cascades FIFO to the customer's other unpaid orders (each allocation = its own Payment row + `PAYMENT` entry); any remainder becomes overpayment credit.
2. **Auto** (`processAutoPayment`): "the customer gave me 500, sort it out" — allocates FIFO by `created_at` across all unpaid orders; remainder becomes credit via `addCredit`.
3. **Automatic credit consumption** happens at *order creation*, not here (see [order-lifecycle.md](../07-business-rules/order-lifecycle.md)).

FIFO ordering is `created_at asc` — combined with backdated `order_date`, payments settle genuinely-oldest debt first. Intended.

## The payment day (`paid_on`, added 2026-12)

Both customer entry paths take an optional `paid_on` (a date). The owner often records yesterday's collections the next morning.

- **Rule** (`App\Rules\PaymentDate`): never in the future; today is always allowed; `store_staff` may only use today; admins and managers may pick any past day from the tenant's start date (`OpeningBalanceService::startDate`: the earliest opening balance — customer or supplier, debt or credit — else the shop's creation day). The screen gets the same limits from `GET /me` → `payment_dates: {can_pick_past, earliest}` (`PaymentDate::limitsFor`), so the date box never copies the rule.
- **What is saved** (`PaymentService::paidAtFor`): today or no date → now; a past day → **23:59:59 local** of that day, so it sorts after that day's invoices. `payments.paid_at` **and every ledger row the payment writes** (direct, FIFO overflow, credit) get that same instant (`LedgerService::createDated`), so every report that groups money by day sees it on the chosen day.
- **Accepted trade-off:** a payment typed later goes to whatever is unpaid *when it is typed* (oldest first), so its invoice link can differ from what happened in the shop; totals and balances stay right. Existing payments are never moved. A past day's reports change after back-dated entry — intended.
- `paid_on` is part of the retry-key hash: the same key with another day → 409.
- `GET /payments` filters by `paid_at` (was `created_at`).

Supplier payments don't take a day yet (planned with the supplier retry key).

## Cash sheets (`POST /cash-sheets`, added 2026-12)

The daily cash sheet: many customers' payments typed on one screen and saved as **one record**.

- **One request, one transaction, one Idempotency-Key** (`CashSheetService`): every line is saved or none is. Each line runs the same logic as `/payments/auto` (`PaymentService::applyAuto`, oldest-first, leftover → credit). All customers on the sheet are locked first **in id order**, so two sheets can't deadlock. A refused line answers 422 on `lines.N.*`.
- `sheet_date` = the payment day of every line (same `PaymentDate` rule). Up to 200 lines; the same customer may appear twice.
- **Tables:** `cash_sheets` (tenant, store, user, `sheet_date`, `total`) and `cash_sheet_lines` (customer, amount, method, position, `credit_amount`). `payments.cash_sheet_line_id` links each payment a line made. `credit_amount` is stored as a number at save time, so a later edit or refund can't change what a past sheet says went to credit. `idempotency_keys.cash_sheet_id` lets a retry of an all-credit sheet (no payment rows) still find its sheet.
- **Reading:** `GET /cash-sheets` (date filters like the orders list, 10 per page, newest first) and `GET /cash-sheets/{id}` (lines + the invoices each paid). Invoices are shown **as the payment is now** (amount, `refunded_amount`, `invoice_cancelled`), while the line's `amount` / `credit_amount` stay as typed — a line that no longer adds up is not proof of an edit. `CashSheetPolicy`: admins see every store's sheets, store users only their store's.
- Sheets are records: no edit or delete endpoint.

## Receipts (`customer_receipts`, added 2026-12)

A `Payment` is a piece of money on one invoice. A **receipt** is what the customer handed over once, before it was split:

```
500 cash -> receipt 500 (credit_amount 50)
              payment 200 -> invoice 12
              payment 250 -> invoice 15
              CREDIT_APPLY 50
```

- **Rule:** the receipt's payments + its `credit_amount` = its `amount`, all at the same `paid_at`.
- **Links:** nullable `receipt_id` on `payments`, `ledger_entries` (the PAYMENT and leftover CREDIT_APPLY rows) and `cash_sheet_lines`. Deleting a receipt that has any of them is refused.
- **Who writes one** (`source`): `/payments/auto` (`balance`), each cash sheet line (`sheet`), `/payments` (`invoice`), a sale paid at once (`sale`). It is written in the same transaction as its payments, so a refused payment leaves none and a retry makes no second one.
- **No receipt** when no money is handed over: store credit used on a sale (`method = credit`), a return offset, an opening credit.
- A refund or a cancelled invoice does not change the receipt: it says what was received.
- A receipt is never used to compute a balance; that stays with the ledger.
- `source` keeps the split order: `balance` and `sheet` paid the oldest invoice first, `invoice` and `sale` paid the chosen one first.
- Nothing reads receipts yet; editing and showing them comes next.

## Credit

Credit = the store owes the customer. Enters via: overpayment leftovers (direct or auto-payment), restored credit on cancellation. There is no manual "add credit": it was removed (D23) because it lowered the balance without paying any invoice, so unpaid invoices stayed unpaid; money handed over goes through auto-payment instead (debt first, excess → credit). Past manual `CREDIT_APPLY` rows stay. Leaves via: auto-consumption at order creation (`PAYMENT` + `CREDIT_CONSUMED` pair). Balance: `LedgerService::getCreditBalance()`. Credit payments **cannot be refunded as cash** — cancel the order instead (enforced in `issueRefund`).

## Refunds (`LedgerService::issueRefund`, `POST /customers/{c}/refund`)

Two modes, both capped and both incrementing `refunded_amount`:
- **Specific payment**: cap = that payment's net remaining; blocked for credit payments.
- **Whole order**: cap = order's total net *cash* paid (`cashOnly` scope); distributed FIFO across the order's cash payments.

Result: one `REFUND` ledger entry (debit — see [ledger.md](ledger.md) for why).

**Staff switch**: while the owner has staff cash refunds turned off (`tenants.staff_cash_refunds_enabled`), store staff get 403 on this endpoint before validation (`give-cash-refund` gate in `RefundCustomerRequest::authorize`). Owners and managers are unaffected.

## Editing payments

`PATCH /payments/{p}` → `LedgerService::adjustPayment`: updates amount+method and the linked `PAYMENT` entry in place ([ADR-006](../01-architecture/decisions/ADR-006-ledger-mutability-boundaries.md)). Blocked once any refund exists on the payment.

- **Cap**: a payment can't be raised above itself + what its invoice still owes (422 with the maximum). Lowering is always allowed, so an invoice overpaid by an old edit can be corrected.
- **History**: each edit that changes the amount or method writes one `audit_logs` row (old and new values, who) in the same transaction. It shows on the activity page with the invoice number.
- Money taken off an edited payment is not moved to other invoices, and a cash sheet line keeps the amount typed on the sheet. **The payment's receipt is not updated either**, so this edit must not be live together with receipts: it is replaced by editing the whole receipt.

## Known defects (do not silently "fix" — they're tracked)

- `processDirectPayment` throws `new \ValidationException(...)` (nonexistent root-namespace class) on the already-fully-paid path → fatals instead of a 422.

---
**Related documents**: [Ledger](ledger.md), [Order Lifecycle](../07-business-rules/order-lifecycle.md), [Financial Calculations](../07-business-rules/financial-calculations.md).
**Future improvements**: fix the defect above; decide whether payment edits should cascade excess like direct payments do.
**Open questions**: should refunds also be possible against credit balances (cash-out of credit) as a first-class flow? Currently only via `REFUND` after payment.
**Last review checklist**: [ ] method enum reference current, [ ] defect list updated after fixes. Last reviewed: 2026-12-23 (receipts added).
