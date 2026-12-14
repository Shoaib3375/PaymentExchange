# Verification: hide backend URL

## Commands and results
- `node -e "import('./next.config.mjs')...rewrites()"` prints `/api/:path*` and `/storage/:path*` pointing at `http://localhost:8000/...`, no `undefined`.
- `npx tsc --noEmit`: 1 error, pre-existing and unrelated: `components/private-send/PayInInstructions.tsx` cannot find module `qrcode.react` (dependency not installed in `node_modules`). No errors in changed files.
- `npx next lint`: only pre-existing errors (`react/no-unescaped-entities`) and warnings. None in changed files.
- Production build in a temp copy (`%TEMP%\hbu`, workspace `.next` untouched) with `BACKEND_URL=http://example-backend.invalid npx next build --no-lint`: succeeded. The temp copy stubbed `qrcode.react` because the package is missing (workaround only in the temp copy).
- Search of `.next/static` for `example-backend.invalid`, `localhost:8000`, `app:8000`, `NEXT_PUBLIC_API_BASE_URL`: 0 matches each. `.next/routes-manifest.json` holds the backend destination (server-only, expected).
- Search of `frontend/app`, `lib`, `components`, `next.config.mjs`, `.env.example`, `docker-compose.yml`, `ansible` for `NEXT_PUBLIC_API_BASE_URL`: none remain (earlier grep showed the only hits were the files changed here; the final recheck command timed out because the local backend is not running).
- Proxy curl (`/api/v1/status` through Next): NOT run. Laravel backend was not running locally. `docker compose config` and SSE live-streaming checks were also not run.

## Files changed
- `frontend/next.config.mjs`: `async rewrites()` for `/api/:path*` and `/storage/:path*` using server-only `BACKEND_URL` (default `http://localhost:8000`). `app/api/admin-file` still wins as a filesystem route.
- New `frontend/lib/api/base.ts` (`API_BASE = '/api/v1'`), `frontend/.env.example`.
- `lib/api/http.ts`, `lib/privateSend/client.ts`, `lib/hooks/useOrderSSE.ts` (EventSource is now relative), `lib/utils.ts` (`getBackendUrl` removed, relative `/storage/...` and `/api/v1/...` URLs), `app/maintenance/page.tsx` (now `/api/v1/status`, fixing the old `/v1/status` path), admin `kyc` and `deposit-requests` pages.
- Server components and `app/api/admin-file/route.ts`: dropped the `NEXT_PUBLIC_API_BASE_URL` fallback; `API_BASE_URL_INTERNAL` kept.
- `docker-compose.yml` (`BACKEND_URL: http://app:8000`), `ansible/roles/frontend/templates/env.local.j2` (`BACKEND_URL=http://127.0.0.1`), local `frontend/.env.local` (gitignored, edited in place, not committed).
- Laravel, CORS and Sanctum config untouched. Auth uses the HttpOnly `auth_token` cookie plus optional Bearer; same-origin proxying keeps both working.

## Remaining places the backend URL could leak
- Absolute URLs Laravel puts in JSON responses (files/images built from `APP_URL`).
- `next.config.mjs` images `remotePatterns` and any external CDN URLs returned by the API (not the backend).
- Laravel stays reachable directly if its host is public.
- `BACKEND_URL` is fixed at `next build`; changing it needs a rebuild.

## SSE and nginx
Production nginx already routes `/api/`, `/storage/`, `/sanctum/` straight to Laravel, and `OrderStreamController` sends `X-Accel-Buffering: no`. If `/api` is ever proxied through Next or another nginx location, set `proxy_buffering off;` and `proxy_read_timeout` above the 10-minute stream cap (e.g. 11m) there. If dev SSE arrives in bursts, change `Cache-Control` to `no-cache, no-transform` in `OrderStreamController` (not done; untested).

## Laravel hardening recommendation
Restrict Laravel to be reachable only from the Next.js server or nginx (firewall/private network), require auth on all non-public routes, and apply `throttle` to all routes. In dev, Laravel sees the Next process as one client IP unless `TrustProxies` trusts it.
