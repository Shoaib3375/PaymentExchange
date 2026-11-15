# Guest live exchange: defaults adopted for open decisions

Each open decision from `plan.md` section 7 was resolved with the plan's recommended default.

| # | Decision | Default adopted | Where to change it |
|---|---|---|---|
| O1 | Guest USD cap | `min(provider.no_kyc_limit_usd, GUEST_MAX_ORDER_USD)`; `GUEST_MAX_ORDER_USD` falls back to `MAX_ORDER_AMOUNT` (5000). In practice the provider limit applies (1000 to 5000 USD; ChangeNOW 2000, SimpleSwap 2000, FixedFloat 3000). | `.env` `GUEST_MAX_ORDER_USD` (`config/exchange.php` `guest_max_order_usd`); per provider: `liquidity_providers.no_kyc_limit_usd` |
| O2 | Unknown guest country / source of country | Country read from header `CF-IPCountry` only when `TRUST_COUNTRY_HEADER=true` (default `false`). Unknown country follows `GUEST_UNKNOWN_COUNTRY_POLICY`, default `allow` (dev). Set `deny` in production. No GeoIP dependency added. | `.env`: `TRUST_COUNTRY_HEADER`, `GUEST_COUNTRY_HEADER`, `GUEST_UNKNOWN_COUNTRY_POLICY`; code in `app/Http/Middleware/CheckJurisdiction.php::handleGuest` |
| O3 | Per-IP daily guest volume cap | Not added. Throttles only: 10 order creations per hour per IP, 120 reads/cancels per minute per IP. | `app/Providers/AppServiceProvider.php` limiters `guest-order-create`, `guest-order-read` |
| O4 | "KYC compliant" hero badge | Replace with "No account needed" (frontend step). | Frontend `AuthCheck.tsx` |
| O5 | QR code on Deposit step | Skipped (no QR dependency). | Frontend |
| O6 | Guest email | Stored and validated (`email:rfc`, max 190) in `orders.guest_email`. No status emails are sent. Never returned by the API. | Add a guest mail template/notification later; storage is ready |
| O7 | Guest order tracking after the browser closes | `sessionStorage` resume only (frontend). No shareable tracking link. The order uuid + token are the only handles. | Frontend |
| O8 | Refund address | Persisted in `orders.refund_address`. Sent to ChangeNOW (`refundAddress`) and SimpleSwap (`userRefundAddress`) only when set. Other 13 providers store it only. | `ChangeNowProvider::createExecution`, `SimpleSwapProvider::createExecution`; add the field name per other adapter |
| O9 | Kill switch | The existing `guest_exchange_enabled` setting also disables guest live orders (403 `GUEST_DISABLED`). | `SettingService` key `guest_exchange_enabled`; a separate key would be a one-line change in `GuestOrderController::store` |
| O10 | Abandoned `awaiting_deposit` guest orders | No expiry job (none exists for any order today). Out of scope. | n/a |

Other defaults taken from the design (D1 to D9), unchanged:

- Guest orders use `orders.user_id = NULL` (no temp user), plus `guest_token_hash` (sha256 of a 40-char token, returned once).
- Token travels in header `X-Guest-Token` (added to `config/cors.php` allowed headers). Wrong, missing and unknown all return the same `404 {"message":"Not found."}`.
- Guest orders have no SSE; the frontend polls `GET /guest/orders/{id}`.
- Server-derived idempotency key `guest-{quote uuid}`; a client `idempotency_key` is ignored.
- Cap is enforced before the quote is accepted, so an over-cap attempt does not consume the quote.
