# Report: guest `/api/v1/me` re-fetched, quote area reloads

First iteration (no `review.json` existed). Changes are uncommitted, as instructed.

## Root cause

A guest's `GET /api/v1/me` returns 401, so the shared `['me']` React Query query ends in `status: 'error'` with `data === undefined`. Two observers use that key on the landing page: `LandingNav` (via `useProfile()`) and `AuthCheck` (its own `useQuery`). Both used the defaults `refetchOnWindowFocus`, `refetchOnReconnect` and `retryOnMount`, which are all `true`. A failed query with no data is always stale, so every window focus, tab return or reconnect, and every remount of an observer, started a new `/me`.

When a fetch starts on a query with `data === undefined`, query-core v5 resets it to `status: 'pending'`. `AuthCheck` rendered `if (!mounted || profileQuery.isPending) return <HeroSkeleton />`. Each refetch therefore swapped the guest hero, including the quote widget passed in as `guestContent`, for the skeleton, then back after the ~10 s 401. The widget unmounted and remounted, losing its state and re-requesting `min-amount`. That is the "quote area reloads again and again" the user saw.

The 401 interceptor in `http.ts` and the zustand store were not involved.

## Fix (frontend only, 3 files)

- `frontend/lib/hooks/index.ts` (`useProfile`)
  - `refetchOnWindowFocus`, `refetchOnReconnect` and `retryOnMount` are now functions that return `false` only when the cached result is a 401. A guest's 401 is treated as settled and is never refetched. Logged-in users and non-401 errors keep the previous behavior.
  - Added an optional `{ enabled }` argument, default `true`, so the existing callers are unchanged.
  - The 401 stays an error (`isError` stays true). `(app)/layout.tsx` and `(admin)/layout.tsx` rely on that to redirect guests to `/auth`.
- `frontend/app/(marketing)/AuthCheck.tsx`
  - Uses `useProfile({ enabled: mounted })` instead of its own duplicate `['me']` query, so there is one set of options per key.
  - Added a `settledRef`: once the first check settles, the hero never swaps back to `HeroSkeleton`, so the quote widget can't be unmounted by a later auth refetch.
- `frontend/app/(auth)/auth/page.tsx`
  - After a successful login and after a successful 2FA verify, calls `qc.removeQueries({ queryKey: ['me'] })` before `router.push`. Without this, the cached guest 401, which is no longer retried on mount, would make the `(app)` layout redirect a just-logged-in user back to `/auth`.
  - Registration needed no change: it returns to the login view, and that login runs the code above.

Not changed: quote and estimate polling, the countdown and expiry code in `QuoteExchangeWizard.tsx`, `http.ts`, `providers.tsx`, and `useLogout`.

Full diff: `fix.patch` in this folder.

### Discarded first version

I first made the `/me` 401 resolve to `null`. Testing showed this would stop `(app)/layout.tsx` and `(admin)/layout.tsx` from redirecting guests, because they check `isError` with a 401. I replaced it with the version above. Its runs are kept as `superseded-v1-null-*` for the record. They are not evidence for the final code.

## Verification (real execution, Playwright headless Chromium, `playwright-core` from `guest-live-exchange/pw`)

All scripts are in `pw/`. Each run uses a fresh browser context (no cookies or storage) against `http://localhost:3000`. API requests took 10–60 s each during the runs.

### Environment note: HMR did not pick up edits

The bind-mounted `next dev` did not recompile after my edits. A runtime check showed the browser still running the original `AuthCheck` queryFn with `refetchOnReconnect: true`. Because of that, runs I had labelled "after" were measuring the original code. They are kept as `before-run2..5-staleHMR-*.json`, and they are valid repeat "before" measurements. From then on I ran `docker restart payment-exchange-frontend` after every code change and checked the served file (`grep -c unlessGuest` in the container) before measuring.

### Guest /me count and widget remount: `pw/me-check.mjs`

The script loads `/` and tags the widget wrapper (`div.w-full` holding the amount input). A MutationObserver logs node replacement and the skeleton reappearing. The script then runs 6 cycles, 10 s apart, of blur, visibilitychange (hidden then visible) and focus. Cycle 3 adds an offline/online toggle and cycle 5 switches to a second tab and back. It waits 12 s at the end.

| | /me requests | widget node replaced | skeleton shown after first render | min-amount requests |
|---|---|---|---|---|
| Before (`before-me-check.json`, original code) | **2** (2nd at the reconnect) | **1** | **1** | 2 (the remount re-requested it) |
| After (`after-me-check.json`) | **1** | **0** | **0** | 1 |

The earlier before-runs (`before-run1`, `before-run2..5-staleHMR`) all show 2 /me requests and a replacement.

### Focus and reconnect via React Query's own handlers: `pw/focus-direct.mjs`

The synthetic DOM focus events in headless Chromium did not trigger React Query's focus refetch, even on the original code. So this script finds the live QueryClient through the React fiber and calls `queryCache.onFocus()` and `queryCache.onOnline()`, which is what `focusManager` and `onlineManager` call on a real tab focus or reconnect.

- Before (`before-focus-direct.txt`): `['me']` went from `error` to `pending/fetching`, a 2nd /me fired, and the widget node was replaced.
- After (`after-focus-direct.txt`): `['me']` stayed `error/idle` with status 401, there was 1 /me total, and the widget node was the same.

For this before-measurement I saved my diff to `fix.patch`, temporarily wrote the HEAD content into the 3 files, restarted the frontend, ran the script, then restored my edits. My first restore command failed (`Copy-Item` argument mistake), so I re-applied the edits by hand. The restored `git diff` is identical to `fix.patch` apart from line endings. tsc, lint, `focus-direct` and `me-check` were re-run on the restored code, and those are the after-results above.

`after-offline-debug.txt` (`pw/offline-debug.mjs`) is on the final code. It shows `['me']` with `status: error`, `errStatus: 401`, 2 observers, and no /me on an offline/online toggle.

### StrictMode

`next.config.mjs` does not set `reactStrictMode`. Every after-run recorded exactly 1 /me per load, so there was no dev double call to explain. React Query also dedupes in-flight fetches on the same key.

### Quote area still works: `pw/quote-flow.mjs` → `after-quote-flow.json`

The script types `0.05` and gets an estimate (200). It fires focus events, then clicks "Get live quote" (201). The countdown ticked "Rate locked for 110s" → "101s" across 9 s and 3 focus cycles, then reached "Quote expired". "Get a new quote" returned 201 and the timer reset to 110 s. The widget node was the same at the end, with 1 /me.

### Guest protected routes and /terms: `pw/guest-protected.mjs` → `after-guest-protected.json`

1. A guest loading `/dashboard` directly ends on `/auth` with 0 /me requests (middleware redirect).
2. A guest on `/` (1 /me) followed by a client-side `router.push('/dashboard')` ends on `/auth` using the cached 401, with 0 extra /me.
3. A guest on `/terms` (LandingNav only) with 3 focus cycles makes 1 /me.

### Logged-in flow: `pw/logged-in-flow.mjs` → `after-logged-in-flow.json`

This uses the seeded local user `customer@example.com` / `password123` from `database/seeders/DatabaseSeeder.php`. No user was created.

- **Phase A (same SPA session).** As a guest on `/`: 1 /me, guest layout. Client-side navigation to `/auth`, then login, landed on `/dashboard`, where 1 fresh /me returned the user. Client-side navigation back to `/`: 0 extra /me (served from cache), LoggedInWizard ("Dashboard →") and "Log out" shown.
- **Phase B.** A full reload of `/` while logged in: 1 /me and LoggedInWizard. After 3 focus cycles it was still 1 /me.
- **Phase C.** "Log out" redirected to `/auth`. Loading `/` afterwards: 1 /me (401), guest layout and "Log in" link shown. Phase C counts 2 requests. The extra one fires at the logout click. The existing `useLogout` runs `qc.clear()`, which makes the still-mounted LandingNav observer refetch, and the `window.location.href = '/auth'` redirect cuts it off with no response. That code is unchanged by this fix.

## tsc / lint (run in `e:/laravel/payments/PaymentExchange/frontend`, final code)

- `npx tsc --noEmit`: exit 0, no output (`tsc-after.txt`).
- `npm run lint`: exit 1 with **15 errors** (the known 15) and 43 warnings (`lint-after.txt`). No error or warning is in the 3 changed files.
- Jest: not run. No test covers `AuthCheck`, `useProfile` or the auth page.

## Files in this folder

- `pw/*.mjs`: measurement scripts.
- `before-*`, `after-*`: results.
- `superseded-v1-null-*`: discarded first version, not valid evidence.
- `pw/diag.mjs`: a one-off page-load diagnostic.
- `fix.patch`: the full diff.
- `git-status.txt`: full status output.

## `git -C e:/laravel/payments/PaymentExchange status --short`

The 45 lines are in `git-status.txt`. The frontend and evidence entries are:

```
 M frontend/app/(auth)/auth/page.tsx
 M frontend/app/(marketing)/AuthCheck.tsx
 M frontend/lib/hooks/index.ts
?? .agents/tasks/guest-me-refetch/
```

The other entries were already modified before this task and I did not touch them: `Dockerfile`, `docker-compose.yml`, files under `app/`, `bootstrap/`, `config/`, `routes/` and `tests/`, `docs/fintech/...`, and other `.agents/tasks/...` folders. Nothing was staged or committed.
