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
| ✅ | Complete |

---

## 1. Admin Navigation ✅

All sidebar links wired up.

| Page | URL | Status |
|---|---|---|
| ✅ Reconciliation Cases | `/admin/reconciliation/cases` | Nav link added |
| ✅ Recovery Actions | `/admin/recovery-actions` | Nav link added |
| ✅ Blockchain Deposits | `/admin/blockchain-deposits` | Nav link added |
| ✅ Blockchain Payouts | `/admin/blockchain-payouts` | Nav link added |

---

## 2. Admin Panel — Pages

### 2.1 Blockchain Deposits Monitor ✅

Standalone `/admin/blockchain-deposits` page — status/network filters, expandable order rows, confirmation progress, TX hash with explorer links.

---

### 2.2 Blockchain Payouts Monitor ✅

Standalone `/admin/blockchain-payouts` page — all 5 verification flags per record, payout address, expected vs received, TX hash with per-network explorer links.

---

### 2.3 Provider Execution Detail ✅

`ProviderExecutionSection` added inside the Swap Timeline drawer on `/admin/orders`. Lazy-loads on expand — provider ID, provider order ID, provider status (color-coded), executed_at, sell/buy amounts, fees, error message. Collapsible raw `raw_response` JSON in a dark code block.

---

## 3. Admin Panel — Incomplete Features

### 3.1 Admin Orders — Filters ✅

Date range (from/to), UUID search, and provider filter added to `/admin/orders`. Expandable "More filters" panel. "Clear all" resets all state.

---

### 3.2 Admin Providers — Exposure / Volume Edit ✅

Inline edit form added per-provider card: status, risk_rating, max_unsettled_exposure, max_daily_volume, notes. Saves via `PATCH /admin/liquidity-providers/{id}`.

---

### 3.3 Admin Quotes — Provider Snapshot View ✅

Provider column with colored badge added. Detail modal renders `provider_quotes_snapshot` table — all providers queried, their buy_amount/rate/fees, winning provider highlighted with gold border.

---

### 3.4 Reconciliation Page — Scope Labels ✅

Scope options render `SCOPE_LABELS[s]` human-readable labels instead of raw enum names.

---

### 3.5 Admin Dashboard — Swap Health Empty States ✅

Skeleton pulse while loading. Real values after load. Color logic (red/emerald) unchanged.

---

### 3.6 Admin Users — Swap Volume Per User ✅

`orders_count` and `orders_volume_usd` now returned by the backend.
- `User` model: added `orders()` HasMany relationship
- `AdminUserController@index`: `withCount('orders as orders_count')` + `withSum` for completed sell_amount as `orders_volume_usd`
- `UserResource`: exposes both fields
- Frontend table and detail drawer render them

---

## 4. Customer Frontend — Pages

### 4.1 Transaction History ✅

`/transactions` — "Live Swaps" tab (`OrderApi.list()`) + "Classic Exchanges" tab. Tab state via URL `?tab=swaps|classic`. All 17 order status pills. "Track →" vs "View →" CTA. Empty state with exchange link.

---

### 4.2 Subscription Payments ✅

`/subscription-payments` — 4-step PayModal wizard (plan → account → payment → confirmation), browse + orders tabs, BDT conversion, proof upload, bKash/Nagad/bank payment methods.

---

### 4.3 Notifications ✅

`/notifications` — All/Unread filter tabs, 6 swap-specific icons, date grouping (Today/Yesterday/date), empty states, mark-read on link click, skeleton loading.

---

## 5. Customer Frontend — Incomplete Features

### 5.1 Order Detail — Confirmation Progress ✅

`/orders/[id]` shows a dedicated block during `deposit_detected` and `deposit_confirmed`:
- Animated spinner + status message
- Progress bar scaled to `deposit_confirmations`
- Deposit TX hash with "View on explorer" link prominently shown
- Details table shows `X confirmed` instead of raw number

---

### 5.2 Quotes Page — Expiry Countdown ✅

`/quotes` now shows live countdown timers per pending quote:
- `ExpiryCountdown` ticks every second, progress bar goes green → yellow → red
- Expired/cancelled cards show "Get new quote →" re-opening `/exchange?sell=X&buy=Y`
- Active pending quotes show "Continue →" link

---

### 5.3 Exchange Wizard — Mobile Optimisation ✅

Currency picker changed to `grid-cols-1 sm:grid-cols-2` — stacks on mobile, side-by-side on sm+. Skeleton loading grid fixed too.

---

### 5.4 Exchange Wizard — Fee Breakdown Tooltip ✅

Platform fee row now has a `?` hover tooltip explaining the 0.5% is deducted from the buy-asset output, not the sell amount.

---

### 5.5 Exchange Wizard — Compare Providers ✅

Collapsible "Compare all N provider quotes" section added to the quote step. Rows sorted by `buy_amount` descending, winner highlighted with star badge. Backend `QuoteResource` now returns `providers_tried` and `provider_quotes_snapshot` for authenticated users.

---

### 5.6 Real-time Order Notifications via SSE ✅

SSE (Server-Sent Events) implemented end-to-end — no external server required:

**Backend (`GET /v1/orders/{order}/stream`):**
- `OrderStreamController` streams: `snapshot` (initial full order), `status` (on change), `confirmations` (count-only), `ping` (keep-alive every 16s), `done` (terminal), `timeout` (10-min cap)
- `AuthorizeTokenFromQuery` middleware reads `?token=` and injects it as `Authorization: Bearer` so Sanctum works with EventSource (which cannot set headers)
- `throttle:sse` rate limiter added (10/min per user) to prevent connection flooding

**Frontend (`lib/hooks/useOrderSSE.ts` + `useOrder`):**
- `useOrderSSE` wraps EventSource with reconnect logic (5x with 3s backoff), calls `onExhausted` when giving up
- `useOrder` upgraded: SSE live for active orders with 30s polling heartbeat; falls back to 10s fast polling when SSE exhausts
- Toast notifications on terminal: `completed` → success toast, `failed` → error toast, `payout_verified` → success toast
### 5.7 Active Swap Banner on Dashboard ✅

Dashboard now:
- All awaiting-deposit reminder links go directly to `/orders/{order_id}` (not `/orders` list)
- New blue animated banner for any non-`awaiting_deposit` active order (deposit_confirmed, provider_execution_pending, settlement_pending, etc.) — shows human-readable status label and "Track order →" link directly to the specific order

---

### 5.8 Pairs Deep-link URLs ✅

`PairCard` already uses `pair.sell_asset` / `pair.buy_asset` which are full currency codes (`ETH-ERC20`, `USDT-TRC20`) from the database — verified by reading `ExchangePairController::formatPair()`. Deep-links were already correct. No change needed.

---

## 6. Frontend Infrastructure Gaps

| Gap | Status | Notes |
|---|---|---|
| ✅ WebSocket / SSE | Done | SSE via `OrderStreamController`, `useOrderSSE` hook, toast on terminal |
| ✅ Service worker / PWA offline | Done | `@ducanh2912/next-pwa@10.2.9`, manifest, offline page, SW gitignored |
| ✅ 429 rate-limit feedback | Done | Toast shown via axios interceptor in `http.ts` |
| ✅ Maintenance mode page | Done | `/maintenance` page with auto-retry countdown + 503 redirect in interceptor |
| ✅ Idempotency key shown to customer | Done | `OrderResource` + `Order` type + shown in order detail with copy button |
| ✅ CSV export for customer orders | Done | `/orders` page has Export CSV button — downloads all orders as `.csv` |

---

## 7. Market Module & Provider Comparison ✅

Full market intelligence, pair aggregator, provider rate comparison, and provider profile suite implemented:
- **Crypto Market Today (`/market`):** Global metrics (market cap, BTC dominance, USDT cap, Fear & Greed), 24h/7d/30d changes, 24h volume, 30d SVG sparklines, and direct swap CTA.
- **Popular Pairs (`/market/pairs`):** Dual coin icons, live rates, 24h change, best exchanger badge, active offers fraction (e.g. 16 of 20), and avg time.
- **Side-by-Side Exchangers (`/market/exchangers`):** Real-time multi-provider comparison, payout quote, "Best rate" badge vs. dollar gap against best offer, speed, rate types.
- **Provider Profile & Reviews:** Dedicated drawer + page (`/market/exchangers/[id]`) with average processing time breakdown, AML/KYC policies (no-KYC threshold, automated risk triggers, country restrictions), and verified platform user reviews/ratings with helpful upvoting.

---

## 8. All Items Complete

Every item in this document is now ✅.

| Category | 🔴 Missing | 🟡 Partial | ✅ Complete |
|---|---|---|---|
| Admin nav | — | — | ✅ 4/4 |
| Admin pages | — | — | ✅ 3/3 |
| Admin features | — | — | ✅ 6/6 |
| Customer pages | — | — | ✅ 3/3 |
| Customer features | — | — | ✅ 8/8 |
| Infrastructure | — | — | ✅ 6/6 |
| Market module | — | — | ✅ 4/4 |
| **Total** | **0** | **0** | **31** |

---

*Updated October 2026. All items complete.*
