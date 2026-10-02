# Missing & Incomplete Features

> Last audited: October 2026  
> Codebase: PaymentExchange — Laravel 13 backend + Next.js 14 frontend  
> M1–M18 implementation complete on backend. Frontend gaps documented below.

---

## Priority Legend

| Symbol | Meaning |
|---|---|
| 🔴 | Missing entirely — page/feature does not exist |
| 🟡 | Partially built — exists but has significant gaps |
| 🟢 | Complete |

---

## 1. Admin Navigation — Unreachable Pages

The sidebar (`frontend/app/(admin)/layout.tsx`) is missing links for two fully-built pages.  
Without these links, admins can only reach them by typing the URL directly.

| Page | URL | Fix needed |
|---|---|---|
| 🔴 Reconciliation Cases | `/admin/reconciliation/cases` | Add nav entry after "Reconciliation" |
| 🔴 Recovery Actions | `/admin/recovery-actions` | Add nav entry after "Reconciliation Cases" |

**Fix:** Add two items to `ADMIN_NAV` array in `frontend/app/(admin)/layout.tsx`.

---

## 2. Admin Panel — Missing Pages

### 2.1 Blockchain Deposits Monitor 🔴

No page to browse `blockchain_deposits` records across all orders.  
Admins currently have no way to see which deposits are in `confirming` state, which are `mismatch`, or how many confirmations each has.

**Backend:** `GET /admin/orders/{order}/swap-timeline` returns deposits per order.  
**Needed:** Standalone `/admin/blockchain-deposits` page with status/network filters.

---

### 2.2 Blockchain Payouts Monitor 🔴

No page to browse `blockchain_payouts` records.  
When payout verification fails, admins see it in reconciliation cases but can't browse all payouts directly.

**Backend:** `GET /admin/orders/{order}/swap-timeline` returns payouts per order.  
**Needed:** Standalone `/admin/blockchain-payouts` page showing status, verification flags, tx hashes.

---

### 2.3 Provider Execution Detail Page 🔴

The backend has `GET /admin/orders/{order}/execution` which returns the raw `ProviderExecution` record including the full `raw_response` JSON from the provider.  
No frontend page or dedicated view exposes this — admins can't inspect raw provider API responses.

**Needed:** Either a dedicated section in the swap-timeline drawer or a `/admin/orders/{order}/execution` sub-page.

---

## 3. Admin Panel — Incomplete Features

### 3.1 Admin Orders — Missing Filters 🟡

The orders list (`/admin/orders`) can filter by status, risk_status, and user_id.  
Missing:

- **Date range filter** (created_at from/to)
- **Search by order UUID or provider execution ID**
- **Filter by provider** (changenow / changelly / simpleswap / fixedfloat)

---

### 3.2 Admin Providers — No Exposure / Volume Edit 🟡

The providers page has create, activate/deactivate, reset-circuit, and add-account.  
Missing from the edit/update form:

- `max_unsettled_exposure` field
- `max_daily_volume` field
- `risk_rating` edit
- `contract_reference` edit

These values can only be changed via direct DB edit or the existing `PATCH /admin/liquidity-providers/{id}` endpoint which has no UI.

---

### 3.3 Admin Quotes — No Provider Snapshot View 🟡

The admin quotes page (`/admin/quotes`) shows quote list and cancel.  
Missing:

- Which provider was selected (`selected_provider_identifier`)
- The `provider_quotes_snapshot` — all providers that were queried and their prices
- Customer net output vs provider gross output breakdown

---

### 3.4 Reconciliation Page — Raw Scope Names 🟡

The trigger form on `/admin/reconciliation` shows scope options.  
The original 5 scopes (`wallet_balance`, `ledger_invariant`, etc.) still render their raw enum name instead of the human-readable label defined in `SCOPE_LABELS`.

**Fix:** Update the options to use `SCOPE_LABELS[s]` instead of `s` directly.

---

### 3.5 Admin Dashboard — No Empty State for Swap Health Cards 🟡

The "Swap Health" section on `/admin/dashboard` can show `undefined` when the treasury or cases API hasn't loaded yet — no skeleton or empty state is rendered.

---

### 3.6 Admin Users — No Swap Volume Per User 🟡

The users table shows account info but has no:
- Total swap count
- Total swap volume (USD)
- Last active swap date

These are useful for compliance and risk review.

---

## 4. Customer Frontend — Missing Pages

### 4.1 Transaction History Page 🔴 / 🟡

A `/transactions` route exists but its content is unknown / not confirmed complete.  
The page should show both classic exchanges and live swap orders in a unified history.

---

### 4.2 Subscription Payments Page 🔴 / 🟡

`/subscription-payments` exists but not confirmed complete.

---

### 4.3 Notifications Page 🟡

`/notifications` route exists. Needs verification that it:
- Marks individual notifications as read
- Shows swap-related notifications (order completed, payout verified, etc.)

---

## 5. Customer Frontend — Incomplete Features

### 5.1 Order Detail — No Live Confirmation Count 🟡

`/orders/[id]` shows the order status badge but does NOT show:
- Current confirmation count vs required (e.g. "2 / 3 confirmations")
- Deposit TX hash with block explorer link while still `deposit_detected`
- A progress bar for the confirmation threshold

**Data available:** `order.deposit_txid`, `order.deposit_confirmations`  
**Fix:** Add a confirmation progress section in the deposit-detected/confirming state.

---

### 5.2 Quotes Page — No Expiry Countdown 🟡

`/quotes` lists all quotes with status badges.  
For `pending` quotes there is no:
- Countdown timer showing seconds until expiry
- "Get new quote" CTA when expired
- Quick-link to re-open the exchange wizard with the same pair

---

### 5.3 Exchange Wizard — No Mobile Optimisation 🟡

The currency picker is a 2-column grid (`grid-cols-2`).  
On screens < 640px the columns are very narrow (each ~160px), making currency names truncated and hard to tap.

**Fix:** Stack to `grid-cols-1` on mobile, use `sm:grid-cols-2`.

---

### 5.4 Exchange Wizard — No Fee Breakdown Tooltip 🟡

The platform fee (0.5%) is silently deducted from the provider output.  
The quote step shows "Platform fee: 0.00000000 ETH-ERC20" which is confusing — it shows in sell-asset units but the fee is taken from the buy-asset output.

**Fix:** Add a `?` tooltip explaining "This platform charges 0.5% of the received amount."

---

### 5.5 Exchange Wizard — No "Compare Providers" View 🟡

M16 spec mentions an optional advanced view showing all provider quotes side-by-side.  
Currently only the best quote is shown.  
**Nice-to-have:** A collapsible "See all provider quotes" section on the quote step showing ChangeNOW/Changelly/SimpleSwap/FixedFloat prices.

---

### 5.6 No Push / Real-time Notifications 🟡

When an order completes or fails, the customer only finds out if:
- They have the `/orders/[id]` page open and the 10s poll fires
- They manually check

Missing:
- **WebSocket / SSE** for real-time order status push
- **Browser push notification** when order completes
- **FixedFloat email subscription** — the FixedFloat API has a `/setEmail` endpoint to subscribe for order updates but no UI exposes this

---

### 5.7 No "Current Swap" Shortcut on Dashboard 🟡

The customer dashboard (`/dashboard`) shows wallets and classic exchanges.  
If the customer has an active live swap order (awaiting deposit, confirming, etc.), there is no prominent banner or shortcut to it from the dashboard.

**Fix:** Add a "You have an active swap" banner on the dashboard when `orders` contains a non-terminal live order.

---

### 5.8 Pairs Deep-link URLs 🟡

The `/pairs` marketing page links to `/exchange?sell=X` but some links may not include the correct full currency code (e.g. `ETH-ERC20` vs just `ETH`).  
Since the URL fix now depends on the exact code matching the DB, all pair links should use the full code.

---

## 6. Frontend Infrastructure Gaps

| Gap | Impact | Notes |
|---|---|---|
| 🟡 No WebSocket / SSE | Order status updates take up to 10s | `useOrder` polls every 10s for active orders |
| 🟡 No service worker / offline support | App unusable offline | Next.js PWA plugin would fix this |
| 🔴 No rate-limit feedback | When backend returns 429, the UI shows a generic error | Should show "Too many requests, please wait" |
| 🔴 No maintenance mode UI | Backend has a maintenance flag but frontend shows no branded maintenance page | |
| 🟡 Idempotency key not shown to customer | Customer can't reference their idempotency key in support | |
| 🟡 No CSV export for customer order history | Admin has CSV export, customers don't | |

---

## 7. Quick Wins (Easiest to Fix)

These are small changes with high impact:

1. **Add nav links** for Reconciliation Cases and Recovery Actions — 2 lines in `layout.tsx`
2. **Fix scope labels** in reconciliation trigger form — use `SCOPE_LABELS[s]` not `s`
3. **Add confirmation count** to order detail page — data already in `order.deposit_confirmations`
4. **Stack currency picker to 1 column on mobile** — change `grid-cols-2` to `grid-cols-1 sm:grid-cols-2`
5. **Add date range filter to admin orders** — add two date inputs to the filter row
6. **Add "active swap" banner to dashboard** — check `orders` for non-terminal live orders
7. **Fix quote page to show expiry countdown** — use the same `CountdownBadge` component from the wizard

---

## 8. Summary Count

| Category | 🔴 Missing | 🟡 Partial | 🟢 Complete |
|---|---|---|---|
| Admin nav links | 2 | — | — |
| Admin pages | 3 | 5 | 15+ |
| Customer pages | 2 | 3 | 12+ |
| Customer features | 1 | 7 | 20+ |
| Infrastructure | 2 | 4 | — |
| **Total** | **10** | **19** | **47+** |

---

*This document should be updated as features are completed. Mark items with ✅ when done.*
