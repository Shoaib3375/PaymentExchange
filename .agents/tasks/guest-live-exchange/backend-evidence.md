# Backend evidence: guest live exchange

Environment: dev API `http://localhost:8000/api/v1` (Docker `app` restarted after the code change, Redis untouched), no token on any request unless stated. Dev DB counts before and after: currencies 1262, liquidity_providers 16, users 5.

Not done against the dev API: creating a real guest order. `POST /guest/orders` would call the real provider's `createExecution` (ChangeNOW creates a real exchange with a deposit address). That is a live provider call, so the success path (create, read with token) is shown from the feature-test run with stubbed adapters (section 3). Read/cancel/token behaviour against the dev API is shown with two fixture order rows I inserted and deleted afterwards (section 2).

## 1. Dev API, real providers (read-only quote calls)

### 1a. Guest quote, no token: `POST /quotes` BTC to ETH-ERC20, 1 BTC, provider=changenow

```
curl.exe -s -X POST http://localhost:8000/api/v1/quotes -H "Content-Type: application/json" -H "Accept: application/json" --data-raw '{"sell_asset":"BTC","buy_asset":"ETH-ERC20","sell_amount":"1","provider":"changenow"}'
```
HTTP 201 (abridged; the real response has all three providers):
```json
{"quote_id":"e76caf53-d408-45b8-8929-bfd56a2c944c","sell_asset":"BTC","buy_asset":"ETH-ERC20","sell_amount":"1.00000000","receive_amount":"35.23752500",
 "selected_provider_identifier":"changenow","providers_tried":["fixedfloat","simpleswap","changenow"],
 "provider_quotes":[
  {"provider":"fixedfloat","receive_amount":"35.45956910","is_selected":false,"is_best":true,"guest_limit_usd":"3000.00","amount_usd":"64587.64"},
  {"provider":"simpleswap","receive_amount":"35.25698555","is_selected":false,"is_best":false,"guest_limit_usd":"2000.00","amount_usd":"64587.64"},
  {"provider":"changenow","receive_amount":"35.23752500","is_selected":true,"is_best":false,"guest_limit_usd":"2000.00","amount_usd":"64587.64"}],
 "guest_limit_usd":"2000.00","amount_usd":"64587.64","status":"pending","expires_at":"2026-11-15T04:17:12+00:00","seconds_until_expiry":113,"accepted_at":null}
```
The guest chose changenow (not the best) and the quote kept it. No 401 any more on a guest `POST /quotes`.

### 1b. Over the guest cap: `POST /guest/orders` with that quote

```
curl.exe -s -i -X POST http://localhost:8000/api/v1/guest/orders -H "Content-Type: application/json" -H "Accept: application/json" --data-raw '{"quote_id":"e76caf53-...","destination_address":"0x000000000000000000000000000000000000dEaD"}'
```
```
HTTP/1.1 422 Unprocessable Content
{"code":"GUEST_LIMIT_EXCEEDED","message":"Amounts above $2000 need verification. Create an account or reduce the amount.","limit_usd":"2000.00","amount_usd":"64587.64"}
```
`select status from quotes` afterwards: `pending` (quote not consumed).

### 1c. Logged-in endpoints still require auth

```
POST /api/v1/orders  (no token)            -> HTTP/1.1 401 Unauthorized  {"message":"Unauthenticated."}
GET  /api/v1/orders/ff0b2267-...  (no token) -> HTTP/1.1 401 Unauthorized  {"message":"Unauthenticated."}
```

## 2. Dev API, token rules (fixture rows, deleted afterwards)

Fixtures inserted with `Order::create`: guest order `ff0b2267-7b8c-4aff-b3e0-a0f1be4050f9` (token hash of `GUESTTOKEN-evidence-0123456789abcdefghijkl`) and a user-owned order `1954ec61-888d-4952-8493-9aaf48d73798` (user_id of the first user). Both deleted (`delete from orders where idempotency_key like 'evidence-fixture-%'`, orders count back to 0), and the 5 guest quotes created by these runs were deleted.

```
GET  /guest/orders/ff0b...  X-Guest-Token: <correct>             -> 200
{"order_id":"ff0b2267-7b8c-4aff-b3e0-a0f1be4050f9","sell_asset":"BTC","buy_asset":"ETH-ERC20","sell_network":null,"buy_network":null,"sell_amount":"0.00100000","buy_amount":"0.03516350","fee_amount":"0.00000000","rate":"35.16350000","deposit_instructions":{"address":"bc1qfixtureevidenceonly","asset":"BTC","network":null,"amount":"0.00100000","memo":null},"deposit_txid":null,"deposit_confirmations":0,...,"status":"awaiting_deposit","quote_id":"f29f52b9-...","provider":"changenow","is_guest":true,"idempotency_key":null,"events":[],"created_at":"2026-11-15T04:16:31+00:00"}

GET  /guest/orders/ff0b...  (no token)                           -> 404 {"message":"Not found."}
GET  /guest/orders/ff0b...  X-Guest-Token: nope                  -> 404 {"message":"Not found."}
POST /guest/orders/ff0b.../cancel  (no token)                    -> 404 {"message":"Not found."}
GET  /guest/orders/00000000-0000-4000-8000-000000000000 (unknown)-> 404 {"message":"Not found."}
GET  /guest/orders/1954... (USER's order, no token)              -> 404 {"message":"Not found."}
GET  /guest/orders/1954... (USER's order, with the guest's valid token) -> 404 {"message":"Not found."}
GET  /orders/ff0b... (guest order via the logged-in endpoint, no auth)  -> 401 {"message":"Unauthenticated."}
```
The guest response contains no token, token hash or email.

## 3. Guest create and read, success path (feature test run, stubbed adapters)

Dumped from a throwaway test on `paymentexchange_test` (rolled back; test file deleted). Providers: stub `changenow` (98.00) and `simpleswap` (99.50, the best), USDT to USDC 100, guest chose `changenow`.

`POST /quotes` (guest) then `POST /guest/orders` with `{"quote_id":...,"destination_address":"0xGuestDestination...","refund_address":"TRefund1234567890","email":"guest@example.com"}`:

```
HTTP 201
{"order_id":"a235c099-b3ab-4d73-a1cf-29bb29960d74","sell_asset":"USDT","buy_asset":"USDC","sell_network":null,"buy_network":null,
 "sell_amount":"100.00000000","buy_amount":"98.00000000","fee_amount":"0.00000000","rate":"0.98000000",
 "deposit_instructions":{"address":"TStubDepositchangenowAddr","asset":"USDT","network":null,"amount":"100.00000000","memo":null},
 "deposit_txid":null,"deposit_confirmations":0,"deposit_detected_at":null,"deposit_confirmed_at":null,"settlement_txid":null,
 "provider_executed_at":null,"completed_at":null,"status":"awaiting_deposit","quote_id":"3fd612cd-...","provider":"changenow","is_guest":true,
 "idempotency_key":null,"events":[{"from_status":null,"to_status":"awaiting_deposit","actor_type":"system","reason":"Order created from accepted quote.","occurred_at":"2026-11-15T04:19:43+00:00"}],
 "created_at":"2026-11-15T04:19:43+00:00","guest_token":"FY43rCbSPHuQp2yokXnl3QoPRyuTlhGcWrzsdcHE"}

GET /guest/orders/a235c099-...  X-Guest-Token: FY43...            -> 200 (same order, no guest_token field)
GET /guest/orders/a235c099-...  (no token)                        -> 404 {"message":"Not found."}
GET /guest/orders/a235c099-...  X-Guest-Token: wrong              -> 404 {"message":"Not found."}
```
Database row: `user_id` NULL, `provider_id` 505 (changenow, not the best provider), `guest_email` guest@example.com, `refund_address` TRefund1234567890, `deposit_address` TStubDepositchangenowAddr, `guest_token_hash` = sha256 of the token (token itself not stored). The stub adapter's `createExecution` received `refund_address=TRefund1234567890` for provider `changenow`.

## 4. Jurisdiction still runs for guests (dev DB rules, real `jurisdiction_rules`: `*` allow, CU/IR/KP/SY/RU deny)

Dev has `TRUST_COUNTRY_HEADER=false`, so the header is ignored over HTTP. The cases below were run through the application HTTP kernel in a script with the config overridden for the process (no `.env` change), against the dev DB; the blocked cases stop before anything is written.

```
trusted header CF-IPCountry: KP -> POST /quotes
HTTP 403  {"code":"JURISDICTION_BLOCKED","message":"Restricted jurisdiction \u2014 verify against current sanctions list."}

trusted header CF-IPCountry: RU -> POST /guest/orders
HTTP 403  {"code":"JURISDICTION_BLOCKED","message":"Restricted jurisdiction \u2014 verify against current sanctions list."}

trusted header, no country header, GUEST_UNKNOWN_COUNTRY_POLICY=deny -> POST /quotes
HTTP 403  {"code":"JURISDICTION_BLOCKED","message":"We could not determine your country. Please sign in to continue."}

header untrusted, policy=deny -> POST /quotes
HTTP 403  {"code":"JURISDICTION_BLOCKED","message":"We could not determine your country. Please sign in to continue."}
```
Feature tests `test_blocked_country_header_is_rejected_on_quotes_and_guest_orders_when_trusted`, `test_country_header_is_ignored_when_not_trusted`, `test_unknown_country_follows_policy` cover the same with assertions.

## 5. Test runs (Docker, `paymentexchange_test`)

```
docker compose exec -T app php artisan test --filter=GuestLiveOrderTest   -> Tests: 19 passed (128 assertions)
--filter=QuoteOrderFlowTest -> 24 passed (91)    --filter=QuoteServiceTest -> 17 passed (34)
--filter=JurisdictionServiceTest -> 11 passed    --filter=SimpleSwapProviderTest -> 33 passed
--filter=MultiProviderRouterTest -> 14 passed    --filter=LedgerServiceTest -> 11 passed
--filter=OutboxEventTest -> 6 passed             --filter=ExchangeEstimateTest -> 2 passed
```
Already failing, not caused by this change (constructor `OrderService::__construct` needs 2 args but the tests pass 1; bad Changelly key in env; Swap* lifecycle tests): `OrderServiceTest` 13, `ChangeNowProviderTest` 5, `ChangellyProviderTest` 20, `SwapFailureTest` 3, `SwapLifecycleTest` 2, `SwapMinimalTest` 1.

`php artisan route:list --path=guest/orders`:
```
POST       api/v1/guest/orders
GET|HEAD   api/v1/guest/orders/{order}
POST       api/v1/guest/orders/{order}/cancel
```
