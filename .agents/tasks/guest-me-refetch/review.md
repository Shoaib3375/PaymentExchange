# Guest /me refetch fix (frontend)

The change stops a guest's 401 on `GET /api/v1/me` from being refetched. It also stops the landing hero from swapping to its skeleton, which was remounting the quote widget. The work is a 3-file frontend diff. The coder's evidence supports the root cause and the fix. Watch for: a logged-in session that expires mid-session (possible, low impact). **Verdict**: APPROVED

## High-level view

The root cause holds up. A 401 leaves `['me']` in error with no data, which counts as stale. Focus, reconnect or an observer mount therefore refetches, and the refetch resets the query to `pending`. `AuthCheck` rendered the skeleton on `isPending`, so the quote widget unmounted and remounted. The before-run (`before-me-check.json`) shows 2 /me requests, 1 widget node replaced, 1 skeleton re-shown and a repeated min-amount request. `before-focus-direct.txt` shows the same flip to pending after the focus handler was triggered.

The fix has two layers. `useProfile` disables focus, reconnect and mount refetch only when the cached error is a 401. `AuthCheck` also reuses that hook and latches `settledRef`, so the skeleton cannot reappear after the first settle. The 401 stays an `isError` state, so the `(app)` and `(admin)` layouts still redirect guests. The login and 2FA success paths call `removeQueries(['me'])`, so a cached guest 401 cannot bounce a freshly logged-in user back to `/auth`.

## Issues (non-blocking)

1. **Mid-session expiry** (possible): a logged-in user whose `/me` refetch returns 401 is no longer refetched on focus. The app layouts should redirect on `isError`, but this path was not exercised. Consider a quick check later.
2. **Logout extra /me** (confirmed, pre-existing): `useLogout` calls `qc.clear()`, which fires one aborted /me. This code is unchanged and not part of this fix.

<details><summary>Details</summary>

## Criteria checks

(a) Root cause: supported by `before-me-check.json` and `before-focus-direct.txt`, plus four more before-runs, each showing 2 /me requests.

(b) After-fix: `after-me-check.json` shows 1 /me request (the 401), 0 replaced widget nodes, 0 skeleton re-shows and 1 min-amount request across 6 blur/visibility/focus cycles. The cycles included an offline toggle and a tab switch. `after-focus-direct.txt` uses React Query's own focus and online handlers, and the query stayed `error/idle`. StrictMode is not enabled in `next.config.mjs`, so there is no double call to justify.

(c) A 401 is treated as settled. The `retry` option already returned false for 401/403. The new `unlessGuest` option closes the focus, reconnect and mount paths. There is no redirect or refresh loop in the diff.

(d) Logged-in behavior: `logged-in-flow.json` records login, the fresh /me, the cached /me on client navigation back to `/`, a reload with 1 /me, and logout. The cached 401 is cleared on login by `removeQueries`.

(e) Quote polling and expiry: `quote-flow.json` shows the estimate, the quote, the countdown to expiry and a re-quote, with the widget node unchanged. `QuoteExchangeWizard.tsx` is untouched.

(f) Scope: the only changes this task owns are `frontend/app/(auth)/auth/page.tsx`, `frontend/app/(marketing)/AuthCheck.tsx` and `frontend/lib/hooks/index.ts`. Nothing is staged (`git diff --cached` is empty) and HEAD is unchanged. The Dockerfile, compose files, `app/`, `config/` and `tests/` modifications in `git status` also appear in the baseline `git-status.txt` and in the user's opening message about the Dockerfile. The report states they pre-date this task. I did not independently verify that none of those files changed during the task.

(g) `tsc-after.txt` is empty (exit 0 per the report). `lint-after.txt` records 15 errors, the known count, with none in the changed files. I did not re-run either.

</details>

<details><summary>Files</summary>

- `frontend/lib/hooks/index.ts`: guest-aware refetch options and an `enabled` argument for `useProfile`.
- `frontend/app/(marketing)/AuthCheck.tsx`: uses `useProfile`, plus `settledRef` so the skeleton shows only once.
- `frontend/app/(auth)/auth/page.tsx`: clears the cached `['me']` on login and on 2FA success.

Full diff: `fix.patch`.

</details>
