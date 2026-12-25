# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## How we work together

### Communication

Work thoroughly, communicate concisely. Explain things at my current level — not as if briefing a senior architect.

Lead with: **what you found → why it matters → what we should do next.**

Short sections and bullets over long reports. Don't repeat context I already have. Don't explain basic Laravel, PHP, React, Git, or database concepts unless directly relevant.

### Investigation vs communication

Be thorough investigating. Do **not** turn a thorough investigation into a long report.

When you find several things, prioritise:

- 🔴 **MUST FIX** — correctness, security, data integrity, or blocks the current task
- 🟡 **CAN SHIP** — meaningful but not blocking
- 🟢 **FUTURE** — legitimate, can wait

Don't classify theoretical edge cases as MUST FIX without evidence.

### Uncertainty

Investigate it rather than speculating. Say: *"I found X. I'm not sure whether Y happens in this flow, so I need to verify it."* No long speculative explanations before verification.

### Explaining code

Explain like we're working together:

> "This observer runs when a Product is deleted. It checks whether the product has financial or inventory history. If it does, deletion is blocked."

Not: *"This constitutes a domain-level enforcement mechanism within the aggregate lifecycle."*

### Architectural learning

I'm actively learning architecture and system design. On important features, help me understand: the requirement, the business rule, the data flow, where the rule is enforced, why the current approach exists, and the trade-offs.

Don't turn every task into a lecture. If a decision matters, explain it briefly and clearly. When I state my understanding of the architecture, verify it against the code and correct me where I'm wrong.

### Scope control

Don't expand the task. Mention unrelated findings briefly with a 🔴/🟡/🟢 tag; don't start fixing them without approval.

### Before making changes

State: what we're changing, why, which files/areas, and what we'll verify. For complicated changes, work step-by-step and let me review important decisions before continuing.

### Git

Before committing: state exactly what will be committed and verify the intended files. No unrelated commits, no commit trailers, no extra commits without approval.

### Output length

Default to concise. A good default response:

> Found the issue: X. It happens because Y. This matters because Z. I recommend A. One thing I need to verify first: B.

Produce a large report only when I ask for one, or when the work genuinely requires detailed documentation.

**Be thorough in the work. Be concise in the conversation.**

## What is this project?

MultiDukkan is a multi-tenant SaaS application for small businesses to manage multi-store inventory and sales. Laravel REST API + MySQL, consumed by a separate React frontend (multidukkan-frontend).

## Documentation — read before non-trivial changes

Long-lived engineering docs live in [`docs/`](docs/README.md). **AI sessions must read [`docs/09-ai-collaboration/ai-collaboration-guide.md`](docs/09-ai-collaboration/ai-collaboration-guide.md) before modifying code**, and the relevant `docs/06-domain/` + `docs/07-business-rules/` files before touching money, stock, or orders. ADRs in `docs/01-architecture/decisions/` record why locked decisions are locked — a change contradicting an Accepted ADR requires asking the user first. Where this file and `docs/` disagree, `docs/` is newer and wins.

## Current Status

- Phase 1 ✅ Complete — customers, products, orders, payments, ledger
- Phase 2 ✅ Complete — warehouses, inventory, inventory transactions
- Phase 2.5 ✅ Shipped organically — suppliers, purchase orders + weighted-average costing, supplier payments, price tiers (a–e), dual units, discounts, refunds, walk-in customers, reports, search, dashboard, AI endpoints
- Phase 3 🔓 In Progress — role enforcement (middleware/policies), stock transfers

## Standing Engineering Rules

**Performance is a top priority, not an afterthought.** Fix N+1 queries, unpaginated full-dataset fetches, and unnecessary payload size immediately when identified. The business owner (Ahmed's father) has explicitly prioritized speed as the most important quality attribute of MultiDukkan.

**Financial/ledger calculations have exactly one source of truth: `LedgerService`.** Never recompute balance, debt, or "amount owed" manually in a controller (e.g. `order.total - payments`). If a balance is needed anywhere, call `LedgerService::getBalance()` (single customer) or `getBalancesForCustomers()` (batch). If the method doesn't exist yet, add it there. This rule exists because a real production bug shipped from three different controllers independently reimplementing the same math and disagreeing with each other.

## Architecture Rules — Non-Negotiable

- `tenant_id` on every table
- Never store `order.status` — calculate from payments
- `order.total` IS stored (superseded old rule — see ADR-004): written once at creation and never changed afterwards
- Invoices are final once created: no added items, no quantity, price, discount or `manual_total` changes (only `notes` and `order_date` stay editable). More products need a new invoice; mistakes are fixed by cancelling
- `order_items.unit_cost_at_sale` is the line's historical cost per base unit, saved at creation under the product lock and never changed; COGS = `quantity × conversion_factor × unit_cost_at_sale` (NULL = unknown, excluded from profit)
- Snapshot product name + price on order items at sale time
- Ledger is append-only: never edit or delete entries. A wrong payment is undone and replaced through its receipt (`PaymentService::editReceipt`, ADR-012); other corrections append reversals. The old in-place `adjustPayment` is being removed: don't extend it
- Inventory transactions are append-only
- Business logic lives in Services — controllers stay thin
- FormRequests are gatekeepers — all validation lives there
- API Resources for all responses — never return raw models
- Always use `$request->validated()` — never `$request->all()`
- Type hint all service method parameters

## Stack

- Laravel (backend), MySQL
- Laravel Sanctum (token-based auth)
- PHPUnit for testing, Postman for API testing

## File Structure

- `app/Http/Controllers/Api/V1/` — all controllers
- `app/Http/Requests/` — all FormRequests
- `app/Http/Resources/` — all API Resources
- `app/Services/` — all business logic (LedgerService, OrderService, PaymentService, InventoryService)
- `app/Models/` — all Eloquent models
- `app/Rules/` — custom validation rules (`BelongsToTenant`, `OrderBelongsToCustomer`)
- `database/migrations/`, `database/factories/`
- `tests/Feature/` — all feature tests

## Database — Key Notes

- `inventory` table is named singular — `$table = 'inventory'` set on model
- `order_items.warehouse_id` is NOT NULL — the location the line's stock left from, always in the order's own store (ADR-010)
- `warehouses.type` is `shelf` or `storage` — every store has exactly one shelf, created with the store
- `customers` has `created_by_store_id` (nullable) — tracking only, not a restriction
- `ledger_entries` and `inventory_transactions` have no soft deletes — append only
- `users.store_id` nullable (null = tenant_admin)

## Auth & Roles

- Laravel Sanctum, token based
- Three roles (string column, not a roles table): `tenant_admin`, `store_manager`, `store_staff`
  - `tenant_admin`: `store_id = null`, full access
  - `store_manager`: `store_id` = their store, full access within store
  - `store_staff`: `store_id` = their store, limited access (orders + payments + read-only inventory/products + request transfers, once the request flow exists)

## Stock Transfer Rules

See [docs/06-domain/stock-transfers.md](docs/06-domain/stock-transfers.md).

- Same store only — source and destination are two locations (shelf or storage) of one store
- **Manual transfers (built, MVP):** tenant_admin or the source store's manager; completed immediately (`status = COMPLETED`, no approval step). `store_staff` gets 403 — the staff request/approve flow is not built yet
- **Replenishment transfers (built, Part 4):** system-generated during a sale whose shelf is short (`StockFulfillmentService`), `type = replenishment`, linked to the order, no approval — `store_staff` sales use it too. Clients can never create one
- **Sales are taken from the shelf:** `warehouse_id` is prohibited in order payloads; the shelf is refilled from the same store's storage only (fullest first, lowest id on ties), inside the sale's transaction
- Atomic: deduct source, add destination, log `TRANSFER_OUT` + `TRANSFER_IN` sharing the transfer's `batch_id`, all through `InventoryService::transferStock`
- Lines save the entered unit (`quantity`, `unit_type`, `conversion_factor`, `unit_name`); stock moves in base units
- Zero ledger entries — inventory only
- Statuses: `PENDING`, `APPROVED`, `REJECTED`, `COMPLETED` (only `COMPLETED` is used until the request flow exists)

## Locked Decisions — Never Revisit

- Sanctum for auth
- String role column (not a roles table)
- Source store approves transfers; store_staff cannot approve
- Products managed by tenant_admin only
- No ledger entries for transfers
- `order_items.warehouse_id` NOT NULL; one shelf per store, which can't be deleted (ADR-010, supersedes ADR-007)
- Warehouse deletion blocked if stock > 0

## Test Rules

- Always use `RefreshDatabase`
- Always declare typed properties in `setUp()`
- Never hardcode IDs — always use factories
- Always use `/api/` prefix in routes
- Wrap single resource assertions with a `data` key
- Negative tests must verify DB state too
