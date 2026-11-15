# Backend notes: guest live exchange (no account, no KYC)

Branch `exProfileReview`. Migration `2026_11_20_000001_add_guest_support_to_orders_table` applied to `paymentexchange` and `paymentexchange_test` (additive; no data touched).

## What the frontend must use

Base `http://localhost:8000/api/v1`. No auth header. All JSON.

### 1. `POST /quotes` (unchanged request, extra response fields)

Request: `{sell_asset, buy_asset, sell_amount, sell_network?, buy_network?, provider?}`. Send `provider` (identifier of the row the user picked) to get a quote locked to that provider; the response `selected_provider_identifier` echoes it.

New response fields, present only for guest quotes (otherwise `null`):

- top level: `guest_limit_usd` (cap for the selected provider), `amount_usd` (USD value of the sell amount; `null` if it could not be valued)
- each `provider_quotes[]` row: `guest_limit_usd`, `amount_usd`

A provider is over its cap when `amount_usd > guest_limit_usd`. Show the row disabled with "Amounts above $X need verification". The server check is authoritative.

### 2. `POST /guest/orders` (replaces accept + create for guests)

Do NOT call `/quotes/{id}/accept` or `/orders` as a guest (they stay login-only).

Request:
```json
{"quote_id":"<uuid>","destination_address":"...","destination_memo":null,"refund_address":null,"email":null}
```
`quote_id` and `destination_address` required. `refund_address` (max 200), `email` (rfc, max 190), `destination_memo` (max 100) optional.

`201` response: the order object (same shape as `GET /orders/{id}`, below) plus `guest_token` (40 chars, shown once; store it with the order id, e.g. `sessionStorage['guest-live-order']`).

Errors:

| HTTP | `code` | Meaning / UI action |
|---|---|---|
| 403 | `GUEST_DISABLED` | kill switch off |
| 403 | `JURISDICTION_BLOCKED` | country denied |
| 404 | none (`{"message":"Not found."}`) | unknown quote, or quote belongs to a logged-in user |
| 409 | `ORDER_EXISTS` | quote already used |
| 422 | `GUEST_NOT_AVAILABLE` | classic (manual) pair; use the classic tab |
| 422 | `GUEST_LIMIT_EXCEEDED` | body has `limit_usd`, `amount_usd`, message `Amounts above $2000 need verification. Create an account or reduce the amount.` Quote is NOT consumed |
| 422 | `GUEST_LIMIT_UNVERIFIABLE` | could not value amount; fails closed |
| 422 | `QUOTE_EXPIRED` | request a new quote |
| 422 | `QUOTE_ALREADY_ACCEPTED` | request a new quote |
| 422 | `RATE_CHANGED` | rate moved more than 1%; request a new quote (the quote stays accepted) |
| 422 | `ORDER_INVALID` | other validation / provider rejected the address (message is user-safe) |
| 422 | (laravel validation) | `quote_id` must be a uuid, bad email, etc. |
| 429 | | 10 creates per hour per IP |

### 3. `GET /guest/orders/{order_id}` and `POST /guest/orders/{order_id}/cancel`

Header `X-Guest-Token: <guest_token>` required. Missing, wrong, someone else's, unknown id, non-uuid id, or a logged-in user's order all return the identical `404 {"message":"Not found."}`. Cancel works only from `awaiting_deposit`, otherwise `422 ORDER_NOT_CANCELLABLE`. Reads and cancels: 120/min per IP. Poll `GET` every 5 s while `awaiting_deposit`, 10 s otherwise, stop on `completed|failed|cancelled|refunded`. There is no SSE for guests.

Order shape:
```json
{"order_id","sell_asset","buy_asset","sell_network","buy_network","sell_amount","buy_amount","fee_amount","rate",
 "deposit_instructions":{"address","asset","network","amount","memo"},   // present once the provider address exists
 "deposit_txid","deposit_confirmations","deposit_detected_at","deposit_confirmed_at","settlement_txid",
 "provider_executed_at","completed_at","status","quote_id","provider","is_guest","idempotency_key":null,
 "events":[{"from_status","to_status","actor_type","reason","occurred_at"}],"created_at"}
```
New fields on the order (also for logged-in users): `provider` (identifier chosen on the quote), `is_guest`.

Notes for the UI:
- `deposit_instructions.network` / `sell_network` / `buy_network` can be `null` (dev DB has no network rows for live coins). Derive the network badge from the asset code suffix, as the wizard already does.
- The create response already contains `deposit_instructions` when the provider address was provisioned inline. If it is missing (transient provider error, job retried via queue), keep polling `GET`.
- The email is stored only (no status emails). `guest_email`, `refund_address`, `guest_token_hash` are never returned.
- `refund_address` is sent to ChangeNOW and SimpleSwap only; for the other providers it is stored only (O8).

## Checks bypassed for guests on the live path, and the safeguard that replaces each

| Check (today for logged-in users) | Guest live path | Replacement |
|---|---|---|
| `auth:sanctum` on accept / create / show / cancel | not applied on `/guest/orders*` | Create: unguessable single-use quote UUID (30 to 120 s TTL), quote must be ownerless. Read/cancel: per-order 40-char token, only its sha256 stored, `hash_equals`, identical 404 for every failure, no list endpoint |
| Quote/order ownership (`quote->user_id === user->id`) | `null === null`, i.e. quote must have no owner | A logged-in user's quote cannot be consumed through the guest endpoint (404) |
| `CheckJurisdiction` user-country lookup | uses the CDN header country (`CF-IPCountry`) only when `TRUST_COUNTRY_HEADER=true`; unknown country follows `GUEST_UNKNOWN_COUNTRY_POLICY` | Deny rules (CU, IR, KP, SY, RU) still block (403 `JURISDICTION_BLOCKED`) on `POST /quotes` and `POST /guest/orders`. `kyc_level_required`, rule daily/monthly/per-transaction limits are ignored for guests |
| KYC level (`kyc_level_required`) | never enforced on the order path before either (`assertKycLevel` / `assertTransactionLimit` have no callers) | USD cap `min(provider.no_kyc_limit_usd, GUEST_MAX_ORDER_USD)`, fail-closed when the amount cannot be valued |
| `IdempotencyKey` middleware (dereferences `$request->user()->id`) | not used | Server key `guest-{quote uuid}` plus the existing-order check (409) |
| User ledger legs (`recordOrderSellLeg` / `recordOrderBuyLeg`) | skipped when `orders.user_id IS NULL`, logged at info | Live path is non-custodial (provider holds funds); no customer account exists to post to |
| SSE stream tokens (user-scoped) | not available | Polling |

Not bypassed: `throttle:quotes`, new `guest-order-create` and `guest-order-read` throttles, provider minimums, quote expiry, 1% rate revalidation, `guest_exchange_enabled`, `EXCHANGE_ENABLED`, "no silent provider switching" (the quote's `selected_provider_id` is used by `ProvisionDepositAddress`, never a fallback). Logged-in orders, quotes, wallets, withdrawals, classic-exchange KYC and the legacy `guest/exchange*` manual flow are untouched.

Known limits / risks:
- Without `TRUST_COUNTRY_HEADER=true` behind a CDN that overwrites the header, guests are NOT country-checked (default `allow`). Production needs Cloudflare (or similar) plus `TRUST_COUNTRY_HEADER=true` and `GUEST_UNKNOWN_COUNTRY_POLICY=deny`, or a GeoIP database (not added).
- No per-IP daily volume cap (O3). A guest can create up to 10 orders per hour per IP, each up to the cap.
- `USD value` for non-stable sell assets comes from `QuoteEngine::getEstimate` to `USDT-TRC20` (cached 30 s); if no provider can value it the order is refused.
- The guest endpoints validate uuids before querying (Postgres uuid columns raise a 500 on malformed input). User endpoints were not touched.

## Files changed

New:
- `database/migrations/2026_11_20_000001_add_guest_support_to_orders_table.php`
- `app/Http/Controllers/Api/Guest/GuestOrderController.php`
- `app/Services/GuestLimitService.php`
- `tests/Feature/GuestLiveOrderTest.php`
- `tests/Concerns/StubsLiveProviders.php`
- `.agents/tasks/guest-live-exchange/{decisions,backend-notes,backend-evidence}.md`

Modified:
- `app/Models/Order.php` (fillable, `$hidden`, docblock, `isGuest()`)
- `app/Services/OrderService.php` (`?User`, guest fields, ledger skip, `cancel(?int $actorId)`)
- `app/Services/QuoteService.php` (`acceptQuote(?User ...)`)
- `app/Services/JurisdictionService.php` (`checkCountry()`; `check()` delegates)
- `app/Http/Middleware/CheckJurisdiction.php` (guest branch)
- `app/Http/Resources/QuoteResource.php` (guest cap fields)
- `app/Http/Resources/OrderResource.php` (`provider`, `is_guest`, no `user` / `idempotency_key` for guests)
- `app/Exchange/Providers/ChangeNowProvider.php`, `SimpleSwapProvider.php` (refund address when set)
- `app/Providers/AppServiceProvider.php` (two throttles), `routes/api.php` (3 routes), `config/cors.php` (`X-Guest-Token`), `config/exchange.php` + `.env.example` (4 keys)

## Tests (run in Docker, `paymentexchange_test`, DatabaseTransactions)

- `GuestLiveOrderTest`: 19 passed (128 assertions). Covers: create without token/KYC and chosen (non-best) provider kept, token read, missing/wrong/other-guest/non-uuid token identical 404, user's quote rejected, reuse 409, expired 422, cap exceeded / at limit / lower platform cap / unvaluable fail-closed, jurisdiction block on `/quotes` and `/guest/orders` with trusted header, header ignored when untrusted, unknown-country policy, logged-in endpoints still 401 and isolated, classic pair 422, kill switch 403, cancel with/without token, 11th create 429, no ledger rows on guest deposit confirm, admin list with guest order, email + refund persisted and passed to the adapter.
- Still green after the change: `QuoteOrderFlowTest` 24, `QuoteServiceTest` 17, `JurisdictionServiceTest` 11, `SimpleSwapProviderTest` 33, `MultiProviderRouterTest` 14, `LedgerServiceTest` 11, `OutboxEventTest` 6, `ExchangeEstimateTest` 2.
- Already failing, not caused by this change, not chased: `OrderServiceTest` (13) and 5 `ChangeNowProviderTest` cases (`OrderService::__construct` needs 2 args, tests pass 1); `ChangellyProviderTest` (20, invalid hex key in env); Swap tests: `SwapFailureTest` 3, `SwapLifecycleTest` 2, `SwapMinimalTest` 1 (QueryException / RoleDoesNotExist / BadMethodCall).
- DB counts before and after: 1262 / 16 / 5 (currencies / liquidity_providers / users). Orders in dev: 0 before and after (fixture rows deleted).
