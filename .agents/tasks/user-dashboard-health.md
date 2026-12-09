# User dashboard health check

Date: read-only investigation. No code changed, no servers restarted.

## Summary

**The dashboard loads and its supporting backend and tests are healthy, but it is not fully correct.** Two figures on the page are wrong for real users, and one is fabricated.

| # | Finding | Severity |
|---|---|---|
| 1 | "Pending Exchange" and "Completed Exchange" counts are always 0. The frontend compares against `'Pending'`/`'Completed'`, the backend writes lowercase `'pending'`/`'completed'`. | High (wrong data) |
| 2 | "Total Wallet Balance" adds raw balances of different currencies (BTC + USDT + EUR...) and labels the sum "USD equiv." | High (misleading money figure) |
| 3 | "▲ 3.2% this month" is a hard-coded string. | Medium (fabricated data) |
| 4 | Frontend `CurrencyPicker` jest suite fails (5 tests). Not part of the dashboard page, but it is a user-facing component. | Low/Medium |
| 5 | Several smaller risks (listed below). | Low |

Not verified: authenticated endpoint responses (no credentials, so only 401 checks were done) and `next lint` (see "What I could not verify").

## 1. Dashboard map

**Frontend page:** `frontend/app/(app)/dashboard/page.tsx`, wrapped by `frontend/app/(app)/layout.tsx` (calls `useProfile()`, redirects to `/auth` on 401).
Hooks in `frontend/lib/hooks/index.ts`, API clients in `frontend/lib/api/index.ts`.

| Widget | Hook | Endpoint (routes/api.php, `auth:sanctum`) | Controller |
|---|---|---|---|
| Greeting / KYC status | `useProfile` / auth store | `GET /api/v1/me` (line ~186) | `ProfileController@show` |
| Total balance, wallet count | `useWallets` | `GET /api/v1/wallets` (201) | `Api\WalletController@index` |
| Exchange counts, recent transactions | `useExchangeRequests` | `GET /api/v1/exchange-requests` (204) | `Api\ExchangeRequestController@index` |
| Exchange Orders block, banners | `useOrders` | `GET /api/v1/orders` (219) | `Api\OrderController@index` |
| Latest notifications | `useNotifications` (30 s poll) | `GET /api/v1/notifications` (241) | `Api\NotificationController@index` |

Related user pages in `frontend/app/(app)/`: wallets, wallets/[currency], orders, orders/[id], transactions, exchange, quotes, kyc, notifications, settings/security (+ setup/disable/regenerate), profile, funding, withdrawal, referrals, support. 2FA endpoints: `/auth/2fa/*` (routes/api.php ~176-183) and `/me/2fa/*`.

Admin dashboard (`/admin/dashboard/*`, `DashboardController`) is out of scope, and it is behind `auth:sanctum` + `admin` + `throttle:admin`.

## 2. Evidence: what works

**Backend tests.** The tests need Postgres host `db`, so I ran them inside the running container (`docker exec payment-exchange-app sh -c "cd /app && php artisan test ..."`). The `paymentexchange_test` database was used (forced in `phpunit.xml`).

- Filter `TwoFactor|OrderServiceTest|QuoteOrderFlow|ExchangeEstimate|WalletBalanceReader|GuestLiveOrder`: **82 passed, 1 failed (441 assertions)**.
  - The failure was `Tests\Unit\OrderServiceTest > create order from a…`: `SQLSTATE[40P01]: Deadlock detected ... relation "currencies_code_unique"` while inserting USDT (`tests/TestCase.php:122`, `tests/Unit/OrderServiceTest.php:27`). Another process held a lock on the same test DB at the same time.
  - Re-run alone: `php artisan test --filter=OrderServiceTest` -> **13 passed (33 assertions)**. So it is test-DB contention, not a defect.
- There is no test named `Dashboard`, and no feature test for `GET /wallets`, `GET /exchange-requests`, `GET /orders` list, or `GET /notifications`. The user dashboard's own endpoints have little or no direct backend coverage (gap).

**Frontend.**
- `npx tsc --noEmit` in `frontend/`: exit 0, no errors.
- `npx jest`: **9 of 10 suites pass, 83 of 88 tests pass**. Failing suite: `__tests__/CurrencyPicker.test.tsx`, 5 failures, e.g. `Unable to find an element with the placeholder text of: Search…` (`CurrencyPicker.test.tsx:96`) and `Unable to find an element with the text: Coins`. Likely the component and test drifted apart (possibly the placeholder uses a different character or the markup changed). No test covers `dashboard/page.tsx`.

**Live checks** (running docker stack, unauthenticated):
- `GET :8000/up` -> 200
- `GET :8000/api/v1/wallets`, `/orders`, `/exchange-requests`, `/notifications` -> 401 (auth enforced, as intended)
- `GET :8000/api/v1/profile` -> 404 (expected: frontend uses `/me`, not `/profile`)
- `GET :3000/dashboard` without cookie -> 307 redirect (middleware sends to `/auth`)
- `GET :3000/` -> timed out after 20 s (marketing home page; not investigated further, may be a slow first render or an external call. Worth a look).

**Shape match (OK).**
- `/wallets` returns `{data: [{id, currency, balance, ...}]}` and `useWallets` unwraps `r.data.data ?? r.data`.
- `/orders` returns `{data, meta}` with `order_id`, `sell_asset`, `buy_asset`, `sell_amount`, `buy_amount`, `status`, `deposit_instructions.address` (`OrderResource.php`), which matches `Order` in `frontend/lib/types.ts:185`.
- `/exchange-requests` returns a paginated resource and the page reads `exchanges.data` and `exchanges.meta.total`.
- Authorization: all five endpoints scope by `$request->user()`; `OrderController@show` checks `user_id`. `exchange-requests` eager-loads currencies (no N+1). Orders list eager-loads relations.
- Empty states exist for recent transactions and notifications; the orders block hides when there are no orders; user name falls back to "there".

## 3. Bugs and risks

### High

**H1. Status case mismatch makes two stat cards always 0.**
- `frontend/app/(app)/dashboard/page.tsx` (`pending`/`completed` computation): `e.status === 'Pending'` and `=== 'Completed'`; `ExchangeRequest.status` in `frontend/lib/types.ts:71` is typed `'Pending' | 'Approved' | 'Completed' | 'Rejected'`.
- Backend: `app/Services/ExchangeService.php:88` writes `'pending'`, `:111` `'approved'`, `:142` `'rejected'`, `:186` `'completed'`. `ExchangeRequestResource` returns `status` unchanged.
- Result: "Pending Exchange" and "Completed Exchange" always show 0. (Check whether `StatusStamp` normalizes case for the table; the counts do not.)
- Not confirmed against live data, because I had no authenticated session. Confirmed by reading code only.

**H2. Total balance sums unlike currencies and labels it USD.**
- `dashboard/page.tsx`: `wallets.reduce(sum + parseFloat(w.balance))`, shown as "Total Wallet Balance / USD equiv." and read to screen readers as "dollars" (`BalanceDigits`, `aria-label`).
- 1 BTC + 1,000 USDT displays as 1,001.00. No conversion by `rate_to_base`/`conversion_rate`.
- `parseFloat` on 8-decimal strings loses precision for large balances; for display only, but should use a decimal-safe approach or a server-computed total.

### Medium

**M1. Fabricated trend.** `dashboard/page.tsx`: `▲ 3.2% this month` is a literal. Remove it or compute it from data.

**M2. `GET /wallets/{currency}` creates rows.** `Api\WalletController@show` uses `Wallet::firstOrCreate` in a GET, so a read creates a wallet. Also `Currency::where('code', ...)->orWhere('id', ...)` can match two currencies for inputs like `"1"`, and `firstOrFail()` takes the first. Minor, but state change on GET and ambiguous lookup are worth fixing.

**M3. CurrencyPicker tests failing** (see section 2). A broken CI signal hides future regressions.

### Low

- **L1. Type drift.** `Wallet` in `lib/types.ts:52` declares `frozen: boolean`; `WalletResource` sends `frozen_balance`, `pending_balance`, `status` and no `frozen`. `ExchangeRequest.you_receive` (types.ts:70) vs API `receive_amount`. Dashboard does not use these, but wallet and transaction pages might.
- **L2. Middleware matcher gaps.** `frontend/middleware.ts` `config.matcher` omits `/funding`, `/payment-methods`, `/quotes`, `/referrals`, `/subscription-payments`, `/withdrawal`. These pages still redirect after the layout's `/me` call returns 401, but they flash the loader and skip the cookie check.
- **L3. Dashboard fetch errors are silent.** Only `walletsLoading` is used; `exchanges`, `notifications` and `orders` errors fall through to "No transactions yet." / "No notifications." with no error state, so an API outage looks like an empty account. `TableRowSkeleton` is keyed to `walletsLoading` rather than the exchange query.
- **L4. Recent-activity date.** `new Date(ex.created_at)` is fine for valid ISO strings; no guard for a null `created_at`.
- **L5. Orders list capped at 20** (`OrderController@index` `paginate(20)`), so "Active/Completed Orders" counts only reflect the latest 20 orders. Counts can be wrong for heavy users. Use `meta.total` or a server-side stats endpoint.
- **L6. Debug noise.** Test logs show `DbReplicaLogger: accumulatePrometheusCounter failed — Class "App\Http\Middleware\CacheService" not found` on every request. Missing `use` import for `CacheService` in the middleware. Non-fatal (caught, debug level) but metrics are not recorded.
- **L7. Dashboard greeting** uses browser local hour; fine.

## 4. What I could not verify

- `npm run lint` / `next lint`: no ESLint config was found in `frontend/`; the command hung for 5 minutes (probably waiting at the interactive setup prompt) and was killed. Lint status is unknown.
- Authenticated responses and real status values in the DB: no credentials, and I did not create users or seed data in the dev DB.
- Whether `StatusStamp` handles lowercase statuses (affects the transactions table only).
- A full `php artisan test` run (very large suite; only dashboard-relevant filters were run).
- Rendering in a browser.

## 5. Recommended fixes (not implemented)

1. Normalize status comparisons in `dashboard/page.tsx` (compare `e.status?.toLowerCase()` to `'pending'`/`'completed'`) and update `ExchangeRequest.status` type in `lib/types.ts` to the lowercase values the API sends. Add a jest test for the dashboard page with mocked hooks.
2. Fix the balance card: either compute a USD total server-side (using currency `rate_to_base`) and return it from `/wallets`, or show per-currency balances and drop the "USD equiv." label.
3. Remove or compute the "3.2% this month" figure.
4. Add error states for exchange, order and notification queries on the dashboard.
5. Use `meta.total` or a stats endpoint for order counts.
6. Fix `CurrencyPicker.test.tsx` or the component so the suite is green.
7. Add backend feature tests for `GET /wallets`, `/exchange-requests`, `/orders`, `/notifications` (auth, scoping to the user, response shape).
8. Make `WalletController@show` side-effect free, or move creation to POST.
9. Align `Wallet` / `ExchangeRequest` TS types with the resources; extend `middleware.ts` matcher to cover all `(app)` routes.
10. Import `CacheService` in the DbReplica logging middleware.
11. Add an ESLint config (`.eslintrc.json` with `next/core-web-vitals`) so `npm run lint` runs non-interactively.
