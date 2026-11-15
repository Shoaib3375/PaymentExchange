# Guest live exchange: no-account, no-KYC orders through the live provider path

Guests can now request a quote and place a live order without an account. `orders.user_id` becomes nullable, and a new `POST /guest/orders` accepts an ownerless quote, applies a USD cap, and creates the order through the normal `createFromQuote` path with the provider saved on the quote. Status reads and cancels are authorised by a 40-character per-order token sent in `X-Guest-Token`, stored only as sha256 and compared with `hash_equals`. The wizard is reworked for provider rows, display badges, a Confirm step and a Deposit step with polling. Logged-in orders, wallets and withdrawals are not touched.

Watch for: (1) country screening for guests is off unless `TRUST_COUNTRY_HEADER=true` is set, and unknown countries are allowed by default, so a production deploy without the env changes has no jurisdiction check (confirmed, non-blocking, deploy config); (2) the success path of `POST /guest/orders` was only exercised with stubbed adapters, not against a live provider (confirmed, accepted by the author for cost reasons); (3) no per-IP daily volume cap, so the effective ceiling is 10 orders/hour/IP times the provider cap (confirmed, decided as O3).

**Verdict**: APPROVED

## High-level view

Authorization for guests is split in two. Creating an order needs possession of a single-use, unguessable quote UUID whose `user_id` is null, so a logged-in user's quote can never be consumed through the guest endpoint. Reading and cancelling need the per-order token. Every failure (unknown order, wrong token, missing token, a user-owned order) returns the same 404 body, there is no list endpoint, and the logged-in `/orders/*` routes still return 401 without a token.

The USD cap replaces KYC limits. It is `min(provider.no_kyc_limit_usd, GUEST_MAX_ORDER_USD)`, applied before the quote is accepted, and fails closed when the amount cannot be valued. The sell currency and amount come from the stored quote, not the request, so a client cannot change the currency or amount after quoting to dodge the cap.

Jurisdiction runs for guests but depends on configuration. The country comes from a CDN header only when the header is trusted. Without that, behaviour is governed by a policy that defaults to allow. Throttles cover quote (10/min/IP), create (10/hour/IP) and read/cancel (120/min/IP).

Regression risk to authenticated flows is low. Changes to `OrderService`, `QuoteService` and `CheckJurisdiction` only widen types to nullable or add a branch for the no-user case, and the existing user-ownership checks still reject a null user against an owned quote. The migration adds columns and relaxes one NOT NULL, with a guarded `down()`.

<details>
<summary>Issues (6)</summary>

1. **Jurisdiction fails open by default** (confirmed, non-blocking) — `trust_country_header=false` and `guest_unknown_country_policy=allow` mean no guest country check unless env is set. Make production default to `deny`, or add a deploy checklist/boot-time warning; ensure prod `.env` sets `TRUST_COUNTRY_HEADER=true` and `deny`.
2. **Live create path not run against a real provider** (confirmed, non-blocking) — only stubbed adapters cover `POST /guest/orders` success. Run one small real order in staging before launch.
3. **Quote consumed when order creation fails** (confirmed, non-blocking) — `acceptQuote` runs before `createFromQuote`, so an expiry or rate change leaves the quote accepted and the client needs a fresh quote. Acceptable as documented, but the frontend should handle `QUOTE_EXPIRED`/`RATE_CHANGED` by requoting.
4. **Possible double-create race** (possible, non-blocking) — the `Order::where(quote_id)->exists()` check is not atomic with `acceptQuote`. The server-derived idempotency key `guest-{quote}` and the accepted-status check likely close it; verify that the unique/idempotency lookup holds under concurrent requests.
5. **No per-IP volume cap** (confirmed, non-blocking) — 10 orders/hour/IP at up to the provider cap. Revisit if abuse appears.
6. **Frontend gaps** (confirmed, non-blocking) — "ChangeNOW" truncates at 390px (full name in tooltip); the Deposit and Order screens were verified with mocked `/guest/orders` responses; the guest token lives in `sessionStorage` (readable by XSS, scoped to the tab).

</details>

<details>
<summary>Details</summary>

## Token and authorization model for guest reads

The order resolver looks up by uuid with `user_id IS NULL`, always hashes the supplied header and runs `hash_equals` against either the stored hash or a zero string, then requires a non-empty token and non-null stored hash. This gives constant-time comparison and identical 404s whether the order is missing, owned by a user, or the token is wrong. The token is 40 random characters and sha256 is adequate at that entropy. `guest_token_hash` is in `$hidden`, and the resource omits token, hash and email. `idempotency_key` is nulled for guests. The evidence run shows a user's order unreadable with a valid guest token, and the guest order unreadable through `/orders/{id}` (401). The create endpoint relies on quote UUID possession, which is acceptable because quotes are single-use and short-lived and user-owned quotes get a 404. Cancel is allowed to any holder of the token while `awaiting_deposit`; there is no provider-side cancellation concern in this diff.

## USD cap and amount-currency manipulation

`GuestLimitService::amountUsd` reads currency and amount from the persisted quote. Stablecoins are valued 1:1 by ticker prefix; everything else is valued through `QuoteEngine` to `USDT-TRC20` and cached for 30 seconds. A null valuation returns 422 `GUEST_LIMIT_UNVERIFIABLE`. The cap uses the selected provider's own `no_kyc_limit_usd`, so choosing a provider cannot raise it above the platform cap. The prefix-based stablecoin shortcut trusts the currency code in the `currencies` table; it would misvalue only if an admin imported a non-pegged asset with such a ticker, which is not a client-controllable path. Tests cover at-limit, over-limit, platform cap lower than provider cap, and unvaluable amounts. A test that crafts a non-pegged currency lookalike is not present.

## Jurisdiction for guests

`handleGuest` reads the country header only when trusted, validates it as two letters and rejects `XX`/`T1`, then applies the allow/deny rules and ignores KYC-level and amount limits. Evidence shows 403 for KP and RU, and 403 for unknown country under `deny`. Under the shipped defaults (`TRUST_COUNTRY_HEADER=false`, policy `allow`) the middleware passes everyone, so the control exists but is inert until configured. The report and `.env.example` both say to use `deny` in production, but nothing enforces it.

## Regression surface for authenticated flows

`createFromQuote(?User ...)` and `acceptQuote(?User ...)` still reject a quote whose owner differs from the caller, so a null caller can only use null-owner quotes and a real user cannot use one either. Order stream and stream-token controllers compare `order->user_id` to an authenticated id and will 404 for guest orders. Ledger legs are skipped for `user_id` NULL, which is consistent with a non-custodial flow; the test asserts no ledger rows. Outbox and stuck-swap code only read `user_id` into payloads. Bearer users calling `POST /quotes` now go through `jurisdiction` with their user, unchanged from the preceding commit. The migration drops and recreates the user foreign key with cascade, which matches the original, and `down()` refuses to run while guest orders exist.

## Test and evidence adequacy

`GuestLiveOrderTest` has 19 tests covering creation with the chosen provider (not the best one), token and no-token reads, user-order isolation, quote reuse and expiry, caps, fail-closed valuation, jurisdiction, kill switch, cancel, the eleventh-request throttle, ledger skipping, admin listing and email/refund persistence. Adjacent suites (quote/order flow, quote service, jurisdiction) pass, and the listed failing suites are documented as pre-existing. Backend evidence includes curl output against the dev API for quote, cap, token rules and 401s, with fixture rows deleted and DB counts unchanged (currencies 1262, providers 16, users 5). Browser evidence has before/after screenshots at 1280, 768 and 390 with layout assertions for overflow and overlap. Not tested: concurrent double submit of one quote, a real provider order, the throttle on `POST /quotes` for guests specifically, and the Deposit polling against a real backend.

</details>

<details>
<summary>File map</summary>

Backend: `GuestOrderController` (new), `GuestLimitService` (new), `CheckJurisdiction` and `JurisdictionService` (guest branch, `checkCountry`), `OrderService`/`QuoteService` (nullable user, ledger skip), `Order` model and `OrderResource`/`QuoteResource` (guest fields, hidden hash, cap info), `ChangeNowProvider`/`SimpleSwapProvider` (refund address), `AppServiceProvider` (two limiters), `routes/api.php` (three guest routes), `config/exchange.php`, `config/cors.php`, `.env.example`, migration `2026_11_20_000001`, `GuestLiveOrderTest`, `StubsLiveProviders`.
Frontend: `QuoteExchangeWizard`, `QuoteWizardParts`, `GuestExchangeWizard`, `AuthCheck`, `lib/address.ts`, `guestOrderStore`, `useGuestOrder`, API client, types, utils, jest tests.
Full diff: `git diff 2df0c37 HEAD`.

</details>
