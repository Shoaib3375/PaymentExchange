# Implementation Plan: native ETH in the picker + selectable provider rates

Repo / worktree: `e:/laravel/payments/PaymentExchange` (branch `exProfileReview`, no separate git worktree; it has uncommitted edits from earlier in this session in QuoteController, QuoteService, routes/api.php, phpunit.xml, tests/TestCase.php, plus an untracked migration).
Frontend source: `e:/laravel/payments/PaymentExchange/frontend` (Next 14.2.5, compose service `frontend`, build context `./frontend`, `npm run dev`).

## 0. Design (decisions and risks)

### Evidence gathered (read-only)
- DB counts now: currencies = **1262** (1258 `live` + 4 `classic`; the brief said 1258 and that is the live count), liquidity_providers = 16, users = 5. Do not change them.
- **P1 root cause confirmed.** `SyncChangeNowCurrencies::normalizeNetworkTag` and `BackfillChangeNowImagesCommand::NETWORK_MAP` map provider network `ETH->ERC20`, `BSC->BEP20`, `TRX->TRC20`. The "tag equals ticker" check never fires for these, so the three native coins are stored with suffixed codes: `ETH-ERC20` (name "Ethereum"), `BNB-BEP20` ("BNB Smart Chain"), `TRX-TRC20` ("TRON"). Query confirmed these are the only three suffixed codes with no bare sibling among ETH/BNB/TRX. Bare `BTC`, `SOL`, `XRP`, `DOGE`, `LTC`, `ETC`, `OP`, `ARB` exist. No bare `ETH` row exists.
- `POST /api/v1/quotes {"sell_asset":"BTC","buy_asset":"ETH"}` returns 422 "Asset 'ETH' is not supported." (`QuoteService::resolveCurrency` is an exact `code` match). `buy_asset` `ETH-ARB` returns 201 and `ETH-ERC20` returns 201 (selected `fixedfloat`, tried fixedfloat/simpleswap/changenow), so the pipeline works for the native coin once the right code is sent.
- The wizard default buy coin uses `matchCurrency(liveCurrencies,'ETH')`, which falls through to the first `ETH-*` row in the list (ETH-ARB, ETH-BASE... sorted by code), so a rollup variant is pre-selected. The picker row label is `c.code`; the network badge comes from the `instruction` text "(ETH)".
- **P2 root cause confirmed (two causes).**
  1. `QuoteResource` only emits `provider_quotes_snapshot` when `$request->user() !== null`. `POST /quotes` was moved outside `auth:sanctum` earlier in this session and has no auth middleware, so the default guard (`config/auth.php` default `web`) is used and a bearer-token user resolves to **null**. Live check: the guest response has no snapshot key. The frontend does `Object.entries(quote.provider_quotes_snapshot ?? {})`, gets 0 entries, prints "0 providers quoted" and shows the fallback "Quote via X" chip.
  2. Same defect, second symptom: `QuoteController::store` calls `$request->user()`, so a logged-in user's quote is saved with `user_id = null`, and `QuoteController::accept` (`quote->user_id !== user->id`) would answer 404 for them. The existing tests miss this because they use `actingAs($user,'sanctum')`, which switches the default guard. This must be fixed with `$request->user('sanctum')` and tested with a real bearer token (`createToken` + `withToken`).
  3. Even with the data present, the frontend only does `setSelectedProvider(id)` locally. The server quote keeps `selected_provider_id`, so `accept` and the order use the original provider. The "Fastest" sort has a code comment "we don't have eta data" and sorts by amount. `displayReceive` uses the gross `buy_amount` from the snapshot, not the net `customer_output`.
- Provider facts: adapters exist for changenow, changelly, simpleswap, fixedfloat (+ sandbox, inactive). The other 11 rows have `circuit_open=true`, so they are not routable and never appear. `liquidity_providers` already has `logo_url` and `avg_speed_minutes` (changenow 12, changelly 20, simpleswap 15, fixedfloat 10) and `supported_rate_types`. These supply logo and ETA with no migration.
- `MultiProviderRouterTest::test_provider_quotes_snapshot_contains_all_successful_providers` asserts a failing provider is **absent** from the snapshot. So failed providers must not be written to the snapshot or `providers_tried`.

### Enabled-flags finding (report, do not change .env)
`config('providers.<id>.enabled')` is read only by the Sync*Currencies commands/jobs, by each adapter's `isAvailable()` (which no quote/router code calls; only `SandboxProvider::assertEnabled` uses it for real), and by tests. `QuoteEngine::eligibleProviders()` and `LiquidityRouter` filter only on the DB (`LiquidityProvider::routable()`: active, status approved/production, circuit closed). Container config: `CHANGENOW=true, SIMPLESWAP=true, FIXEDFLOAT=false, CHANGELLY=false`, but the DB marks all four routable. Result: FixedFloat quotes (and wins) with `FIXEDFLOAT_ENABLED=false` because it has API credentials; Changelly is routable with no API key (`providers.changelly.api_key` empty), so it fails on every fan-out and each failure calls `recordFailure()`, eventually opening its circuit. Recommendation for the user (not applied): either make `eligibleProviders()` also require `adapter->isAvailable()` (then FixedFloat disappears until the flag is true), or set the flags to match intent. Report this in the final summary and leave `.env` alone.

### Decisions
| # | Decision | Why / trade-offs |
|---|----------|------------------|
| D1 | **P1 = option (a)+(b) combined, no data changes.** Config map of native aliases (`ETH->ETH-ERC20`, `BNB->BNB-BEP20`, `TRX->TRX-TRC20`) used for (b) alias resolution in the quote path and (a) additive `display_code` / `network_label` fields on `GET /currencies`, rendered by the picker. | Zero DB/provider-mapping change, reversible, no re-sync. Option (c) (rename codes to `ETH`) would touch 1262 rows, image_path file names (`cn_eth_erc20.svg`), exchange_pairs, orders, quotes, adapter parsing and sync dedupe, and risk collisions on the next sync. Option (a) alone would leave `buy_asset=ETH` returning 422 for API clients. Option (b) alone would not fix the picker label. |
| D2 | Alias applies **only when the exact code is missing** (`Currency::where(code)` first, alias second). | A future real `ETH` row wins automatically. |
| D3 | P2 provider choice = optional `provider` param on `POST /quotes`. Server fans out to **all** routable providers as before, persists the full list, and makes the requested provider the winner. | One endpoint, backward compatible, reuses all validation and persistence. `selected_provider_id` is correct for accept and order (`LiquidityRouter::resolveProviderForOrder`). Cost: one extra fan-out only when the user picks a non-default provider. |
| D4 | Frontend switches the left card **instantly from the already-returned list** on row click (no network call). Re-pricing happens once, on "Continue", only if the chosen provider differs from `quote.selected_provider_identifier`. | Keeps `throttle:quotes` (10/min for guests by IP) from being burned by browsing. If the re-priced receive amount differs from what was shown, show a toast and make the user press Continue again; otherwise proceed to accept. |
| D5 | Unavailable providers are **not** listed (no error rows). | Matches the existing snapshot test and the brief ("do not fake quotes; simply not appear"). `status` is therefore always `"ok"` in v1; the field is in the contract so error rows can be added later without a breaking change. Documented scope cut. |
| D6 | Public `provider_quotes` is a sanitized view (no `provider_quote_id`, no raw JSON). Existing `provider_quotes_snapshot` keeps its current gating and gets only additive keys. | Never expose raw provider data to guests. |
| D7 | No migration. Snapshot JSON gets extra keys. | Column exists (json). |
| D8 | ETA = `liquidity_providers.avg_speed_minutes`. Rate type = adapter `raw['rate_type']` if present, else `config("providers.{id}.fixed_rate") ? 'fixed' : 'floating'`. | `QuoteEngine::normalize` hardcodes `'floating'`. ETA is an estimate and the UI labels it "~N min". |

### Risks
- OPcache: `opcache.validate_timestamps=0` in the app container CLI ini, so run `docker compose restart app` (only that service) after backend edits before curl checks. The repo is bind-mounted at `/app`, so no rebuild.
- `/currencies` JSON is cached 1 h in Redis (`ref.currencies.json`). After deploying, flush with `docker compose exec -T app php artisan tinker --execute="App\Services\CacheService::flushCurrencies();"` (cache only, no DB).
- Frontend dev container: bind mount `./frontend:/app` with `/app/.next` and `/app/node_modules` as anonymous volumes, `next dev` HMR. Windows bind mounts may not deliver file events (no `WATCHPACK_POLLING` is set). If a change does not show, run `docker compose restart frontend` (the `.next` cache volume survives). Do not run `next build` in the container (it would clobber the dev `.next`).
- Tests: `phpunit.xml` uses `paymentexchange_test` + `DatabaseTransactions`. Run only targeted `--filter` tests. Pre-existing failures (e.g. `Tests\Unit\Blockchain\TatumBlockchainScannerTest`) are unrelated: report only.
- Guest "Continue" still hits the authenticated `POST /quotes/{quote}/accept`; guests are expected to use `/guest/exchange`. Out of scope, mention in the report.
- `throttle:quotes` limiter keys on `$request->user()` (default guard), so logged-in users get the guest limit on this route. Out of scope; mention only.

## 1. API contract

### `GET /api/v1/currencies` (additive)
Each item gains: `display_code` (string; `"ETH"` for `ETH-ERC20`, `"BNB"` for `BNB-BEP20`, `"TRX"` for `TRX-TRC20`, otherwise equal to `code`) and `network_label` (string|null; `"Ethereum"`, `"BNB Smart Chain"`, `"Tron"` for those three, otherwise null). `code`, `name`, `image_path`, `instruction` are unchanged.

### `POST /api/v1/quotes` (public; bearer token optional)
Request (existing fields unchanged):
```json
{ "sell_asset":"BTC", "buy_asset":"ETH", "sell_amount":"1",
  "sell_network":null, "buy_network":null,
  "provider":"simpleswap" }
```
- `buy_asset`/`sell_asset`: exact currency code, or a native alias (`ETH`, `BNB`, `TRX`) when no exact row exists. The response echoes the resolved code (`"ETH-ERC20"`).
- `provider` (optional): `string|max:32|regex:/^[a-z0-9_-]+$/`. Must be an identifier that is routable and has a registered adapter. Otherwise 422 `{"code":"QUOTE_INVALID","message":"Provider 'x' cannot quote this pair right now."}`. Ignored for classic (non-live) pairs.
- Auth: `$request->user('sanctum')` resolves a bearer token without rejecting guests; the quote gets `user_id` for logged-in users, null for guests.

Response 201 (existing keys unchanged, new keys marked +):
```json
{
  "quote_id":"uuid", "sell_asset":"BTC", "buy_asset":"ETH-ERC20",
  "sell_network":null, "buy_network":null, "sell_amount":"1.00000000",
  "receive_amount":"35.54821780", "fee":"0.00000000", "fee_percent":"0.0000",
  "platform_fee":"0.00000000", "rate":"35.54821780", "network_cost":"0.00000000",
  "selected_provider_identifier":"fixedfloat",
  "providers_tried":["fixedfloat","simpleswap","changenow"],
  "provider_quotes_snapshot": { "...": "existing; auth only; extra keys added" },
  "provider_quotes": [                                    // + public, sorted best receive_amount first
    { "provider":"fixedfloat", "name":"FixedFloat", "logo_url":"https://...|null",
      "status":"ok", "reason":null,
      "receive_amount":"35.54821780",                      // customer_output (net)
      "rate":"35.54821780",                                // receive_amount / sell_amount, 8 dp
      "provider_fee":"0.00000000", "network_fee":"0.00000000",
      "rate_type":"floating",                              // "floating" | "fixed"
      "eta_minutes":10,                                    // int|null
      "min_amount":null, "max_amount":null,                // string|null
      "is_selected":true, "is_best":true }
  ],
  "status":"pending", "expires_at":"...", "seconds_until_expiry":117, "accepted_at":null
}
```
Snapshot entry additive keys (persisted in `quotes.provider_quotes_snapshot`): `name`, `logo_url`, `customer_output`, `rate_type`, `eta_minutes`, `min_amount`, `max_amount`. Existing keys (`provider_id`, `buy_amount`, `provider_fee`, `network_cost`, `rate`, `provider_quote_id`) stay as they are. `providers_tried` stays = successful providers only.

Backward compatibility: clients that omit `provider` and use `ETH-*` codes see identical behavior plus extra keys.

## 2. Ordered work

- [ ] 1. **Backend (FEAT-001).** Files, in order:
  1. `config/exchange.php`: add `native_coin_aliases` => `['ETH'=>['code'=>'ETH-ERC20','network'=>'Ethereum'], 'BNB'=>['code'=>'BNB-BEP20','network'=>'BNB Smart Chain'], 'TRX'=>['code'=>'TRX-TRC20','network'=>'Tron']]`.
  2. `app/Models/Currency.php`: add static helpers `nativeAliasTarget(string $code): ?string` and `nativeDisplay(string $code): array{display_code:string,network_label:?string}` reading the config map (reverse lookup by suffixed code).
  3. `app/Services/QuoteService.php`: `resolveCurrency` tries exact code, then alias; in `requestQuote` read `$data['provider'] ?? null`, validate it (routable + registered adapter via `ProviderAdapterFactory::registeredIdentifiers()`) before the Quote row is created for live pairs, pass it to `LiquidityRouter::fetchBestProviderQuote($quote, $provider)`; when the router throws `InvalidArgumentException`, cancel the quote row and rethrow.
  4. `app/Http/Controllers/Api/NetworkController.php` (`forPair`): resolve both codes through the alias helper.
  5. `app/Http/Controllers/Api/CurrencyController.php` (`buildIndex` map): add `display_code`, `network_label`.
  6. `app/Exchange/QuoteEngine.php`: `getBestQuote(Quote $quote, ?string $preferredProvider = null)`; `normalize()` sets `rate_type` (D8), `eta_minutes`, `min_amount`, `max_amount`, `provider_name`, `logo_url`; with a preferred provider, pick it from `$validQuotes` (throw `InvalidArgumentException("Provider '{$id}' cannot quote this pair right now.")` if absent); add `'all_quotes'` (sanitized list, no `_raw`) to the returned winner array. `persistSnapshots` unchanged.
  7. `app/Exchange/LiquidityRouter.php`: `fetchBestProviderQuote(Quote $quote, ?string $preferredProvider = null)`; build the snapshot from `$winner['all_quotes']` with the old keys plus the additive keys (D6/D7); `providers_tried = array_keys($snapshot)`. `fetchProviderQuote` passes through.
  8. `app/Http/Controllers/Api/QuoteController.php`: `store` validates `provider`, uses `$request->user('sanctum')`. `app/Http/Resources/QuoteResource.php`: add `provider_quotes`, gate the existing snapshot by `$request->user('sanctum')`. `routes/api.php`: fix the comment above `Route::post('quotes')` (it says a bearer user is resolved, which it only is with `user('sanctum')`). No middleware change.
  9. Tests (append to existing files, no new files): `tests/Unit/MultiProviderRouterTest.php` (preferred provider wins even when worse; unknown/unquotable preferred provider throws; snapshot has `customer_output`, `rate_type`, `eta_minutes`), `tests/Unit/QuoteServiceTest.php` (`ETH` resolves to `ETH-ERC20`, exact code still wins, unknown still throws), `tests/Feature/QuoteOrderFlowTest.php` (guest `POST /quotes` returns `provider_quotes`; bearer token via `createToken()` + `withToken()` stores `user_id` and the same user can accept; `GET /currencies` item for ETH-ERC20 has `display_code` "ETH").
  Verify: `docker compose restart app`, then `docker compose exec -T app php artisan test --filter=MultiProviderRouterTest`, `--filter=QuoteServiceTest`, `--filter=QuoteOrderFlowTest` all pass; `--filter=SwapLifecycleTest` and `--filter=SwapMinimalTest` still pass. Then flush the currency cache and run the curl checks in section 3.

- [ ] 2. **Frontend (FEAT-002), depends on 1.** Files:
  1. `frontend/lib/types.ts`: `Currency` gets `display_code?: string; network_label?: string | null`; `QuoteRequest` gets `provider?: string`; add `ProviderQuoteView`; `Quote` gets `provider_quotes?: ProviderQuoteView[]`.
  2. `frontend/lib/api/index.ts`: `QuoteApi.request` param type gets `provider?: string`.
  3. `frontend/lib/utils.ts`: add pure helpers `currencyLabel(c)` (returns `c.display_code ?? c.code`, so non-native variants keep their full code) and `findNativeCurrency(currencies, raw)`; unit-test them in a new `frontend/__tests__/nativeCoin.test.ts` (new behavior, justified).
  4. `frontend/components/shared/QuoteExchangeWizard.tsx`: (a) `matchCurrency` returns the currency whose `display_code` equals the raw ticker before the `startsWith('ETH-')` fallback, so the default buy coin is native ETH; (b) picker rows and `CoinBtn` show `display_code` and the `network_label` badge ("Ethereum"), search ranks `display_code === q` first, other variants (ETH-ARB, USDT-ERC20...) display unchanged; (c) quote step reads `quote.provider_quotes` (fallback to the old snapshot), count text uses it, rows show logo/name, receive amount (net), rate, rate type, "~N min", Best rate badge, "Fastest" sorts by `eta_minutes` asc then receive desc; (d) clicking a row updates left card amounts, rate, rate type, ETA, button text from that row with no request; (e) `handleAccept`: if chosen !== `quote.selected_provider_identifier`, call `requestQuote.mutateAsync({...same params, provider: chosen})`, set the returned quote and selected provider, toast and stop if `receive_amount` changed, else accept.
  Verify: `docker compose exec -T frontend npx tsc --noEmit` (compare against baseline errors, report any pre-existing), `docker compose exec -T frontend npx jest __tests__/nativeCoin.test.ts __tests__/CurrencyPicker.test.tsx` pass; open http://localhost:3000 swap page (restart `frontend` if HMR misses) and run the manual checklist below.

- [ ] 3. **Final review loop** (cross-feature build + review): run the full relevant backend tests, frontend jest, curl matrix, row-count check; reviewer writes `review.json`.

## 3. Verification checklist
Before and after (must be identical): `docker compose exec -T db psql -U dbuser paymentexchange -c "select (select count(*) from currencies) c,(select count(*) from liquidity_providers) lp,(select count(*) from users) u"` -> `1262, 16, 5`. (Test-created quotes rows are fine; test DB is separate.)

PowerShell curl pattern: `$b='{...}'; curl.exe -s -X POST http://localhost:8000/api/v1/quotes -H "Content-Type: application/json" -H "Accept: application/json" --data-raw $b`

1. Alias: `{"sell_asset":"BTC","buy_asset":"ETH","sell_amount":"1"}` -> 201, `buy_asset":"ETH-ERC20"`, `provider_quotes` has >=2 entries (changenow, simpleswap, maybe fixedfloat).
2. Exact codes: `ETH-ARB`, `ETH-ERC20`, `USDT-ERC20` as buy -> 201 as before.
3. Unknown: `buy_asset":"NOPE"` -> 422 "Asset 'NOPE' is not supported."
4. Provider choice: repeat with `"provider":"changenow"` -> `selected_provider_identifier":"changenow"`, `provider_quotes[*].is_selected` true only for changenow, `receive_amount` equals that provider's row. With `"provider":"godex"` -> 422 QUOTE_INVALID. With `"provider":"x y"` -> 422 validation.
5. Guest vs token: guest response has `provider_quotes` and no `provider_quotes_snapshot`. With a token (create a throwaway user token via the feature test, not in the dev DB): quote row has `user_id`, `POST /quotes/{id}/accept` succeeds.
6. `GET /api/v1/currencies`: ETH-ERC20 has `display_code":"ETH"`, `network_label":"Ethereum"`; ETH-ARB has `display_code":"ETH-ARB"`; USDT-ERC20 unchanged; count of items unchanged.
7. UI: swap page opens with ETH (Ethereum) as default receive coin; picker search "eth" lists "ETH / Ethereum / Ethereum" first, variants after, USDT-ERC20 still labelled `USDT-ERC20`; quote step shows "N providers quoted" with N >= 2, both sort buttons reorder, clicking a row changes the left card and button text, Continue with a non-default provider ends with an accepted quote whose `selected_provider_identifier` is the chosen one (check via `docker compose exec -T db psql ... -c "select uuid,user_id,selected_provider_identifier,status from quotes order by id desc limit 3"`).
8. Regression: `--filter=MultiProviderRouterTest`, `QuoteServiceTest`, `QuoteOrderFlowTest`, `SwapLifecycleTest`, `SwapMinimalTest`, `SwapFailureTest`; frontend `npx jest`.
9. Report-only items: enabled-flags inconsistency (section 0), guest accept path, quote limiter guard, unrelated failing tests.
