# User dashboard fix report (iteration 1)

## What changed
- **Status canonicalization (lowercase, matches backend).**
  - `frontend/lib/types.ts`: `ExchangeRequest.status` is now `'pending'|'approved'|'completed'|'rejected'`. `User.kyc_status` and `KycDocument.status` left alone.
  - `frontend/app/(app)/dashboard/page.tsx`: Pending/Completed counts compare to `'pending'`/`'completed'`.
  - `frontend/components/shared/StatusStamp.tsx`: color lookup is case-insensitive, displayed text unchanged.
  - `frontend/app/(app)/transactions/page.tsx`: filter values lowercase, labels capitalized.
  - `app/Http/Controllers/Api/ExchangeRequestController.php@index`: now honors `?status=` (case-insensitive, allow-listed; unknown values ignored). The filter chips never worked before.
- **Balance card (item 2).** Replaced the summed "USD equiv." total with a per-currency "Wallet Balances" list (funded wallets first, top 4, "+N more" link to `/wallets`, empty state with link). No conversion. Formatting uses new string-only helpers `formatDecimalString` and `isPositiveDecimal` in `frontend/lib/format.ts`; no `parseFloat`/`Number`.
- **Fake "▲ 3.2% this month" removed** (no data source exists).
- **Lint:** added `frontend/.eslintrc.json` (`next/core-web-vitals`).

## Decision for item 2 and why
Per-currency breakdown, no USD conversion. The only rate fields (`currencies.rate_to_base`, `conversion_rate`) are seeded as `1.00000000` by the FixedFloat, Changelly and SimpleSwap sync jobs, so they are not reliable for a USD value. There is also no endpoint exposing wallet USD value. A wrong money total is worse than none. Balances stay decimal strings end to end.

## Failing test verdicts
1. CurrencyPicker `opens dropdown on button click`: outdated test (placeholder is now `Name, ticker…`). Test updated.
2. `filters by search query`: outdated test, same placeholder.
3. `filters by coins category`: outdated test, tab is now `Crypto`. Test updated.
4. `shows empty message when no currencies match`: outdated test, same placeholder.
5. `closes dropdown on outside click`: outdated test, same placeholder.
   The component was not edited. "Closed by default" and "closes after select" assertions now use the real placeholder (they passed vacuously before). Added a test that the Stable tab hides Bitcoin.
6. Backend `OrderServiceTest` failure: not a product bug or outdated test. Per the plan, it was a Postgres deadlock (`40P01`) from two test processes sharing `paymentexchange_test`. No code change. Run one test process at a time.
   I did not re-run `OrderServiceTest` separately. See the backend results below.

## Tests added or updated
- `tests/Feature/ExchangeRequestIndexTest.php` (new, 4 tests): auth required, own requests only with lowercase status, status filter case-insensitive, unknown status ignored.
- `frontend/__tests__/format.test.ts` (new), `DashboardPage.test.tsx` (new, 4 tests: lowercase counts, separate wallet lines and no USD equiv/3.2%/▲, "+2 more", empty state), `StatusStamp.test.tsx` (lowercase cases added), `CurrencyPicker.test.tsx` (fixed and strengthened).

## Lint
- `npx next lint --no-cache` (CI=1) no longer hangs. It exits 1 on existing errors.
- Whole project (`npx eslint . --ext .ts,.tsx`): 156 files, **16 errors, 45 warnings**. Top rules: `@next/next/no-img-element` 30, `react/no-unescaped-entities` 15, `react-hooks/exhaustive-deps` 13, `jsx-a11y/role-supports-aria-props` 2, `react-hooks/rules-of-hooks` 1.
- Touched files (dashboard, transactions, StatusStamp, format.ts, `__tests__`): 0 errors, 0 warnings, exit 0.
- Other lint issues were not fixed (out of scope). Not run: `next build`; it may now fail on the 16 existing errors.

## Commands run and results
All frontend commands were run in `e:\laravel\payments\PaymentExchange\frontend`.
- `npx tsc --noEmit`: exit 0.
- `npx jest`: **12 suites passed, 116 tests passed, 0 failed.**
- `docker exec payment-exchange-app sh -c "cd /app && php artisan test --filter=ExchangeRequestIndexTest"`: **4 passed (11 assertions).**
- `docker exec payment-exchange-app sh -c "cd /app && php artisan test"` (full suite): finished in 788.82 s. **The pass/fail counts were not captured.** My output filter dropped the `Tests:` summary line, and a rerun failed because the Docker engine had stopped. The filtered output showed no `FAIL` lines, but that is not a confirmed count. Baseline before my changes was 1074 passed, 1 skipped, 0 failed. Please rerun once Docker is up to confirm: `docker exec payment-exchange-app sh -c "cd /app && php artisan test --no-ansi > /tmp/full.log 2>&1; grep -E 'Tests:|Duration' /tmp/full.log"`.

## Scope
Nothing in `agio-*` or unrelated files was touched. Out of scope and unchanged: wallet-show row creation, order counts capped at 20, dashboard error states, missing `CacheService` import in the DB replica middleware (visible in test logs).
