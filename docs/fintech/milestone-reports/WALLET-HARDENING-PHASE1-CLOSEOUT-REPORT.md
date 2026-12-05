# Wallet Hardening, Phase 1 close-out report

Branch `fintechEngineeringIntegration`. Close-out base `6f701b01099fd6dbf10d11aebfebcaa6bf1fc580` (`.agents/tasks/fintech-m00/closeout-base-sha.txt`). Nothing pushed.

**Phase 2 has NOT been started.** Withdrawal fund reservation (HoldService wiring) is unchanged. Phase 2 requires the owner's explicit written approval.

This report covers the four owner decisions applied on top of `WALLET-HARDENING-PHASE1-REPORT.md` (items 1 to 7). All results below were executed in this close-out step unless a source file is named.

## 1. Changes per decision

### Decision 1: mandatory binding for LARGE_WITHDRAWAL approvals
- `ApprovalRequestService::submit()` calls `assertWithdrawalBinding()` for `LARGE_WITHDRAWAL`. `withdrawal_id`, `user_id` and `amount` are mandatory. IDs must be positive integers. `amount` must be a positive decimal string with at most 8 decimals. The withdrawal must exist, belong to `user_id`, be `pending`, and have an amount equal under `bccomp(..., 8)`. `withdrawal_reference` is optional metadata and is checked only if present.
- Failures raise the new `ApprovalBindingException` (HTTP 422 with a machine-readable `code`) through `Admin\ApprovalRequestController`.
- `WithdrawRequestController::approve()` gate (still behind `fintech.governance.enforce`, default off): lookup is now by `payload->>'withdrawal_id'`, and a matching APPROVED request must carry all three fields and match all of them. Reference-only requests no longer satisfy the gate.
- No production flow submits reference-only LARGE_WITHDRAWAL payloads (the feature is shadow/unused).

### Decision 2: reconciliation statuses `awaiting_provider`, `awaiting_approval`, `rejected`, `escalated`
- New migration `2027_01_22_000001_extend_reconciliation_cases_status_check` (section 3).
- `App\Models\ReconciliationCase` gains the four constants, one transition map (`STATUS_TRANSITIONS`), `ADMIN_TARGET_STATUSES`, `allowedTransitionsFrom()` and `canTransitionTo()`. `resolved`, `auto_resolved` and `rejected` are terminal. `OPEN_STATUSES` and `CLOSED_STATUSES` include the new values.
- `Admin\ReconciliationController::updateCaseStatus()` lowercases input, validates against the shared list, and returns 422 with `current_status`, `requested` and `allowed` for an invalid edge. Before, the four new statuses caused HTTP 500 from the CHECK constraint. The dashboard open-status list includes the new open statuses.
- `ReconciliationCase::escalate()` (legacy flow) is limited to the three legacy open statuses.

### Decision 3: severity with USD-normalized thresholds
- Default severity stays `high` for WALLET_BALANCE and LEDGER_INTEGRITY run types. Thresholds stay 1,000 (high) and 10,000 (critical), now defined as USD values.
- New `AssetUsdRateResolver`: USD is identity. A stablecoin counts only if `conversion_rate` (fallback `rate_to_base`) is inside the peg band 0.90 to 1.10 and `updated_at` is newer than `usd_rate.max_age_hours` (default 720, env `FINTECH_RECONCILIATION_USD_RATE_MAX_AGE_HOURS`). BCMath scale 16.
- `SeverityClassifier` order: `asset_thresholds.<ASSET>` in raw units of that asset (legacy `amount_thresholds.assets` alias kept), then USD-normalized default thresholds, then fail-safe.
- Fail-safe: when no trustworthy rate exists, the amount is not compared. Base severity goes up one level, capped at `high` (never auto-critical). Evidence records `unnormalized_amount` with a detail code, and a warning `reconciliation.severity.unnormalized_amount` is logged without amounts.
- `ReconciliationService::run()` stores `severity_normalization` (method, rate, rate source, rate timestamp, normalized amount) in case evidence.
- Config additions in `config/fintech.php`: `asset_thresholds`, `usd_rate`.

### Decision 4: permission events documented and tested
- `config/permission.php` keeps the `PERMISSION_EVENTS_ENABLED` flag (default true) and documents the dependency on auto-discovery. `PermissionChangeListener` docblock says registration is by auto-discovery. `docs/fintech/MAKER_CHECKER.md` has a "Permission change history" section.
- `PermissionChangeListenerTest` gained tests (7 tests in the file at the time of the D4 run).

## 2. Tests

All commands ran in `payment-exchange-app` via `docker exec payment-exchange-app ...`, strictly sequentially.

| Run | Result |
|---|---|
| `php artisan test` (full backend suite, run before pint formatting of new files) | **1157 passed, 1 skipped, 0 failed** (9723 assertions), 1027.29 s. Output: `.agents/tasks/fintech-m00/closeout-final-full-suite.txt` |
| Baseline (last verified run) | 1074 passed, 1 skipped, 0 failed. Delta: +83 passed, skipped and failed unchanged |
| `ReconciliationStatusCheckMigrationTest` | 5 passed (13 assertions). Covers up, rejected values, down success, down refusal, idempotency |
| Re-run after pint: `tests/Feature/Fintech/Reconciliation tests/Feature/Governance tests/Unit/Reconciliation tests/Unit/Governance` | 160 passed (633 assertions), 0 failed, re-run inside the app container after the review. Output: `.agents/tasks/fintech-m00/closeout-postpint-rerun.txt`, which also records `pint --test` on the 6 new files (pass, exit 0) |
| Guest/ledger/hold regression: `tests/Feature/GuestLiveOrderTest.php tests/Feature/Ledger/GuestRegressionTest.php tests/Feature/QuoteOrderFlowTest.php tests/Unit/Fintech/HoldServiceReserveTest.php` | 52 passed (250 assertions), 0 failed. Output: `closeout-final-guest-tests.txt` |

The full suite was not repeated after pint reformatted five new files. Those five files are covered by the 160-test re-run above (all five are in the Reconciliation, Governance suites). A transient failure earlier in the project (SQLSTATE 42P01 on `cache`) came from overlapping runs on the shared test DB, not from code.

- Frontend Jest and `tsc`: not run. No frontend file changed (`.agents/tasks/fintech-m00/closeout-final-pathcheck.txt`).
- Static analysis: PHPStan is not configured in this repository, so none was run. `php -l` was clean on changed files in the D1 and D3 runs.
- Pint: `vendor/bin/pint --test` on the 25 new or changed PHP files reported 23 files with style issues, so the repository is not Pint-clean under the default Laravel preset (pre-existing code uses a different style, for example aligned arrows and brace placement). As instructed, pint was applied only to the 6 files new in this close-out. It changed 5 of them (`AssetUsdRateResolver`, the migration, `ReconciliationCaseStatusTransitionTest`, `ReconciliationStatusCheckMigrationTest`, `LargeWithdrawalApprovalSubmitTest`) with formatting only. `ApprovalBindingException` was already clean. `pint --test` on those 6 files now passes. The 19 modified pre-existing files were not reformatted. Pint changes to these files are formatting only and are not yet covered by a second full-suite run.

### Test changes (from `closeout-test-changes.md`)
Existing tests modified, with reasons:

| Test file | Change | Reason |
|---|---|---|
| `tests/Unit/Governance/MakerCheckerServiceTest.php` | fixtures switched from LARGE_WITHDRAWAL to MANUAL_WALLET_ADJUSTMENT | the tests exercise generic maker-checker transitions. Reference-only LARGE_WITHDRAWAL submit is now rejected |
| `tests/Feature/Governance/ApprovalRequestIndexMigrationTest.php` | same switch (expireStale test) | same |
| `tests/Feature/Governance/ApprovalRequestApiTest.php` | submit fixtures switched to MANUAL_WALLET_ADJUSTMENT. `test_large_withdrawal_passes_with_approved_request` payload now has withdrawal_id, user_id, amount | gate requires bound fields |
| `tests/Feature/Governance/WithdrawalGovernanceGateTest.php` | `test_d_reference_only_payload_still_proceeds` replaced by `test_d_reference_only_payload_no_longer_passes_when_enforced` (expects 403). Added missing-field, fully-bound-without-reference, and enforce=false-with-reference-only tests | gate no longer accepts reference-only |
| `tests/Unit/Reconciliation/SeverityClassifierTest` (2 tests) | classifier built with a USDT=1 USD resolver. Assertions unchanged | without a resolver, USDT now fails safe (medium to high) |
| `tests/Feature/Fintech/Reconciliation/ReconciliationSeverityTest` | setUp seeds a USDT stablecoin currency with rate 1. `record()` and `runWithAmounts()` take an optional asset. Existing assertions unchanged | fake records use USDT, which needs a trustworthy rate to normalize |
| `tests/Feature/Governance/PermissionChangeListenerTest.php` | tests added | decision 4 |

New tests: `LargeWithdrawalApprovalSubmitTest` (11), `ReconciliationCaseStatusTransitionTest` (47), `ReconciliationStatusCheckMigrationTest` (5), `SeverityClassifierTest` (+7), `ReconciliationSeverityTest` (+4). The semantics changes are intentional: reference-only gate passes and raw-unit comparison of assets without a USD rate are no longer accepted.

## 3. Migration and rollback

Only one migration was added in this close-out: `database/migrations/2027_01_22_000001_extend_reconciliation_cases_status_check.php`. `php artisan migrate:status` (run in this step) shows it as `[13] Ran` and no Pending migrations.

SQL generated by `up()` (from `migrate --pretend`, recorded in `closeout-d2-migration-evidence.md`):

```sql
ALTER TABLE reconciliation_cases DROP CONSTRAINT IF EXISTS reconciliation_cases_status_check;
ALTER TABLE reconciliation_cases ADD CONSTRAINT reconciliation_cases_status_check
  CHECK (status::text IN ('open','investigating','action_required','resolved','auto_resolved',
                          'awaiting_provider','awaiting_approval','rejected','escalated')) NOT VALID;
ALTER TABLE reconciliation_cases VALIDATE CONSTRAINT reconciliation_cases_status_check;
```

- `up()`: PostgreSQL only, in one transaction. Additive: every existing row still satisfies the wider list. Does nothing on other drivers.
- `down()`: counts rows using any of the four new statuses. If any exist it throws `RuntimeException` ("Cannot restore ... Move those cases to a legacy status first; no data was changed.") and changes nothing. Otherwise it recreates the legacy five-value CHECK with the same transaction and NOT VALID, VALIDATE steps.
- Backward compatible: no column, data or index change, and no data is deleted or rewritten in either direction.

Rollback evidence:
- Full demo (up, rollback, re-apply, insert test row, refused rollback with row present, constraint and row unchanged, cleanup of only the test row): `.agents/tasks/fintech-m00/closeout-d2-migration-evidence.md`.
- Re-run in this step (`closeout-final-rollback-rerun.txt`): `migrate:rollback --step=1` returned DONE and the CHECK returned to the five legacy values. `migrate` re-applied it (DONE) and `migrate:status` shows `[13] Ran`.
- The refusal path was re-verified in this step by `ReconciliationStatusCheckMigrationTest` ("down refuses when rows use new statuses and changes nothing", passed). It was not re-run live against the dev database in this step.
- The migration file was reformatted by pint after the recorded demo (formatting only). Its tests passed after the change.

Other Phase 1 migration: `2027_01_21_000001_add_status_expires_at_index_to_approval_requests` (earlier item 2), also `Ran`.

## 4. Security implications

- Mandatory binding fields (`withdrawal_id`, `user_id`, `amount`) plus ownership and amount validation close the gap where an approval could be created for another user's withdrawal, a mismatched amount, or a non-pending withdrawal, and where a reference-only APPROVED request satisfied the gate. The gate and submit validation now agree. Enforcement stays behind `fintech.governance.enforce` (default off), so nothing changes in production until the owner turns it on.
- Residual: the gate only protects withdrawals above `fintech.governance.large_withdrawal_threshold` when enforce is on.
- Lowercase-status normalization: the status endpoint lowercases and trims input and validates against one list, so invalid or mixed-case values return 422 instead of reaching the database, and the stored value always matches the CHECK constraint. Terminal statuses cannot be reopened.
- Fail-safe severity: assets with no trustworthy USD rate are never compared as if they were USD. This avoids under-classifying a large non-USD discrepancy as `medium` or `low`. Severity is bumped one level, capped at `high`, so no case is auto-critical. A warning is logged without amounts.
- Permission history depends on auto-discovery and `PERMISSION_EVENTS_ENABLED`. If either is disabled, `permission_changes` stops recording silently. This is documented in `config/permission.php`, `PermissionChangeListener` and `MAKER_CHECKER.md`, and tested. The check is `php artisan event:list --event=Spatie`.
- No secret, credential or PII is added. `AssetUsdRateResolver` reads only `currencies`.

## 5. Guest Exchange protection verification

Path check against base (`closeout-final-pathcheck.txt`): `git diff --name-only 6f701b01...` listed 31 files. A case-insensitive match for `guest`, `ExchangeRequestController`, `ExchangeService`, `GuestLiveOrder`, `Provider`, `Hold`, `Reserv`, `routes/`, `frontend/` and `package.json` returned **NONE**. No `.ts/.tsx/.js/.jsx` file changed. No untracked file exists outside `.agents/`. Therefore no guest controller, route, migration, `GuestLiveOrder`, provider integration, or HoldService/withdrawal reservation file changed.

Guest tests executed: 52 passed (see section 2), comprising `GuestLiveOrderTest`, `Ledger/GuestRegressionTest`, `QuoteOrderFlowTest` and `Unit/Fintech/HoldServiceReserveTest`. The full suite also passed.

Commit `354b8da` (`COMMIT-354b8da-INVESTIGATION.md`; read-only, no protected code changed):
- It edited `app/Http/Controllers/Api/ExchangeRequestController.php` (+4 lines): `index()` accepts an optional `?status=` filter limited to `pending, approved, completed, rejected` (case-insensitive). With no parameter, the result is identical to before. The rest of the commit is frontend, frontend tests, one backend test (`ExchangeRequestIndexTest`, 4 tests) and a task report.
- Classified NOT guest-affecting. The route is behind `auth:sanctum`. Guest rows without an account have `user_id = null` and are never returned. Converted guests see their own rows as before, and may now filter by status. No write path, financial behavior or provider code changed.
- Risks noted: coverage gap (no test pairs the filter with a guest-linked request), and a process note that the commit mixes a protected-file edit with frontend work.
- Options: keep (recommended), revert, or ask the owner. Revert or any further controller edit needs explicit written owner approval. No decision has been taken.

## 6. Remaining risks

1. Governance enforcement is off by default. Decision 1 does nothing until `fintech.governance.enforce` is enabled.
2. Severity for assets other than USD and qualifying stablecoins (BTC, ETH, non-USD fiat) only gets the fail-safe bump until `asset_thresholds` entries are configured. Classic stablecoin rates older than 30 days also fail safe until the row is touched or `max_age_hours` is tuned. There is no staleness column on `currencies`, so `updated_at` is used.
3. `currencies.rate_to_base` and `conversion_rate` have inconsistent direction across the codebase, so only the narrow USD and stablecoin path is trusted.
4. The reconciliation `evidence` column is double-encoded (json_encode plus array cast). It was preserved, not corrected.
5. Permission history silently stops if events or auto-discovery are disabled.
6. Custody `network` stays `null` for multi-network assets (for example USDT) until custody accounts carry the network in `purpose` (item 7 of the earlier report).
7. The repository is not Pint-clean (19 modified pre-existing files fail the default preset). No PHPStan is configured, so there is no static analysis gate.
8. The full suite was last run before pint formatted five new files. Only the Reconciliation and Governance suites were re-run after that (160 passed).
9. The 354b8da guest-linked coverage gap remains open pending the owner's decision. A previously recorded transient failure was due to overlapping test runs on the shared test DB, so runs must stay sequential.
10. Behavior notes: (a) PATCHing a reconciliation case to its current status (for example `investigating` to `investigating`) now returns 422 because the transition map has no self-edges; the old endpoint accepted it. (b) Case `evidence` is `{match_evidence, severity_normalization}` when an amount was evaluated and flat otherwise. `ReconciliationController` returns it raw. No consumer was found in `frontend/src` or `resources`, but external API clients were not checked.
11. Submit-time withdrawal binding reads the withdrawal without a lock and the enforce-time gate does not re-check `pending`, so the withdrawal can change state between submit and approval. Low impact while enforcement is off; address before enabling `fintech.governance.enforce`.
12. The rollback refusal path in the dev database was demonstrated earlier and re-verified by test in this step, not live again.

## 7. Recommended next milestone

Do not start Phase 2 automatically. After owner review of this report, the proposed order is:
1. Owner decision on 354b8da (keep, with an optional guest-linked test, or another option) and on turning on `fintech.governance.enforce` in a lower environment.
2. Add `asset_thresholds` entries and tune the stablecoin rate age for production assets.
3. Then, only with explicit written approval, Phase 2: wiring fund holds into withdrawals (FE-M04).

## 8. Phase 2 status

**Phase 2 has NOT been started.** It, and any change to withdrawal fund reservation behavior, Guest Exchange, or provider integrations, requires the owner's explicit written approval.
