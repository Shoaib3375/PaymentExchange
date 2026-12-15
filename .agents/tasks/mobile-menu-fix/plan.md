# Mobile menu (hamburger) does nothing on phone: investigation and fix plan

Reported: on a phone, `/dashboard` (authenticated, production build, served through ngrok), tapping the hamburger does not open the menu.
Rule for this task: the bug must be reproduced in a real browser at a mobile viewport before any fix is written, and the same script must show it fixed afterwards. Do not log in to the live site, create data there, or SSH anywhere. Read-only loads of live public pages with header `ngrok-skip-browser-warning: 1` are allowed.

## What the code says (read, not yet reproduced)

Dashboard route: `frontend/app/(app)/layout.tsx` (client component, route group `(app)`; `/dashboard` is `frontend/app/(app)/dashboard`).

- Layout holds `sidebarOpen` state. It renders `<UserTopbar onMenuClick={() => setSidebarOpen(o => !o)} />`, then `<UserSidebar />` with **no props**, then a backdrop `<div className="fixed inset-0 bg-black/40 z-10 lg:hidden">` only when `sidebarOpen`.
- Hamburger is the `<button ... className="lg:hidden ..." aria-label="Open menu">` in `frontend/components/shared/UserTopbar.tsx`. It is a real `<button>` with `onClick={onMenuClick}`, so handler type is fine for touch.
- `frontend/components/shared/UserSidebar.tsx` takes no `open`/`onClose` prop. Its `<aside id="sidebar">` has classes `fixed lg:sticky top-16 left-0 z-20 w-64 h-[calc(100vh-4rem)] ...` and **no** `-translate-x-full` / `hidden` for small screens. Its links have no `onClick` to close.
- Compare `frontend/app/(admin)/layout.tsx`, which works as intended: aside has `transition-transform ${sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'}`, links call `setSidebarOpen(false)`, and the hamburger is `setSidebarOpen(true)`.

Consequence on a phone (<1024px): the user sidebar state is disconnected from the sidebar. Expected symptoms to confirm: (a) the 256px sidebar is permanently drawn over the left of the page below the topbar, or (b) if it is somehow off-screen, it never slides in. In both cases the only effect of a tap is a dim `bg-black/40` backdrop at z-10 that sits **below** the sidebar (z-20) and below the header (z-30). Tapping the hamburger toggles the dim layer, which looks like "nothing happens". `git log -S"sidebarOpen"` shows the wiring was never present in the user layout since the first commit (`e9400e4`); it was only ever done in the admin layout.

This is the top hypothesis but is NOT confirmed. Step 3 below must confirm or reject it with a real mobile browser.

## Ranked candidate causes

1. **Sidebar not wired to `sidebarOpen`** (`UserSidebar.tsx` has no open prop and no mobile translate classes; backdrop z-10 under sidebar z-20). Code-level evidence is strong. Confirm by: tap changes only the backdrop; `aside#sidebar` bounding box does not change between taps; `getComputedStyle(aside).transform` is `none` both before and after.
2. **Hydration error / client tree not interactive in production only.** Layout does `if (!mounted || isLoading)` and returns a spinner; `commit 33be913` previously fixed a dashboard hydration mismatch. Confirm by: capture `pageerror` and `console` messages in the prod build (React errors #418/#423/#425 are minified in prod). If the button's `onClick` never attaches, `page.evaluate` of the React fiber props on the button will show no handler, or the toggle will not change DOM at all.
3. **Stale PWA service worker / precache** (`frontend/next.config.mjs`: `@ducanh2912/next-pwa`, `aggressiveFrontEndNavCaching`, `cacheOnFrontEndNav`, `skipWaiting`+`clientsClaim`; generated `frontend/public/sw.js` precaches `/_next/static/chunks/*` and a `/offline` fallback). A phone that visited an older build may run old JS (for example before any menu wiring) or old HTML with new chunk hashes. Confirm by: check `navigator.serviceWorker.getRegistrations()` in the prod run, load, redeploy a changed build, reload with the SW active, and compare. On the real phone: have the user clear site data / unregister the SW and retest. Note `public/sw.js`, `workbox-*.js`, `fallback-*.js` are generated and tracked-or-ignored per `.gitignore`; check `git status` after builds and do not commit them.
4. **Overlay or z-index covering the button.** Header is `sticky top-0 z-30` and contains `TickerStrip`. Nothing found above z-30 on the page except modals. Confirm by: `document.elementFromPoint(cx, cy)` at the hamburger center at 390x844 must return the button or its svg. If another element is returned, find it. Also test with `ngrok` footer/banner and the PWA install prompt, if any component renders one.
5. **Toggle opens and immediately closes** (outside-click handler on same tap). Not found in the user layout (backdrop is only rendered after opening, no document listeners). Rule out by logging `sidebarOpen` transitions and checking for any `document.addEventListener('click'|'pointerdown'|'touchstart')` in `frontend/components` / `frontend/app/providers.tsx`.
6. **`pointer-events` / non-interactive element / onMouseDown-only.** Ruled out by reading: the control is a `<button onClick>`, no `pointer-events-none` on ancestors seen. Re-check in the browser with `tap()`.
7. **Portal outside viewport / CSS hiding at small breakpoints.** No portal for the user menu. `lg:hidden` on the button is correct for <1024px. `viewport` in `frontend/app/layout.tsx` sets `maximumScale: 1`, so the layout viewport equals device width. Phones in landscape or tablets >=1024px CSS px will hide the hamburger by design; record the phone's viewport width if the user can supply it.
8. **ngrok interstitial.** The browser warning page only appears on first visit and for non-browser UAs; it would block the whole app rather than only this button. Check only that the page renders; low likelihood.

## Environment facts

- Local stack (Docker, from repo root `e:\laravel\payments\PaymentExchange`): `docker-compose.yml` services `app` (Laravel, host :8000), `db`, `redis`, `rabbitmq`, `mailpit`, `frontend` (Next dev, `Dockerfile.dev`, host :3000, `BACKEND_URL=http://app:8000`). Currently running containers (checked): `payment-exchange-frontend`, `payment-exchange-app`, db primary/replicas, redis, rabbitmq, mailpit. `docker compose up -d` if not.
- Frontend scripts (`frontend/package.json`): `npm run dev`, `npm run build` (`next build`), `npm start` (`next start`), `npm run lint`, `npm test` (jest). Next 14, `output: 'standalone'` in `frontend/next.config.mjs`.
- `frontend/.env.local` defines `BACKEND_URL`, `API_BASE_URL_INTERNAL`, `NEXT_PUBLIC_APP_URL`. `BACKEND_URL` is baked into the rewrites manifest at build time, so set it when building.
- Production image recipe: `frontend/Dockerfile.prod` runs `npx next build --no-lint` then `node server.js` from `.next/standalone` (needs `.next/static` and `public` copied beside it).
- Seeded users (`database/seeders/DatabaseSeeder.php`): `admin@example.com` (is_admin) and `customer@example.com`, both `password123`. Local DB only. Seed if login fails: `docker compose exec app php artisan db:seed` (or `--class=DatabaseSeeder`). Use the **customer** account for `/dashboard` (user area); admin may redirect to `/admin`. Login API: `POST http://localhost:8000/api/v1/auth/login` with `{login, password}`, as `.agents/tasks/classic-exchange-ux/shoot.mjs` does; the UI form is at `/auth`. The app uses an `auth_token` HttpOnly cookie (`frontend/middleware.ts` redirects to `/auth` without it).
- Playwright: not installed in the repo. A browser cache exists at `%LOCALAPPDATA%\ms-playwright` (`chromium-1194`, `chromium_headless_shell-1194`, matching Playwright 1.56.x). Node is v22.19.0.
- Existing scripts to reuse: `.agents/tasks/classic-exchange-ux/shoot.mjs` and `shoot-exchange.mjs` use raw Chrome CDP (`C:/Program Files/Google/Chrome/Application/chrome.exe`), log in by calling the login API, then set `auth_token` cookie and `localStorage`. Reuse the login-by-API-then-set-cookie approach and the `SHOOT_BASE` env convention. Use Playwright instead of raw CDP here because it provides touch emulation and `tap()`.

## Steps for the implementer

1. **Set up the repro harness (no app code changes).** In `e:\laravel\payments\PaymentExchange\.agents\tasks\mobile-menu-fix\` run `npm init -y` then `npm i playwright@1.56` (this keeps it out of `frontend/package.json`). If the browser download is needed run `npx playwright install chromium`. Verify: `node -e "require('playwright')"` exits 0.

2. **Build and serve a local production build on port 3100** (so the Docker dev server on :3000 is untouched). In `e:\laravel\payments\PaymentExchange\frontend` (PowerShell):
   `$env:BACKEND_URL='http://localhost:8000'; $env:NEXT_TELEMETRY_DISABLED='1'; npx next build --no-lint` then `npx next start -p 3100`.
   Because of `output: 'standalone'`, `next start` prints a warning but still works; if it fails, run `node .next/standalone/server.js` with `PORT=3100 HOSTNAME=0.0.0.0` after copying `.next/static` to `.next/standalone/.next/static` and `public` to `.next/standalone/public`. Alternative: `docker build -f frontend/Dockerfile.prod --build-arg BACKEND_URL=http://host.docker.internal:8000 -t pe-frontend-prod frontend` then `docker run -p 3100:3000 pe-frontend-prod`. Confirm the backend answers: `curl http://localhost:8000/api/v1/...` any public endpoint, or the login call in step 3. Verify: `http://localhost:3100/auth` returns 200. If the build leaves changed generated files (`public/sw.js`, `public/workbox-*.js`), do not commit them (check `git status`).

3. **Reproduce in a real mobile browser.** Create `.agents/tasks/mobile-menu-fix/repro.mjs` (Playwright, Chromium) with this recipe:
   - For each of `devices['iPhone 13']` and `devices['Pixel 7']` (both already set `isMobile: true, hasTouch: true`, viewport 390x664 and 412x839), create a new context with `{...device, serviceWorkers: 'allow'}`.
   - Collect `page.on('console')` (errors/warnings) and `page.on('pageerror')`, and `page.on('requestfailed')`.
   - Log in: `fetch` `POST http://localhost:8000/api/v1/auth/login` with `{login:'customer@example.com', password:'password123'}` (or fill the `/auth` form), then `context.addCookies([{name:'auth_token', value: token, url: BASE, httpOnly: true, sameSite: 'Lax'}])` like `shoot.mjs`. Prefer the real form login if the token cookie is set by the Next/Laravel response, since that mirrors the phone.
   - `await page.goto(BASE + '/dashboard')`, then wait for `button[aria-label="Open menu"]` to be visible (the layout shows a spinner until `mounted` and the profile query resolve).
   - Before the tap record: `aside#sidebar` bounding box and computed `transform`, `elementFromPoint` at the button center (must be the button or a child), and whether the backdrop exists.
   - `await page.locator('button[aria-label="Open menu"]').tap()` (NOT `click()`; touch events are the point), wait 400 ms, record the same state plus a screenshot (`before-<device>.png`, `after-tap-<device>.png`).
   - Tap again, record state (toggle back). Tap a sidebar link while open and record whether the menu closes and navigation occurs.
   - Print a JSON summary: console errors, page errors, aside rect before/after, backdrop present before/after, `elementFromPoint` tag.
   - Run once with a fresh context (no SW) and once after a second load so the SW is registered (`navigator.serviceWorker.controller` non-null), to cover candidate 3.
   - Run with `node repro.mjs` against `BASE=http://localhost:3100` (the production build). Also run against the dev server `http://localhost:3000` to see whether it is production-only.
   - Verify this step: the script prints the state table and screenshots exist. Expected for the top hypothesis: the aside is at the same on-screen position (x=0, visible) before and after the tap, or never enters the viewport, and only the backdrop changes. Write the observed result into `.agents/tasks/mobile-menu-fix/findings.md` and state which candidate cause was confirmed. If hypothesis 1 is NOT what is observed (for example the sidebar is correctly hidden and the tap shows no state change at all), go down candidates 2, 3, 4 in order using the same script before touching code.

4. **Read-only live check (optional, allowed).** `curl -sI -H "ngrok-skip-browser-warning: 1" https://digitinervate-meltable-bernarda.ngrok-free.dev/auth` and a Playwright load of `/auth` (public page, no login) at iPhone 13 with the header set via `extraHTTPHeaders`, to record console errors, whether the SW registers, and the Next build id (`/_next/static/<buildId>/`) to compare with the local build. Do not submit the form. Do not open `/dashboard` while authenticated.

5. **Fix (only after step 3 confirms; assuming cause 1).** Edit:
   - `frontend/components/shared/UserSidebar.tsx`: change the signature to `UserSidebar({ open, onClose }: { open: boolean; onClose: () => void })`. Add to the `<aside>` class `transition-transform ${open ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'}` (same as `app/(admin)/layout.tsx`). Call `onClose` from every `Link` `onClick` in `NavLink` and from the logout button handler. Leave desktop (`lg:`) behavior unchanged.
   - `frontend/app/(app)/layout.tsx`: pass `open={sidebarOpen} onClose={() => setSidebarOpen(false)}` to `<UserSidebar />`. Keep the backdrop at z-10 (below the aside at z-20 is fine because the aside is slid in at x 0..256 and the backdrop covers the rest; tapping it closes). Also close the sidebar on route change via a `useEffect` on `usePathname()` if links do not already close it. Optionally add `aria-expanded={sidebarOpen}` and `aria-controls="sidebar"` on the hamburger in `UserTopbar.tsx`; add `type="button"`.
   - If step 3 shows a different cause, fix that instead: a hydration mismatch means removing the mismatching render (compare against `33be913`); stale SW means adding a versioned cache bust or disabling `aggressiveFrontEndNavCaching` for HTML in `next.config.mjs`, and telling the user to clear site data once.
   - Do not change the admin layout.

6. **Verify the fix.**
   - `cd frontend && npx tsc --noEmit` and `npm run lint` pass; `npm test` (jest, `frontend/__tests__`) still passes. If feasible, add a small jest test only if an existing component test pattern in `frontend/__tests__` applies; otherwise rely on the Playwright script.
   - Rebuild (`next build --no-lint`), restart `next start -p 3100`, rerun `repro.mjs` for iPhone 13 and Pixel 7: after one `tap()` the aside bounding box is at x=0 and visible, the backdrop is present; tapping the backdrop or a sidebar link hides it again (aside x = -256). At 1280x800 desktop viewport the sidebar remains permanently visible and the hamburger is hidden. Attach `after-tap-*.png`.
   - Also check with the SW active (second load) that the new build's JS is what runs.

7. **Deployment note for the user (do not deploy from here).** After the fix is deployed, phones with the old PWA service worker may need a hard reload or "clear site data" once. The build must be redeployed via the existing flow (`scripts/deploy-prod.sh`, `DEPLOY_IP_ONLY.md`, `DEPLOY_ALMALINUX.md`); the ngrok URL tunnels to the production-mode frontend, so the change reaches the phone only after the frontend image is rebuilt.

## Out of scope

No changes to the Laravel API, the admin layout, or ngrok/server configuration. No login or data creation on the live site. The earlier items in the conversation (currency images, seeding, env file) are separate tasks.
