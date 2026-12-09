# FE-M10 admin finance, ledger, wallet-ops and governance dashboards (re-review of commit 932acaa)

Four read-only admin controllers (finance summary, ledger browser with trial balance, wallet holds/transactions, governance summary), nine routes under the `auth:sanctum` + `admin` + `throttle:admin` group, and five admin pages. The previous pass found frontend/backend field-name mismatches on the finance, governance and trial balance views. Commit 932acaa aligns the page types and rendering with the API (`*_by_asset` arrays with available/reserved merged by `asset_code`, `completed_approvals_today`, `emergency_overrides_last_30_days`, `permission_changes_last_7_days`, `items`/`total_debit`/`total_credit`) and drops the unsent `generated_at`. Spot-check of `FinanceSummaryTest` and `LedgerTrialBalanceTest`: 15 passed.

Watch for: (1) **possible** the frontend test fixtures are still hand-written, so future drift from the PHP responses would not be caught; (2) **possible** `custody_assets_by_asset` always reports `network: null`, so the page's network column is empty.

**Verdict**: APPROVED

## High-level view

Per-asset separation holds in every finance array, and no sum crosses asset codes. Money is computed with `bcadd`/`bcsub` on string SUM results and returned as strings. Available funds and reserved funds both use `amount - settled_amount` for PENDING/RESERVED/PARTIALLY_SETTLED holds, so partially settled holds are no longer overcounted.

Wallet holds are scoped with `where('wallet_id', $wallet->id)` through route model binding. Governance counts use PENDING/ESCALATED for pending, APPROVED/REJECTED with `decided_at` today, `emergency_override` over 30 days and permission changes over 7 days.

The five pages follow the existing admin pattern, render money as raw API strings (no Number/parseFloat/toFixed on money), and have loading and error states. No guest exchange files and no migrations are in the diff, so there is nothing to check for `down()` methods.

<details>
<summary>Issues (2)</summary>

1. **Hand-written frontend fixtures (possible, non-blocking)** — `AdminM10Pages.test.tsx` mocks payloads typed to the page, so API renames would pass. Derive fixtures from the backend test payloads or add a shared contract fixture.
2. **Custody network always null (possible, non-blocking)** — `custodyAssets()` hardcodes `network => null`. Populate it or drop the column from the page.

</details>

<details>
<summary>Details</summary>

### Test coverage

Backend feature tests exist for all four controllers (finance, ledger/trial balance, wallet holds, governance), covering auth, per-asset structure, string amounts, high-precision values, hold subtraction and date filters. The notes in `m10-backend-notes.md` report 941 passed, 0 failed, with 24 new tests. Not tested: `reserved_funds_by_asset` with a PARTIALLY_SETTLED hold specifically, and frontend-to-backend contract alignment.

</details>

<details>
<summary>File map</summary>

Controllers under `app/Http/Controllers/Admin/` (Finance, LedgerBrowse, WalletHolds, GovernanceSummary), `routes/api.php`, five pages under `frontend/app/(admin)/admin/`, `frontend/lib/api/admin/index.ts`, `frontend/__tests__/AdminM10Pages.test.tsx`, and `tests/Feature/Admin/*`. Full diff: `git diff 1f6216b~1 HEAD`.

</details>
