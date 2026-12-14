# Plan: guest `/api/v1/me` re-fetched repeatedly, quote area reloads

Frontend: `e:/laravel/payments/PaymentExchange/frontend` (Next 14.2.5, @tanstack/react-query 5.101.4 installed, zustand 4). No code written in this step.

## 1. Every `/me` call site

`ProfileApi.show = () => http.get('/me')` in `frontend/lib/api/index.ts:67` is the only caller of GET `/me`. Two components use it, both with queryKey `['me']`:

| Site | File:line | Options |
|---|---|---|
| `AuthCheck` (landing hero) | `frontend/app/(marketing)/AuthCheck.tsx:243-254` | `retry:false`, `enabled: mounted`, staleTime inherited = 30 s (providers.tsx) |
| `useProfile()` | `frontend/lib/hooks/index.ts:24-43` | `staleTime: 5 min`, retry skips 401/403, `enabled:true` |

`useProfile()` is called by:
- `frontend/app/(marketing)/LandingNav.tsx:21`, which is rendered on the landing page and on terms, privacy and other marketing pages.
- `frontend/app/(admin)/layout.tsx:70`.
- `frontend/app/(app)/profile/page.tsx:15`.

`invalidateQueries(['me'])` appears at `hooks/index.ts:199` and `:291` (profile update, 2FA toggle). Both are legitimate and only run when logged in.

Global defaults are in `frontend/app/providers.tsx`: `staleTime 30_000, retry 1`. `refetchOnWindowFocus`, `refetchOnMount` and `refetchOnReconnect` are left at their default of `true`.

The 401 interceptor in `frontend/lib/api/http.ts:102-111` skips redirect and token-clear when `url.includes('/me')`. It does not cause a loop. There is no `router.refresh()`.

## 2. Root cause

**RC1 (primary, explains the quote area reloading).**
1. A guest's `/me` returns 401, so the `['me']` query ends in `status:'error'` with `data === undefined`. A failed query never gets `dataUpdatedAt`, so it is always stale.
2. Because it is always stale, every trigger refetches it: window focus, reconnect, and each new observer mount. The mount case applies because `LandingNav` and `AuthCheck` are two observers on the same key, and either one remounting re-triggers. Both observers use the default `refetchOnMount: true`, `refetchOnWindowFocus: true` and `refetchOnReconnect: true`.
3. In query-core v5, `fetchState()` (`node_modules/@tanstack/query-core/build/modern/query.js:411-421`) resets `status` to `'pending'` and `error` to `null` whenever a fetch starts and `data === undefined`. Every refetch of a guest `/me` therefore flips `profileQuery.isPending` from false to true.
4. `AuthCheck.tsx:~262` has `if (!mounted || profileQuery.isPending) return <HeroSkeleton />`. It swaps the guest layout, and the `guestContent` quote widget inside it, for the skeleton, then swaps back after the ~10 s 401. The widget unmounts and remounts (all state lost, currency and network effects re-run, estimate and min-amount queries re-run). The user sees the quote area reload each time. A browser tab with focus changes or devtools toggles repeats it.

**RC2 (secondary, extra requests).**
- Two observers with different options on one key (staleTime 30 s vs 5 min, different retry).
- `retry:1` default plus `retry:false` mismatch. `AuthCheck` has `retry:false`. `useProfile` stops retry on 401. Both are fine on their own, but the inconsistency means the options of whichever observer mounted first can apply.
- React StrictMode dev double-mount (check `next.config.js` `reactStrictMode`) can add a second request on initial load. React Query dedupes in-flight requests, so it is usually one request.

Not the cause: the 401 interceptor, zustand store (`setUser` is only called on success; a guest never writes it), and the widget's own `key=` props. `GuestExchangeWizard.tsx` is a server-rendered prop passed through `AuthCheck`.

## 3. Minimal fix

1. **Single source of truth for `/me`.** Change `useProfile()` in `frontend/lib/hooks/index.ts` to the canonical options and make `AuthCheck.tsx` call `useProfile()` instead of its own `useQuery`:
   - `staleTime: Infinity` for the query's data lifetime is not needed. Use `staleTime: 5*60_000`, `refetchOnWindowFocus:false`, `refetchOnReconnect:false`, `refetchOnMount:false`, `retry:false` for 401/403 (keep `failureCount<2` for other errors).
   - Make a 401 a settled state: in `queryFn`, catch an axios 401 and return `null` (and `setUser(null)`) instead of throwing. The query then resolves with `data: null`, gets `dataUpdatedAt`, honours staleTime, and never returns to `'pending'`. Non-401 errors still throw.
   - Keep `enabled` as is. `AuthCheck` keeps its `mounted` gate via a new optional argument `useProfile({ enabled })`, or the gate is dropped if `useProfile` is only called after mount (preferred: pass `enabled: mounted`; default `true` so the other callers are unchanged).
2. **Never unmount the widget for background state.** In `AuthCheck.tsx`, show `HeroSkeleton` only for the initial load: `if (!mounted || (profileQuery.isPending && !profileQuery.data && profileQuery.fetchStatus === 'fetching' && !hasSettled))`. Simpler and preferred: with step 1, `isPending` is true only before the first settle, so `if (!mounted || profileQuery.isPending)` is acceptable. Add a `useRef` flag `settled` that is set once the query has resolved, and use `!settled && isPending` so a later refetch (for example after `invalidateQueries(['me'])` on login) can never swap back to the skeleton.
3. **Login and logout.** `useLogout` already calls `qc.clear()` and redirects, so no change. After login, find the login success handler under `frontend/app/(auth)` or `AuthApi.login` callers. It must `setUser(...)` and `qc.setQueryData(['me'], user)` or `invalidateQueries(['me'])`. Because the cached 401 result is `null` with a 5 min stale time, login must update or invalidate `['me']` (verify during implementation; add it if missing).
4. Do not change quote polling or expiry code in `QuoteExchangeWizard.tsx` (`['exchange-estimate']`, `['min-amount']`, countdown intervals). Do not touch `http.ts` 401 handling.

## 4. Verification

Prerequisites: `cd frontend; npm run build` (or `npx tsc --noEmit`) passes, `npm run dev` on :3000, API on :8000. The API is slow (~10 s per request), so wait on events and not on fixed delays.

Playwright script (reuse `.agents/tasks/guest-live-exchange/pw/` which has package.json and node_modules). Write `.agents/tasks/guest-me-refetch/pw/me-check.mjs`:
1. `chromium.launch({headless:true})`, `newContext()` (clean, no cookies or storage), `newPage()`.
2. Log requests: `page.on('request', r => /\/api\/v1\/me$/.test(r.url().split('?')[0]) && log('me'))`, and a separate log for `/quote|estimate|min-amount|currencies`.
3. Before navigation, `page.addInitScript` installs a `MutationObserver`. After load, tag the widget root (the guest wizard container inside `AuthCheck`'s right column) with `window.__w = el; el.dataset.probe='1'`. Detect remount if `document.querySelector('[data-probe]') !== window.__w` or the node is no longer connected. Also record whether `HeroSkeleton` (`.animate-pulse` in the hero) reappears after first settle.
4. `goto('http://localhost:3000/', {waitUntil:'domcontentloaded'})`, then wait for the guest widget to appear and the first `/me` response (status 401).
5. For ~60 s, every 10 s dispatch `window.dispatchEvent(new Event('blur'))`, `document.dispatchEvent(new Event('visibilitychange'))` with `visibilityState` overridden to `hidden` then `visible`, then `window.dispatchEvent(new Event('focus'))`. Also `context.setOffline(true)` then `false` once for the reconnect case. Also open a second page in the context and `bringToFront()` back to the first.
6. Assert and print: number of `/me` requests, widget node still connected and identical, skeleton did not reappear, no quote or estimate requests were caused by these events (only by typing an amount).

Pass criteria, run **before** the fix (expect >1 `/me` and widget remount, to prove RC1) and **after**:
- `/me` requests <= 1 per page load (2 only if StrictMode double-invoke, which must show no skeleton or widget replacement).
- Widget node never replaced. Skeleton never reappears.
- After typing an amount, the estimate request fires once per debounced change, and countdown or quote expiry refresh still works.
- Logged-in check: log in (with a test user from the prior task's notes), reload, confirm one `/me`, the user shown in `LoggedInWizard`, then log out and confirm the guest layout and a redirect to `/auth`. Log in again and confirm `/me` re-resolves with the user (no stale `null`).
- Also load `/terms` (LandingNav only) as a guest and confirm one `/me`.

Also run: `npx tsc --noEmit` and `npm run lint` in `frontend/`; the Jest tests if any touch `AuthCheck` or the hooks (`npm test`).
