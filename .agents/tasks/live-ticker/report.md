# Live ticker: report

Hardcoded ticker rates are replaced with live data from a new public endpoint, `GET /api/v1/market/ticker`.

## Files changed
Backend
- `app/Services/ExchangeRateService.php`: fixed rate-history snapshotting. The old rate is now read before `update()`. A snapshot is written when the rate moves more than 0.001%, when the old rate is <= 0, or when the currency has no history yet.
- `app/Services/MarketTickerService.php` (new): builds pairs from `rate_to_base` with bcmath (8 dp). The 24h change comes from the latest `exchange_rate_history` row recorded 24-48 h ago. Result cached 60 s; an empty result is not cached.
- `app/Http/Controllers/Api/MarketController.php`: `ticker()` action, sends `Cache-Control: public, max-age=30`.
- `routes/api.php`: `market/ticker` inside the `throttle:ref-data` group (public, 200/min/IP).
- `config/exchange.php`: `ticker_pairs` (USD/EUR, GBP/USD, USD/JPY, BTC/USD, ETH/USD, EUR/GBP, USD/AED). Codes resolve via `Currency::resolveActiveByCode`, so ETH maps to ETH-ERC20. Pairs with missing data are skipped.
- `tests/Feature/MarketTickerTest.php`, `tests/Feature/ExchangeRateHistorySnapshotTest.php` (new).

Frontend
- `lib/types.ts` (`TickerItem`), `lib/api/index.ts` (`MarketApi.ticker`), `lib/hooks/index.ts` (`useMarketTicker`, 60 s refetch, keeps last good data), `lib/ticker.ts` (formatting).
- `components/shared/TickerStrip.tsx`: hardcoded array and unused `currencies` prop removed. It renders a fixed-height empty bar while loading and nothing when there is no data.
- `app/(auth)/auth/page.tsx`: inline array replaced with live data; the marquee is hidden without data.
- `__tests__/ticker.test.ts`, `__tests__/TickerStrip.test.tsx` (new).
- `.agents/tasks/live-ticker/`: plan, report, verification, `ticker-check.mjs`, screenshots, sample response.

## Endpoint
`GET /api/v1/market/ticker`, no auth, no params.
```json
{"data":[
 {"pair":"BTC / USD","base":"BTC","quote":"USD","rate":"42482.00000000","change_24h":1.84,"updated_at":"2026-12-16T02:45:57+00:00"},
 {"pair":"USD / AED","base":"USD","quote":"AED","rate":"3.67255499","change_24h":null,"updated_at":"2026-12-16T02:47:23+00:00"}
],"meta":{"generated_at":"2026-12-16T02:47:29+00:00","ttl":60}}
```
`change_24h` is a percent number, or null when a non-USD side has no 24-48 h baseline (the UI then shows the rate only). `data: []` is a valid 200. Full sample: `sample-response.json`.

## Notes
- The history bug: `getOriginal('rate_to_base')` was read after `update()`, so it always equalled the new value and no history was written (0 rows locally). In production `change_24h` stays null for about 24 h after deploy, until baselines accumulate.
- Not fixed: the classic-crypto branch of `syncRates` stores `1/usdPrice` for BTC/ETH, which is inverted relative to the USD-value convention. Production BTC/ETH are `source=live`, so it does not apply there.
- Out of scope: `CoinsTable` still uses a browser-side Binance WebSocket.
- Local data prep (dev DB only): GBP, JPY, AED were unsynced at 1.0, so I set plausible rates (GBP 1.2648, JPY 0.006412, AED 0.27229). I also inserted history rows 28 h old for GBP, JPY, BTC, ETH and EUR, none for AED. BTC and ETH use the local live-synced values. Production was not touched.
- Stable rates with no change for over 48 h lose the baseline to the daily prune, so their change shows null. Left as is.

## Evidence
See `verification.md`. Screenshots: `ticker-dashboard.png`, `ticker-dashboard-strip.png`, `ticker-auth.png`.
