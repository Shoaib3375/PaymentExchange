# Next.js rewrite proxy hides the Laravel backend URL from the browser

The frontend now calls relative `/api/v1/...` and `/storage/...` paths. `next.config.mjs` rewrites `/api/:path*` and `/storage/:path*` to a server-only `BACKEND_URL`, which defaults to `http://localhost:8000`. `useOrderSSE` opens its `EventSource` on a relative URL. `NEXT_PUBLIC_API_BASE_URL` is removed from code, `docker-compose.yml`, the Ansible template and the new `frontend/.env.example`. Laravel, `agio-investigation` and `agio-sentinel` are untouched. The change is committed as HEAD (3c75232).

Watch for: (1) the live proxy and SSE streaming through the Next rewrite were never exercised because the backend was not running (confirmed, in verification.md); (2) absolute backend URLs inside Laravel JSON responses can still leak (likely, the coder noted it too).

**Verdict**: APPROVED

## High-level view

Browser code goes through one constant, `API_BASE = '/api/v1'`, and the two axios clients, the SSE hook, the admin file pages and the `lib/utils.ts` image helpers all use it. A `/storage` rewrite covers image `<img>` URLs. Because the rewrites are `afterFiles`, the local `/api/admin-file` route handler still takes precedence.

In production nginx already sends `/api/`, `/storage/` and `/sanctum/` to Laravel, so the rewrite is mainly the dev and docker path. The URL stays visible only in server-side code (`API_BASE_URL_INTERNAL` defaults and the routes manifest). A grep of the committed tree confirms those are the only remaining absolute backend URLs, and none sit in client code.

Auth is unchanged. The HttpOnly `auth_token` cookie becomes first-party on the frontend origin, and Bearer headers still come from localStorage. The SSE stream token is passed by query parameter, so the relative URL needs no auth change.

<details>
<summary>Issues (4)</summary>

1. **Proxy and SSE not exercised live** (confirmed, non-blocking) — `/api/v1/status` through Next and `curl -N` on the stream were not run. Run them once with the backend up. If events arrive in bursts in `next dev`, set `Cache-Control: no-cache, no-transform` in `OrderStreamController`.
2. **Absolute URLs in Laravel JSON** (likely, non-blocking) — Files and images built from `APP_URL` still expose the backend host. Check the API resources, or return relative paths.
3. **`BACKEND_URL` is fixed at build time** (confirmed, non-blocking) — Changing it needs a rebuild. Document this in the deploy notes, since `.env.example` only warns about `NEXT_PUBLIC_`.
4. **Direct backend access** (likely, non-blocking) — Hiding the URL is not access control. Restrict Laravel at the network level if the host is public.

</details>

<details>
<summary>Details</summary>

## Rewrite and route precedence

`rewrites()` returns a plain array, which Next treats as `afterFiles`. The `app/api/admin-file` handler therefore wins over `/api/:path*`, and no other local `/api` route exists. A trailing slash on `BACKEND_URL` is stripped, and the fallback prevents `undefined/api/...`. The coder's evidence shows the rewrites print correctly. A production build with a sentinel backend host found no match for it, `localhost:8000`, `app:8000` or the old env name under `.next/static`. That is the key proof that the host is out of the client bundle. The workaround stubs for `qrcode.react` apply only to the temp copy.

The PWA `urlPattern` regexes match any host, so same-origin `/api/v1/` and `/storage/` requests keep their caching behaviour.

## SSE through the rewrite

The hook builds `${API_BASE}/orders/{id}/stream?stream_token=...` and keeps `withCredentials: false`. In production nginx bypasses Next and the controller already sends `X-Accel-Buffering: no`. Through `next dev` or `next start`, Next's gzip can batch `text/event-stream`, which is why the plan had a fallback step 8. No test shows whether batching happens (confirmed gap). The impact is limited to dev and any deployment that proxies `/api` through Next. Any such nginx location needs `proxy_buffering off` and a read timeout above the 10-minute stream cap.

## Maintenance page path fix

`/maintenance` now fetches `/api/v1/status` instead of the old `${base}/v1/status`, which would have resolved to `/api/v1/v1/status`. This is a behaviour change, but it is in the touched line and matches `routes/api.php`. It should be confirmed against the running backend with the same curl as above.

## Config and secrets

`frontend/.env.local` is gitignored and was not committed (`git ls-files` is empty for it). The new `.env.example` holds only non-secret placeholders. Ansible sets `BACKEND_URL=http://127.0.0.1`, which matches the existing internal base.

</details>

<details>
<summary>File map</summary>

Full diff: `git show 3c75232`.

- `frontend/next.config.mjs`: `/api` and `/storage` rewrites using `BACKEND_URL`
- `frontend/lib/api/base.ts`: new `API_BASE` constant
- `frontend/lib/api/http.ts`, `lib/privateSend/client.ts`: axios `baseURL` now relative
- `frontend/lib/hooks/useOrderSSE.ts`: relative EventSource URL
- `frontend/lib/utils.ts`: `getBackendUrl` removed, relative image URLs
- `frontend/app/maintenance/page.tsx`: relative status path
- admin `kyc` and `deposit-requests` pages: relative file URLs
- `frontend/app/api/admin-file/route.ts` and marketing/market pages: dropped `NEXT_PUBLIC_` fallback
- `docker-compose.yml`, `ansible/.../env.local.j2`, `frontend/.env.example`: `BACKEND_URL` replaces the public var
- `.agents/tasks/hide-backend-url/verification.md`: coder evidence

</details>
