# Live ticker served from the backend rate table

Replaces the hardcoded rates in `TickerStrip.tsx` and `auth/page.tsx` with data from a new public `GET /api/v1/market/ticker`. Rates come from `currencies.rate_to_base`, and the 24h change comes from `exchange_rate_history`. The commit also fixes the `syncRates` bug that stopped history from being written. The frontend polls every 60 s and shows no ticker on loading or failure.

Watch for: (1) `change_24h` stays null for about 24 h after deploy because history was never written before (confirmed, expected, in the report); (2) the history fix changes `syncRates` behavior for all currencies (confirmed, covered by a test); (3) the ticker is hidden when the endpoint fails, so a prolonged backend outage removes the strip (confirmed, intentional per the goal).

**Verdict**: APPROVED

## High-level view

The backend builds ordered pairs from config as USD-value ratios using bcmath. It skips any pair with a missing, inactive or zero-rate currency, and caches the result for 60 s without caching an empty result. The route sits in the existing public `throttle:ref-data` group and is read-only. The response carries `Cache-Control: public, max-age=30`.

The 24h change uses the newest history row recorded 24–48 h ago. It is null when either side lacks a baseline, and the UI then shows the rate only, with no arrow or percentage. The history writer was broken because `getOriginal` was read after `update()`. It now reads the old rate first and also snapshots when no history exists.

The frontend uses one `useMarketTicker` hook (60 s refetch, last good data kept on failure). It renders a fixed-height empty bar while loading and nothing when data is empty or the request failed. The marquee markup and classes are unchanged. No browser-side third-party calls were added.

<details>
<summary>Issues (3)</summary>

1. **Null change for ~24 h after deploy** (confirmed, non-blocking) — expected; optionally note in the release notes.
2. **Baseline lost for stable rates** (confirmed, non-blocking) — a rate unchanged for more than 48 h loses its baseline to the daily prune, so its change shows null. The report acknowledges this. Consider a nearest-prior-row lookup later.
3. **Pre-existing lint errors elsewhere** (confirmed, non-blocking) — full `npm run lint` fails on untouched files. Changed files are clean.

</details>

<details>
<summary>Details</summary>

## Evidence check

The verification note records the following. The feature tests passed (8 MarketTickerTest, 2 history snapshot, 7 route audit). `tsc --noEmit` exited 0. Lint on the changed files was clean. Jest passed 33 suites with 315 tests. A Playwright run ended ALL PASS, with screenshots committed under `.agents/tasks/live-ticker/`. The Playwright run covered a refresh about 63 s apart, last good values kept after forced 500s, no ticker when the endpoint fails from the start, and no old hardcoded strings. The tests were not re-run, as instructed. A grep of the frontend finds the old numbers only in test fixtures and assertions.

## History snapshot fix changes writer behavior

`syncRates` now snapshots when the old rate is <= 0, the move exceeds 0.001%, or the currency has no history row. The extra `exists()` query runs per currency per sync, which is cheap at this scale. Because history was effectively empty before, the first sync after deploy writes a row for every currency. That row is a baseline only after 24 h. This is why the change is null at first.

## Scope and hygiene

The commit adds no `node_modules`. The working tree is clean, with the unrelated `.env` and seeder changes not staged. The branch is ahead of origin and not pushed. The classic-crypto inverted-rate branch in `syncRates` and the `CoinsTable` Binance WebSocket are untouched and out of scope, and the report flags both.

</details>

<details>
<summary>File map</summary>

Backend: `MarketController.php` (ticker action), `MarketTickerService.php` (new), `ExchangeRateService.php` (history fix), `config/exchange.php` (pairs), `routes/api.php` (route). Frontend: `TickerStrip.tsx`, `auth/page.tsx`, `lib/{ticker,types,hooks,api}`. Tests: `MarketTickerTest`, `ExchangeRateHistorySnapshotTest`, `ticker.test.ts`, `TickerStrip.test.tsx`. Task artifacts are in `.agents/tasks/live-ticker/`. Full diff: `git diff HEAD~1 HEAD`.

</details>
