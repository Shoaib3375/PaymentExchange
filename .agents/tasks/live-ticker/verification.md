# Verification (all run locally, dev stack only)

Backend (inside `payment-exchange-app`):
- `php artisan test --filter=ExchangeRateHistorySnapshotTest`: 2 passed (5 assertions).
- `php artisan test --filter="MarketTickerTest|RouteAuditCoverageTest"`: 8 MarketTickerTest passed; RouteAuditCoverageTest 7 passed. The first run of MarketTickerTest had one failure (test used status `inactive`, but the DB constraint allows only `active`/`disabled`). I changed it to `disabled`, then re-ran MarketTickerTest and all 8 passed.
- `php artisan route:list --path=market/ticker` lists `GET api/v1/market/ticker`. I restarted the app container because the running server returned 404 until restart.

Frontend (`frontend/`):
- `npx tsc --noEmit`: exit 0.
- `npx next lint` on the changed files: no warnings or errors. Full `npm run lint` exits 1 because of existing `react/no-unescaped-entities` and `rules-of-hooks` errors in other files that I did not touch.
- `npx jest` (full): 33 suites, 315 tests passed, including the 9 new ones.

Playwright: `node .agents/tasks/live-ticker/ticker-check.mjs` against http://localhost:3000 (dev container) and backend :8000. Output in `playwright-output.txt`, final run: ALL PASS.
- Dashboard strip shows real API values, arrows and percentages (BTC / USD 42,482 ▲ 1.84%). USD / AED has no arrow or percentage because its change is null.
- No old hardcoded strings appear.
- 2 ticker requests about 60 s apart (gap 62-64 s) with no page reload.
- After forcing 500 responses, the last good values stayed.
- Auth page marquee shows the live values.
- With the endpoint failing from the start, no ticker renders on the dashboard or the auth page.
- Earlier runs failed on dev-server navigation timeouts, a too-tight refresh-gap tolerance, and a live BTC price that moved during the run. I fixed the script each time (longer goto timeout, wider gap tolerance, re-fetching the API value before the auth comparison).

Screenshots: `.agents/tasks/live-ticker/ticker-dashboard.png`, `ticker-dashboard-strip.png`, `ticker-auth.png`.
