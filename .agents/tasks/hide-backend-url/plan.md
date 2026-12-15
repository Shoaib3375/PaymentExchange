# Plan: hide the Laravel backend URL from the browser (Next.js proxy via rewrites)

## Findings

- Frontend: `e:\laravel\payments\PaymentExchange\frontend` (Next.js 14.2.5, App Router, `output: 'standalone'`, `next.config.mjs` wraps next-pwa and optional Sentry). Ignore `.worktrees/*/frontend` copies, `agio-investigation` and `agio-sentinel`.
- Today every browser call goes straight to Laravel because `NEXT_PUBLIC_API_BASE_URL=http://localhost:8000/api/v1` is bundled into client JS. Ansible sets it to `{{ app_url }}/api/v1`. Docker compose also sets it.
- `next.config.mjs` has no `rewrites()` yet. The only local route handler is `app/api/admin-file/route.ts` (`/api/admin-file`). Rewrites returned as an array are `afterFiles`, so filesystem route handlers win. `/api/admin-file` keeps working and every other `/api/*` goes to Laravel.
- Production nginx (`ansible/roles/nginx/templates/paymentexchange.conf.j2`) already sends `/api/`, `/sanctum/` and `/storage/` to Laravel and everything else to Next on :3000. So in production a same-origin `/api/v1/...` never reaches Next and the rewrite is only used by `next dev`/docker dev (`docker-compose.yml` service `frontend`, port 3000, backend container `app:8000`). The rewrite is still required as the dev/non-nginx path.
- Auth: the browser uses an HttpOnly `auth_token` cookie set by `AuthController::tokenResponse` (`domain: null`, `SameSite=Lax`, `Secure` only in production), sent via axios `withCredentials: true`. `Authorization: Bearer` is only added from localStorage. `middleware.ts` reads the `auth_token` cookie. With same-origin proxying the host-only cookie lands on the frontend origin and Set-Cookie passes through the rewrite. No CORS or Sanctum change is needed (`config/cors.php`, `SANCTUM_STATEFUL_DOMAINS` become irrelevant for same-origin calls). Do not touch Laravel.
- SSE: `lib/hooks/useOrderSSE.ts` opens `EventSource(`${NEXT_PUBLIC_API_BASE_URL}/orders/{id}/stream?stream_token=...`, { withCredentials: false })`. The stream token is already short-lived and passed by query param, so relative URL needs no auth change. `OrderStreamController` already sends `X-Accel-Buffering: no`.

## Inventory of references to the backend URL (all under `frontend/`)

| File:line | Current | Action |
|---|---|---|
| `lib/api/http.ts:53` | axios `baseURL: process.env.NEXT_PUBLIC_API_BASE_URL` | `baseURL: API_BASE` |
| `lib/privateSend/client.ts:9` | same | `baseURL: API_BASE` |
| `lib/hooks/useOrderSSE.ts:62,96,156` | `baseUrl` from env, used for EventSource URL and in the deps array | use `API_BASE`, drop `baseUrl` var and dep |
| `app/maintenance/page.tsx:5,14` | `API_BASE` from env, `fetch(`${API_BASE}/v1/status`)` | import `API_BASE`; verify the status path (see step 4) |
| `app/(admin)/admin/deposit-requests/page.tsx:105` | `${NEXT_PUBLIC_API_BASE_URL}/admin/files/local/...` fetched directly | `${API_BASE}/admin/files/local/...` |
| `app/(admin)/admin/kyc/page.tsx:133` (and file_path usage via `fetchViaProxy` at 61) | `${NEXT_PUBLIC_API_BASE_URL}/admin/files/local/...` passed to `/api/admin-file?url=` | `${API_BASE}/admin/files/local/...` (the proxy regex `/api/v1/(.+)$` still matches a relative path) |
| `lib/utils.ts:18-33,60` | `getBackendUrl()` builds `http://localhost:8000` for `/storage/...` and `/api/v1/currencies/{id}/image` | return relative `/storage/...` and `/api/v1/currencies/{id}/image`; remove `getBackendUrl` |
| `app/api/admin-file/route.ts:15-17` (server) | `API_BASE_URL_INTERNAL ?? NEXT_PUBLIC_API_BASE_URL ?? 'http://localhost:8000/api/v1'` | drop the `NEXT_PUBLIC_` fallback |
| `app/(marketing)/page.tsx:27,42,61`, `market/page.tsx:10,22`, `market/exchangers/page.tsx:16`, `market/exchangers/[identifier]/page.tsx:12`, `market/pairs/page.tsx:16,28` (server components) | `API_BASE_URL_INTERNAL ?? NEXT_PUBLIC_API_BASE_URL ?? 'http://app:8000/api/v1'` | drop the `NEXT_PUBLIC_` fallback; keep `API_BASE_URL_INTERNAL` (server-only) |
| `docker-compose.yml:252` | `NEXT_PUBLIC_API_BASE_URL: http://localhost:8000/api/v1` | replace with `BACKEND_URL: http://app:8000`; keep `API_BASE_URL_INTERNAL` |
| `frontend/.env.local` | `NEXT_PUBLIC_API_BASE_URL=...` | remove it, add `BACKEND_URL=http://localhost:8000` |
| `ansible/roles/frontend/templates/env.local.j2:1` | `NEXT_PUBLIC_API_BASE_URL={{ app_url }}/api/v1` | replace with `BACKEND_URL=http://127.0.0.1` (matches the existing `API_BASE_URL_INTERNAL=http://127.0.0.1/api/v1`) |

Unchanged on purpose: `NEXT_PUBLIC_APP_URL` (frontend's own public URL, used in sitemap/metadata), `NEXT_PUBLIC_SENTRY_*`, external explorer links, `next.config.mjs` PWA `urlPattern`s (they match any host, so same-origin `/api/v1/` and `/storage/` still match). No `EventSource` or WebSocket usage other than `useOrderSSE.ts`. No frontend `.env.example` exists.

## Steps (ordered)

- [ ] 1. Add the rewrites in `frontend/next.config.mjs`.
      Add `async rewrites()` to `nextConfig` returning `[{ source: '/api/:path*', destination: `${process.env.BACKEND_URL}/api/:path*` }, { source: '/storage/:path*', destination: `${process.env.BACKEND_URL}/storage/:path*` }]`. The `/storage` entry is needed because currency/service images are `<img src>` URLs that currently point at the backend host. Do not add `NEXT_PUBLIC_`. Add a comment that `BACKEND_URL` is read at build time for `next build` (routes-manifest) and at start for `next dev`, so it must be present in the environment of both. If `BACKEND_URL` is unset, throw nothing; fall back to `http://localhost:8000` so dev never produces `undefined/api/...`.
      Files: `frontend/next.config.mjs`
      Verify: `cd frontend; node -e "import('./next.config.mjs').then(m=>m.default.rewrites().then(r=>console.log(JSON.stringify(r))))"` prints both rewrites with no `undefined`.

- [ ] 2. Add the shared relative base constant.
      Create `frontend/lib/api/base.ts` with `export const API_BASE = '/api/v1'`. Depends on nothing.
      Files: `frontend/lib/api/base.ts`
      Verify: `cd frontend; npx tsc --noEmit` exits 0.

- [ ] 3. Switch browser code to the relative base (depends on 2).
      Edit `lib/api/http.ts`, `lib/privateSend/client.ts` (`baseURL: API_BASE`), `lib/hooks/useOrderSSE.ts` (URL becomes `${API_BASE}/orders/${orderId}/stream?stream_token=...`; remove `baseUrl` const and its entry in the `useCallback` deps), `app/(admin)/admin/deposit-requests/page.tsx:105`, `app/(admin)/admin/kyc/page.tsx:133`, and `lib/utils.ts` (`getStorageUrl` -> `/storage/${path}`, `getCurrencyImageUrl` -> `/api/v1/currencies/${id}/image`, `getCurrencyImage` -> `/storage/${normalised}`, delete `getBackendUrl`; confirm with a search that nothing else imports it, only `lib/utils.ts` uses it).
      Files: the seven files above
      Verify: `cd frontend; npx tsc --noEmit` exits 0, then `npm test` (jest) passes.

- [ ] 4. Fix the maintenance page (depends on 2).
      `app/maintenance/page.tsx`: import `API_BASE`, remove the env const. The current URL is `${base}/v1/status`; with base `.../api/v1` that resolves to `/api/v1/v1/status`. Confirm the real path with `php artisan route:list --path=status` (in the `app` container: `docker compose exec -T app php artisan route:list --path=status`). Routes line `routes/api.php:65` is `Route::get('status')`. Use `${API_BASE}/status` if the listed URI is `api/v1/status`; keep `/v1/status` under `/api` only if the list shows `api/v1/v1/status`.
      Files: `frontend/app/maintenance/page.tsx`
      Verify: `npx tsc --noEmit`; after step 7 `curl -s -o NUL -w "%{http_code}" http://localhost:3000/<chosen path>` returns 200.

- [ ] 5. Remove `NEXT_PUBLIC_API_BASE_URL` fallbacks from server code.
      In `app/api/admin-file/route.ts` and the marketing server components listed in the inventory, change to `process.env.API_BASE_URL_INTERNAL ?? '<existing default>'` (keep each file's existing default string).
      Files: `app/api/admin-file/route.ts`, `app/(marketing)/page.tsx`, `app/(marketing)/market/page.tsx`, `app/(marketing)/market/exchangers/page.tsx`, `app/(marketing)/market/exchangers/[identifier]/page.tsx`, `app/(marketing)/market/pairs/page.tsx`
      Verify: `cd frontend; npx tsc --noEmit` exits 0, and `npx next lint --file <each changed file>` reports no new errors (the repo already has 15 unrelated lint errors, see `.agents/tasks/frontend-check/report.md`).

- [ ] 6. Update env files without printing secrets.
      `frontend/.env.local`: delete the `NEXT_PUBLIC_API_BASE_URL` line, add `BACKEND_URL=http://localhost:8000` (file is gitignored; edit with a line edit, do not echo the whole file). Create `frontend/.env.example` with `BACKEND_URL=http://localhost:8000`, `API_BASE_URL_INTERNAL=http://app:8000/api/v1`, `NEXT_PUBLIC_APP_URL=http://localhost:3000` and a comment that `BACKEND_URL` must not be prefixed with `NEXT_PUBLIC_`. `docker-compose.yml` frontend service (line ~252): replace `NEXT_PUBLIC_API_BASE_URL` with `BACKEND_URL: http://app:8000` (process env overrides `.env.local`, so Docker uses the container hostname). `ansible/roles/frontend/templates/env.local.j2`: replace line 1 with `BACKEND_URL=http://127.0.0.1`.
      Files: `frontend/.env.local`, `frontend/.env.example`, `docker-compose.yml`, `ansible/roles/frontend/templates/env.local.j2`
      Verify: `docker compose config --quiet` exits 0; search for `NEXT_PUBLIC_API_BASE_URL` across `frontend/app frontend/components frontend/lib frontend/*.mjs frontend/.env* docker-compose.yml ansible` returns no matches.

- [ ] 7. Verify end to end in dev and confirm the host is not in the bundle.
      a) Restart only the frontend container so it picks up the new env: `docker compose up -d --force-recreate frontend` (do not touch other containers). b) `curl -s http://localhost:3000/api/v1/status` returns the Laravel JSON through Next. c) Log in through the UI and confirm DevTools Network shows only `localhost:3000/api/v1/...` and the `auth_token` cookie is stored for `localhost`. d) Open an order page and confirm `GET /api/v1/orders/{id}/stream?...` is relative and events arrive live: `curl -N "http://localhost:3000/api/v1/orders/<id>/stream?stream_token=<token>"` (token from `POST /api/v1/orders/<id>/stream-token`) must print `snapshot`/`ping` events as they happen, not in one burst. e) Open `/admin/kyc` and `/admin/deposit-requests` files and confirm images load. f) Bundle check without touching the workspace `.next`: copy `frontend` to `%TEMP%` excluding `node_modules`, `.next` (`robocopy frontend $env:TEMP\hbu /E /XD node_modules .next`), `npm ci`, `$env:BACKEND_URL='http://example-backend.invalid'; npx next build --no-lint`, then search `.next/static` for `example-backend.invalid`, `localhost:8000` and `app:8000`: expect zero matches (server bundles under `.next/server` may contain `API_BASE_URL_INTERNAL` defaults and `routes-manifest.json` holds the destination; that is server-only). Use `--no-lint` because the repo has 15 pre-existing lint errors.
      Verify: all checks above pass; the bundle search returns no matches.

- [ ] 8. SSE buffering fallback (only if 7d shows batching).
      Next's gzip (`compress: true`) can buffer `text/event-stream` proxied through a rewrite in `next dev`/`next start`. If events arrive in bursts, change the header in `app/Http/Controllers/Api/OrderStreamController.php` from `'Cache-Control' => 'no-cache'` to `'no-cache, no-transform'` (the only Laravel edit allowed; it makes Next skip compression for that response). If events already stream live, make no change.
      Files: `app/Http/Controllers/Api/OrderStreamController.php` (conditional)
      Verify: repeat 7d and see events arrive one by one.

## Notes for the final report

- Production nginx: `/api/`, `/sanctum/`, `/storage/` are already routed straight to Laravel and `X-Accel-Buffering: no` is sent by the controller, so SSE works there. If a deployment instead proxies `/api` through Next or another nginx location, add `proxy_buffering off;` (and `proxy_read_timeout` above the 10-minute stream cap, e.g. 11m) to that location.
- `BACKEND_URL` is evaluated at `next build` for standalone output. The Ansible `.env.local` is written before `npm run build`, so this works. Changing it later requires a rebuild.
- In dev all API calls reach Laravel from the Next process, so Laravel rate limits (`throttle:*`) see one client IP unless `TrustProxies` trusts the Next/docker network. This is dev-only, since production nginx bypasses Next. Do not change it unless it causes 429s in testing.
- Caveat the frontend cannot fix: any absolute backend URL that Laravel puts inside JSON responses (e.g. files or images built with `APP_URL`) is still visible in network responses. `admin-file` already tolerates this. Report any such field found during step 7.
- Hiding the URL is obscurity, not access control; Laravel is still reachable directly if its host is public. Restrict that at the network level if required.
- Not changed: `config/cors.php`, `SANCTUM_STATEFUL_DOMAINS`, `FRONTEND_URL`, auth cookie logic.
- No tests added.
