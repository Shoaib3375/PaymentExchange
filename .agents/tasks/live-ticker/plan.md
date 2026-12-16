# Live ticker: implementation plan

Repo: `e:\laravel\payments\PaymentExchange`, branch `fintechEngineeringIntegration`. Commit locally only (no push, no force, no reset). Use `git -C e:\laravel\payments\PaymentExchange ...`. Stage files by name. Never stage `node_modules` (`.gitignore` already ignores `/node_modules` and `.agents/**/node_modules/`). The working tree has unrelated changes (`.env`, seeders): do not stage them.

## Findings (read from the code)

Backend
- `routes/api.php` line ~101: public read-only reference routes sit in `Route::middleware('throttle:ref-data')` inside `Route::prefix('v1')->middleware(['throttle:api'])`. `ref-data` is defined in `app/Providers/AppServiceProvider.php:154` (200/min per IP for guests, 300/min per user). Market routes (`market/overview|coins|pairs|exchangers`, `partners`) are in that group, handled by `App\Http\Controllers\Api\MarketController`.
- `MarketController::pairs()` and `coins()` are **not reusable**. `MarketService::getPairs()` is a hardcoded array (e.g. `change_24h => 0.95`). `getCoins()` is hardcoded and only partly overwritten from Binance (third-party call, and fake fallback numbers).
- `GET /api/v1/currencies` (`CurrencyController::index`) is public and cached, but it returns about 1,400-1,700 rows, has no 24h change, and uses the display-only code alias. It is too heavy and incomplete for a ticker. **Decision: add a new small endpoint.**
- `currencies.rate_to_base` = USD value of 1 unit (`DatabaseSeeder` comment, line ~87). Cast `decimal:8`. `Currency::active()` scope = `status = 'active'`. `rate_updated_at` is set automatically on change.
- Native-coin aliases: `config/exchange.php` `native_coin_aliases` maps `ETH => ETH-ERC20`, `BNB => BNB-BEP20`, `TRX => TRX-TRC20`. `Currency::resolveActiveByCode('ETH')` already tries the exact code, then the alias. Use it for every ticker code.
- `exchange_rate_history` (`currency_id`, `rate decimal(24,8)`, `recorded_at`, index `(currency_id, recorded_at)`), model `App\Models\ExchangeRateHistory` (no timestamps). Pruned daily to the last 48 h (`routes/console.php:25-30`).
- **Bug that blocks 24h change.** In `App\Services\ExchangeRateService::syncRates()` the code calls `$currency->update([...])` first and only then reads `$currency->getOriginal('rate_to_base')`. After `save()`, "original" already equals the new value, so `$changed` is always false and `WalletLedgerService::snapshotRate()` is never called. The local DB confirms it: 1368 currencies, **0** `exchange_rate_history` rows. Without a fix, `change_24h` would be null forever. The fix is in scope, and the baseline only exists 24 h after the fix is deployed.
- Side note, do NOT fix, mention in the report: the classic-crypto branch of `syncRates` stores `1/usdPrice` for BTC/ETH (inverted vs. the USD-equivalent convention). Production BTC/ETH use `source = 'live'` (ChangeNOW, USD per unit), so this does not matter there. Locally, check the BTC/ETH `rate_to_base` values before trusting the screenshot (see step 7).
- Existing test conventions: `tests/Feature/*Test.php`, `Tests\TestCase`, `getJson('/api/v1/...')`, `Cache::flush()` in `setUp` (see `tests/Feature/ExchangeEstimateTest.php`). `phpunit.xml` forces pgsql DB `paymentexchange_test`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`. Tests run **inside the app container** (DB host `db`). Before writing the test, open a feature test that creates `Currency` rows (e.g. `tests/Feature/QuoteOrderFlowTest.php`) and copy its DB trait (`RefreshDatabase`/`DatabaseTransactions`) and required columns.

Frontend (`frontend/`, Next 14.2.5, React Query 5, axios, jest + ts-jest, Tailwind)
- `components/shared/TickerStrip.tsx`: hardcoded `FALLBACK` array (7 pairs). Optional `currencies` prop is unused (the only user, `components/shared/UserTopbar.tsx:48`, renders `<TickerStrip />`). It duplicates the row (`<Row /><Row />`) inside `.ticker-track` (CSS marquee in `app/globals.css:63`, `translateX(-50%)`, 32 s).
- `app/(auth)/auth/page.tsx:131-139`: inline array of 5 pairs inside `BrandPanel`; renders `.tick` spans with rate and colour only (no pct).
- Grep of `app/`, `components/`, `lib/` found no other hardcoded rates. Other hits are unrelated (`PartnerTicker`, `CoinsTable` uses Binance WebSocket from the browser; it is a different feature and out of scope, mention it in the report).
- API client: `lib/api/http.ts` (axios, `API_BASE=/api/v1`, `next.config.mjs` rewrites `/api/*` to `BACKEND_URL`). API objects live in `lib/api/index.ts` (e.g. `CurrencyApi`, `PublicSettingApi`), hooks in `lib/hooks/index.ts` (`useQuery` with `staleTime`), types in `lib/types.ts`. Global `QueryClient` default `staleTime: 30_000, retry: 1` (`app/providers.tsx`).
- Tests: `frontend/__tests__/*.test.ts(x)`, jest config in `frontend/jest.config.ts` (jsdom, `@/` alias). Scripts: `npm run lint` (`next lint`), `npm test` (jest), typecheck via `npx tsc --noEmit`.

## Decisions

1. **New endpoint** `GET /api/v1/market/ticker`, in the `throttle:ref-data` group beside `market/pairs`. No new limiter: 200/min/IP is ample for a 60 s poll.
2. **Pair definitions in config**, `config/exchange.php`, key `ticker_pairs`: ordered list of `['base' => 'USD', 'quote' => 'EUR']`. Pairs (same order as the old strip): USD/EUR, GBP/USD, USD/JPY, BTC/USD, ETH/USD, EUR/GBP, USD/AED. The auth page uses the same endpoint and shows every returned pair (fine: it is a marquee).
3. **Pair rate** = `usd(base) / usd(quote)` where `usd(USD) = 1` and `usd(X) = resolveActiveByCode(X)->rate_to_base`. Use bcmath with 8 decimals (`bcdiv`; already used in `ExchangeRateService`). Skip a pair if either side is missing, inactive, or has `rate_to_base <= 0`.
4. **24h change** = `(rateNow / rateThen - 1) * 100`, rounded to 2 decimals, where `rateThen` is the pair rate computed from each non-USD side's baseline: the latest `exchange_rate_history` row with `recorded_at` between `now-48h` and `now-24h`. If any non-USD side has no baseline, `change_24h = null`. Never fabricate a value. Because history rows are written only when a rate changes by more than 0.001 %, "latest row at or before the cutoff" is the rate in force 24 h ago.
5. **Fix history snapshotting** in `ExchangeRateService::syncRates()` (minimal: capture the old rate before `update()`; also snapshot when the currency has no history row yet, so baselines start accumulating). No change to the prune job.
6. **Cache** 60 s with `Cache::remember('market:ticker', 60, ...)`; do not cache an empty list (so a transient empty result is not pinned for 60 s). Add header `Cache-Control: public, max-age=30`. Logic lives in a new `App\Services\MarketTickerService` (keeps `MarketService` untouched).
7. **No staleness hiding.** Return `updated_at` per pair (max of the two sides' `rate_updated_at`, ISO-8601 or null). The 5-minute sync keeps data fresh. Hiding stale pairs would blank the ticker whenever a provider hiccups.
8. **Frontend**: one shared hook `useMarketTicker` (React Query, `refetchInterval: 60_000`, keeps last good data on error), one shared formatting helper file. Both TickerStrip and the auth page consume it. Loading: TickerStrip renders a fixed-height empty bar (no layout shift); the auth marquee is hidden. Error with no data: render nothing. The old arrays and the `currencies` prop are deleted.

## Response shape

```json
{
  "data": [
    { "pair": "BTC / USD", "base": "BTC", "quote": "USD",
      "rate": "64120.12345678", "change_24h": 1.84,
      "updated_at": "2026-12-16T05:10:00+00:00" },
    { "pair": "USD / EUR", "base": "USD", "quote": "EUR",
      "rate": "0.86206897", "change_24h": null, "updated_at": "..." }
  ],
  "meta": { "generated_at": "2026-12-16T05:10:30+00:00", "ttl": 60 }
}
```
`rate` is a decimal string (8 dp); `change_24h` is a number or null (percent, sign included). Empty `data: []` is a valid 200.

## Ordered steps

- [ ] 1. **Fix rate-history snapshotting.**
      In `app/Services/ExchangeRateService.php::syncRates()`, read `$oldRate = (string) $currency->rate_to_base` **before** `$currency->update(...)`. After the update, snapshot (`$this->ledger->snapshotRate($currency, $newRate)`) when the old rate is `<= 0`, or the relative change is above 0.00001 (0.001 %), or `ExchangeRateHistory::where('currency_id', $currency->id)->doesntExist()`. Replace the broken `bcdiv(...)` expression with a plain float calculation. Do not change anything else in the method (do not touch the inverted-crypto branch).
      Test: add `tests/Feature/ExchangeRateHistorySnapshotTest.php` (check first with `Select-String -Path tests -Pattern ExchangeRateService -Recurse` whether a test already exists and extend it instead). Use `Http::fake` for `open.er-api.com` and `api.coingecko.com`, create an active classic `EUR` fiat currency with `rate_to_base` 1.10, run `app(ExchangeRateService::class)->syncRates()`, assert one `exchange_rate_history` row exists for it. Run the sync a second time with an unchanged rate and assert no second row. Also assert a changed rate adds a row.
      Files: `app/Services/ExchangeRateService.php`, `tests/Feature/ExchangeRateHistorySnapshotTest.php`
      Verify: `docker exec payment-exchange-app php artisan test --filter=ExchangeRateHistorySnapshotTest` passes. If the container does not see edited files (no bind mount, check `docker-compose.yml` volumes for the `app` service), use `docker cp` for the changed files or rebuild per the compose file.

- [ ] 2. **Add ticker pair config.**
      Append `'ticker_pairs'` to `config/exchange.php` (after `native_coin_aliases`, line ~188), array of `['base' => ..., 'quote' => ...]` for the 7 pairs in the decision above, plus a comment that codes are resolved through `Currency::resolveActiveByCode` (so `ETH` maps to `ETH-ERC20`) and that pairs with missing data are skipped.
      Files: `config/exchange.php`
      Verify: `docker exec payment-exchange-app php artisan tinker --execute="echo count(config('exchange.ticker_pairs'));"` prints 7.

- [ ] 3. **Create `MarketTickerService`.**
      `app/Services/MarketTickerService.php`, method `getTicker(): array` returning `['data' => [...], 'meta' => [...]]` in the shape above. Steps inside: collect distinct non-USD codes from config, resolve each with `Currency::resolveActiveByCode`, load baselines (one query per resolved currency, `ExchangeRateHistory::where('currency_id', $id)->whereBetween('recorded_at', [now()->subHours(48), now()->subHours(24)])->orderByDesc('recorded_at')->value('rate')`), build pairs with bcmath, compute change, skip invalid pairs, wrap in `Cache::remember('market:ticker', 60, ...)` but only store non-empty results (use `Cache::get` then `Cache::put` when non-empty). Add the display-friendly label `"{$base} / {$quote}"` using `Currency::nativeDisplay` is unnecessary since config uses display tickers.
      Files: `app/Services/MarketTickerService.php`
      Verify: `docker exec payment-exchange-app php artisan tinker --execute="echo json_encode(app(App\Services\MarketTickerService::class)->getTicker());"` returns JSON without exceptions (data may be partial/empty depending on local rates).

- [ ] 4. **Add controller action and route.** (depends on 3)
      In `app/Http/Controllers/Api/MarketController.php` add `ticker(MarketTickerService $svc): JsonResponse` (method injection, so the existing constructor stays unchanged) returning `response()->json($svc->getTicker())->header('Cache-Control', 'public, max-age=30')`, with a docblock `GET /v1/market/ticker`. Register `Route::get('market/ticker', [MarketController::class, 'ticker']);` in `routes/api.php` inside the `throttle:ref-data` group, next to `market/pairs` (line ~116).
      Files: `app/Http/Controllers/Api/MarketController.php`, `routes/api.php`
      Verify: `docker exec payment-exchange-app php artisan route:clear; docker exec payment-exchange-app php artisan route:list --path=market/ticker` lists the route with `throttle:ref-data`. Note `tests/Feature/Audit/RouteAuditCoverageTest.php` exists: run it too (step 5) in case public GET routes must be registered somewhere.

- [ ] 5. **Backend feature tests.** (depends on 3 and 4)
      Create `tests/Feature/MarketTickerTest.php` (follow `ExchangeEstimateTest` style: `Cache::flush()` in `setUp`, DB trait copied from a test that creates currencies). Cases:
      a) guest GET returns 200 and expected pair rates: `USD/EUR` from EUR `rate_to_base` 1.25 gives `0.80000000`; `BTC/USD` equals BTC `rate_to_base`.
      b) `ETH / USD` resolves from an active `ETH-ERC20` currency (alias).
      c) a pair is skipped when a currency is missing, inactive, or has rate 0; the response is still 200.
      d) change: BTC history row 30 h ago at 50,000 and current 55,000 gives `change_24h = 10.0`; a cross pair (`EUR / GBP`) with both baselines gives the expected value.
      e) no history gives `change_24h = null`; a history row only 2 h old is ignored (null).
      f) caching: after the first call, changing a currency rate and calling again within 60 s returns the old value; after `Cache::flush()` it returns the new one.
      g) all currencies missing gives `{"data": []}` with 200 and is not cached.
      h) endpoint is throttled via `ref-data` (assert the route middleware contains `throttle:ref-data`, using `Route::getRoutes()->getByName/match`), no auth needed.
      Files: `tests/Feature/MarketTickerTest.php`
      Verify: `docker exec payment-exchange-app php artisan test --filter="MarketTickerTest|ExchangeRateHistorySnapshotTest|RouteAuditCoverageTest"` passes.

- [ ] 6. **Frontend data layer.** (independent of 5; needs the response shape only)
      - `frontend/lib/types.ts`: add `interface TickerItem { pair: string; base: string; quote: string; rate: string; change_24h: number | null; updated_at: string | null }`.
      - `frontend/lib/api/index.ts`: add `export const MarketApi = { ticker: () => http.get('/market/ticker') }` (if an object for market calls already exists there, add the method to it; otherwise create it next to `CurrencyApi`).
      - `frontend/lib/hooks/index.ts`: add `useMarketTicker()` = `useQuery({ queryKey: ['market-ticker'], queryFn: () => MarketApi.ticker().then(r => (r.data?.data ?? []) as TickerItem[]), staleTime: 55_000, refetchInterval: 60_000, refetchIntervalInBackground: false, retry: 1 })`. React Query keeps the previous `data` when a refetch fails, which gives "keep last good data".
      - New `frontend/lib/ticker.ts`: `formatTickerRate(rate: string): string` (en-US grouping, decimals by magnitude: >= 1000 gives 0 dp ("64,120"), >= 100 gives 2 dp ("157.42"), else 4 dp ("0.9241")); `tickerChange(change: number | null)` returning `null` when null, else `{ dir: '▲' | '▼' | '—', pct: '1.84%', color: 'text-emerald' | 'text-brick' | 'text-gold' }` (zero gives `—`, `0.00%`, `text-gold`, matching the old USD/AED look; use absolute value for pct since the arrow shows the sign).
      Files: `frontend/lib/types.ts`, `frontend/lib/api/index.ts`, `frontend/lib/hooks/index.ts`, `frontend/lib/ticker.ts`
      Verify: `cd frontend; npx tsc --noEmit` passes.

- [ ] 7. **Rewrite the two ticker UIs.** (depends on 6)
      - `frontend/components/shared/TickerStrip.tsx`: remove `FALLBACK` and the `currencies` prop. Use `useMarketTicker()`. While `isLoading`, render the same outer `div.bg-ink.overflow-hidden.border-y.border-ink2` with a fixed height (`h-[34px]`, match the real row height) and no content. If there is no data (error or empty), return `null`. Otherwise render the same `.ticker-track` with `<Row /><Row />` and `.tick` spans: `{pair} <b className={color}>{formatTickerRate(rate)}</b>` followed by `<i>` arrow + pct only when `tickerChange` is non-null; when `change_24h` is null show the rate only (no colour class so `.tick b` default applies). Keep markup and classes otherwise unchanged. Define `Row` outside the component or memoize so the marquee does not restart on each 60 s refresh (keep the track element mounted; keys stable on `pair`).
      - `frontend/app/(auth)/auth/page.tsx` (`BrandPanel`, lines ~130-139): replace the inline array with `useMarketTicker()` data; keep the wrapper `div.relative.z-10.bg-ink2...` and `.ticker-track`; render `.tick` spans with the formatted rate coloured by `tickerChange` colour (rate only, as today). Hide the whole wrapper when there is no data. Import `useMarketTicker` from `@/lib/hooks` (check how this file or neighbours already import hooks; `AuthApi` comes from `@/lib/api`).
      Files: `frontend/components/shared/TickerStrip.tsx`, `frontend/app/(auth)/auth/page.tsx`
      Verify: `cd frontend; npm run lint; npx tsc --noEmit` both pass. Then `Select-String -Path frontend\app,frontend\components -Recurse -Pattern "64,120|3,412|0\.9241|1\.2718|157\.42|3\.6725"` returns nothing (sanity only, not the verification).

- [ ] 8. **Frontend unit tests.** (depends on 7)
      - `frontend/__tests__/ticker.test.ts`: `formatTickerRate` for `"64120.12345678"` gives `64,120`, `"3412.5"` gives `3,413`, `"157.4200"` gives `157.42`, `"0.86206897"` gives `0.8621`; `tickerChange(null)` is null, `1.84` is up/emerald, `-0.08` is down/brick, `0` is flat/gold.
      - `frontend/__tests__/TickerStrip.test.tsx` (pattern: `__tests__/DashboardPage.test.tsx` for mocking hooks): mock `@/lib/hooks` `useMarketTicker`. Cases: loading renders no pair text; data renders formatted rate, arrow and pct; `change_24h: null` renders the rate with no arrow or pct; empty/error with no data renders nothing; none of the old hardcoded strings (`3,412`, `64,120`) appear when data is empty.
      Files: `frontend/__tests__/ticker.test.ts`, `frontend/__tests__/TickerStrip.test.tsx`
      Verify: `cd frontend; npx jest __tests__/ticker.test.ts __tests__/TickerStrip.test.tsx` passes, then `npm test` passes in full (or the failures are shown to pre-date this change via `git stash`-free comparison, i.e. by running the same failing test on `HEAD` in a scratch worktree; do not use `git reset`).

- [ ] 9. **Browser verification with Playwright against the local stack.** (depends on 1-8)
      Local stack (already running when this plan was written: `docker ps` shows `payment-exchange-app` :8000, `payment-exchange-frontend` :3000, db primary :5436, redis :6379). Confirm the containers see your edits (bind mounts in `docker-compose.yml`); if the frontend container is a production build, instead run `cd frontend; $env:BACKEND_URL='http://localhost:8000'; npm run dev -- -p 3100` in the background (this is what `mobile-menu-fix/repro.mjs` did with `BASE=http://localhost:3100`) and use that base URL. Never touch the production site or SSH anywhere.
      Data prep (local dev DB only; the test DB is separate): make sure `GBP, EUR, JPY, AED, BTC, ETH-ERC20` exist and are active with plausible `rate_to_base` (EUR about 1.1, BTC about 60,000+). Run `docker exec payment-exchange-app php artisan tinker --execute="dispatch_sync(new App\Jobs\SyncExchangeRates);"` (backend calls to third-party APIs are fine locally). If BTC/ETH come out inverted because of the classic-crypto sync quirk (value < 1), set them with a local tinker update to realistic USD prices and say so in the report. To get non-null change values, insert local-only `exchange_rate_history` rows dated 25-30 h ago (about 2-5 % away from the current rates) for BTC, ETH-ERC20, EUR, GBP, JPY, and leave AED without history to show the null case. Clear the cache: `docker exec payment-exchange-app php artisan cache:clear`.
      Write `.agents/tasks/live-ticker/ticker-check.mjs` (modelled on `.agents/tasks/mobile-menu-fix/repro.mjs`; env `BASE`, default `http://localhost:3000`). Playwright is installed only under `.agents/tasks/mobile-menu-fix/node_modules` (gitignored), so import it by absolute file URL: `await import(pathToFileURL('E:/laravel/payments/PaymentExchange/.agents/tasks/mobile-menu-fix/node_modules/playwright/index.mjs').href)` (check the package's real entry file). Script: (1) fetch `http://localhost:8000/api/v1/market/ticker` and print it; (2) log in as `customer@example.com` / `password123` via `/api/v1/auth/login` and set the `auth_token` cookie and localStorage as in `repro.mjs`; open `/dashboard`, wait for `.ticker-track .tick`, assert no text contains `3,412` or `64,120` unless the API returned that exact value, assert the rendered `BTC / USD` text equals `formatTickerRate` of the API value, screenshot `ticker-dashboard.png`; (3) open `/auth` (logged out context), wait for `.ticker-track .tick`, screenshot `ticker-auth.png`; (4) intercept `**/market/ticker` with `route.fulfill({ status: 500 })` in a fresh context and assert the strip is absent (no hardcoded numbers); (5) after a first successful load, fail the next request and wait for one refetch (use `page.clock` or temporarily shorten via waiting 62 s) and assert the last good values stay; (6) assert at least 2 `/market/ticker` requests happen about 60 s apart without a navigation (`page.on('request')`), proving periodic refresh.
      Files: `.agents/tasks/live-ticker/ticker-check.mjs`, screenshots in `.agents/tasks/live-ticker/`
      Verify: `node .agents\tasks\live-ticker\ticker-check.mjs` exits 0 and prints PASS lines; the screenshots show real values.

- [ ] 10. **Report, then commit.** (depends on 9)
      Write `.agents/tasks/live-ticker/report.md`: files changed, endpoint shape (copy the JSON example with real values from step 9), the history-snapshot bug and its fix, the caveat that production `change_24h` stays null for about 24 h after deploy (history was never being written), the unfixed inverted classic-crypto rate observation, `CoinsTable` browser-side Binance WebSocket (out of scope), the commands run with their results (artisan tests, lint, tsc, jest, Playwright), and screenshot paths. Commit locally on `fintechEngineeringIntegration`, staging only these files by name: `app/Services/ExchangeRateService.php`, `app/Services/MarketTickerService.php`, `app/Http/Controllers/Api/MarketController.php`, `routes/api.php`, `config/exchange.php`, `tests/Feature/MarketTickerTest.php`, `tests/Feature/ExchangeRateHistorySnapshotTest.php`, `frontend/lib/types.ts`, `frontend/lib/api/index.ts`, `frontend/lib/hooks/index.ts`, `frontend/lib/ticker.ts`, `frontend/components/shared/TickerStrip.tsx`, `frontend/app/(auth)/auth/page.tsx`, `frontend/__tests__/ticker.test.ts`, `frontend/__tests__/TickerStrip.test.tsx`, and `.agents/tasks/live-ticker/*` (plan, report, script, screenshots; no `node_modules`). Suggested message: `feat(ticker): serve live ticker rates from /market/ticker and fix rate-history snapshots`.
      Verify: `git -C e:\laravel\payments\PaymentExchange status --short` shows no staged `node_modules`, `git -C ... show --stat HEAD` lists only the files above, nothing is pushed.

## Risks and open items

- 24h change is null in production until about 24 h of history accumulates after deploy (the snapshot bug means history is empty today). The UI handles null by showing the rate only.
- Stable rates with no change for over 48 h lose their baseline to the daily prune, so the change shows null. Accept for now; a longer prune window or "keep newest pre-cutoff row" is a possible follow-up, not part of this task.
- If a pair's currency is absent in production (e.g. AED not listed), it is silently skipped, as required.
- `RouteAuditCoverageTest` might require new public GET routes to be annotated: check in step 4/5 and follow what it says.
- Reviewer focus: no hardcoded numbers left, endpoint correctness of the history-baseline window, bcmath rounding, hook behaviour on error (last good data kept), no `node_modules` in the commit.
