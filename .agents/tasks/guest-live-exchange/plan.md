# Implementation Plan: guest live exchange without KYC + wizard design fixes

Branch `exProfileReview`. Commit only your own files, staged by name, no push.
Never stage `app/Http/Controllers/Api/Internal/InternalInvestigationController.php` or `app/Models/DepositRequest.php` (pre-existing uncommitted edits).

## 0. Hard constraints (apply to every item)

- Never wipe or reset the dev DB: no `migrate:fresh`, `migrate:reset`, `db:wipe`, truncate, or destructive `Sync*Currencies`. Migrations are additive only.
- Apply migrations with `docker compose exec -T app php artisan migrate --force`. The test DB also needs them: `docker compose exec -T -e DB_DATABASE=paymentexchange_test app php artisan migrate --force`.
- Record DB counts before and after your work:
  `docker compose exec -T db psql -U dbuser paymentexchange -c "select (select count(*) from currencies) c,(select count(*) from liquidity_providers) lp,(select count(*) from users) u"`
  Baseline observed while planning: 1262 / 16 / 5. Note: 16 providers exist, 15 are active.
- Tests use `DatabaseTransactions` on `paymentexchange_test` (forced by `phpunit.xml`). Run targeted tests only: `docker compose exec -T app php artisan test --filter=<Name>`.
  Several Swap lifecycle/failure/minimal tests and `frontend/__tests__/CurrencyPicker.test.tsx` already fail. Report them, do not chase them.
- Never make a live, money-moving provider call. Backend tests use stub adapters (pattern in `tests/Feature/QuoteOrderFlowTest.php::setUpLivePairWithProviders`) plus `Http::preventStrayRequests()`. Browser checks mock the guest order endpoints (item 21). If the only way to verify something is a real ChangeNOW/SimpleSwap order, STOP and report.
- Do not touch `.env` secrets. New config keys go in `config/exchange.php` and `.env.example` only.
- Windows/PowerShell: use `curl.exe --data-raw` with a JSON variable. No `grep`/`tail` on PATH, use `Select-String` / `Select-Object`.

## 1. Findings (root causes)

1. The guest flow breaks at step 2 because the frontend calls login-only endpoints. `QuoteApi.accept` -> `POST /quotes/{quote}/accept` and `OrderApi.create` -> `POST /orders` are inside `Route::middleware('auth:sanctum')` in `routes/api.php`. A guest's `POST /quotes` already works (`quotes.user_id` is nullable, migration `2026_11_14_000001`), but nothing downstream accepts guest quotes.
2. The data model blocks guests. `orders.user_id` is `NOT NULL` with a cascade FK (`2026_08_31_120000_create_orders_and_order_events_tables.php`). `OrderService::createFromQuote(User $user, ...)` and `QuoteService::acceptQuote(User $user, ...)` require a `User`. Controllers compare `$quote->user_id !== $request->user()->id`.
3. "KYC" is not actually enforced on the live order path today. `JurisdictionService::assertKycLevel` and `assertTransactionLimit` have no callers. `kyc_required_before_exchange` and `Currency::requires_kyc` are only read in the classic `ExchangeService`. The real guest blockers are:
   - the auth middleware;
   - the user-ownership checks;
   - `CheckJurisdiction`, which needs a `User` country and passes guests through unchecked;
   - `IdempotencyKey` middleware, which dereferences `$request->user()->id`;
   - SSE stream tokens, which are scoped to a user id (`OrderStreamTokenController`, `OrderStreamController`);
   - ledger legs keyed by `user_id` (`OrderService::markDepositConfirmed` and `complete`, which call `LedgerService::recordOrderSellLeg` / `recordOrderBuyLeg`; failures are only logged).
4. The legacy `guest/exchange` flow (`GuestExchangeController`) is the classic manual flow. It asks for national id, id document and proof, and uses `FeeCalculator` instead of providers. It does not fit. `ExpireGuestAccount` only suspends temp users created by `GuestExchange.wants_account`. It is not a reusable guest-account concept.
5. There is no GeoIP or country-header code anywhere (grep for CF-IPCountry/geoip found nothing). IP-based jurisdiction for guests has to be built. The comment in `CheckJurisdiction` promises it, but it is not implemented.
6. `MAX_ORDER_AMOUNT` (`config/exchange.php`) is defined but not enforced anywhere in `app/`. Provider `no_kyc_limit_usd` exists on `liquidity_providers`: 1000 to 5000 USD for the 15 active providers (changenow 2000, simpleswap 2000, fixedfloat 3000, changelly 1500). No order path uses it. `jurisdiction_rules` has a `*` default of per_transaction 5000 plus deny rules for CU, IR, KP, SY, RU.
7. `config/cors.php` allows only `Content-Type, Authorization, Accept, X-Requested-With, Idempotency-Key, X-Idempotency-Key`. A new `X-Guest-Token` header is blocked in the browser unless it is added.
8. Providers never receive a refund address today (`SimpleSwapProvider::createExecution` comments it out; ChangeNOW does not send one).

## 2. Design decisions

**D1. Data model: nullable `orders.user_id` plus a hashed guest token. No temp user.**
The reused-account alternative would create fake users and need KYC/status handling and cleanup. A nullable column follows the precedent already set for `quotes.user_id`, and nothing else on the live path reads `order->user` (admin views use `user?->`).
New additive migration `database/migrations/2026_11_20_000001_add_guest_support_to_orders_table.php`:
- `user_id` becomes nullable. Follow the `quotes` migration pattern: dropForeign, `->nullable()->change()`, re-add FK with cascadeOnDelete.
- `guest_token_hash` `string(64) nullable`, indexed.
- `guest_email` `string(190) nullable`.
- `refund_address` `string(200) nullable`.
- `created_from_country` `string(2) nullable`, an audit field.
- `down()` reverses the new columns and restores NOT NULL only if no null rows exist; otherwise it throws.

**D2. Capability model.**
- The unguessable quote UUID (a 30 to 120 s TTL, single-use quote) authorizes order creation.
- A per-order `guest_token` (`Str::random(40)`, about 238 bits) is returned once in the create response. Only `hash('sha256', token)` is stored.
- Reads and cancels require header `X-Guest-Token`, compared with `hash_equals`. A header is used, not a query string, so the token stays out of logs and the Referer.
- A missing, wrong or other-order token returns 404 `{message: "Not found."}`, indistinguishable from an unknown order. There is no listing endpoint, so there is nothing to enumerate.
- Add `X-Guest-Token` to `config/cors.php` `allowed_headers`.

**D3. Endpoints (new `App\Http\Controllers\Api\Guest\GuestOrderController`, routes outside `auth:sanctum`).**

| Method | Path | Middleware |
|---|---|---|
| POST | `/api/v1/guest/orders` | `jurisdiction`, `throttle:guest-order-create` |
| GET | `/api/v1/guest/orders/{order}` | `throttle:guest-order-read` |
| POST | `/api/v1/guest/orders/{order}/cancel` | `throttle:guest-order-read` |

The existing `guest/exchange*` routes stay untouched.

POST body:
```
{quote_id, destination_address, destination_memo?, refund_address?, email?}
```
- `email` is validated with `email:rfc`, max 190.
- A client `idempotency_key` is ignored. The server sets `idempotency_key = 'guest-' . $quote->uuid`.

Create response: `201`, the `OrderResource` JSON plus `guest_token`.

Flow:
1. Check setting `guest_exchange_enabled` (existing admin kill switch, via `SettingService`). If off, return 403.
2. Load the quote by uuid. It must have `user_id === null`, otherwise return 404. This stops a guest from using a logged-in user's quote.
3. Require the sell currency `source === 'live'` (classic returns 422 `GUEST_NOT_AVAILABLE`) and a selected provider on the quote.
4. If an order already exists for the quote, return 409 `ORDER_EXISTS`. Never return another party's order via the idempotency lookup.
5. Enforce the guest cap (D5).
6. `QuoteService::acceptQuote(null, $quote)`.
7. `OrderService::createFromQuote(null, $quote, $data)`, which does revalidation, creation, and `ProvisionDepositAddress` via the selected provider on the quote. This is the existing live path with no silent provider switching.

Error mapping reuses the existing codes: `QUOTE_EXPIRED`, `QUOTE_ALREADY_ACCEPTED`, `ORDER_INVALID`, `RATE_CHANGED` (all 422).
If acceptance succeeded but creation failed on expiry or rate change, the quote stays accepted and the frontend must request a new quote. Document this in the controller.

**D4. Service changes (minimal).**
- `QuoteService::acceptQuote(?User $user, Quote $quote)`: ownership becomes `$quote->user_id !== $user?->id`. Guest null equals null; authenticated callers are unchanged.
- `OrderService::createFromQuote(?User $user, ...)`: the same ownership check, and `user_id => $user?->id`. For guests, the `data` array also carries `guest_token_hash`, `guest_email`, `refund_address` and `created_from_country`. Add those four to `Order::$fillable` and the `@property` docblock.
- `OrderService::cancel(..., ?int $actorId, ...)`. Actor type `guest` for guests.
- Ledger: in `markDepositConfirmed` and `complete`, skip `recordOrderSellLeg` / `recordOrderBuyLeg` when `$updated->user_id === null` and log at info. Guest funds never sit in a customer account; the provider is non-custodial. Do not invent a guest ledger account.
- Refund address: `ChangeNowProvider::createExecution` and `SimpleSwapProvider::createExecution` add the provider's refund parameter only when `$order->refund_address` is non-empty. Read each adapter's request body first and use the field names in its docblock (SimpleSwap: `userRefundAddress`; ChangeNOW v2: `refundAddress`). Other adapters keep ignoring it (stored only). Existing behaviour is unchanged when null.

**D5. Guest amount cap (decision and source).**
- Cap in USD = `min( provider.no_kyc_limit_usd of the quote's selected provider, config('exchange.guest_max_order_usd') )`.
- `guest_max_order_usd` is new: `env('GUEST_MAX_ORDER_USD', env('MAX_ORDER_AMOUNT', 5000))`. If the provider limit is null, only the config value applies.
- USD valuation lives in a new `App\Services\GuestLimitService`:
  - The sell amount counts as USD directly for USDT, USDC, DAI, BUSD, TUSD and FDUSD (tickers before the first `-`).
  - Otherwise it calls `QuoteEngine::getEstimate` for sell -> `USDT-TRC20` (the method used by `ExchangeEstimateController`) and caches the result 30 s.
  - If it cannot be valued, fail closed: 422 `GUEST_LIMIT_UNVERIFIABLE`.
- Exceeding the cap returns 422 `GUEST_LIMIT_EXCEEDED`, message `Amounts above $X need verification. Create an account or reduce the amount.`, with `limit_usd` and `amount_usd` fields.
- Early UX: `QuoteResource` adds `guest_limit_usd` and `amount_usd` per `provider_quotes[]` row and at top level (nullable), computed only when `quotes.user_id` is null. The wizard greys out providers over their limit (item 15). The server check in `GuestOrderController` is the authority.
- Do not add a per-IP daily-volume cap in this change (see open decision O3). Throttles are the abuse control for now.

**D6. Throttles** (`AppServiceProvider`, next to `guest-exchange`):
- `guest-order-create`: `Limit::perHour(10)->by('guest-order:' . $request->ip())`.
- `guest-order-read`: `Limit::perMinute(120)->by('guest-order-read:' . $request->ip())`. This covers 10 s polling plus cancels.
- `POST /quotes` keeps `throttle:quotes`.

**D7. Jurisdiction for guests.**
- Refactor `JurisdictionService`: add `checkCountry(string $country, string $product = 'exchange', string $assetCode = '*'): array` containing the rule lookup. `check(User ...)` delegates with the user's country, so behaviour is unchanged for users.
- `CheckJurisdiction`: when there is no user, read the country from the header named by `config('exchange.guest_country_header', 'CF-IPCountry')`, only when `config('exchange.trust_country_header')` is true (env `TRUST_COUNTRY_HEADER`, default false, because the header is forgeable unless a CDN or proxy overwrites it). Then call `checkCountry`. A denied result returns `403 JURISDICTION_BLOCKED` exactly as for users.
- Missing or unknown country (`XX`, `T1`, empty) follows `config('exchange.guest_unknown_country_policy')`: `allow` by default for dev, `deny` for production. This is open decision O2.
- For guests, `kyc_level_required`, `per_transaction_limit` and the daily and monthly limits of the matched rule are ignored. The USD cap in D5 replaces them. The deny rules (CU, IR, KP, SY, RU) still apply.
- Record `created_from_country` on guest orders.
- Applies to guest `POST /quotes` and `POST /guest/orders`. Logged-in behaviour is unchanged.

**D8. Resource and status exposure.** `OrderResource` adds `provider` (`$this->quote?->selected_provider_identifier`) and `is_guest` (`user_id === null`). It never exposes `guest_token_hash` or `guest_email`. `idempotency_key` is already hidden for admins only; for guest orders return null.

**D9. Realtime.** No SSE for guests (stream tokens are user-scoped). The wizard polls `GET /guest/orders/{id}` every 5 s while awaiting deposit and every 10 s afterwards, until terminal.

## 3. Backend task list

- [ ] 1. Record baseline DB counts and run the relevant existing tests before changing anything.
      Files: none.
      Verify: `docker compose exec -T app php artisan test --filter=QuoteOrderFlowTest` and note pass/fail as the baseline.

- [ ] 2. Add the migration from D1 and the `Order` model changes (`$fillable`, `@property`, `isGuest()` helper).
      Files: `database/migrations/2026_11_20_000001_add_guest_support_to_orders_table.php`, `app/Models/Order.php`.
      Verify: migrate dev and test DBs with the commands in section 0, then run `docker compose exec -T app php artisan test --filter=QuoteOrderFlowTest` (still green). Re-run the DB count query and confirm 1262 / 16 / 5.

- [ ] 3. Make `QuoteService::acceptQuote` and `OrderService::createFromQuote` / `cancel` accept a null user. Skip the user ledger legs for guest orders. Include `guest_token_hash`, `guest_email`, `refund_address` and `created_from_country` in `Order::create`.
      Files: `app/Services/QuoteService.php`, `app/Services/OrderService.php`.
      Verify: `docker compose exec -T app php artisan test --filter=QuoteOrderFlowTest` and `--filter=OrderServiceTest` if it exists (find it with `file_search`; run any existing OrderService tests).

- [ ] 4. Add `JurisdictionService::checkCountry`, update `CheckJurisdiction` for guests (D7), add config keys `guest_max_order_usd`, `trust_country_header`, `guest_country_header`, `guest_unknown_country_policy` to `config/exchange.php`, and document them in `.env.example`.
      Files: `app/Services/JurisdictionService.php`, `app/Http/Middleware/CheckJurisdiction.php`, `config/exchange.php`, `.env.example`.
      Verify: `docker compose exec -T app php artisan test --filter=QuoteOrderFlowTest` (existing jurisdiction tests still pass).

- [ ] 5. Add `GuestLimitService` (D5). Extend `QuoteResource` with `guest_limit_usd` / `amount_usd` (top level and per provider row) for guest quotes. `OrderResource` gets `provider`, `is_guest`, null `idempotency_key` for guests.
      Files: `app/Services/GuestLimitService.php`, `app/Http/Resources/QuoteResource.php`, `app/Http/Resources/OrderResource.php`.
      Verify: unit coverage arrives in item 8. For now `docker compose exec -T app php artisan test --filter=QuoteOrderFlowTest` stays green.

- [ ] 6. Add the guest refund parameter to `ChangeNowProvider` and `SimpleSwapProvider` request bodies (only when set).
      Files: `app/Exchange/Providers/ChangeNowProvider.php`, `app/Exchange/Providers/SimpleSwapProvider.php`.
      Verify: `docker compose exec -T app php artisan test --filter=Provider` (run any existing provider tests; with HTTP faked). Do not call real providers.

- [ ] 7. Add `GuestOrderController`, the throttles in `AppServiceProvider`, the three routes in `routes/api.php` (next to the existing `guest` group), and `X-Guest-Token` in `config/cors.php`.
      Files: `app/Http/Controllers/Api/Guest/GuestOrderController.php`, `app/Providers/AppServiceProvider.php`, `routes/api.php`, `config/cors.php`.
      Verify: `docker compose exec -T app php artisan route:list --path=guest/orders` shows 3 routes. Behaviour is covered by item 8.

- [ ] 8. Write `tests/Feature/GuestLiveOrderTest.php`, plus `tests/Concerns/StubsLiveProviders.php` extracted from `QuoteOrderFlowTest::setUpLivePairWithProviders`. Do not edit the old test. The stub adapter's `createExecution` must return `['provider_execution_id' => ..., 'status' => 'pending']` and `getDepositInstructions` must return `['address' => 'TStubDepositAddr...']`. Call `Http::preventStrayRequests()` and `Cache::flush()` in `setUp`, and `RateLimiter::clear` for the guest limiters. For tests that trigger `markDepositConfirmed`, call `Queue::fake()` so `ExecuteProviderOrder` does not run.
      Cases (use helpers from `tests/TestCase.php`: `makeStablecoins`, `makeUser`, `allowAllJurisdictions`):
      1. guest requests a quote, creates an order with no token and no KYC: 201, `guest_token` present, `orders.user_id` null, `provider_id` equals the chosen provider (not the best), `deposit_instructions.address` set, status `awaiting_deposit`, quote accepted.
      2. `GET /guest/orders/{id}` with `X-Guest-Token`: 200. No header, wrong token, and another guest's token: 404 with an identical body. The response contains no `guest_token_hash` or token.
      3. a quote owned by a logged-in user is rejected by the guest endpoint (404). Reusing a quote returns 409 `ORDER_EXISTS`. An expired quote returns 422 `QUOTE_EXPIRED`.
      4. cap: amount above the provider `no_kyc_limit_usd` returns 422 `GUEST_LIMIT_EXCEEDED` with `limit_usd`. At the limit it passes. An unvaluable pair returns 422 `GUEST_LIMIT_UNVERIFIABLE`. A lower `GUEST_MAX_ORDER_USD` config wins over a higher provider limit.
      5. jurisdiction: with `trust_country_header` on, `CF-IPCountry: KP` returns 403 `JURISDICTION_BLOCKED` on both `/quotes` and `/guest/orders`. With the flag off the header is ignored. Unknown country follows the policy config.
      6. logged-in rules unchanged: `POST /orders`, `POST /quotes/{id}/accept` and `GET /orders/{id}` return 401 with no token. A user cannot read another user's order. A guest order is 404 for a logged-in user on `GET /orders/{id}`. `GET /orders` for a user does not list guest orders.
      7. classic-currency pair returns 422 `GUEST_NOT_AVAILABLE`. `guest_exchange_enabled=false` returns 403.
      8. guest cancel with the token returns `cancelled`; without it returns 404.
      9. throttle: the 11th create from one IP returns 429.
      10. `markDepositConfirmed` on a guest order does not throw and writes no ledger rows (`Queue::fake()`).
      11. admin `GET /admin/orders` lists a guest order with `user` absent and no error.
      12. refund address and email are persisted; refund address reaches the stub adapter (assert on the order passed to `createExecution`).
      Verify: `docker compose exec -T app php artisan test --filter=GuestLiveOrderTest` all pass; then `--filter=QuoteOrderFlowTest` still green.

- [ ] 9. Re-run affected suites and the DB counts. Run `docker compose exec -T app php artisan test --filter=Order`, `--filter=Quote` and `--filter=Jurisdiction` and compare with the item 1 baseline. Report only the failures that were not already failing.
      Verify: counts still 1262 / 16 / 5.

- [ ] 10. Backend commit: stage files by name (list every path above) and commit `feat: guest live orders without account or KYC (nullable orders.user_id, guest token, IP jurisdiction, USD cap)`.
      Verify: `git status --short` shows only the two pre-existing files modified plus untracked `.agents/`.

## 4. Frontend task list

Source root: `e:\laravel\payments\PaymentExchange\frontend` (Next.js 14, Tailwind 3.4, jest + ts-jest, compose service `frontend`).
Run tests with `docker compose exec -T frontend npx jest <file>`. Type check with `docker compose exec -T frontend npx tsc --noEmit` (compare against the baseline errors recorded at the start).

Files to read first:
- `frontend/components/shared/QuoteExchangeWizard.tsx`: 1449 lines, holds Select/Quote/Confirm(`accept`)/Deposit/Done steps, the in-file `CurrencyPickerModal`, `StepDots`, `CountdownBar`, `buildProviderRows`, `InfoRow`.
- `frontend/components/shared/CurrencyPicker.tsx` (separate shared picker, used by other pages; its test already fails, do not chase it).
- `frontend/app/(marketing)/GuestExchangeWizard.tsx`: tab bar around line 137 and the `LiveGuestWizard` banner around line 171.
- `frontend/app/(marketing)/AuthCheck.tsx`: `ExchangeTabBar` badge, hero pill, `GuestLayout`.
- `frontend/app/(app)/exchange/page.tsx` (`TABS` badge `ChangeNOW`).
- `frontend/lib/utils.ts` (`currencyLabel`, `findNativeCurrency`), `frontend/lib/types.ts`, `frontend/lib/api/index.ts` (`QuoteApi`, `OrderApi`), `frontend/lib/hooks/index.ts` (`useRequestQuote`, `useAcceptQuote`, `useCreateOrder`, `useOrder`, `useCancelOrder`), `frontend/lib/hooks/useOrderSSE.ts`.

- [ ] 11. Add the guest API and hooks.
      - Types: in `lib/types.ts` add `GuestOrderCreatePayload {quote_id, destination_address, destination_memo?, refund_address?, email?}`, `GuestOrder = Order & {guest_token: string}`, and `guest_limit_usd?`, `amount_usd?` on `Quote` / `ProviderQuoteView`; add `provider?: string | null` and `is_guest?: boolean` on `Order`.
      - `lib/api/index.ts`: `GuestOrderApi = { create(p), get(id, token), cancel(id, token) }`. `get` and `cancel` send header `X-Guest-Token`.
      - `lib/hooks/index.ts`: `useCreateGuestOrder`, `useGuestOrder(orderId, token)` (queryKey `['guest-order', id]`, no SSE, `refetchInterval` 5000 while `awaiting_deposit`, 10000 otherwise, `false` when terminal), `useCancelGuestOrder`. Surface server `message` in toasts and expose the error `code` so the wizard can react to `GUEST_LIMIT_EXCEEDED`, `QUOTE_EXPIRED`, `RATE_CHANGED`.
      Verify: `docker compose exec -T frontend npx tsc --noEmit` shows no new errors.

- [ ] 12. Add shared display helpers with tests.
      - `lib/utils.ts`: `assetParts(code, currencies?) -> {ticker, badge}`. Native coins (a currency with `network_label`) return `{display_code, network_label}`, so ETH-ERC20 gives `ETH` + `Ethereum`. Other suffixed codes split at the first `-`, so USDT-ERC20 gives `USDT` + `ERC20` and ETH-ARB gives `ETH` + `ARB`. Unsuffixed codes (BTC) have no badge. `formatAmount(value: string|number, maxDecimals = 6)` trims trailing zeros, uses 8 decimals when the magnitude is below 0.01, and returns `—` for non-finite values. `formatAmount` is display only; the full value is passed to a `title`.
      - New `components/shared/AssetLabel.tsx`: ticker plus a small badge (`border 1px var(--sd-line)`, 11px).
      - Tests: `frontend/__tests__/assetDisplay.test.ts` covering the cases above and `formatAmount`. Keep `nativeCoin.test.ts` green.
      Verify: `docker compose exec -T frontend npx jest __tests__/assetDisplay.test.ts __tests__/nativeCoin.test.ts` passes.

- [ ] 13. Apply `AssetLabel` / `assetParts` everywhere in the wizard and pickers (defect 3). In `QuoteExchangeWizard.tsx` replace every raw `quote.sell_asset`, `quote.buy_asset`, `order.sell_asset`, `order.buy_asset`, `sellCode`, `buyCode`, `deposit_instructions.asset`, `minAmount` caption, estimate caption, Rate rows, and the Select/Quote/Confirm/Order/Deposit/Done strings. Examples: the subtitle "N providers quoted ...", the receive ticker, the info-panel Rate row, the Confirm step "Your {asset} address", the locked-rate summary, the Deposit "Send exactly" line and the Done text. In the in-file `CurrencyPickerModal` the badge falls back to the code suffix when `network_label` and the instruction hint are both missing (tokens show `ERC20`). Apply the same label rule in `components/shared/CurrencyPicker.tsx`.
      Verify: `npx tsc --noEmit` clean for these files, and `npx jest __tests__/assetDisplay.test.ts`. Visual check in item 21.

- [ ] 14. Fix the provider panel and summary card layout (defects 1 and 2).
      - Wrap the wizard root in a container query context (`container-type: inline-size; container-name: sdwiz`, set via an inline style or the existing `<style>` block). Replace the `@media(max-width:860px)` rule on `.sd-split` with `@container sdwiz (max-width: 720px)` so it stacks to one column by container width. Wider than 720px keeps the two columns. Drop `position: sticky` when stacked. In single-column mode put the summary card first or keep the provider list first as today, whichever keeps "Continue" visible (provider list first, then summary; the current `.sd-prov{order:-1}`).
      - Provider row (`sortedRows.map`): flex row with `min-width:0` on the text block; name `<b>` gets `overflow:hidden; text-overflow:ellipsis; white-space:nowrap`; amount block `flex: 0 1 auto; max-width: 55%; text-align:right; font-variant-numeric: tabular-nums; overflow-wrap:anywhere`; display `formatAmount(row.receive_amount, 6)` plus `AssetLabel` ticker, `title` = full value; rate line uses `formatRate`; below a container width of 420px, wrap so the amount block goes under the name (`flex-wrap: wrap` with the amount on its own line).
      - Summary card "You send / You receive": use a CSS grid. Side by side when wide, stacked (send above, arrow rotated 90 degrees, receive below) when container width is below 560px. Amounts use `font-size: clamp(16px, 4cqi, 20px)`, `overflow-wrap:anywhere`, `formatAmount`, and `title` with the full value. This removes the "36.1..." truncation and the arrow overlap.
      - Optionally extract the provider panel into `components/shared/ProviderPanel.tsx` if that keeps the diff reviewable; keep behaviour identical.
      Verify: `npx tsc --noEmit`; visual check in item 21 at 1280, 768 and 390 widths, container about 580px.

- [ ] 15. Guest mode in the wizard (Part A UI).
      - New prop `guest?: boolean` on `QuoteExchangeWizard`. `GuestExchangeWizard.tsx::LiveGuestWizard` passes `guest`. `AuthCheck.tsx::LoggedInWizard` and `exchange/page.tsx` do not.
      - In guest mode `handleAccept` skips `acceptQuote` and goes straight to the Confirm step (`goStep('accept')`). If the user picked a different provider, keep the existing re-quote logic with `provider`.
      - Providers whose `guest_limit_usd` is lower than `amount_usd` are shown disabled with the text "Amounts above $X need verification" and cannot be selected. If every provider is over its limit, show a notice above the list and disable Continue. If `guest_limit_usd` is absent (old server), do nothing.
      - Confirm step in guest mode: show a note "No account or KYC needed for this swap"; recipient address field with network-aware validation (`validateAddress(asset, network, value)` helper in `lib/utils.ts`: BTC bech32/base58, EVM `0x` + 40 hex, TRON `T` + 33 base58, SOL base58 32 to 44 chars; unknown networks only check non-empty and length, never block on a false negative; the message names the network, e.g. "Enter a valid Ethereum address"); optional refund address field (validated against the sell network); optional email; memo only when the buy network needs it; order summary with the chosen provider (`ProviderBadge`) and rate; a countdown (`CountdownBar` with `quote.seconds_until_expiry`). When the quote has expired, replace "Create order" with "Get a new quote" that calls `handleRequestQuote` and returns to the Quote step.
      - `handleCreateOrder` in guest mode calls `useCreateGuestOrder`, stores `{orderId, token}` in `sessionStorage['guest-live-order']`, sets the order state and moves to Deposit. Handle error codes: `GUEST_LIMIT_EXCEEDED` shows the server message inline; `QUOTE_EXPIRED` and `RATE_CHANGED` go back to the Quote step with a fresh request.
      - Order polling and cancel use `useGuestOrder` and `useCancelGuestOrder` when `guest`; otherwise the existing hooks. The "View order →" link in Done is hidden for guests (the `/orders/{id}` page needs login). Show the order id instead, and on mount restore a non-terminal order from `sessionStorage` with a "Resume your order" state.
      - Deposit step (both modes): copy buttons for address and amount (add `CopyBox` for the exact amount), the line "Send exactly X ASSET to this address" with the network badge and a warning to use the right network, memo copy when present, status badge and the existing special states, an elapsed-time counter since `created_at` (there is no server deposit expiry, so do not invent one). No QR: there is no QR dependency in `package.json`; see O5.
      Verify: `npx tsc --noEmit`; `docker compose exec -T frontend npx jest` for new and existing non-failing tests (add `__tests__/guestOrderApi.test.ts` asserting header `X-Guest-Token` is sent, mocking axios in the style of `__tests__/http.test.ts`); browser check in item 21.

- [ ] 16. Copy and branding fixes (defect 4).
      - `GuestExchangeWizard.tsx` banner: "Live quotes from multiple providers · Rate locked once you confirm". Do not state a fixed number of seconds (dev `DEFAULT_QUOTE_TTL_SECONDS` is 120, `.env.example` says 30).
      - Tab badge "ChangeNOW" -> "Multi-provider" in `GuestExchangeWizard.tsx`, `AuthCheck.tsx` (`ExchangeTabBar`), `app/(app)/exchange/page.tsx` (`TABS`). Leave `transactions/page.tsx` ("ChangeNOW · Changelly · SimpleSwap" is accurate).
      - `AuthCheck.tsx` hero: the pill "Live quotes · ChangeNOW liquidity" -> "Live quotes · multiple providers". The "KYC compliant" feature badge contradicts "no KYC for live guest swaps": see O4 (default: change to "No account needed").
      - Wizard footer text "Rates sourced live from provider APIs. Final rate locked at acceptance." -> "locked when you confirm" in guest mode.
      Verify: `npx tsc --noEmit`; visual check in item 21.

- [ ] 17. Wizard-wide design pass at 1280 / 768 / 390 (defect 4 and 5). Using the browser run from item 21, fix what is broken. Known candidates from reading the code:
      - Stepper (`StepDots`): labels use `hidden sm:inline` by viewport, so use container width and verify the connector lines do not crush at 390px.
      - Buttons have no visible focus ring (inputs change border on focus, buttons do not): add `.sd-wiz button:focus-visible, .sd-wiz a:focus-visible { outline: 2px solid var(--sd-gold); outline-offset: 2px }` in the existing inline `<style>`.
      - The select-step network selectors use a fixed two-column grid; make it one column in narrow containers.
      - Number input: hide spin buttons and confirm 32px amounts do not overflow beside the coin button at 390px.
      - Check disabled, loading and error states: quote request pending, estimate loading, below-min, quote expired, no providers (`rows.length === 0`), order `failed`, `provider_hold`, `amount_mismatch`; check the in-picker "no coins" empty state; check contrast of `--sd-faint` (#7f93a6) text on `--sd-card` (#182b3c) (about 4.3:1: raise to `#8da2b5` if below 4.5 for body-size text).
      - Dead code: `CompareProviders` is unused; leave it unless it blocks lint.
      Keep the visual language: dark navy cards, gold primary buttons, green positive amounts.
      Verify: `npx tsc --noEmit`; browser screenshots (item 21) attached to the report.

- [ ] 18. Frontend commit: stage by name and commit `feat(frontend): guest live checkout, provider panel layout, native asset labels`.
      Verify: `git status --short`.

## 5. Browser verification (item 21)

Tooling found on this machine:
- Playwright browsers are installed at `%LOCALAPPDATA%\ms-playwright` (`chromium-1194`, `chromium_headless_shell-1194`), which matches Playwright 1.56.x.
- `npx` exists (`C:\Program Files\nodejs\npx.ps1`) and Google Chrome is at `C:\Program Files\Google\Chrome\Application\chrome.exe`.
- There is no `playwright` or `puppeteer` package in the repo's `node_modules`.

- [ ] 21. Check for a Playwright MCP tool first. If none is available, write a throwaway script in `e:\laravel\payments\PaymentExchange\.agents\tasks\guest-live-exchange\browser\` (outside the frontend source, not committed) and run it with `npx -y -p playwright@1.56 node run.mjs` (fallback: `chromium.launch({ channel: 'chrome' })`).
      Script: open `http://localhost:3000/` as a guest, screenshot each step at 1280x900, 768x1024 and 390x844 (Select, Quote, Confirm, Deposit, Done).
      - Quotes and estimates run against the real local API (read-only provider calls, throttled by `throttle:quotes`).
      - `page.route('**/api/v1/guest/orders**', ...)` fulfils create, get and cancel with canned JSON (a created order with `deposit_instructions`, then statuses `awaiting_deposit` -> `deposit_detected` -> `completed`). This guarantees no real provider order is created.
      Assertions: no horizontal overflow (`document.documentElement.scrollWidth <= innerWidth`), no element in `.sd-prov` whose `scrollWidth > clientWidth`, provider names not overlapping amounts (compare bounding boxes), and text content shows `ETH` + `Ethereum` badge rather than `ETH-ERC20` for the native coin.
      Save screenshots under `.agents/tasks/guest-live-exchange/browser/shots/` and list them in the report.
      If the browser cannot be launched, report that and fall back to the jest checks, saying so explicitly.

## 6. Final report must state

- Exactly which checks are bypassed for guests on the live path, and why that is safe:
  1. `auth:sanctum` on accept, create, show and cancel is replaced by quote-UUID capability plus a hashed 40-char per-order token compared with `hash_equals`; wrong tokens look identical to unknown orders; no list endpoint.
  2. The quote/order user-ownership check becomes "quote has no owner", so a logged-in user's quotes cannot be hijacked through the guest endpoint.
  3. User-country jurisdiction and `kyc_level_required` (never enforced on the order path before anyway) are replaced by the IP-country deny rules, subject to O2, and the USD cap. Sanctioned countries stay blocked wherever a trusted country header exists.
  4. `IdempotencyKey` middleware is not used for guests; the server derives the key from the quote uuid.
  5. User ledger legs are skipped; the live path is non-custodial, so the platform holds no customer balance.
  6. SSE is replaced by polling.
  Not bypassed: throttles, provider minimums, quote expiry and rate revalidation (1% tolerance), `guest_exchange_enabled` switch, `EXCHANGE_ENABLED`, no silent provider switching, the guest USD cap. Classic orders, withdrawals, wallets, classic-exchange KYC and logged-in behaviour are untouched.
- DB counts before and after (1262 / 16 / 5), migrations applied, test results with the already-failing tests listed separately.
- Browser verification result and screenshot paths.

## 7. Open product decisions (defaults chosen so work can proceed)

- O1. Guest cap value. Default: `min(provider no_kyc_limit_usd, GUEST_MAX_ORDER_USD)`, where `GUEST_MAX_ORDER_USD` falls back to `MAX_ORDER_AMOUNT` (5000). In practice the provider limit applies (1000 to 5000 USD). Do you want a lower platform-wide guest cap, for example 1000?
- O2. Guests whose country cannot be determined. There is no GeoIP in the stack. Default: header `CF-IPCountry` only when `TRUST_COUNTRY_HEADER=true`; unknown country is allowed in dev and should be `deny` in production. Is production behind Cloudflare, or do you want a GeoIP database (MaxMind) added? That is a separate dependency and a user-visible block for unknown countries.
- O3. Per-IP daily guest volume cap. Not included (throttles only: 10 orders/hour per IP). Add it?
- O4. The AuthCheck hero badge "KYC compliant". Default: replace with "No account needed". Confirm the marketing wording.
- O5. QR code on the Deposit step. Not present today and no dependency exists. Default: skip. Adding `qrcode.react` needs an install inside the `frontend` container.
- O6. Guest email. Default: stored and validated only; the UI says it is kept for support, not that automated status emails are sent. Sending status emails to guests needs new mail templates (`ExchangeStatusEmail` requires a `User`). Build that?
- O7. Guest order tracking after the browser closes. Default: `sessionStorage` resume only, plus the order id shown in the UI. A shareable tracking link (`/track/{id}#token`) is not included. Add it?
- O8. Refund address. Persisted, and sent only to ChangeNOW and SimpleSwap. For the other 13 providers it is stored only, so the UI must say "refund address is used when the selected provider supports it". Acceptable?
- O9. The existing `guest_exchange_enabled` setting now also switches off guest live orders. Use a separate setting instead?
- O10. Abandoned guest orders (`awaiting_deposit` forever) have no expiry job today for any order. Out of scope here.

## 8. Workflow note

The work splits cleanly into backend (items 1 to 10) and frontend (items 11 to 21), which matches the existing `backend`, `frontend` and `verify-loop` steps. I did not restructure the workflow tail. The existing `review.json` verdict gate is unchanged.
