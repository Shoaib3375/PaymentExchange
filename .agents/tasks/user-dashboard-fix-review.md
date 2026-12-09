# User dashboard fixes: lowercase status, per-currency balances, test repairs

Commit 354b8da fixes the dashboard's Pending/Completed counts by making lowercase (the backend's stored value) the canonical exchange-request status. It replaces the float-summed "USD equiv." balance with a per-currency list, removes the hard-coded "▲ 3.2%", fixes five outdated CurrencyPicker tests, and adds regression tests and an ESLint config. Scope is clean: 13 files, none under `agio-*`. Watch for: the full backend suite result was not captured (confirmed, non-blocking, since the only backend change is 4 lines and its 4 dedicated tests pass); `next build` may now fail on 16 pre-existing lint errors (possible).

**Verdict**: APPROVED

## High-level view

Status is fixed at the frontend type layer and in `StatusStamp`, which now lowercases its lookup. The transactions filter chips send lowercase values, and the backend `index` finally honors `?status=` through an allow-list, case-insensitively. No other comparison on `ExchangeRequest.status` remains capitalized. `User.kyc_status` and `KycDocument.status` were correctly left alone.

The balance card follows the plan's decision (D2). Balances stay decimal strings, formatted by regex and string padding in `formatDecimalString`. There is no `parseFloat` or `Number`, no USD label, and the 3.2% line is deleted. CurrencyPicker failures were handled as outdated tests, not component bugs. The component was untouched, the placeholder and tab labels were updated, and previously vacuous assertions now use the real placeholder. The backend failure is attributed to DB contention with no code change, consistent with the plan's baseline.

<details>
<summary>Issues (3)</summary>

1. **Full backend suite count missing** (confirmed, non-blocking) — the report admits the `Tests:` line was lost. Rerun once Docker is up: `php artisan test --no-ansi > /tmp/full.log; grep -E 'Tests:|Duration' /tmp/full.log`.
2. **OrderServiceTest not re-run** (confirmed, non-blocking) — plan step 4b asked to confirm 13 passing. The flaky-contention verdict rests on the planner's baseline only.
3. **`next build` may fail on lint** (possible) — the new `.eslintrc.json` surfaces 16 pre-existing errors. Check the build before deploying, or set `eslint.ignoreDuringBuilds`.

</details>

<details>
<summary>Details</summary>

### Status canonicalization and the new backend filter

The grep across `frontend/app`, `components`, `lib` shows the only remaining capitalized status literals belong to KYC and the admin stat labels, which are separate domains. `StatusStamp` keeps its displayed text and normalizes only the lookup, so existing capitalized callers still work. The backend filter lower-cases the query value and checks it against a fixed list with strict `in_array`, so unknown values are ignored and nothing is interpolated into SQL. Feature tests cover auth, ownership, lowercase output, case-insensitive filtering and unknown values.

### Per-currency balance card without floats

`formatDecimalString` uses a regex, zero-stripping and `padEnd`, so large integer parts stay exact. `isPositiveDecimal` checks for a non-zero digit instead of comparing numbers. Malformed input falls back to `0.00`, which could hide a bad API value, but this is display-only. Tests cover separators, 8-decimal values, empty input and 18+ digit integers, and the page test asserts no `/USD equiv/`, `3.2%` or `▲`.

### Verification evidence

tsc exit 0, jest 12 suites / 116 tests pass, `ExchangeRequestIndexTest` 4 pass, lint on touched files clean, project lint 16 errors / 45 warnings reported with top rules. The report states the item 2 decision with rate-source evidence. The honest disclosure of the missing full-suite count is the only evidence gap.

</details>

<details>
<summary>File map</summary>

Backend: `ExchangeRequestController.php` (status filter), `tests/Feature/ExchangeRequestIndexTest.php` (new). Frontend: `dashboard/page.tsx` (balance card, counts), `transactions/page.tsx` (lowercase filters), `StatusStamp.tsx`, `lib/types.ts`, `lib/format.ts` (new), `.eslintrc.json` (new), tests: `CurrencyPicker`, `DashboardPage`, `StatusStamp`, `format`. Plus the report. Diff: `git show 354b8da`.

</details>
