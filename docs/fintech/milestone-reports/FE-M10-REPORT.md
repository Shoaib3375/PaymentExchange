# FE-M10 Milestone Report: Financial Reports and Operations Dashboard

**Completed:** 2027-01-13
**Branch:** `fintechEngineeringIntegration`
**Commits:** `28e64a5` (backend), `1f6216b` (frontend pages), plus the final FE-M10 commit (tests, docs, wallet detail fix)

---

## 1. Milestone Overview

FE-M10 adds read-only finance and operations dashboards to the Next.js admin area, backed by nine new read-only admin API endpoints. It does not post to the ledger, move funds, or change any existing endpoint. Feature flags are unchanged.

## 2. Scope Summary (what was built)

- Finance dashboard: customer liabilities, custody assets, available vs reserved, fee revenue and outstanding settlements, each per asset and never summed across assets.
- Ledger explorer: accounts, journals (with entry detail modal) and trial balance with an optional as-of date.
- Wallet operations: search and detail link on the wallets list, plus a wallet detail page with holds and transactions tabs.
- Reconciliation operations: M08 engine dashboard (open cases by severity, recent runs) and a discrepancy queue with escalate and resolve actions.
- Governance dashboard: approval counters, emergency overrides, pending and history tabs, permission change log.

## 3. Backend Endpoints Added

All are `GET`, under `/api/v1/admin`, inside the existing `auth:sanctum` + `admin` + `throttle:admin` group.

| Endpoint | Controller |
|---|---|
| `/finance/summary` | `Admin\FinanceDashboardController` |
| `/ledger/accounts` | `Admin\LedgerBrowseController` |
| `/ledger/accounts/{id}` | `Admin\LedgerBrowseController` |
| `/ledger/journals` | `Admin\LedgerBrowseController` |
| `/ledger/journals/{id}` | `Admin\LedgerBrowseController` |
| `/ledger/trial-balance` | `Admin\LedgerBrowseController` |
| `/wallets/{wallet}/holds` | `Admin\WalletHoldsController` |
| `/wallets/{wallet}/transactions` | `Admin\WalletHoldsController` |
| `/governance/summary` | `Admin\GovernanceSummaryController` |

The reconciliation dashboard reuses the existing M08 route `GET /admin/reconciliation-engine/dashboard` (the spec path `/admin/reconciliation/dashboard` does not exist).

## 4. Frontend Pages/Components Added

| Route | File |
|---|---|
| `/admin/finance` | `frontend/app/(admin)/admin/finance/page.tsx` |
| `/admin/ledger` | `frontend/app/(admin)/admin/ledger/page.tsx` |
| `/admin/wallets/[id]` | `frontend/app/(admin)/admin/wallets/[id]/page.tsx` |
| `/admin/reconciliation-ops` | `frontend/app/(admin)/admin/reconciliation-ops/page.tsx` |
| `/admin/governance` | `frontend/app/(admin)/admin/governance/page.tsx` |

Sidebar: four new entries in `ADMIN_NAV` (Recon Operations, Finance, Ledger, Governance).

## 5. Files Changed (complete list)

Backend (commit `28e64a5`):
- `app/Http/Controllers/Admin/FinanceDashboardController.php` (new)
- `app/Http/Controllers/Admin/LedgerBrowseController.php` (new)
- `app/Http/Controllers/Admin/WalletHoldsController.php` (new)
- `app/Http/Controllers/Admin/GovernanceSummaryController.php` (new)
- `routes/api.php` (9 routes added)
- `tests/Feature/Admin/FinanceSummaryTest.php`, `LedgerTrialBalanceTest.php`, `WalletHoldsTest.php`, `GovernanceSummaryTest.php` (new)

Frontend (commit `1f6216b` and final commit):
- The five new pages listed in section 4
- `frontend/app/(admin)/layout.tsx` (nav entries and slice indices)
- `frontend/app/(admin)/admin/wallets/page.tsx` (search, detail link, `parseFloat().toLocaleString()` removed from balance)
- `frontend/lib/api/admin/index.ts` (five new API objects)
- `frontend/__tests__/AdminM10Pages.test.tsx` (new, final commit)
- `frontend/app/(admin)/admin/wallets/[id]/page.tsx` (final commit: see below)

Docs and notes:
- `docs/fintech/FINTECH_IMPLEMENTATION_ROADMAP.md` (FE-M10 status added)
- `docs/fintech/milestone-reports/FE-M10-REPORT.md` (this file)
- `.agents/tasks/fintech-m00/m10-baseline.md`, `m10-backend-notes.md`, `m10-frontend-notes.md`, `m10-test-results.txt`, `m10-impl-summary.md`

**Fix found while writing tests:** the wallet detail page called React's `use(params)` on a Promise. The project runs React 18.3.1 and Next 14.2.5, where `use` is not exported and `params` is a plain object, so the page would have thrown at render. It now reads `params.id` directly.

## 6. Files NOT Changed (Guest Exchange)

Guest Exchange files found in the repository, none modified by FE-M10:
- `app/Http/Controllers/Api/Guest/GuestExchangeController.php`
- `app/Http/Controllers/Api/Guest/GuestOrderController.php`
- `app/Http/Resources/GuestExchangeResource.php`
- `app/Models/GuestExchange.php`
- `app/Services/GuestLimitService.php`
- `app/Jobs/ExpireGuestAccount.php`
- `app/Exceptions/Fintech/GuestExchangeHoldException.php`
- `app/Domain/Ledger/Exceptions/GuestFlowNotPostableException.php`
- `database/migrations/2026_11_20_000001_add_guest_support_to_orders_table.php`
- `frontend/app/(marketing)/GuestExchangeWizard.tsx`
- `frontend/lib/guestOrderStore.ts`
- `frontend/lib/hooks/useGuestOrder.ts`
- `tests/Feature/GuestLiveOrderTest.php`, `tests/Feature/Ledger/GuestRegressionTest.php`

## 7. Database Changes

None. No migrations were added; all endpoints read existing tables.

## 8. Test Results

| | Passed | Failed | Skipped |
|---|---|---|---|
| Baseline (FE-M09 final) | 917 | 0 | 1 |
| Final (`php artisan test`, 6393 assertions, 684 s) | 941 | 0 | 1 |

24 new backend tests, no regressions. The skipped test is `ProviderExecutionGuardTest`, which was already skipped before FE-M10 and waits for governance activation. Full output: `.agents/tasks/fintech-m00/m10-test-results.txt`.

## 9. Frontend Test Status

Jest and Testing Library are configured (`frontend/jest.config.ts`). Added `frontend/__tests__/AdminM10Pages.test.tsx` with 15 tests: render, loading and error states for each of the five pages, with the API module mocked.

Full frontend run: 87 tests, 82 passed, 5 failed. All 5 failures are in `__tests__/CurrencyPicker.test.tsx`, a file and component FE-M10 did not touch. NEEDS_VERIFICATION: confirm those failures exist on the parent commit; they were not investigated here. `npx tsc --noEmit` exits 0.

## 10. Financial Value Safety

The five new pages and the edited wallets list render money fields as the raw strings returned by the API. A search of those files finds no `Number()`, `parseFloat()` or `toFixed()`. The only `toLocaleString()` calls format dates. Backend totals are decimal strings produced with bcmath or `number_format`, with no cross-asset summation.

Not fixed (out of the FE-M10 task as delivered): `frontend/app/(admin)/admin/dashboard/page.tsx` line 41 still uses `Number(stats.total_volume_usd).toLocaleString()`.

## 11. Package.json Changes

None.

## 12. Known Limitations / Out of Scope

- `decimal.js` (roadmap Q7) was not added; the legacy dashboard `Number()` call remains.
- The `localStorage` token fallback in `lib/api/http.ts` remains.
- `middleware.ts` still checks cookie presence only, with no server-side token validation.
- Resolve and manage buttons show to all admins because `authStore` exposes only `isAdmin`. The backend enforces `can:resolve-reconciliation-case`.
- Ledger and holds endpoints return Laravel's flat paginator JSON, not a `{data, meta, links}` envelope.
- Wallet detail `reserved` and `available` depend on the API returning them; null renders as empty.
- Pages were checked with mocked API tests and `tsc`, not in a live browser against seeded data.
- Backend log noise: `DbReplicaLogger` reports `App\Http\Middleware\CacheService` not found during tests. It is pre-existing and does not fail tests.

## 13. Production Activation Gate

Before going live:
1. Owner approval of FE-M10 in writing, after review of the new endpoints and pages.
2. Governance gate active: FE-M09 flags remain shadow by default, so enabling them is a separate owner decision. Confirm roles and permissions are mapped to named people.
3. Confirm the admin account used for review has the `admin` gate and, for reconciliation, `view-reconciliation`.
4. Load check of `finance/summary` and `ledger/trial-balance` against production-size data, since they aggregate ledger postings.
5. Browser smoke test of all five pages with real data.
6. Decide the open items in section 14 that affect finance reporting accuracy.

No new feature flags were introduced by FE-M10.

## 14. Decisions Needed Before FE-M11

- Q7: adopt `decimal.js` and remove the legacy dashboard `Number()` use, or accept it.
- Whether to remove the `localStorage` token fallback now, and when to add token validation in `middleware.ts`.
- Whether to expose granular permissions to the frontend so buttons can be hidden per permission.
- Whether the flat paginator shape is acceptable or should move to a resource envelope.
- Whether the five CurrencyPicker test failures should be fixed in a separate task.

## 15. Guest Exchange Untouched Confirmation

Guest Exchange was not modified by FE-M10. None of the files listed in section 6 appear in the FE-M10 diffs, and no migration, route or test touching Guest Exchange was added or changed.

## 16. Next Milestone Recommendation

Proceed to FE-M11 (AGIO financial investigation integration, non-authoritative) once the section 14 decisions are made. Before that, resolve the CurrencyPicker failures and the legacy dashboard `Number()` call so the frontend suite is green and money display is consistent.
