# Implementation Plan: user dashboard fixes

Environment: Windows/PowerShell. Frontend commands run in `e:\laravel\payments\PaymentExchange\frontend`. Backend tests run in the container: `docker exec payment-exchange-app sh -c "cd /app && php artisan test --filter=<Name>"` (DB host `db` is only reachable there; do not run two test processes at once, see item 4b). No dev servers.

Baseline measured while planning:
- `npx jest`: only `__tests__/CurrencyPicker.test.tsx` fails (5 of 12 tests).
- Full backend suite in the container, run alone: **1074 passed, 1 skipped, 0 failed** (1046 s). The "1 failing backend test" from the report is not reproducible when the suite runs alone.

## Decisions

### D1. Canonical status = lowercase (what the backend already stores)
Evidence (read, not assumed):
- Backend writes and compares lowercase: `app/Services/ExchangeService.php` (`'pending'` at create, `approve()` requires `'pending'`, `reject()` allows `['pending','approved']`, `complete()` requires `'approved'`), `app/Services/ReferralService.php:227` (`where('status','completed')`), admin `Api/Admin/ExchangeRequestController.php:22-23` (`where('status', $status)`), `ReportController` (groups by raw status). `ExchangeRequestResource` returns `status` unchanged. Admin pages (`transactions`, `withdraw-requests`, etc.) already use lowercase.
- Changing the backend to Capitalized would touch the state machine, referrals, reports and existing data. Changing the frontend is a few lines. Fix at the frontend/type layer.

Every status comparison/consumer site for exchange requests (the only ones that need change):
1. `frontend/app/(app)/dashboard/page.tsx` lines 29-30: `=== 'Pending'` / `=== 'Completed'` -> `'pending'` / `'completed'`.
2. `frontend/lib/types.ts:71` `ExchangeRequest.status`: `'Pending'|'Approved'|'Completed'|'Rejected'` -> `'pending'|'approved'|'completed'|'rejected'`. (Do NOT change `User.kyc_status` line 12 or `KycDocument.status` line 419: those are separate, capitalized-by-design values used by the KYC page and `UserResource`; verify `UserResource`/KYC docs output before touching, default is leave alone.)
3. `frontend/components/shared/StatusStamp.tsx`: `COLOR` keys are Capitalized, so lowercase backend values render grey (`text-muted`) in the dashboard and transactions tables. Make the lookup case-insensitive (normalize the key to lowercase, keep keys lowercase) and keep displaying the received text. Existing `__tests__/StatusStamp.test.tsx` passes Capitalized inputs and must still pass.
4. `frontend/app/(app)/transactions/page.tsx:150` `STATUSES = ['', 'Pending', ...]`: these are sent as `?status=` and compared with the active button. Change values to lowercase, show a capitalized label.
5. Backend `app/Http/Controllers/Api/ExchangeRequestController.php@index` ignores `status` entirely, so the transactions filter chips have never worked. Add `->when(in_array($s = strtolower((string)$request->query('status')), ['pending','approved','completed','rejected'], true), fn($q) => $q->where('status', $s))`. Small, direct dependency of the transactions page and makes item 4 above meaningful.

Not changed: order statuses (`Order.status`, already lowercase, dashboard/transactions order logic correct), subscription/withdraw/deposit statuses (already lowercase).

### D2. Balance card: per-currency breakdown, no "USD equiv." (recommendation)
**Recommendation: show per-currency balances (no summed total, no USD label). Do not convert to USD.**

Evidence about rate sources:
- Only rate fields are `currencies.rate_to_base` and `currencies.conversion_rate` (decimal:8, `app/Models/Currency.php`). `FeeCalculator` treats `conversion_rate` as "USD per 1 unit".
- Live currency sync jobs seed `1.00000000` for many assets: `SyncFixedFloatCurrencies.php:103-104`, `SyncChangellyCurrencies.php:101-102`, `SyncSimpleSwapCurrencies` (`seedRateFromSibling` returns `1.00000000` when no sibling). `SyncExchangePairs` itself treats `conversion_rate == 1` as a stale default. `ExchangeRateService` updates only some currencies and classic stablecoins/fiat are admin-set manually.
- `ExchangeRateService` has no "get USD value of a wallet" method and `GET /wallets` / `WalletResource` expose no USD value, so a conversion would need a new backend endpoint plus a staleness policy. A wrong USD total for a money figure is worse than none. Default rule from the task applies: rates are not reliably available -> per-currency breakdown.
- Money handling: balances arrive as decimal strings (`WalletResource.balance`, 8 decimals). The frontend has no decimal library and the plan adds none: the card must not parse or sum. Format by string manipulation only.

Implementation (dashboard/page.tsx):
- Remove `totalUsd`, `parseFloat`, `toLocaleString`, `BalanceDigits`'s "dollars" aria-label and the `USD equiv.` stamp.
- Card title "Wallet Balances". List wallets (those with balance > 0 first by string comparison on a normalized decimal, otherwise API order; limit display to top 4 with "+N more" linking to `/wallets`), each row: currency code + balance string via a new pure helper `formatDecimalString(balance: string)` in `frontend/lib/format.ts` (create if absent; check `frontend/lib` first): insert thousands separators into the integer part, trim trailing zeros but keep at least 2 decimals, never converts to Number. Empty state: "No wallets yet." with link to `/wallets`.
- Keep the `Available Wallets` card as is.

### D3. "▲ 3.2% this month": remove
No data source exists: `GET /wallets` returns only current balances, wallet transactions are not aggregated, and a % change of a multi-currency balance would need the same missing conversion. Delete the `<p>` line. No placeholder.

### D4. Failing tests: verdicts

CurrencyPicker (`frontend/__tests__/CurrencyPicker.test.tsx` vs `frontend/components/shared/CurrencyPicker.tsx`; component was reworked in commits `c4d6c81`/`d31eedf`, test was not updated). All five are **outdated tests**, the component behaves correctly:
1. `opens dropdown on button click` (line 34/96 area): expects placeholder `Search…`; component placeholder is `Name, ticker…` (component line ~205). Outdated test.
2. `filters by search query`: same placeholder. The component filter (code/name includes query, ranked) works. Outdated test.
3. `filters by coins category`: expects a tab labelled `Coins`; tabs are now `All / Crypto / Stable / Fiat` (`TYPE_TABS`, key `crypto`, filters `c.type === 'crypto'`). Update to click `Crypto`; assertions (Bitcoin shown, US Dollar hidden) remain valid.
4. `shows empty message when no currencies match`: same placeholder; message `No currencies match.` still exists.
5. `closes dropdown on outside click`: same placeholder (first assertion fails).
Fix: replace `Search…` with `Name, ticker…` and `Coins` with `Crypto` (use a constant at the top of the test). Strengthen, do not weaken: also assert the "closed by default" and "closes after select" tests with the real placeholder (they currently pass vacuously because `queryBy…('Search…')` is always null). Add one test that Stable tab hides Bitcoin (guards the crypto/stablecoin split). Do not edit the component.

Backend (1 failing): `Tests\Unit\OrderServiceTest > create order from a…` (from the report) failed with Postgres deadlock `40P01` on `currencies_code_unique` at `tests/TestCase.php:122`, caused by another process using the same `paymentexchange_test` DB at the same time. Re-run alone: pass; full suite alone: 1074 passed, 0 failed. Verdict: **neither a product bug nor an outdated test; test-environment contention (flaky when two runs overlap)**. No code change. Mitigation in report: run one test process at a time. Optional (only if cheap, otherwise just report): in `tests/TestCase.php` near line 122 look for a `firstOrCreate`/insert of currency rows that could use `updateOrInsert`; do not change if it needs refactoring.

## Ordered steps

- [ ] 1. Status canonicalization (frontend types, dashboard counts, StatusStamp, transactions filter) and backend `status` filter.
      Files: `frontend/lib/types.ts`, `frontend/app/(app)/dashboard/page.tsx`, `frontend/components/shared/StatusStamp.tsx`, `frontend/app/(app)/transactions/page.tsx`, `app/Http/Controllers/Api/ExchangeRequestController.php`.
      Extract the count logic into an exported pure helper in `frontend/lib/format.ts` or keep inline; the dashboard page test (item 3) covers it.
      Verify: `npx tsc --noEmit` exit 0; `npx jest __tests__/StatusStamp.test.tsx` passes (extend it with lowercase cases `pending`->`text-gold`, `completed`->`text-emerald`, `rejected`->`text-brick`).

- [ ] 2. Backend feature test for the user exchange-requests list.
      File: new `tests/Feature/ExchangeRequestIndexTest.php` (copy the setup/auth style of an existing feature test such as `tests/Feature/Investigation/InvestigationEndpointsTest.php` and `tests/TestCase.php` helpers for creating users and currencies). Cases: returns only the authenticated user's requests; `status` is returned lowercase (`pending`); `?status=pending` filters, `?status=Pending` is treated the same; unknown status value is ignored; 401 when unauthenticated.
      Verify: `docker exec payment-exchange-app sh -c "cd /app && php artisan test --filter=ExchangeRequestIndexTest"` passes.

- [ ] 3. Balance card + remove fake trend + dashboard page test.
      Files: `frontend/app/(app)/dashboard/page.tsx`, `frontend/lib/format.ts` (new `formatDecimalString`), new `frontend/__tests__/format.test.ts`, new `frontend/__tests__/DashboardPage.test.tsx`.
      `format.test.ts`: `'1234.50000000'`->`'1,234.50'`, `'0.00012345'`->`'0.00012345'`, `'0'`/`''`/undefined->`'0.00'`, 18+ digit integer part stays exact (no Number conversion).
      `DashboardPage.test.tsx`: `jest.mock('@/lib/hooks')` and `@/lib/stores/authStore`, `next/link` works under jest-environment-jsdom (check `jest.config.ts`/`jest.setup.ts` for existing mock patterns first). Cases: exchanges `[pending, pending, completed]` (lowercase) -> Pending card shows 2, Completed card shows 1; wallets BTC `0.5` + USDT `1000.00000000` render two separate lines and no text matching `/USD equiv/i`, no `3.2%`, no `▲`; empty wallets shows empty state.
      Verify: `npx jest __tests__/format.test.ts __tests__/DashboardPage.test.tsx` pass; `npx tsc --noEmit` exit 0.

- [ ] 4. Fix CurrencyPicker tests (item D4).
      File: `frontend/__tests__/CurrencyPicker.test.tsx` only.
      Verify: `npx jest __tests__/CurrencyPicker.test.tsx` -> 12+ tests, all pass.
      4b. Backend flaky test: no code change; confirm with `docker exec payment-exchange-app sh -c "cd /app && php artisan test --filter=OrderServiceTest"` (13 pass) and record the contention explanation.

- [ ] 5. Get lint running and report.
      Cause: no ESLint config in `frontend/`, so `next lint` prompts interactively and hangs. `eslint ^8` and `eslint-config-next 14.2.5` are already in devDependencies (confirm with `Test-Path node_modules/.bin/eslint`; if missing run `npm ci` or `npm install` in `frontend/`, which is allowed since it only restores declared deps).
      Create `frontend/.eslintrc.json` with `{ "extends": "next/core-web-vitals" }`.
      Run non-interactively with a timeout: `$env:CI='1'; npx next lint --no-cache` (tool timeout 300000 ms), then `npx eslint "app/(app)/dashboard" components/shared/StatusStamp.tsx "app/(app)/transactions" lib/format.ts __tests__` for touched files. Fix lint errors only in files touched by this task; report the total project error/warning counts and top rules without fixing the rest. If the config makes `next build` fail on existing lint errors, note it in the report (do not run `next build`).
      Verify: lint command exits with a normal result (0 or a rule report) and does not hang; touched files have no errors.

- [ ] 6. Final verification and report.
      Run `npx tsc --noEmit`, `npx jest` (all 10+ suites green), and `docker exec payment-exchange-app sh -c "cd /app && php artisan test --filter=ExchangeRequestIndexTest"`. Run the full backend suite only once at the end (about 17 minutes, nothing else using the test DB) if time allows.
      Final report must state: canonical status decision (lowercase) and sites changed, D2 decision with the rate-source evidence, D3 removal, the 6 test verdicts (5 outdated tests; 1 flaky DB contention), lint results, and that nothing in `agio-*` or unrelated files was touched. Commit locally, never push; stage files by name.

## Out of scope (mention in report only)
Report items M2 (GET /wallets/{currency} creates rows), L1-L6 other than those listed, dashboard error states, order counts capped at 20, missing `CacheService` import in the DB replica middleware.
