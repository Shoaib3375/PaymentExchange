# Classic Exchange: "You'll receive" latency

## Root cause

The calculation itself is cheap. `POST /api/v1/exchange/calculate` (`ExchangeCalculateController` → `FeeCalculator::calculate`) runs four small indexed queries (two `exists` validations, two `findOrFail`) and some bcmath. It makes no provider or HTTP calls, and no tier lookup happens because the wizard does not send `volume_usd`.

The time goes into PHP bootstrapping every request in the dev Docker setup:

- The app container mounts the Windows checkout as a bind mount (`./:/app`). On Docker Desktop, every file `stat` on that mount crosses the host file share.
- The baked-in `.docker/php/php.ini` sets `opcache.validate_timestamps=1` and `revalidate_freq=0`. With those settings OPcache re-stats every PHP file Laravel loads (framework, vendor, app) on every request.
- Result: every API request took 6–17 s, even `/up`. The same cause made `/api/v1/currencies` take about 36 s, longer than the Next proxy's 30 s timeout, which returned 500.

The frontend added a smaller amount on top:

- a 350 ms debounce;
- a blank field showing "Calculating…" until the server answered;
- `retry: 1` on every error, which doubled the wait on 422s;
- no request cancellation.

Experiments (the calc endpoint timed with curl inside the container):

| PHP setting | calc request time |
|---|---|
| original (`validate_timestamps=1`, `revalidate_freq=0`) | 16.8, 11.3, 14.6, 13.8, 7.1, 6.9, 6.9, 5.7 s |
| `revalidate_freq=2` | 17.1, 11.7, 5.5, 6.9, 3.5, 9.8, 7.7, 5.6 s (no real gain) |
| `validate_timestamps=0` + realpath cache | 1.5, 1.5, 1.6, 1.3, 1.2, 1.0, 1.1 s (the first request after reload was 37 s while OPcache warmed) |
| `config:cache` | could not be built: `sentry.before_send` is a closure |

## Fix

Backend (dev environment only, no PHP code changed):

- Added `.docker/php/dev-bindmount.ini` with `opcache.validate_timestamps=0`, `realpath_cache_size=4096K` and `realpath_cache_ttl=600`.
- `docker-compose.yml` mounts this file into the app container as `conf.d/zz-dev-bindmount.ini`. The production image and `docker-compose.prod.yml` are unchanged.
- **Trade-off:** PHP edits no longer take effect automatically. Run `docker compose restart app`, or send USR2 to the php-fpm master. To go back to the old behaviour, remove the mount line.
- Applied to the running container with `docker compose cp` plus an FPM reload, so no container recreate was needed. The compose mount takes effect on the next `docker compose up`.
- I did not add a cache for the rate lookup. The remaining ~0.5–1 s is framework boot, not queries, and there is no provider call to avoid. No DB indexes were needed.

Frontend (`AuthenticatedExchangeWizard.tsx`, `lib/api/index.ts`):

- **Instant estimate:** `estimateReceive()` mirrors `FeeCalculator` for `buy` with no volume tier. The field shows `≈ value` in muted text on every keystroke, from the rates already loaded.
  - The server result replaces it and turns the field gold (`data-state="confirmed"`).
  - Continue stays disabled until the server confirms.
  - The fee/rate line also appears only after the server confirms.
- **Debounce:** cut from 350 ms to 250 ms.
- **Request handling:**
  - React Query's `signal` is passed to axios, so a stale request is aborted when the amount or pair changes.
  - `placeholderData` keeps the previous result for the same pair, so the field never goes blank.
  - `staleTime` is 30 s.
- **Errors:**
  - Only network and 5xx errors are retried; 4xx errors are not.
  - The error hint now has a **Retry** button.
- **Loading state:** the hint reads "Estimated. Confirming exact amount…" while the server call runs.
- Guest flow and the Live Exchange tab are untouched.

Caveat: the server uses `conversion_rate ?? rate_to_base`, and the currencies API only exposes `rate_to_base`. If an admin sets a different `conversion_rate`, the `≈` estimate can differ until the server value replaces it. The submitted order always uses the server value.

## Measurements (headless Chrome, `calc-timing.mjs`, customer@example.com, BDT → USD-VOLET, typed at 90 ms/char)

The timer starts after the last keystroke.

| | value first shown | server value shown | calculate request (via Next proxy) |
|---|---|---|---|
| Before (4 runs) | 16.7, 15.3, 18.2, 13.9 s (avg **16.0 s**) | same | 16.4, 15.0, 17.9, 13.6 s |
| After (6 runs) | **0 ms** (estimate) | 1.16, 0.99, 0.76, 0.70, 0.74, 0.86 s (avg **0.87 s**) | 1.0, 0.83, 0.59, 0.53, 0.57, 0.70 s |

In all six runs the estimate equalled the server value (for example, 1000 BDT gave `≈ 7.89`, and the server returned 7.89399685).

The raw logs are in `before-timing.log` and `after-timing.log` in this folder. They are git-ignored, so the numbers are copied into the table above.

## Verification

- `npx tsc --noEmit`: only the known unrelated `qrcode.react` error.
- `next lint --file` on both changed files: no errors. The only warnings are older ones (`<img>`, and `exhaustive-deps` at line 640).
- Backend tests: no PHP code changed, and no test covers `/exchange/calculate`, so none were run.

## Changed files

- `frontend/components/shared/AuthenticatedExchangeWizard.tsx`
- `frontend/lib/api/index.ts`
- `.docker/php/dev-bindmount.ini` (new)
- `docker-compose.yml`
- `.agents/tasks/classic-exchange-ux/calc-timing.mjs` (new measurement script)
