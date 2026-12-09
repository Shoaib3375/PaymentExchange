# Phase 1b owner decisions: gate review

Phase 1b applies the seven owner decisions: guest-controller status filter revert, reconciliation self-edges, severity default `high` with a hard floor, a locked and idempotent withdrawal approval, a dedicated rate timestamp, and three compatibility fixes (permission history, evidence shape, custody network tag). The diff (base 85ef2c6 to HEAD) matches the stated scope. The only protected-file edit is the 4-line status filter removal in `ExchangeRequestController`. There is no HoldService, reservation or settlement work, and no float money in added app code. The evidence files are present and consistent with each other, and the test numbers are reported honestly.

Watch for: the full suite was not re-run after the H7 test fix, so 1242 passed / 5 skipped / 0 failed is derived, not measured (confirmed, stated openly by the coder). The evidence `severity_normalization` field is not in the OpenAPI/JSON schemas (confirmed, deferred to the owner by the coder).

**Verdict**: APPROVED

## High-level view

The status filter revert is minimal. The controller loses only the `when(...)` filter, the frontend filters the fetched page client-side, and a skipped guest-linked test class records the contract for when the filter is reinstated. Reconciliation status handling gains self-edges on every status, with a short-circuit in the controller that returns `{unchanged:true,status}` before any write or event.

Severity default is `high` on the existing `fintech.reconciliation.severity.default` key. Wallet balance and ledger integrity runs are hard-floored at `high` in code, and `asset_thresholds` is documented. The USD normalization path is intact.

Withdrawal approval now runs the status re-check, the governance gate and ownership/amount revalidation inside one transaction, after the `withdraw_requests` row lock. A repeat approval returns 200 `already_approved` with no side effects. Three real multi-process concurrency tests cover it.

Rate freshness uses a new nullable `rate_updated_at` set by a model hook only when a rate changes. NULL is stale, and the backfill uses only `exchange_rate_history`. Custody network identification uses an additive nullable `asset_network_id` tag that is read first. The untagged-accounts command is read-only.

<details>
<summary>Issues (4)</summary>

1. **OpenAPI not updated for evidence shape / unchanged response** (confirmed, non-blocking) — `docs/fintech/openapi/investigation-v1.yaml` was not changed and has no `severity_normalization` or `unchanged`. The coder's note says the case evidence is not exposed in that spec, so this is a decision for the owner. Add the field to the spec if the admin endpoint is meant to be contracted.
2. **Suite not re-run after H7 fix** (confirmed, non-blocking) — only `HotfixGroupCTest` (17 passed) was re-run. Run the full suite once at the next milestone gate to turn the derived 1242/5/0 into a measured number.
3. **Wallet ownership check is tautological** (confirmed, non-blocking) — in `WithdrawRequestController::approve` the wallet is queried by `user_id` and `currency_id`, so the following ownership comparison cannot fail. The amount check, status check and bound-approval check carry the real protection. Remove the check or compare against something independent.
4. **Frontend status filter is page-local** (confirmed, non-blocking) — filtering is applied to the current page only while pagination totals stay unfiltered, so it is a UI regression until the server filter returns. The code comment and report document this.

</details>

<details>
<summary>Details</summary>

### Guest Exchange protection and the status filter revert

`git diff 85ef2c6 HEAD -- ExchangeRequestController.php` is exactly the removal of the `when(status in [...])` clause. It leaves the user-scoped query, eager loads and pagination untouched. `ExchangeRequestIndexTest` now characterizes the unfiltered endpoint, including guest-linked rows converted to an account and null-user guest rows never being returned. `ExchangeRequestStatusFilterGuestLinkedTest` exists and is skipped by design (4 skips, giving the 5 total). The frontend change is additive: it stops sending `status` and filters locally.

### Same-status PATCH on reconciliation cases

Every status has a self-edge in `STATUS_TRANSITIONS`, and terminal statuses have only their own self-edge, so other terminal transitions still fail `canTransitionTo` and return 422. The controller validates against all keys of the map and returns early on a same-status request. The test compares the whole row byte for byte (with `updated_at`, `resolved_at` and `escalated_at` pinned to old values), checks outbox and `financial_audit_entries` counts, runs the request twice, and asserts no events fire. This covers the decision fully.

### Withdrawal approval under lock

Order is `lockAndRefresh` on `withdraw_requests`, then approved short-circuit, then pending check, then the governance gate, then the wallet `lockForUpdate`. This is the same request-then-wallet order used by reject, complete and bulk. The governance gate moved inside the transaction and returns a 403 outcome, so mismatched bound approvals (`approvalMatchesWithdrawal`) still get 403 and nothing is written. The amount check uses a decimal regex and `bccomp`. The concurrency tests spawn real worker processes (`tests/Support/withdrawal_governance_worker.php`) and cover same-withdrawal double approve (debits once), approve against reject, and overlapping approvals that would exceed balance. The coder found and fixed an orphan-row leak in the test's own tearDown and recorded a zero-orphan check afterwards.

The idempotent response changes a second approve from 422 to 200. This is what the owner asked for, and it broke the H7 test, whose expectation was updated (test-only change).

### Severity

The default `high` is on the existing key, with an env override and an invalid-value fallback to `high`. The classifier's `HARD_FLOOR_RUN_TYPES` is applied through `max`, so config can raise but not lower it. USD normalization in the resolver is unchanged apart from the timestamp source. The unnormalized fail-safe bump still caps at high.

### Rate freshness

The migration is guarded with `hasColumn`, backfills only NULLs from the latest `exchange_rate_history.recorded_at`, never copies `updated_at`, and `down()` drops only that column. The `saving` hook stamps only when `conversion_rate` or `rate_to_base` is dirty, and an explicit value wins. Raw query-builder writes bypass the hook. The docblock states this and `ExchangeRateService` uses model saves. The resolver treats NULL as stale.

### Permission history, evidence shape, custody tag

`PermissionHistoryHealth` is invoked from `app->booted` with a try/catch and a cache-deduplicated critical log, so it only reports. Original flat evidence keys stay at the top level in storage. `severity_normalization` is one extra key, and `CaseEvidence` decodes the double-encoded legacy strings, the transient `match_evidence` shape and garbage input in the resource layer, and the response adds `severity_normalization` beside `evidence` (the coder flagged this placement for the owner). `asset_network_id` is nullable with a RESTRICT FK, hidden from serialization, idempotent up and safe down. `custodyNetwork` uses the tag first, and a tag pointing to the wrong asset yields null instead of falling through. `CustodyUntaggedAccountsCommand` contains no write calls.

### Evidence and reporting honesty

Full suite recorded: 1241 passed, 5 skipped, 1 failed (H7), against baseline 1157/1/0, so +84 passed and +4 skipped. The failure and its root cause are stated, not hidden. Concurrency: 6 passed (50 assertions), then the withdrawal file alone 3 passed (32) after the cleanup fix. The coder's integration pass corrected the report's diff stat.

</details>

<details>
<summary>File map</summary>

Full diff: `git diff 85ef2c6c8fbf86c4a109c4a755c5ae6ba37c8960 HEAD`.

- `app/Http/Controllers/Api/ExchangeRequestController.php`: status filter removed
- `app/Http/Controllers/Api/Admin/WithdrawRequestController.php`: locked, idempotent approve
- `app/Http/Controllers/Admin/ReconciliationController.php`, `app/Models/ReconciliationCase.php`: self-edges, unchanged response, evidence normalization
- `app/Services/Reconciliation/*`, `app/Services/ReconciliationService.php`, `config/fintech.php`: severity default, floor, additive evidence
- `app/Models/Currency.php`, `app/Services/Reconciliation/AssetUsdRateResolver.php`, migration `2027_01_23_000001`: rate_updated_at
- `app/Models/LedgerAccount.php`, `FinanceDashboardController.php`, migration `2027_01_23_000002`, `CustodyUntaggedAccountsCommand.php`: custody tag
- `PermissionHistoryHealth.php`, `PermissionHistoryCheckCommand.php`, `AuditServiceProvider.php`: permission history check
- `app/Support/Reconciliation/CaseEvidence.php`: evidence normalizer
- `frontend/app/(app)/transactions/page.tsx`: client-side status filter
- tests, docs, report, `.agents/tasks/fintech-m00/phase1b-*`: coverage and evidence

</details>
