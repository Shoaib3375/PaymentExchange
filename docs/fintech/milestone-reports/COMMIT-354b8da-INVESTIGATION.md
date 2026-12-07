# Commit 354b8da Investigation

**NO CHANGE was made to the protected module.** This was a read-only investigation. `ExchangeRequestController`, Guest Exchange code, and commit `354b8da` were not edited, reverted, or amended.

## Classification: NOT guest-affecting (with one indirect-visibility note)

No guest route, guest controller, guest table, `GuestLiveOrder` behavior, provider integration, or guest response contract is touched. The one overlap is that "convert to account" guests own `ExchangeRequest` rows reachable from the authenticated endpoint the commit changed. That overlap is read-only and opt-in (see Evidence 3).

## Commit facts

- SHA: `354b8da9bb00e967455930837b2b9a4d856b3c40`
- Author: Shoaib3375 <mestabd60@gmail.com>
- Author/commit date as recorded: Sat Dec 5 01:45:35 2026 +0600 (the date is later than many other repo dates; it is recorded as-is and not corrected)
- Subject: `fix: user dashboard status counts, per-currency balances, tests, lint config`
- Contained only in branch `fintechEngineeringIntegration`. Pre-close-out HEAD: `6f701b01099fd6dbf10d11aebfebcaa6bf1fc580` (saved in `.agents/tasks/fintech-m00/closeout-base-sha.txt`).
- 13 files, +340/-33. Only one backend production file: `app/Http/Controllers/Api/ExchangeRequestController.php` (+4 lines). The rest is frontend (dashboard, transactions, StatusStamp, format helpers, eslint config), frontend tests, a task report, and one new backend test `tests/Feature/ExchangeRequestIndexTest.php`.
- `git diff 354b8da HEAD` for the controller shows no later changes. The controller is currently identical to the commit's version.

## Exact before/after behavior (`ExchangeRequestController::index`)

Before: `GET /api/.../exchange-requests` returned the caller's own requests (`where user_id = auth user`), newest first, paginated. Any `?status=` parameter was ignored.

After: the same query, plus an optional filter. If `strtolower(?status)` is one of `pending, approved, completed, rejected` (strict match), it adds `where status = <value>`. Any other value, or no parameter, adds no filter.

- With no `status` parameter, the result is identical to before.
- Query is parameterized by Eloquent. The value is allow-listed, so there is no injection surface.
- Response shape (`ExchangeRequestResource::collection(...)`) is unchanged.
- No write path changed. `store`, `show`, and the admin controller are untouched.

## Evidence

1. **Routes and middleware.** `routes/api.php` registers `GET exchange-requests` (line ~204) inside `Route::middleware('auth:sanctum')`. Guest routes are separate: `guest/exchange*` (`GuestExchangeController`, throttle `guest-exchange`) and `guest/orders*` (`GuestOrderController`). `ExchangeRequestController` is not referenced from either guest group. Anonymous callers get 401 on `index`; `$request->user()->id` is always a real user.
2. **Guest rows with no account.** `GuestExchangeController::store` creates an `ExchangeRequest` with `user_id = $convertedUserId`, which is `null` unless the guest asked for an account. `index` filters `user_id = <auth id>`, so null-user guest rows are never returned.
3. **Guests who chose an account.** When `wantsAccount` is true, a `User` is created and the `ExchangeRequest` row has `user_id` set and `status = 'pending'`. After that user logs in, those rows appear in their `index` list, as they did before the commit. The commit only lets that user narrow the list by status. It does not add rows, fields, or write access. The resource's `guest_exchange` block only renders if the `guestExchange` relation is loaded; `index` loads only `fromCurrency` and `toCurrency`, so guest data is not exposed here (unchanged by the commit).
4. **Status vocabulary.** Guest-created rows use `'pending'`, and `ExchangeService` writes `pending/approved/rejected/completed`, so the allow-list matches the backend values already in use.
5. **Guest tests.** `tests/Feature/GuestLiveOrderTest.php` and `tests/Feature/Ledger/GuestRegressionTest.php` do not reference `exchange-requests` or this controller, so no guest test covers this change. `tests/Feature/ExchangeRequestIndexTest.php` (added by the commit, 4 tests) covers auth required, own-requests-only, case-insensitive filter, and unknown-value ignored. It has no guest-linked fixture.
6. **Financial behavior.** None changed. The edit is a read-only `SELECT` filter. No ledger, wallet, fee, rate, reservation, or status transition code was modified. The frontend change replaces a summed "USD equiv." display with per-currency balances using string formatting, which is display only.
7. **Provider integrations.** None touched.

## Risk

- Guest-affecting: none found.
- Low: a converted-guest user's `?status=` filtering now works. This is additive and opt-in.
- Low (process): the commit mixes a protected-file edit with frontend work, and the task report notes the full backend suite count was not captured. Guest regression tests were not shown to have been run for this commit.
- Coverage gap: no test pairs the status filter with a guest-linked `ExchangeRequest` (`guest_exchange_id` set, `user_id` set).

## Options

1. **Keep (recommended).** Behavior is additive and not guest-affecting. Optionally run `GuestLiveOrderTest` and `GuestRegressionTest` plus `ExchangeRequestIndexTest` to confirm.
2. **Revert.** Would break the Transactions page status chips and the dashboard counts, which were fixed together with this change. Not recommended. Any revert touches a protected module and **REQUIRES EXPLICIT WRITTEN OWNER APPROVAL**.
3. **Ask owner.** Request written confirmation to keep, and approval to add a guest-linked test for the filter. Adding that test would not change the controller, but any controller edit **REQUIRES EXPLICIT WRITTEN OWNER APPROVAL**.

**NO CHANGE was made to the protected module.**
