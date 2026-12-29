# MultiDukkan — Frontend Guide

The frontend is a **separate repository**: `multidukkan-frontend`, a sibling directory to this one.
This guide documents it from the backend developer's point of view — enough to trace a change from
the UI to the API and back, and to know which files to touch. It was read on 2026-08-30 at
`../multidukkan-frontend`, and corrected on 2026-12-29.

That repo has its own `CLAUDE.md` covering its internal conventions in more depth. This
document is the map, not the replacement.

Labels: ✅ Confirmed · 🔍 Inferred · ❓ Unclear · ⚠️ Potential issue.

---

## 1. Stack

| Concern | Choice |
|---|---|
| Framework | React **19** |
| Build | Vite 8 |
| Routing | react-router-dom **7**, `BrowserRouter` |
| Server state | **TanStack React Query v5** |
| HTTP | axios, one shared instance |
| Styling | Tailwind CSS 3 + a few Radix UI primitives (`components/ui/`) |
| Icons | lucide-react |
| Charts | recharts |
| i18n | **hand-rolled** — no i18next, no react-intl |
| Client state | `useState` + `localStorage`/`sessionStorage`. **No Redux, no Zustand, no Context for data.** |

The only React Context in the app is `LanguageProvider` (language) and `ToastProvider`
(notifications). Everything else is either server state (React Query) or local component state. ✅

---

## 2. Directory layout

```
src/
├── api/axios.js              THE single HTTP client. Every request goes through it.
├── App.jsx                   All routes + AuthGate + PrivateRoute + RoleRoute.
├── main.jsx                  Providers: LanguageProvider → QueryClientProvider → App.
├── components/               Shared components, plus one folder per larger screen:
│   ├── balance/              Tables of the customer and supplier balance pages.
│   ├── cash-sheets/          Parts of the payment sheets (customers and suppliers).
│   ├── receipts/             Payments list, and the edit and cancel payment windows.
│   ├── invoice/  statement/  supplier-returns/
│   └── ui/                   Radix wrappers.
├── hooks/
│   ├── useToast.jsx          ToastProvider + useToast().
│   ├── useUser.js            The signed-in user, and saveUser() to change it.
│   ├── usePages.js           One page at a time of a list the server pages.
│   ├── useTableSearch.js     Search and pages for a list already loaded.
│   └── useKeyboardShortcuts.js   F2 → new order, F4 → new payment sheet, Ctrl+K → global search.
├── i18n/
│   ├── translate.js          Pure lookup + interpolation. No React.
│   ├── index.jsx             LanguageProvider — owns lang, syncs <html lang/dir>.
│   ├── useTranslation.js     The hook every component calls.
│   ├── ar/  en/              One namespace file per feature, mirrored.
├── lib/                      Plain functions, most with a *.test.js beside them (npm test).
│   ├── format.js             formatCurrency / formatDate / formatDateTime / formatTime.
│   ├── money.js              Rounding that matches the server.
│   ├── permissions.js        Who may open or see what. Mirrors the server's gates and policies.
│   ├── enums.js              Canonical backend enum values.
│   ├── auditLog.js           Activity-feed display helpers.
│   └── utils.js              cn() classname merger.
└── pages/                    One file per page. Customer and supplier sheets share theirs,
                              and so do their statements.
```

**Deliberately absent**: no `services/` or `api/` module per resource, no generated API client, no
form library, no schema validation. Pages call `api.get('/orders')` directly. 🔍 For a codebase this
size that is a reasonable trade — the cost is that endpoint URLs are scattered across about 70 files,
so a route rename is a grep-and-replace.

---

## 3. The API layer — `src/api/axios.js`

One axios instance, one request interceptor, one response interceptor, and that is the entire
integration.

```js
baseURL: import.meta.env.VITE_API_URL   // .env.development or .env.production
withCredentials: true
headers: { 'Content-Type': 'application/json', Accept: 'application/json' }
```

The request interceptor attaches three things to **every** request, and turns Arabic digits in the
search params into Western ones:

| Header | Value | Backend consumer |
|---|---|---|
| `Authorization` | `Bearer ${localStorage.token}` | `auth:sanctum` |
| `X-Locale` | stored language, validated against `['en','ar']` | `SetLocale` middleware |
| `X-Timezone` | `Intl.DateTimeFormat().resolvedOptions().timeZone`, in a try/catch | `SetTimezone` middleware |

`Accept: application/json` matters: without it Laravel returns HTML error pages instead of JSON.

**The response interceptor handles a 401** (an expired or revoked login) from any request: it clears
the saved session and sends the user to `/login?loggedOut=1`, where a message asks them to sign in
again. A 401 from
`/login` or `/register` is left alone, because there it means "wrong credentials". ✅

---

## 4. Routing and authentication

```mermaid
graph TD
    M["main.jsx<br/>LanguageProvider → QueryClientProvider"] --> A["App.jsx<br/>BrowserRouter → ToastProvider"]
    A --> SC[ScrollToTop]
    A --> AG["AuthGate<br/>calls GET /me on every route change"]
    AG --> R[Routes]
    R --> PR["PrivateRoute<br/>localStorage.token exists?"]
    PR -->|no| L["/login"]
    PR -->|yes| P["Sidebar + Layout + Page"]
    AG --> GS["GlobalSearch (Ctrl+K)"]
    A --> T[Toast]
    A --> CW["ChatWidgetGuard<br/>hidden on auth/invoice/print routes"]
```

**`PrivateRoute`** is deliberately dumb: it only checks that a token string exists in
`localStorage`. It does **not** check roles or onboarding state.

**`AuthGate`** does the real work, on **every route change**:
1. `GET /me` — fresh user data, not the stale `localStorage` copy.
2. Writes the response back to `localStorage.user`, through `saveUser()`.
3. If `role === 'tenant_admin' && !has_store` and you're not already on an auth page → redirect to
   `/onboarding`.
4. On failure → nothing here. A 401 is handled by the response interceptor; no internet or a server
   error keeps the user signed in.

The code comment explains the "fresh data" choice: an earlier version read `localStorage` and
redirected existing admins to onboarding incorrectly. ✅

⚠️ **`/me` fires on every navigation**, uncached — one extra round-trip per page change. React Query
is right there and unused for this call. 🔍

**Authorization in the UI**: components read
`JSON.parse(localStorage.getItem('user') || '{}')` and branch on `user.role` / `user.store_id`.
Routes that not every role may open are also wrapped in **`RoleRoute`**, which sends the others to the
dashboard. Its checks live in `src/lib/permissions.js`:

| Check | Who | Routes |
|---|---|---|
| `canViewCostData` | owner | suppliers, supplier statements, supplier sheets, purchase orders, supplier returns |
| `canViewReports` | owner | reports |
| `canViewStatement` | owner, store manager | customer statements |
| `canTransferStock` | owner, store manager | stock transfers |

This only avoids a dead end — **the backend is the authority**; the frontend only hides things it
knows the API will refuse. Never treat a hidden button as a permission.

**Route shape**: every authenticated page is wrapped inline as
`<PrivateRoute><Sidebar /><Layout><Page /></Layout></PrivateRoute>`. The print pages skip
`Sidebar`/`Layout` on purpose: the two invoices (`/orders/:id/invoice`,
`/purchase-orders/:id/invoice`), `/reports/print`, the return slips, the statements and the payment
sheets. So does `/onboarding`.

---

## 5. How a typical page works

```
Page mounts
  → useQuery(['orders', {filters}])            server state, cached + deduped
  → render from data?.data, data?.meta, data?.stats
  → user acts (submit a payment)
  → async handler calls api.post('/payments', {...})     ← raw axios, NOT useMutation
  → showToast(...) on success or error
  → queryClient.invalidateQueries({ queryKey: ['orders'] })
  → React Query refetches → UI updates
```

### Why each step exists

| Step | Why |
|---|---|
| `useQuery` with the filters **in the key** | Changing a filter is a different query, so it gets its own cache entry. `placeholderData: keepPreviousData` keeps the old page visible while the new one loads instead of flashing a spinner. |
| Reading `data?.data` / `data?.meta` / `data?.stats` | The backend's list endpoints return that three-part envelope (see §7). |
| Raw `api.post` in the handler | Gives the page direct control over toasts, redirects and per-field error display. |
| `showToast` | The only feedback channel — there are no inline field errors in most forms. 🔍 |
| `invalidateQueries` | React Query has no idea a POST changed anything. This is the manual cache-coherence step, and **forgetting it is the #1 "why didn't the UI update?" bug** in this codebase. |

### ⚠️ The pattern gap: `useMutation` is used **nowhere**

Nearly every page reads with `useQuery`. **Zero** use `useMutation`. Every write is a hand-rolled
`try/catch/finally` with a `saving` boolean.

What that costs, concretely:
- Loading state is manual (`const [saving, setSaving] = useState(false)`), repeated on every form.
- No automatic retry, no optimistic updates, no rollback.
- Cache invalidation is manual and therefore skippable.
- The same `err.response?.data?.message || t('…failed')` expression is copy-pasted across ~40 files.

This is the single biggest structural improvement available on the frontend, and it is a mechanical
refactor. It is **not** urgent — the current pattern works — but if you touch several forms in one
sitting, converting them is worth it.

### Two nice touches worth knowing about

- **Draft persistence**: `CreateOrder.jsx` writes its in-progress cart to
  `sessionStorage['createOrderDraft']` and restores it on mount. A refresh mid-sale doesn't lose the
  basket. The payment sheets do the same, with one draft for customers (`cashSheet:customers`) and
  one for suppliers (`cashSheet:suppliers`).
- **Remembered default store**: `localStorage['default_store_id']` — a tenant admin's last-used store
  is preselected next time.

---

## 6. Forms and validation

There is **no form library and no client-side schema validation.** ✅ Forms are controlled
`useState` fields plus a few `required` attributes and hand-written guards in the submit handler.

**The backend is the validator.** A 422 comes back and its `message` is toasted. This is why
`SetLocale` matters so much: the user sees the API's Arabic validation message verbatim.

Trade-off, stated honestly: fewer round-trips would be nicer, and field-level error highlighting is
mostly absent. But there is exactly **one** validation implementation, so the UI can never disagree
with the API about what's allowed. For a money app that is the right side of the trade. 🔍

**Enum discipline** — `src/lib/enums.js` is a good pattern to follow:

```js
// Canonical backend enum values, in the order they should be listed in the UI.
// These are API contract values — send them raw, and render them through
// t(`enums.<group>.${value}`). Never send a translated label to the API.
export const EXPENSE_CATEGORIES = ['SALARIES', 'RENT', ...]   // mirrors Expense::CATEGORIES
```

Raw value on the wire, translated label on screen. If you add a backend enum, mirror it here.

---

## 7. The API response contract

Three shapes exist, and knowing which you're getting saves a lot of `console.log`:

**A. Paginated list with stats** — orders, customers, suppliers, purchase orders, inventory, expenses:
```jsonc
{
  "data":  [ … ],
  "meta":  { "current_page": 1, "last_page": 4, "total": 37 },
  "stats": { … },          // endpoint-specific
  "years": [2026], "months": [ … ]   // orders / purchase orders only
}
```

**B. Plain Resource collection** — products, warehouses. Laravel's default envelope:
`{ "data": [ … ] }`, with pagination meta only when paginated.

**C. Bespoke JSON** — dashboard, reports, search, audit log, ledger summaries. Hand-built arrays.

⚠️ Shapes B and C are why you'll see both `res.data.data` and `res.data` in the pages. There is no
single unwrapping helper. Check the controller before assuming.

**`per_page=all`** is a real backend feature on `/products` and `/inventory` (and `/suppliers`) —
used where the full catalogue is needed in memory for client-side product search: new invoice, new
purchase, quick sale, stock transfer and the supplier pages. ⚠️ This scales linearly with the catalogue and will be the first thing to
hurt on a large tenant.

---

## 8. Internationalisation

Hand-rolled, ~80 lines total, and genuinely well built. **Arabic is the default.**

### How it works

```
src/i18n/translate.js       pure: bundles, DEFAULT_LANG='ar', translate(lang, key, params)
src/i18n/index.jsx          LanguageProvider — owns `lang`, syncs <html lang> and <html dir>
src/i18n/useTranslation.js  const { t, lang, dir, setLang } = useTranslation()
src/i18n/{ar,en}/*.js       mirrored namespace files, one per feature
```

- **Dot-path lookup**: `t('orders.payModal.success')`.
- **Interpolation**: `{name}` placeholders, replaced by `params`. React escapes the output.
- **Missing key** → returns the key itself and `console.warn`s in dev. A gap is visible but never
  crashes a page.
- **No browser-language detection** — deliberate, with a comment: a browser set to English would
  otherwise silently flip an existing Arabic user's UI.

### RTL

`LanguageProvider` sets `document.documentElement.dir = lang === 'ar' ? 'rtl' : 'ltr'`. Tailwind's
logical properties handle most of the layout. Components that need direction read `dir` from the hook
— e.g. `CreateOrder` picks `ChevronLeft` vs `ChevronRight` for a hint arrow based on it.

### Adding a string

1. Add the key to `src/i18n/ar/<namespace>.js` **and** `src/i18n/en/<namespace>.js`.
2. If it's a new namespace, register it in **both** `src/i18n/ar/index.js` and `en/index.js`.
3. Use `t('namespace.key')`.

Miss the English file and English users see the raw key. There is no CI check for this. ⚠️

---

## 9. Timezone handling on the client

The frontend's job is small and specific: **tell the backend which calendar day it's in, and render
UTC instants in the local zone.** It never converts anything itself.

| Direction | Mechanism |
|---|---|
| Out | `X-Timezone: <IANA zone>` on every request, from `Intl.DateTimeFormat().resolvedOptions().timeZone` |
| In | Timestamps arrive as ISO-8601 with `Z`; `new Date(value)` + `toLocaleString(...)` renders local |
| Date pickers | `new Date().toLocaleDateString('en-CA')` → `YYYY-MM-DD` in **local** time, sent as a plain string |

That `en-CA` trick appears in `CreateOrder` (default `order_date`) and `Orders` (the "today" filter).
It matters: `toISOString().slice(0,10)` would give the **UTC** date and be wrong for the first three
hours of every Cairo morning.

`src/lib/format.js` owns all rendering. Two decisions worth knowing:
- Arabic screens show **Arabic digits** with the Arabic thousands and decimal marks (`١٬٢٥٠٫٥٠`,
  locale `ar-EG`), like the shop's previous system. Invoice numbers get Arabic digits too, through
  `formatIdentifier`. English stays Western (`en-US`). This is display only: state, API payloads
  and date-picker values (`en-CA`) stay Western. Decided 2026-10-20, replacing the earlier
  Western-numerals rule.
- **SKUs, customer and supplier codes, and phones always show Western digits**, on Arabic screens
  too: `formatCode` on display, and the code/phone boxes (`lib/identifierInput.js`) show and save
  Western digits, converting Arabic digits as they are typed. The owner's choice, 2026-10-27;
  invoice numbers were deliberately left Arabic for now.
- `hour12: true` is set explicitly, because `en-GB` defaults to 24-hour and `ar-EG` to 12-hour, so
  without it the same screen would read differently in each language.

---

## 10. Component inventory

**Layout / navigation**: `Layout`, `Sidebar`, `BackButton`, `ScrollToTop`, `LanguageSwitcher`.

**Feedback**: `Toast` + `useToast`, `LoadingSpinner`, `Modal`, `DeleteModal`.

**Domain modals** — these carry real business meaning, not just presentation:

| Component | Endpoint | Note |
|---|---|---|
| `QuickSaleModal` | `POST /orders` with `pay_immediately: true` + walk-in customer | **The whole of Quick Sale.** There is no separate backend flow. |
| `RefundModal` | `POST /customers/{id}/refund` | Chooses between payment-target and order-level refund |
| `ExpenseModal` | `POST`/`PATCH /expenses` | |
| `PaySupplierModal` | `POST /supplier-payments` | One payment to one supplier, from their balance page or a purchase in the list |
| `EditReceiptModal` | `PATCH /receipts/{receipt}` or `PATCH /supplier-receipts/{supplierReceipt}` | Corrects a customer or a supplier payment; `components/receipts/kinds.js` holds what differs |
| `CancelSupplierPaymentModal` | `DELETE /supplier-receipts/{supplierReceipt}` | The whole payment, no partial. Suppliers only |
| `AuditLogDrawer` | `GET /audit-log/inventory-batches/{batchId}` | Expands a batched activity row |

**Payment sheets** — many payments saved together, for customers or for suppliers. Both use the same
four pages; `components/cash-sheets/kinds.js` holds what differs. Supplier sheets are for the owner
only.

| Page | Route | Endpoint |
|---|---|---|
| `CashSheet` (new sheet) | `/cash-sheets/create`, `/supplier-sheets/create` | `POST /cash-sheets`, `POST /supplier-sheets` |
| `CashSheets` (list) | `/cash-sheets`, `/supplier-sheets` | `GET` on the same paths |
| `CashSheetDetail`, `CashSheetPrint` | `/cash-sheets/:id`, `/supplier-sheets/:id`, and `/print` | `GET /cash-sheets/{id}`, `GET /supplier-sheets/{id}` |

**Search inputs** — `ProductSearchInput`, `CustomerSearchInput`, `SupplierSearchInput`,
`OrderSearchInput` (client-side over preloaded lists), `SearchInput` (debounced server search),
`GlobalSearch` (Ctrl+K, hits `GET /search`).

**Other**: `SupplierMultiSelect` (drives `supplier_ids[]` on the product form), `StatBoxes`,
`ChatWidget` (→ `POST /ai/chat`, hidden on auth/invoice/print routes).

---

## 11. Tracing a change end to end

**"The order list shows the wrong unpaid total."**

```
src/pages/Orders.jsx
  → reads data.stats.unpaid_amount
  → useQuery key ['orders', {…}] → GET /api/orders
      ↓ backend
routes/api.php                  → OrderController@index
app/Http/Controllers/…/OrderController::index
  → LedgerService::orderPaymentTotals($orders)['unpaid']
      = per order: total − (payments − refunds), never below 0
```

This was a real bug: the controller did its own math and left out payments made from store credit, so
an order settled with credit still counted as unpaid. The fix went into `LedgerService`, not into
`Orders.jsx`. See [CODEBASE_NOTES.md](CODEBASE_NOTES.md) #8.

That is the general lesson: when a number looks wrong, follow it to the controller or service. The
frontend renders numbers; it should never compute them.

---

## 12. Conventions to follow

**Do:**
- Import the shared `api` instance — never create an axios call by hand.
- Put every filter that changes the result **inside** the React Query key.
- `invalidateQueries` after every successful write.
- Route every user-facing string through `t()`, and add both `ar` and `en`.
- Format money with `formatCurrency(value, lang)` — never `toFixed(2)` inline.
- Send raw backend enum values; translate only for display.
- Let the backend validate. Show its message.

**Don't:**
- Compute a balance, a total, or an order status in a component. Those come from the API.
- Trust `localStorage.user` for authorization — it's a UI hint, and it can be edited by hand.
- Add a new state library. `useState` + React Query covers everything here.
- Use `toISOString().slice(0,10)` for a date field — it's UTC, and it will be off by a day.

---

**Related documents**: [DEVELOPER_GUIDE.md](DEVELOPER_GUIDE.md) §5 for the backend flows behind
these pages, §8 for the full timezone model; [CODEBASE_NOTES.md](CODEBASE_NOTES.md) for the ranked
issue list; `../multidukkan-frontend/CLAUDE.md` for that repo's own conventions.
**Future improvements**: convert writes to `useMutation`; cache `/me`.
**Open questions**: should the frontend guide live here or in `multidukkan-frontend`?
[README.md](README.md) currently answers "the frontend repo, with stubs here" — this document is a
deliberate exception, because a backend developer tracing a bug needs it on this side.
**Last review checklist**: [ ] route list matches `App.jsx`, [ ] response-shape table matches the
controllers, [ ] role table matches `permissions.js`. Last full review: 2026-08-30.
