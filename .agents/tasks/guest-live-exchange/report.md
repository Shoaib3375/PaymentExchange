# Guest live exchange: final report

## Root causes
- `POST /quotes` returned 401 for guests (auth required); accept/create/show were login-only and `orders.user_id` was NOT NULL. The wizard showed `ETH-ERC20` because it displayed raw asset codes. Provider rows overflowed because amounts/names had no `min-width:0` and the layout was viewport-based, not container-based.

## Checks bypassed for guests and replacements
See `backend-notes.md` table. Summary: `auth:sanctum` on accept/create/show/cancel is replaced by a single-use quote UUID plus a per-order 40-char token (sha256 at rest, `hash_equals`, identical 404 on every failure); KYC level replaced by USD cap `min(provider.no_kyc_limit_usd, GUEST_MAX_ORDER_USD)` (fail closed); user-country jurisdiction replaced by IP/CDN-header country (deny rules still apply); idempotency middleware replaced by server key `guest-{quote}`; throttles `guest-order-create` (10/h/IP) and `guest-order-read` (120/min/IP); ledger legs skipped for `user_id NULL` (non-custodial).

## API contract changes
`POST /quotes` adds `guest_limit_usd`, `amount_usd` (guest only) and accepts `provider`. New `POST /guest/orders`, `GET /guest/orders/{id}`, `POST /guest/orders/{id}/cancel` (header `X-Guest-Token`). Order resource adds `provider`, `is_guest`. Migration `2026_11_20_000001` is additive. Frontend calls match this contract (verified in the browser run and by code review).

## Files changed
Backend and frontend lists: `backend-notes.md`, `frontend-notes.md`. This step: `frontend/components/shared/QuoteWizardParts.tsx` (ProviderRow: name row wraps so the Best badge drops under the name, amount column no longer shrinks), plus this report, `curl-check.ps1`, `screenshots/final.cjs`.

## Tests (Docker, `paymentexchange_test`)
- `docker compose exec -T app php artisan test --filter=GuestLiveOrderTest`: 19 passed (128 assertions).
- `--filter="QuoteOrderFlowTest|QuoteServiceTest|JurisdictionServiceTest"`: 52 passed.
- Frontend: `node node_modules/typescript/bin/tsc --noEmit`: exit 0. `npx jest`: 67 pass, 5 fail (all `CurrencyPicker.test.tsx`, pre-existing). `npx jest QuoteWizardParts addressAndAsset`: 19 passed. `next lint` not runnable (no ESLint config; interactive prompt).
- Pre-existing failures, not chased: Swap lifecycle/failure/minimal tests, `OrderServiceTest`, 5 `ChangeNowProviderTest`, `ChangellyProviderTest`, `CurrencyPicker.test.tsx`.

## Real verification
### curl.exe as guest, no token (`curl-check.ps1`, against http://localhost:8000/api/v1)
- `POST /quotes` BTC->ETH 0.01: 201, 3 providers (fixedfloat, changenow, simpleswap), `guest_limit_usd` and `amount_usd` present; `buy_asset` resolves to `ETH-ERC20`.
- `POST /quotes` with `provider=changenow`: `selected_provider_identifier=changenow`.
- 1 BTC quote then `POST /guest/orders`: 422 `GUEST_LIMIT_EXCEEDED` (limit 3000, amount 63990.25); no provider call.
- `GET /guest/orders/{id}` with missing token and with wrong token: 404 `{"message":"Not found."}` (identical).
- `GET /orders/{id}` and `POST /quotes/{id}/accept` without a token: 401 (login-only paths still protected).
- Not run live: a successful `POST /guest/orders` (would create a real provider order). Covered by `GuestLiveOrderTest` (create, token read, other guest, user's order unreadable, jurisdiction block on `/quotes` and `/guest/orders`, throttle, cap) and code review.
- Jurisdiction on a real request not exercised from localhost (header untrusted by default); covered by the feature tests.

### Browser (Playwright, system Chrome, `screenshots/final.cjs`)
Quotes are real. `POST /guest/orders` and `GET /guest/orders/*` are MOCKED via `page.route` to reach Order/Deposit without a real provider order, so the Deposit screens show mock data (fake address) and verify layout only.
Screenshots (viewport shots, all <= 1600px): `after-{select,quote,quote-b,confirm,confirm-b,deposit,deposit-b}-{1280,768,390}.png`. Sizes: 1280x900, 768x1024, 390x844.
Assertions (3 provider rows at each width): no document horizontal overflow, no row with scrollWidth > clientWidth, no child outside its row, no row overlap, at 1280, 768 and 390. Create order enabled after a valid address; "Send exactly ..." visible at all 3 widths.
Visual inspection (viewed quote 1280/390, confirm 768, deposit 390): badges show ETH and "Ethereum", banner reads "Live quotes from multiple providers", the confirm step has the "No account or KYC needed" note. Fixed in this step: at 390px the provider name truncated to "Fix..." beside the Best badge. Now FixedFloat shows in full with the badge under it. Remaining: "ChangeNOW" truncates to "ChangeN..." at 390px (full name in the tooltip). I did not fix this further.

### Serving
Frontend runs with a bind mount and `next dev` (HMR), so no rebuild was needed. The browser run used the new code. App container: `php artisan route:clear` run; the guest routes respond. Redis untouched.

### DB counts
Before (`db-counts-before.txt`): currencies 1262, liquidity_providers 16, users 5. After: 1262 / 16 / 5, orders 0. No rows created by this step.

## Open-decision defaults adopted
O1 to O10 in `decisions.md` (cap = min(provider no-KYC limit, `GUEST_MAX_ORDER_USD`, falling back to 5000); unknown country allowed in dev; no daily per-IP volume cap; email stored only; refund address sent to ChangeNOW/SimpleSwap only; QR skipped; sessionStorage tracking; kill switch `guest_exchange_enabled`).

## Needs a product decision
- Guest USD limit: today it is the provider's `no_kyc_limit_usd` (FixedFloat 3000, ChangeNOW 2000, SimpleSwap 2000). Confirm these values.
- Above the limit the row is disabled with "Amounts above $X need verification" and the server returns 422. Confirm that this is what should happen (alternative: route to sign-up).
- Production needs `TRUST_COUNTRY_HEADER=true` behind a CDN and `GUEST_UNKNOWN_COUNTRY_POLICY=deny`, or a GeoIP DB, otherwise guests are not country-checked.
- No guest status emails and no tracking after the tab closes.
