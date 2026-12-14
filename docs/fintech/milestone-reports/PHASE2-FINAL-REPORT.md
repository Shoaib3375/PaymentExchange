# Phase 2 final report (withdrawal holds, hold storage, available balance, audit, governance, activation gates)

Branch `fintechEngineeringIntegration`, local development only, nothing pushed. Phase 2 base `d70e4e77e48be4b79dfb36530249f8d8ef922c9f`. Phase 2B-3 base `8ada5532a9ce43baf7f4d448b9d043bb0d8c13ec`. HEAD when this report was written: `03e905c86efcbbf3e040f3b919b2554e3d065fec`, plus the commit that adds this report and the step 4 evidence.

**Production activation is NOT approved.** All reservation flags are OFF, `FINTECH_GOVERNANCE_ENFORCE` is false, the ledger is not authoritative, and audit is not enabled in any `.env`. Guest Exchange is untouched by Phase 2. The plain statement block is in section 8.

This report covers all of Phase 2: Phase 2 (withdrawal holds), 2B-1 (hold storage on `balance_holds`, repair, rollback guard), 2B-2 (available-balance guard, balance fields, ledger comparison, command outcomes) and 2B-3 (fail-closed audit, governance gaps, follow-ups, activation-gate package). Earlier reports stay as the detailed record of each part:
- `PHASE2-WITHDRAWAL-HOLDS-REPORT.md`, `PHASE2-ACCEPTANCE-SUMMARY.md` and `PHASE2-MIGRATION-ROLLBACK-REPORT.md` (Phase 2).
- `PHASE2B1-HOLD-STORAGE-REPORT.md` and `PHASE2B2-AVAILABLE-BALANCE-REPORT.md`.
- `PHASE2-ACTIVATION-GATES.md` (2B-3).

Where they disagree with this report, this report is the later statement.

**Review iteration 2 update.** The Phase 2B-3 review (`.agents/tasks/fintech-m00/review-phase2b3.md`) found two issues after this report was first written. Both are fixed on this branch:
- R1 (blocking): the month-wide `wallet:YYYY-MM` audit stream could deadlock multi-wallet transactions. Fixed in `4a36389` with one audit stream per wallet. Test ordering was hardened in `5899fd5`.
- R2: the readiness commands passed while the AUDIT_REQUIRED gate was DISABLED. Fixed in `ac0550d` (owner-delegated decision A).

The test results in section 2 and the concurrency results in section 5 come from runs made after these fixes (`iter2-final-*` files). The step 4 runs are kept and labelled pre-fix. Notes: `.agents/tasks/fintech-m00/phase2b3-fix-notes.md`.

## 0. Evidence and images

Every step 4 run file is under `.agents/tasks/fintech-m00/phase2b3-runs/step4-*.txt`. Each test, artisan and pint run file starts with the UTC start time, git HEAD, container image id and `php -v`, and ends with the exit code and finish time. The three host-side check files (`step4-grafana-check.txt`, `step4-flag-sources.txt`, `step4-violation-scan.txt`) carry a timestamp but no image, because they ran no PHP (table below). The index is `phase2b3-runs/step4-run-index.md`. The helper that produced the files is `phase2b3-runs/run.ps1`; the shell scripts it ran are in `phase2b3-runs/step4-scripts/`. Runs were strictly sequential: one `docker exec` at a time, and no run overlapped another (start and finish times are in each file).

| Evidence | Image | PHP |
|---|---|---|
| Phase 2B-3 PHP runs: every test, artisan and pint run in `step1-*`, `step2-*`, `step3-*` and `step4-*`, both drill transcripts (`drill-emergency-stop.txt`, `drill-rollback-staging-equivalent.txt`), the review-iteration check `iter1-integration-check.txt` and every review-iteration-2 test and pint run `iter2-*.txt` (helper `iter2-run.ps1`; the two `iter2-*-db-*.txt` files are database-only, see the next row) | `sha256:e55e6f7ee78e5fe6184c75b4bb50c7d88a35f395bed0a4116c4e519eaa2a6ebf` (recorded in each file header; `step1-route-list-admin.json` is raw JSON without a header, and its image is in `step1-env.txt`) | 8.4.28 |
| Phase 2B-3 database-only files run with `psql`/`pg_dump` in `payment-exchange-db-primary`: `drill-rollback-schema-compare.txt`, `drill-test-db-restores.txt`, `canary-candidates-dev.txt`, `iter2-concurrency-audit-on-db-state.txt`, `iter2-final-concurrency-audit-on-db-cleanup.txt` | `postgres:16-alpine` `sha256:38fc304aa5b136f221507ef048367b45c83eb46f171b72bb944de128966a79d6` (recorded in each file header; the app image is not used) | none |
| Phase 2B-3 host-side checks: `step3-monitoring-validation.txt` (host Python), `step4-violation-scan.txt` (git only), `step4-grafana-check.txt` (HTTP probe and `docker ps`), `step4-flag-sources.txt` (file grep plus one `docker exec ... env` count, image id not recorded) | not applicable | none |
| Phase 2B-2 full suite (attempt 3) and the 2B-2 review-iteration runs (`phase2b2-runs/step5-iter1-*`) | image id not recorded. They report PHP 8.4.28 and started after the current image was built (2026-12-12T06:59Z), so they most likely ran on it | 8.4.28 |
| Other Phase 2B-2 runs, Phase 2B-1 and Phase 2 runs | earlier image (id not recorded at the time) | 8.4.26 |

`drill-emergency-stop-INVALID-partial.txt` is not evidence (`drill-summary.md`).

The 8.4.28 image was built from the working-tree `Dockerfile`, which carries an uncommitted owner change (sockets extension, `npx next build --no-lint`). It is not in any commit. **Release-candidate evidence must be regenerated from one committed image on staging or CI.**

During step 4, two commits by the repository owner landed on this branch at 2026-12-13T13:36Z (19:36 +06:00), between the guest-groups run and the guards run: `fe081a7 fix(frontend): stop guest /me refetch loop that reloaded the quote widget` (3 files under `frontend/`) and `03e905c chore(docker): make frontend dev container use IPv4 for outbound requests` (`docker-compose.yml`). They are not Phase 2 work and I did not touch them. They change no PHP file, and the app container was not restarted (it stayed up from before the first step 4 run, `step4-grafana-check.txt`). So the runs before and after them tested the same backend code.

## 1. Git diff

### 1.1 Complete diff

- File: `.agents/tasks/fintech-m00/phase2b3-runs/phase2-final-complete.diff` (8,168,201 bytes), written by `git diff --binary --output=... d70e4e7 03e905c -- . ':(exclude)frontend/' ':(exclude)docker-compose.yml'`. Review iteration 1 regenerated it with the same command: the result is byte-identical (8,168,201 bytes, SHA-256 `EA44077FD96B5488F49648E4BDA4A3EE1A68CAD9A401479C249B1D8A9D0A10D5`; `iter1-integration-check.txt`). `git apply --check --reverse` against today's working tree fails on one file, `PHASE2-ACTIVATION-GATES.md`, because the step 4 commit `4af36c0` added its evidence-pointer line after the diff was cut at `03e905c`. That is expected and does not affect the diff.
- The exclusion removes exactly the two owner commits above. No Phase 2 commit touches `frontend/` or `docker-compose.yml` (`git log d70e4e7..HEAD -- docker-compose.yml frontend` lists only `fe081a7` and `03e905c`; see `step4-violation-scan.txt`).
- Not in the diff: this report and the step 4 evidence added by the final commit (`step4-*.txt`, `step4-scripts/`, `run.ps1`, the diff and stat files themselves). The commit's own file list is in section 1.4.

### 1.2 Stat by kind (`phase2b3-runs/phase2-final-diffstat.txt`, which also has the full name-status list)

Total: 500 files changed, 85,703 insertions, 437 deletions.

| Kind | Files | Insertions | Deletions |
|---|---|---|---|
| Production (`app/`, `config/`, `database/`, `routes/`, `bootstrap/`) | 69 | 5,444 | 349 |
| Monitoring provisioning (`.docker/monitoring/`) | 2 | 339 | 0 |
| Tests (`tests/`) | 55 | 8,968 | 67 |
| Docs (`docs/`) | 23 | 2,322 | 21 |
| Evidence and run logs (`.agents/`) | 351 | 68,630 | 0 |

### 1.3 Every production file and its purpose

A = added, M = modified. Phase = where the change was made (P2 = Phase 2, B1/B2/B3 = 2B-1/2B-2/2B-3). Files changed in several phases list each.

| File | St | Phase | Purpose |
|---|---|---|---|
| `config/fintech.php` | M | P2, B1, B3 | withdrawal-hold flags and TTL (default off/null); `repair_enabled` (off); `audit.required_for_activation` (true, a guard); `governance.bulk_max_items` (100); `withdrawal_holds.canary_wallet_ids` (empty) |
| `config/outbox_schemas.php` | M | P2, B2 | `withdrawal_hold.expiry_alert` and `wallet.ledger_drift_detected` event schemas |
| `bootstrap/app.php` | M | B3 | `governed.can` middleware alias; 503 rendering of `AUDIT_UNAVAILABLE` and `AUDIT_REQUIRED` |
| `routes/api.php` | M | P2, B1, B3 | manual release and repair routes behind `can:` permissions; `governed.can:<permission>` on 7 admin money routes |
| `routes/console.php` | M | B2 | scheduled `fintech:expire-holds` gets `--allow-skip` |
| `database/migrations/2026_12_01_000001_create_wallet_holds_table.php` | M | B1 | `down()` calls the shared rollback guard first; `up()` unchanged |
| `database/migrations/2026_12_01_000002_fix_wallet_holds_unique_constraint.php` | M | B1 | same `down()` guard; `up()` unchanged |
| `database/migrations/2027_06_01_000001_add_funds_reserved_at_to_withdraw_requests.php` | A | P2, B1 | nullable `funds_reserved_at` marker (separates the new hold-backed population from legacy); refusing `down()` |
| `database/migrations/2027_06_01_000002_extend_approval_requests_operation_type_manual_hold_release.php` | A | P2, B1 | `MANUAL_HOLD_RELEASE` operation type; `down()` refuses on every Phase 2 condition (owner fix 1) |
| `database/migrations/2027_06_02_000001_extend_balance_holds_for_wallet_holds.php` | A | B1 | O1: wallet holds stored in `balance_holds` (hold_kind, wallet columns, scoped CHECKs, partial unique indexes, terminal and no-delete triggers) |
| `database/migrations/2027_06_02_000002_extend_approval_requests_operation_type_hold_repair.php` | A | B1 | `HOLD_REPAIR` operation type |
| `database/migrations/2027_06_02_000003_extend_reconciliation_cases_case_type_hold_repair.php` | A | B1 | `hold_repair_ambiguous` reconciliation case type |
| `database/seeders/RolesAndPermissionsSeeder.php` | M | P2, B1 | `release-wallet-hold` and `repair-wallet-hold` permissions (idempotent) |
| `app/Models/WithdrawRequest.php` | M | P2 | `funds_reserved_at` attribute |
| `app/Models/WalletHold.php` | M | B1 | repointed to `balance_holds` (wallet kind scope, attempt, `reference_key` mapping) |
| `app/Models/BalanceHold.php` | M | B1 | legacy-kind global scope: legacy code never sees wallet rows |
| `app/Models/ReconciliationCase.php` | M | B1 | `hold_repair_ambiguous` constant |
| `app/Services/Fintech/WithdrawalHoldCoordinator.php` | A | P2, B1, B3 | the only caller of `HoldService` for withdrawals (reserve at submit, settle at approve, release at reject); canary allow-list check |
| `app/Services/Fintech/HoldService.php` | M | P2, B1, B3 | attempt-based reserve, `settleReconciled()`, AUDIT_REQUIRED check, `fintech.hold.lifecycle` log after commit |
| `app/Services/Fintech/HoldStore.php` | A | B1 | read-only query builder over wallet-kind rows |
| `app/Services/Fintech/ManualHoldReleaseService.php` | A | P2, B1, B2, B3 | maker-checker manual release of stranded holds; repair-procedure message; self-action check under enforce |
| `app/Services/Fintech/RepairWithdrawalHold.php` | A | B1, B2, B3 | O4 repair (branches A settle with debit, B reconcile, C case); consumes own hold; `bindWallet`, self-action and large-withdrawal checks under enforce |
| `app/Services/Fintech/AvailableBalanceGuard.php` | A | B2, B3 | O2 spending check on every debit while holds are on; shared `logRefusal()` |
| `app/Services/Fintech/WalletBalanceReader.php` | M | B1, B2 | `reserved()`, `operationalView()`, batch `operationalViews()` |
| `app/Services/Fintech/WalletLedgerComparator.php` | A | B2 | O5 operational vs ledger comparison |
| `app/Services/WalletLedgerService.php` | M | B2, B3 | guard call in `record()`; `debitConsumingHold()`; `wallet.credited`/`wallet.debited` audit rows in the same transaction; review R1: `auditStreamId()` gives one audit stream per wallet (`wallet:{id}:YYYY-MM`) |
| `app/Services/ApprovalRequestService.php` | M | B3 | every decision in one transaction with a row lock; pending check for emergency override under enforce |
| `app/Services/Reconciliation/Sources/WalletBalanceSource.php` | M | B1 | repointed; real hold states and `amount - settled_amount` (OD-5) |
| `app/Support/Fintech/PhaseTwoRollbackGuard.php` | A | B1 | shared refusal conditions for every Phase 2 `down()` |
| `app/Support/Fintech/AuditActivationGate.php` | A | B3 | AUDIT_REQUIRED gate (activation flag on while audit off: refuse, once-per-process critical log); review R2: `failsReadiness()` (FAILED or DISABLED) for the two readiness gates |
| `app/Support/Fintech/LargeWithdrawalApproval.php` | A | B3 | shared large-withdrawal binding rules (approve and repair A) |
| `app/Domain/Audit/AuditContext.php` | A | B3 | correlation id (header or one UUID per request/command) |
| `app/Domain/Audit/FinancialAuditWriter.php` | M | B3 | fail closed: any write failure, or a non-pgsql driver, throws `AuditUnavailableException` while audit is on |
| `app/Domain/Audit/Observers/WithdrawRequestAuditObserver.php` | M | B3 | `withdrawal.submitted` row; correlation id |
| `app/Domain/Audit/Listeners/RoleChangeAuditListener.php` | M | B3 | `permission.granted` / `permission.revoked` rows |
| `app/Providers/AuditServiceProvider.php` | M | B3 | registers the permission listeners (an audit provider, not a provider integration) |
| `app/Exceptions/Fintech/AuditUnavailableException.php` | A | B3 | stable code `AUDIT_UNAVAILABLE` (503) |
| `app/Exceptions/Fintech/AuditRequiredException.php` | A | B3 | stable code `AUDIT_REQUIRED` (503) |
| `app/Exceptions/Fintech/HoldRepairException.php` | A | B1 | repair error codes |
| `app/Exceptions/Fintech/InsufficientAvailableBalanceException.php` | A | B2 | `INSUFFICIENT_AVAILABLE_BALANCE`, decimal figures, no PII |
| `app/Exceptions/Fintech/ManualHoldReleaseException.php` | A | P2 | manual release error codes |
| `app/Http/Middleware/RequirePermissionWhenGoverned.php` | A | B3 | `governed.can:<permission>`: no-op with enforce false; 403 `PERMISSION_REQUIRED` under enforce |
| `app/Http/Controllers/Api/WalletWithdrawalController.php` | M | P2, B2, B3 | reserve at submit (flag-gated); `withdrawal/currencies` `available_balance` = total - reserved plus `legacy_total_balance` (fix 5) |
| `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` | M | P2, B2, B3 | settle at approve, release at reject, D4 legacy pre-check, bulk per-item results, audit stop on failure, bulk cap and self-action under enforce |
| `app/Http/Controllers/Api/Admin/WalletController.php` | M | B2, B3 | 422 for adjust beyond available; adjust/freeze/unfreeze audited in one transaction; batch index views; self-adjust denied under enforce; review R1: `wallet.adjusted` on the wallet's own stream |
| `app/Http/Controllers/Api/WalletController.php` | M | B3 | user wallet index uses the batch balance views |
| `app/Http/Controllers/Api/Admin/RoleController.php` | M | B3 | role change and its audit row in one transaction |
| `app/Http/Controllers/Admin/UserGovernanceController.php` | M | B3 | revoke role/permission in one transaction with its audit row |
| `app/Http/Controllers/Admin/ReconciliationController.php` | M | B3 | case status change locked and audited (`reconciliation_case.status_changed`) |
| `app/Http/Controllers/Admin/ApprovalRequestController.php` | M | P2, B1, B3 | generic endpoints refuse `MANUAL_HOLD_RELEASE` and `HOLD_REPAIR`; 503 pass-through |
| `app/Http/Controllers/Admin/WalletHoldReleaseController.php` | A | P2 | manual release maker-checker endpoints |
| `app/Http/Controllers/Admin/WalletHoldRepairController.php` | A | B1 | repair maker-checker endpoints |
| `app/Http/Controllers/Admin/FinanceDashboardController.php` | M | B1 | repointed hold reads |
| `app/Http/Controllers/Admin/WalletHoldsController.php` | M | B1 | repointed hold reads |
| `app/Http/Controllers/Api/Internal/Investigation/WalletHoldController.php` | M | B1 | repointed read; `reference_id` kept by alias |
| `app/Http/Resources/WalletResource.php` | M | P2, B2, B3 | `total_balance`, `reserved_balance`, `available_balance` (scale-8 strings); `collectionWithViews()` |
| `app/Http/Resources/Concerns/PresentsWalletBalances.php` | A | B2 | the one balance presenter |
| `app/Console/Concerns/ReportsCheckOutcome.php` | A | B2, B3 | PASSED/FAILED/SKIPPED convention (fix 4); `fintech.check.outcome` log line |
| `app/Console/Commands/Fintech/WithdrawalHoldsStatusCommand.php` | A | P2, B1, B3 | hold-backed vs legacy populations; AUDIT_REQUIRED line; `active_while_disabled` log |
| `app/Console/Commands/Fintech/WithdrawalHoldsRollbackCheckCommand.php` | A | P2, B1, B2, B3 | exit 1 while active holds exist, resolution per withdrawal; AUDIT_REQUIRED line; review R2: gate DISABLED also exits 1 |
| `app/Console/Commands/Fintech/WithdrawalHoldsExpiryMonitorCommand.php` | A | P2, B1 | expiry alerts, no financial action |
| `app/Console/Commands/Fintech/WithdrawalHoldsRepairCommand.php` | A | B1 | O4 repair CLI (dry-run default) |
| `app/Console/Commands/Fintech/HoldsMigrateStorageCommand.php` | A | B1 | `wallet_holds` to `balance_holds` copy (dry-run default, idempotent, verified) |
| `app/Console/Commands/Fintech/MigrationRollbackPreflightCommand.php` | A | B1, B2, B3 | read-only SAFE/UNSAFE per migration, PARTIAL ROLLBACK RISK warning, AUDIT_REQUIRED line; review R2: gate DISABLED also exits 1 (never SKIPPED) |
| `app/Console/Commands/Fintech/WalletLedgerCompareCommand.php` | A | B2 | MATCH/DRIFT/NOT_COMPARABLE; opens one case per drifting wallet, never corrects |
| `app/Console/Commands/Fintech/WalletIntegrityCheckCommand.php` | M | P2, B1, B2, B3 | withdrawal defects (a) to (g); outcomes; AUDIT_REQUIRED line |
| `app/Console/Commands/Fintech/DetectOrphanHoldsCommand.php` | M | P2, B1, B2 | withdrawal orphan checks; exit 1 on suspects (OD-B2-6) |
| `app/Console/Commands/Fintech/ExpireHoldsCommand.php` | M | B2, B3 | SKIPPED outcome; exits 1 on `AUDIT_UNAVAILABLE` |
| `app/Console/Commands/Fintech/ReconcileCommand.php` | M | B2 | SKIPPED outcome (exit 3) when disabled |
| `.docker/monitoring/grafana/dashboards/wallet-holds-governance.json` | A | B3 | 14-panel Loki dashboard (provisioned file, not verified live) |
| `.docker/monitoring/grafana/provisioning/alerting/wallet-holds-governance.yml` | A | B3 | 7 Grafana alert rules |

### 1.4 Commits

Phase 2 commits (`d70e4e7..03e905c`, 25 commits; full list with dates in `step4-violation-scan.txt`):
- Phase 2: `936d5cf` to `9fa7843`.
- 2B-1: `e90adfa` to `25889aa`.
- 2B-2: `e806157` to `8ada553`.
- 2B-3: `9937fd1`, `61d1bbf`, `6d2bfce`, `0c7079e`, `4685698`, plus this step's commit.

The two owner commits `fe081a7` and `03e905c` are on the same branch and are not part of Phase 2.

Review commits after this report was first written:
- `b2c2dd6`: iteration 1 documentation corrections.
- `4a36389`: R1 code fix and its test.
- `ac0550d`: R2 code fix, its tests and the doc updates.
- `5899fd5`: R1 test ordering.
- The iteration 2 evidence commit, which also updates this report.

The production and test changes of the review fixes are in `phase2b3-runs/iter2-review-fixes.diff`, which covers `b2c2dd6..5899fd5` for `app/`, `tests/` and `docs/`. The complete Phase 2 diff is `phase2-final-complete.diff` plus that file. The 3 production files changed by R1 and R2 are already rows in section 1.3.

This step's commit adds only:
- this report;
- `phase2b3-runs/step4-*.txt`, `step4-scripts/*`, `run.ps1`;
- `phase2-final-complete.diff` and `phase2-final-diffstat.txt`;
- a one-line evidence pointer in `PHASE2-ACTIVATION-GATES.md`.

It contains no production or test change.

## 2. Tests

### 2.0 Post-fix runs (review iteration 2): the current results

These runs used committed HEAD `5899fd5`, which includes the R1 and R2 fixes, with image `sha256:e55e6f7e…a6ebf`, PHP 8.4.28 and test DB `paymentexchange_test`. They ran strictly one after another through `phase2b3-runs/iter2-sequence.ps1`; the progress log is `iter2-sequence-log.txt (copy of the git-ignored iter2-sequence.log)`, 2026-12-13T22:23Z to 2026-12-14T00:23Z. Every file records git HEAD, image id and `php -v`.

| Run | Result | File |
|---|---|---|
| R1 multi-wallet lock-order test (`AuditStreamLockOrderTest`, real processes, audit on) with the per-wallet stream | 2 passed (24 assertions) | `iter2-r1-lock-order-AFTER-fix.txt` (run on the `5899fd5` test code before it was committed; app code identical to `ac0550d`) |
| Same test with `auditStreamId()` temporarily set back to `wallet:YYYY-MM` (never committed) | 2 failed: SQLSTATE 40P01 deadlock between the multi-wallet transaction and the adjust; the unrelated-wallet credit finished after the long transaction | `iter2-r1-lock-order-BEFORE-fix.txt` |
| R2: the 7 test files that call `withdrawal-holds-rollback-check` or `migration-rollback-preflight`, including the new DISABLED (exit 1) and NOT_APPLICABLE (exit unchanged) tests and the `wallet-integrity-check` exit-unchanged assertion | 73 passed (584 assertions) | `iter2-final-r2-command-callers.txt` |
| Same 7 files, audit on | 73 passed (584 assertions) | `iter2-final-r2-command-callers-audit-on.txt` |
| Audit on: the four `phase2b3-*` groups + `withdrawal-holds`, `phase2b1`, `phase2b2`, `bulk-approval` | 327 passed (3006 assertions): the step 4 set plus the 2 new R2 tests | `iter2-final-audit-on-groups.txt` |
| Audit on: `tests/Feature/{Governance,Audit,Fintech,Hotfix}` (after R1; R2 touches no test or command used there) | 364 passed (2818 assertions) | `iter2-audit-on-dirs.txt` (HEAD `b2c2dd6` plus the uncommitted R1 change, committed unchanged as `4a36389`) |
| Audit on: `tests/Feature/Ledger/Concurrency` by path (real parallel processes, crash tests); the workers inherit the env override | 53 passed (1074 assertions): the 51 step 4 tests + the 2 R1 tests | `iter2-final-concurrency-dir-audit-on.txt`; test DB cleanup afterwards in `iter2-final-concurrency-audit-on-db-cleanup.txt` |
| `tests/Feature/Ledger/Concurrency` by path, audit off | 53 passed (1075 assertions) | `iter2-final-concurrency-dir.txt` |
| Full backend suite, attempt 1 of max 2 | see 2.2 | `iter2-final-full-suite-attempt1.txt` |
| `pint --test` on the 2 PHP files added in iteration 2 | PASS | `iter2-pint-new-files.txt` |

Superseded, failed-setup and invalid attempts are kept under `iter2-*` with `SUPERSEDED`, `INVALID` or `attempt` in the name. Each one is explained in `phase2b3-fix-notes.md`. None of them counts as evidence.

### 2.1 Step 4 runs (PRE-FIX: before the review fixes R1 and R2; kept as the record, superseded by 2.0; image `sha256:e55e6f7e…a6ebf`, PHP 8.4.28, PHPUnit 12.5.34, test DB `paymentexchange_test`)

| Run | Result | File |
|---|---|---|
| New groups `phase2b3-audit`, `phase2b3-governance`, `phase2b3-followups`, `phase2b3-gates` | 91 passed (655 assertions) | `step4-new-groups.txt` |
| Audit on (`-e FINTECH_AUDIT_ENABLED=true`): the four `phase2b3-*` groups + `withdrawal-holds`, `phase2b1`, `phase2b2`, `bulk-approval` | 325 passed (2963 assertions) | `step4-audit-on-groups.txt` |
| Audit on: `tests/Feature/{Governance,Audit,Fintech,Hotfix}` | 364 passed (2818 assertions) | `step4-audit-on-dirs.txt` |
| Proof that the override reaches config | `configurationIsCached=false fintech.audit.enabled=true`; without the override `false` | `step4-audit-on-env-proof.txt` |
| Governance: `GovernanceGapsTest` (enforce-off characterization and enforce-on tests, testdox names) | OK, 34 tests (135 assertions) | `step4-governance-characterization-and-enforce-on.txt` |
| Phase 2 groups `withdrawal-holds`, `phase2b1`, `phase2b2`, `bulk-approval` (audit off) | 234 passed (2308 assertions) | `step4-phase2-groups.txt` |
| Governance, Audit, Hotfix, Fintech, Admin directories + `tests/Unit` (audit off) | 898 passed (5906 assertions) | `step4-governance-audit-hotfix-fintech-admin-unit-dirs.txt` |
| `tests/Feature/Ledger/Concurrency` by path (real parallel processes, crash tests) | 51 passed (1051 assertions) | `step4-concurrency-dir.txt` |
| Guest groups `guest-exchange-regression`, `guest-reconciliation`, `guest-manual-review-ops` | 182 passed, 1 skipped (1870 assertions) | `step4-guest-groups.txt` |
| Guard tests (the same 10 paths as the 2B-2 guards run; none changed in 2B-3) | 93 passed, 1 skipped (572 assertions) | `step4-guards.txt` |
| Full backend suite | see 2.2 | `step4-full-suite-attempt1.txt` |
| `pint --test` on the 14 PHP files added in 2B-3 | PASS, 14 files | `step4-pint-new-files.txt` |
| PHPStan | not configured (no `phpstan*` file, no `vendor/bin/phpstan`, no phpstan/larastan in `composer.json`); not run | - |

The audit-on runs cover only tests that do not set `fintech.audit.enabled` themselves. Tests that set it through `config()` keep their own value.

The concurrency assertion count (1051) differs from step 3 (1053) because the parallel tests loop over a variable number of worker results. The test count and outcome are the same.

### 2.2 Full backend suite

**Current (post-fix, review iteration 2).** Attempt 1 of the allowed two completed, so no second attempt was needed. Command: `docker exec payment-exchange-app vendor/bin/phpunit --display-phpunit-notices` on HEAD `5899fd5`. It started 2026-12-13T23:29:41Z and ran 53:34. Nothing else used the test DB: the runs before it in the sequence had finished, and the test DB had 0 other sessions afterwards.

**Result: OK, but there were issues. 1923 tests: 1917 passed, 6 skipped, 0 failed, 0 errors. 16,830 assertions. 129 PHPUnit notices (129 tests triggered 132 notices). Exit 0.** File: `iter2-final-full-suite-attempt1.txt`.

| | Step 4 run (pre-fix) | Post-fix run | Change |
|---|---|---|---|
| Tests | 1921 | 1923 | +2: the 2 new R2 tests in `AuditRequiredGateTest`. The 2 R1 tests are in the concurrency directory, which the default suite excludes |
| Passed | 1915 | 1917 | +2 |
| Skipped | 6 | 6 | 0 |
| Failed / errors | 0 / 0 | 0 / 0 | 0 |
| Assertions | 16,787 | 16,830 | +43 |
| PHPUnit notices | 129 tests / 132 notices | 129 tests / 132 notices | 0 (same split: `ProviderAdapterFactory` 101, `BlockchainScannerManager` 30, `OutboxPublisherService` 1) |

The +43 assertions are:
- the 2 new tests;
- the stream-id and chain assertions added to `AuditCoverageTest`;
- the DISABLED-then-audit-on assertions added to `CommandOutcomeTest`, `ActivationGatesTest`, `RecoveryMatrixGapsTest` and `WithdrawalHoldCommandsTest`.

**Pre-fix record (step 4, superseded).** Same command, started 2026-12-13T15:45:35Z and ran 48:10. OK: 1921 tests, 1915 passed, 6 skipped, 0 failed, 16,787 assertions, 129 tests / 132 notices, exit 0 (`step4-full-suite-attempt1.txt`). Against the 2B-2 baseline (1830 tests, 16,132 assertions), that was +91 tests and +655 assertions, which are exactly the `phase2b3-*` groups.

- **Notices:** all are "No expectations were configured for the mock object for ...": `App\Exchange\ProviderAdapterFactory` 101, `App\Services\Blockchain\BlockchainScannerManager` 30, `App\Services\OutboxPublisherService` 1. This is the same split as in 2B-2. The 22 reporting test classes are pre-existing guest, webhook, quote, router, monitoring and outbox tests. None is a Phase 2 test file.
- **Default suite scope:** the concurrency directory is excluded by `phpunit.xml`, so its 51 tests are counted separately (section 5).

## 3. Migrations

Phase 2B-3 adds no migration. Every Phase 2 migration's `down()` calls `PhaseTwoRollbackGuard::assertSafe()` first. That guard checks the common conditions:
- active holds;
- hold operation records (`MANUAL_HOLD_RELEASE` and `HOLD_REPAIR` approvals);
- hold-backed pending withdrawals;
- repair cases.

It also checks the migration's own conditions.

| Migration | up() | down() |
|---|---|---|
| `2026_12_01_000001_create_wallet_holds_table` (FE-M04, pre-Phase 2) | creates `wallet_holds` (now frozen history) | guard first (B1); UNSAFE while `wallet_holds` has rows |
| `2026_12_01_000002_fix_wallet_holds_unique_constraint` (FE-M04) | unique constraint fix | guard first (B1) |
| `2027_06_01_000001_add_funds_reserved_at_to_withdraw_requests` | nullable `funds_reserved_at`, partial index (brief ACCESS EXCLUSIVE lock) | refuses while hold-backed pending withdrawals or other Phase 2 conditions exist; otherwise drops the index and the column (historical markers of terminal withdrawals are lost) |
| `2027_06_01_000002_..._manual_hold_release` | adds `MANUAL_HOLD_RELEASE` to the operation-type CHECK | refuses while `MANUAL_HOLD_RELEASE` rows or any common condition exist (owner fix 1, B1); otherwise restores the 9-value CHECK |
| `2027_06_02_000001_extend_balance_holds_for_wallet_holds` | wallet columns on `balance_holds`, scoped CHECKs, partial unique indexes, terminal/no-delete/no-truncate triggers | refuses unless every wallet-kind row is a drained, byte-equal copy of a `wallet_holds` row; then deletes the copies and drops the additions |
| `2027_06_02_000002_..._hold_repair` | adds `HOLD_REPAIR` operation type | guard; refuses while `HOLD_REPAIR` rows exist |
| `2027_06_02_000003_..._hold_repair` | adds `hold_repair_ambiguous` case type | guard; refuses while such cases exist |

Step 4 migration checks (read-only):
- `step4-migrations-dev-db.txt` and `step4-migrations-test-db.txt`: all 7 Phase 2 migrations `Ran` on both databases. `migrate:status --pending` reports "No pending migrations", and `migrate --pretend` reports "Nothing to migrate" (exit 0).
- `fintech:migration-rollback-preflight --steps=5` reports all 5 `2027_06_*` migrations SAFE on dev and test, OVERALL SAFE, exit 0 (`step4-recon-commands-*.txt`).

Executed migrate, refusal, single-step rollback and re-apply evidence comes from earlier steps. I did not repeat it in step 4 because 2B-3 changed no migration:
- Phase 2: `PHASE2-MIGRATION-ROLLBACK-REPORT.md`.
- 2B-1: `PHASE2B1-HOLD-STORAGE-REPORT.md` section 5.
- 2B-3 staging-equivalent drill: `phase2b3-runs/drill-rollback-staging-equivalent.txt`, summary `drill-summary.md`.
- Migration tests ran again in step 4 inside the `withdrawal-holds` and `phase2b1` groups: `WithdrawalHoldMigrationTest`, `PhaseTwoRollbackGuardTest`, `StagingRollbackDrillTest`.

## 4. Rollback results

The rollback drill ran on the test DB inside Docker ("staging-equivalent"). **No real staging environment exists, and a real staging drill is still required before activation.**

1. With an active hold, the preflight reported UNSAFE (exit 1). `migrate:rollback --step=1` was refused at the first Phase 2 migration, and the schema fingerprint and migration count were identical before and after.
2. The drain used three routes:
   - reject (hold RELEASED);
   - maker-checker manual release (the maker's own approve was refused);
   - repair branch A (one debit, hold SETTLED; a second approve was refused; still one debit).
3. After the drain, the preflight was still UNSAFE, because the approval records are audit trail and block every Phase 2 migration. I used a **drill-only archive stand-in** to remove them. No owner- or finance-approved archive procedure exists (OD-9/OD-12).
4. Each of the five `2027_06_*` migrations then rolled back with `--step=1`, with a preflight before each.
5. Re-apply passed. The schema differs from the baseline only in the text rendering of 6 equivalent IN-list expressions.
6. The data migration was re-verified: per-state counts and sums EQUAL, and a second run copied 0.

The `2026_12_01_*` migrations were evaluated but not executed, because 35 unrelated migrations sit above them, including guest ones.

The emergency-stop drill (`drill-emergency-stop.txt`):
- Withdrawal flag off: new submissions took the legacy path and existing holds stayed intact.
- Master switch off with active holds: 409 `HOLD_SERVICE_DISABLED`, no write.
- Drain, then rollback-check exit 0, integrity check PASSED, then resume.

Rollback of the feature itself: turn `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED` off, drain, require `fintech:withdrawal-holds-rollback-check` exit 0, then turn the master switch off (runbook section 4 and section 9). A code rollback with flags OFF is always possible. A schema rollback after real holds exist needs an approved archive procedure.

## 5. Concurrency results

`tests/Feature/Ledger/Concurrency` (excluded from the default suite by `phpunit.xml`, run by path) uses real parallel PHP worker processes (`proc_open`). Crash tests kill or throw inside a worker at injected points, using a fault hook that exists only in the test worker.

Post-fix results (HEAD `5899fd5`):
- 53 passed, 1075 assertions, with audit off (`iter2-final-concurrency-dir.txt`).
- 53 passed, 1074 assertions, with `FINTECH_AUDIT_ENABLED=true`, which the worker processes inherit (`iter2-final-concurrency-dir-audit-on.txt`).

Pre-fix step 4 result: 51 passed, 1051 assertions, 1321 s, audit off only (`step4-concurrency-dir.txt`).

| Class | Tests | Covers |
|---|---|---|
| `WithdrawalHoldsConcurrencyTest` | 8 | parallel submits on one wallet reserve only what fits and never go negative; submit racing approve/reject; two approvers settle and debit once; reject racing approve has one winner; racing bulk rejects release each hold once; racing bulk approves settle each hold once |
| `WithdrawalHoldsCrashTest` | 10 | submit/approve/reject atomic when the worker dies or throws (kill and throw data sets) |
| `Phase2b1ConcurrencyTest` | 7 | parallel submits that exactly fit; approve racing reject (one winner); repair branches A/B/C racing (exactly once, one case); retry racing expiry never reactivates a terminal hold; one new attempt after expiry |
| `Phase2b1CrashTest` | 8 | repair branches A/B/C, retry attempt and expiry atomic when the worker is killed or throws |
| `Phase2b2ConcurrencyTest` | 5 | two debits racing on reserved funds never both pass; admin adjust racing submit; exchange debit racing settle; parallel ledger compare opens one drift case |
| `BulkWithdrawalApprovalConcurrencyTest` | 3 | two bulk requests and bulk vs single debit each withdrawal exactly once; overlapping bulk never goes negative |
| `WithdrawalApprovalConcurrencyTest` | 3 | concurrent approvals debit once; approve vs reject serialize; overlapping approvals never go negative (existing) |
| `ConcurrencyTest` | 3 | ledger: concurrent debits never overdraw, lock order prevents deadlock, duplicate idempotency key posts once (existing) |
| `GuestManualReviewConcurrencyTest` | 4 | existing guest test (unchanged) |
| `AuditStreamLockOrderTest` (review R1) | 2 | audit on: a multi-wallet transaction and an adjust of its second wallet both commit with no deadlock; a credit of an unrelated wallet does not wait for the other transaction; every wallet's rows are on its own stream and `fintech:audit-verify` passes. On the old month-wide stream the first test deadlocks (40P01, `iter2-r1-lock-order-BEFORE-fix.txt`) |

With audit on, each wallet's movements serialize on that wallet's own audit stream. Movements of the same wallet already serialize on its row lock. Throughput under production load with audit on was not measured (risk 2).

## 6. Reconciliation results

Both databases are empty of wallets, holds and withdrawals (dev: 0 wallets, 0 holds; test DB after the runs: 0 wallets, 0 holds, 0 withdrawals, 0 cases). The commands can therefore only show that they run and report honestly. They cannot show detection on real data.

The detection logic was proven in tests that ran in step 4:
- `WithdrawalHoldCommandsTest` injects defects (a) to (g), and each is detected and never corrected.
- `WalletLedgerCompareTest` covers DRIFT and NOT_COMPARABLE.
- The withdrawal-hold concurrency and crash tests end with the integrity check (Phase 2 acceptance summary, section 4).
- `RecoveryMatrixGapsTest` covers the missing recovery rows.
- The emergency-stop drill ran `wallet-integrity-check` with holds on: PASSED, exit 0.
- The rollback drill flagged 4 violations, all on its own fabricated history rows.

Step 4 command outcomes, all flags OFF (`step4-recon-commands-dev-db.txt`, `step4-recon-commands-test-db.txt`; the test DB run disabled the read replicas for the process):

| Command | Dev DB | Test DB | Meaning |
|---|---|---|---|
| `fintech:wallet-integrity-check` | SKIPPED, exit 3 | SKIPPED, exit 3 | not executed: holds are disabled. Not a pass. |
| `fintech:detect-orphan-holds` | SKIPPED, exit 3 | SKIPPED, exit 3 | not executed: holds are disabled |
| `fintech:withdrawal-holds-status` | exit 0; both populations 0; 0 active, 0 expired-on-pending, 0 orphans; AUDIT_REQUIRED gate NOT_APPLICABLE | same | informational |
| `fintech:withdrawal-holds-rollback-check` | PASSED, exit 0 (no active withdrawal hold) | PASSED, exit 0 | real check; trivially true on empty data |
| `fintech:withdrawal-holds-expiry-monitor` | exit 0, 0 new alerts | exit 0, 0 alerts | alert only |
| `fintech:migration-rollback-preflight --steps=5` | PASSED, 5 SAFE, exit 0 | PASSED, 5 SAFE, exit 0 | real check |
| `fintech:wallet-ledger-compare` | SKIPPED, exit 3 (no wallet; ledger off) | SKIPPED, exit 3 | nothing verified; gives no assurance until the ledger is on and wallets exist |
| `fintech:ledger-trial-balance` | exit 0, `Status: OK`, no assets, 13 integrity counters 0 | same | trivially balanced on an empty ledger |
| `fintech:reconciliation-status` | exit 0; engine DISABLED (shadow); 0 open cases; last completed run 2026-12-13 13:46 UTC (a scheduled run on dev), dead-man OK | exit 0; 0 cases; no completed run, dead-man OVERDUE | informational; the test DB has never had a reconciliation run |

These outcomes were recorded before the review fixes and were not re-recorded. Neither fix changes them with all flags off. R1 only renames the stream of audit rows, and audit is off. R2 only changes the DISABLED case, and with every activation flag off the gate is NOT_APPLICABLE. `AuditRequiredGateTest::test_gate_not_applicable_keeps_the_exit_of_both_commands_for_either_gate_setting` asserts the unchanged exits.

## 7. Outstanding risks and open owner decisions

### 7.1 Risks (consolidated from every Phase 2 report and review, de-duplicated, ranked)

**High: must be resolved or explicitly accepted before any activation**

1. **External gates not passed.** The independent security review, independent ledger review, finance sign-off and a real staging drill are all NOT PASSED (`PHASE2-ACTIVATION-GATES.md`). The security review is internal only.
2. **Audit is implemented but not enabled or verified on any environment (O6).** The owner must add `FINTECH_AUDIT_ENABLED=true` and verify it with `fintech:audit-verify` per stream. Wallet streams are now one per wallet (`wallet:{id}:YYYY-MM`), so verification needs one call per wallet stream (there is no all-streams option).
   - Review R1 found that the first 2B-3 version took one month-wide `wallet:YYYY-MM` advisory lock after the wallet row lock. That serialized all wallet movements and deadlocked multi-wallet transactions with an adjust or approve on their second wallet. The multi-wallet transactions are deposit bulk confirm and exchange buy completion. PostgreSQL aborted one side (40P01) and the writer reported it as `AUDIT_UNAVAILABLE`.
   - The fix is one stream per wallet. `AuditStreamLockOrderTest` reproduces the 40P01 on the old key and passes on the new one.
   - Remaining paths with the same shape, documented and not changed:
     - the month-wide `deposit:YYYY-MM` stream inside deposit bulk confirm (deposit area, protected);
     - `hashtext()` key collisions between stream ids.
   - A deadlock inside the writer is still reported as `AUDIT_UNAVAILABLE`, not as a retryable conflict. This is an open owner decision (7.2).
   - The concurrency directory was run with audit on (section 5). Production load with audit on was not measured.
3. **Leftover active holds become spendable when the master switch is off.** The guard returns before any query. Admin adjust and exchange debits can then spend reserved funds if the drain is skipped. The only protection is procedural: rollback-check exit 0 is a hard precondition (runbook section 4), plus the `fintech.holds.active_while_disabled` alert. No code blocks the switch.
4. **Schema rollback after real use is blocked or partial (OD-9, OD-12).**
   - Approval records, repair cases and wallet-kind hold history block Phase 2 `down()` permanently without an approved archive procedure. The drill needed a stand-in.
   - A multi-step rollback can partially apply, because newer migrations do not check older migrations' specific conditions. The preflight warns, and the runbook requires `--step=1`.
   - A code rollback with the flags off is always possible.
5. **The ledger is not authoritative, and the continuous comparison gives no assurance yet (O5).** `wallet-ledger-compare` is SKIPPED until `fintech.ledger.enabled` is on. The legacy journal mirror swallows posting failures (`WalletLedgerService.php:319-323`), so a wallet debit can commit without a journal entry; both drills hit this. Question 3 of the ledger review request covers it.
6. **Governance is not enforced.** With `FINTECH_GOVERNANCE_ENFORCE` false, the 7 governed admin money routes and bulk-action need only the `admin` alias. Self-action, large-withdrawal on bulk and repair, and the bulk cap apply only under enforce.
7. **Evidence comes from an image built from an uncommitted `Dockerfile`.** All evidence must be regenerated from one committed image on staging or CI.

**Medium**

8. The large-withdrawal threshold is labelled USD but compared with the amount in the withdrawal's own currency (pre-existing).
9. A `transaction_hash` longer than 64 characters makes the processing/complete audit insert fail. With audit on, that completion fails closed with 503 (pre-existing column limit).
10. Recovery matrix findings:
    - R-1: approving a pending withdrawal with a PARTIALLY_SETTLED hold writes nothing but returns 500 instead of 409.
    - R-2: a DISPUTED hold is not counted as reserved, yet it blocks a schema rollback.
    - R-3: rows 6, 8, 13 and 19 have no tooling beyond detection plus a manual case.
    - R-4: rejecting with a PARTIALLY_SETTLED hold releases the remainder without forcing an investigation.
11. Mixed population. Legacy pending withdrawals are not encumbered. With holds on, they can be refused at approval when newer holds reserve the funds (OD-B2-1). Draining the queue before activation avoids this. There is no backfill (owner decision 3).
12. An expired hold on a pending withdrawal blocks approval (`HOLD_EXPIRED`) until an operator rejects it. Expired holds are terminal (O3). No operator retry path is built (OD-4). TTL defaults to none.
13. Monitoring is not live:
    - Grafana is not running (`step4-grafana-check.txt`: localhost:3001 does not answer, and no grafana, loki or prometheus container exists), so the dashboard and rules were never loaded.
    - The alerts see only scheduler runs, and the check commands are not scheduled (OD-C4).
    - There is no contact point.
    - The guard-spike threshold (10 per 15 min) is unconfirmed.
14. An empty canary list means every wallet reserves (OD-C1). A forgotten list does not fail safe.
15. Exchange buy completion (D3) does not lock the `exchange_requests` row. This is a pre-existing double-complete race; the exchange state machine is out of scope.
16. With the ledger on, `WalletBalanceReader::getBalance()` can double count a wallet that has accounts in both engines (reported as `ambiguous_ledger_mapping`).
17. Exchange refusals carry no `code` key (OD-B2-11), so clients cannot tell "reserved" from "insufficient" except by message text.
18. Once holds are on, clients that read `withdrawal/currencies` `available_balance` as total will see smaller numbers. `legacy_total_balance` stays at least 90 days (OD-B2-12).
19. The single-writer rule for holds rests on an architecture regex scanner and DB triggers. A database superuser can disable the triggers.
20. 2B-3 behavior choices that the owner has to confirm:
    - bulk stops at the first `AUDIT_UNAVAILABLE`;
    - under enforce, a legacy pending self-reject (no money moves) stays allowed;
    - mark-processing and complete reuse `approve-withdrawal`;
    - `tests/TestCase.php` sets `required_for_activation=false` as a test default (the production default stays true);
    - review R2, decision A (owner-delegated): `withdrawal-holds-rollback-check` and `migration-rollback-preflight` exit 1 when the gate is DISABLED, and `wallet-integrity-check` keeps its exit code. A drain with the master switch on therefore needs audit on. Option B, where the integrity check also fails, stays available if the owner asks for it.

**Low**

21. Payloads written before the storage move reference `wallet_holds` ids (mapping `source_wallet_hold_id`). The `agio-investigation` contract still names `wallet_holds` (OD-2). The old guest guard tests count the frozen `wallet_holds` (OD-3; `GuestHoldIsolationTest` covers `balance_holds`).
22. Repair journal evidence models only the legacy engine reference. `--seal` has never run on a real database.
23. The marker migration takes a brief ACCESS EXCLUSIVE lock. Lock duration on large tables was not measured.
24. Pre-existing PHPUnit mock notices (`ProviderAdapterFactory`, `BlockchainScannerManager`, `OutboxPublisherService`). None comes from a Phase 2 file (2B-2 inventory). PHPStan is not configured.
25. With the feature disabled, `guest-reconciliation-report` and `guest-manual-review-sla --emit-breaches` still exit 0. They are kept under Guest Exchange protection.
26. The local environment has lost long runs before (2B-2: two of three full-suite attempts). Release-candidate evidence should come from CI or staging.
27. Drill artifacts: the rollback transcript contains one already-used repair confirm token from the test DB. The integrity violations in that drill come from fabricated history rows.
28. The owner commits `fe081a7` (frontend guest `/me` refetch) and `03e905c` (`docker-compose.yml`) landed on this Phase 2 branch during step 4. They are outside Phase 2. The owner should confirm they belong on this branch before any merge.

### 7.2 Open owner decisions

| Id | Decision | Current state |
|---|---|---|
| O1 | hold storage on `balance_holds` via `HoldService` | implemented (2B-1); confirm |
| O2 | admin adjust and registered-user exchange debits respect available | implemented (2B-2), active only while holds are on |
| O3 | expired holds terminal; retry = fresh validation + new hold attempt | terminal implemented; no operator retry path (OD-4) |
| O4 | controlled idempotent repair | implemented (branches A/B/C); needs `repair_enabled` (off) |
| O5 | ledger authority; standardized balance strings; continuous comparison | fields standardized; comparison SKIPPED until the ledger is on; ledger not authoritative |
| O6 | enable `FINTECH_AUDIT_ENABLED=true` and verify | **owner action**: add `FINTECH_AUDIT_ENABLED=true` to the target environment; verify with `php artisan tinker --execute="echo var_export(config('fintech.audit.enabled'), true);"` (must print `true`) and `php artisan fintech:audit-verify --stream=<stream_id>` per stream (`FINTECH_ENGINEERING_AUDIT_FRAMEWORK.md` 11.5) |
| OD-1 to OD-11 (2B-1) | legacy LedgerService hold methods, investigation contract, old guest guard counts, retry after expiry, WalletBalanceSource fix, break-glass repair, status trigger, amount width, irreversible storage migration, repair switch scope, SKIPPED exit 6 | defaults applied as listed in `PHASE2B1-HOLD-STORAGE-REPORT.md` section 9; confirm |
| OD-12 | newer migrations also refuse on older migration-specific conditions | not done; preflight warns, runbook requires `--step=1` |
| OD-B2-1 to OD-B2-12 | legacy approvals guarded, no override to spend reserved, scale 8, fix-5 strategy, compare cadence, orphan exit 1, guest exit codes, repair SKIPPED 6, expire-holds `--allow-skip`, manual release code, exchange `{message}` shape, 90-day `legacy_total_balance` | defaults applied (`PHASE2B2-AVAILABLE-BALANCE-REPORT.md` section 11); confirm |
| OD-C1 to OD-C4 | empty canary = all; wave 1 wallet ids, caps, window, lead; wave 2; scheduling of check commands | open (`PHASE2-CANARY-PROPOSAL.md`) |
| R-1, R-2 | 409 for partially settled hold; DISPUTED semantics | open (`ACTIVE_HOLD_RECOVERY.md`) |
| 2B-3 choices | bulk stop on audit failure; legacy self-reject; `approve-withdrawal` reuse; test default `required_for_activation=false`; guard-spike threshold | applied; confirm |
| Review R2 | DISABLED gate in readiness commands | decision A applied (owner-delegated); option B available on request |
| Review R1 follow-ups | map 40P01/55P03 inside the audit writer to a retryable conflict instead of 503 `AUDIT_UNAVAILABLE` (changes the HTTP contract); per-entity `deposit:` stream (deposit area is protected) | open; not implemented |
| Archive procedure | how operation records and hold history are archived before a schema rollback | none exists (OD-9/OD-12) |
| Dockerfile / image | commit or discard the working-tree `Dockerfile` change; build the release image | open |
| Canary list | pick the wallets on the target environment (dev has 0 wallets) | open |
| TTL, expiry-monitor schedule, backfill | TTL value (default none); schedule; any backfill needs finance approval and a reviewed plan | open; nothing built for backfill |
| Staging | provision staging and repeat both drills from a committed image | open |
| Independent security review | `PHASE2-INDEPENDENT-REVIEW-REQUEST.md` | NOT PASSED |
| Independent ledger review | `PHASE2-LEDGER-REVIEW-REQUEST.md` | NOT PASSED |
| Finance sign-off | `PHASE2-FINANCE-SIGNOFF.md` | NOT PASSED |
| Governance enforcement | separate decision after the security sign-off | `FINTECH_GOVERNANCE_ENFORCE` false |
| Owner commits on this branch | `fe081a7`, `03e905c` | confirm they belong here |

## 8. Plain statement

- **Reservation flags OFF.** `fintech.wallet.holds_enabled`, `fintech.wallet.withdrawal_holds.enabled` and `withdrawal_holds.repair_enabled` all default to false (`config/fintech.php:128,135,146`). The canary list is empty. The effective dev values are false (`step4-recon-commands-dev-db.txt`).
- **Governance enforce false** (`config/fintech.php:32`, effective false).
- **Ledger not authoritative** (`config/fintech.php:383`, effective false).
- **Audit not enabled in any `.env` by this work.** `.env`, `.env.docker`, `.env.example` and `.env.testing` set none of the activation or audit keys, and none of them has a commit in `d70e4e7..HEAD`. The app process has 0 `FINTECH_*` variables (`step4-flag-sources.txt`). `FINTECH_AUDIT_ENABLED` was turned on only per process for the audit-on test runs and drills. The only added config line that defaults to true is `audit.required_for_activation`, a guard that refuses activation without audit; it does not activate anything.
- **Guest Exchange untouched by Phase 2.**
  - Path filter (`step4-violation-scan.txt`) over `d70e4e7..HEAD` with the case-insensitive regex for guest, GuestExchange, GuestOrder, ExchangeRequest, provider, quote, pricing, deposit, `app/Models/Order.php`, OrderState, orders, `.env`, docker-compose, phpunit.xml, Dockerfile and agio-investigation. It matched only:
    - evidence logs of guest test runs;
    - `app/Providers/AuditServiceProvider.php` ("Provider" in the class name; not a provider integration);
    - the new guard test `tests/Feature/Phase2b2/GuestHoldIsolationTest.php`;
    - `docker-compose.yml`, from owner commit `03e905c`, which is not Phase 2.
  - No guest, order, provider, quote, pricing or deposit application file is in any Phase 2 commit.
  - The owner's own commit `fe081a7` changed frontend guest `/me` behavior outside Phase 2.
  - Step 4 guest groups (pre-fix): 182 passed, 1 skipped. Guards: 93 passed, 1 skipped. The post-fix full suite contains the same guest tests and passed (2.2). The review fixes touch no guest file (`iter2-review-fixes.diff`).
  - `HoldService` refuses `guest_exchange` references, and `GuestHoldIsolationTest` asserts zero guest holds with every hold flag on.
- **Violation scan of the Phase 2 commits: no violation to fix.**
  - `Dockerfile`, `phpunit.xml` and `.env*` are not in any commit.
  - `docker-compose.yml` appears only through the owner commit `03e905c`, which I left as it is.
  - The enabled-flag scan found 2 added lines: a SKIPPED message string that names `FINTECH_RECONCILIATION_ENABLED=true`, and the `required_for_activation` guard default. Neither enables a feature.
- **Production activation is NOT approved** and requires the owner's separate written approval. Governance enforcement and production reservations stay off until every applicable gate in `PHASE2-ACTIVATION-GATES.md` is PASSED and separately approved.
