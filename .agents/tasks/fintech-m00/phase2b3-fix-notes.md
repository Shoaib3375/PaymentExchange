# Phase 2B-3 review loop: fix notes

## Iteration 1 (integration check)

`review-phase2b3.json` did not exist, so this was iteration 1: an integration check of the whole Phase 2B-3 work. HEAD at the start was `4af36c0`; the base is `8ada553` (`phase2b3-base-sha.txt`).

Evidence: `phase2b3-runs/iter1-integration-check.txt`. It records the image `sha256:e55e6f7e...a6ebf` and PHP 8.4.28, the effective flag values and row counts on the dev and test DBs, and the host-side git checks. No test suite was re-run, because no production or test file changed in this iteration.

### Checks and results

| Check | Result |
|---|---|
| Diff `8ada553..HEAD` | 135 files. Production changes are under `app/`, `config/`, `routes/` and `bootstrap/`, and tests under `tests/Feature/Phase2b3` plus 5 touched test files. The rest is docs and evidence. Two commits are not Phase 2: `fe081a7` (frontend guest `/me` refetch, 3 `frontend/` files) and `03e905c` (`docker-compose.yml` NODE_OPTIONS). Both came from the separate owner-requested task `.agents/tasks/guest-me-refetch/` and are already disclosed in the final report (sections 0, 1.1, 7.1 risk 28, 7.2, 8). I left them alone. Reverting them would change behavior the owner asked for. |
| Protected-file scan | The only hits are guest test-run evidence logs, `app/Providers/AuditServiceProvider.php` (an audit provider, not a provider integration) and `docker-compose.yml` via `03e905c`. `Dockerfile`, `phpunit.xml` and `.env*` appear in no commit. The step 4 commit `4af36c0` has 29 files, all under `.agents/` or `docs/`. The working-tree `Dockerfile` change is still uncommitted and was not touched. |
| Enabled-flag scan | One added non-test line defaults to true: `audit.required_for_activation`, a refusal guard. Effective values on dev and test are false for `holds_enabled`, `withdrawal_holds.enabled`, `repair_enabled`, `governance.enforce`, `audit.enabled`, `ledger.enabled`, `ledger.authoritative` and `reconciliation.enabled`. The canary list is `[]`. The app process has 0 `FINTECH_*` env vars. |
| Reported step 4 results vs run files | All match: 91/655, 325/2963, 364/2818, 34/135, 234/2308, 898/5906, 51/1051, 182+1 skipped/1870, 93+1 skipped/572, and the full suite at 1921 tests (1915 passed, 6 skipped, 16787 assertions, 129 tests / 132 notices, exit 0). Recon outcomes match too (SKIPPED exit 3, PASSED exit 0 as stated). |
| Step 2/3 results vs run indexes and the audit framework doc | Match: 302/2751, 9-failed first run (all `ReconciliationCaseStatusTransitionTest`), 364/2818, step 3 91/655 and the other figures. |
| Report section 1.3 production file list | All 69 production files and both monitoring files are listed. |
| Complete diff | Regenerated with the documented command: byte-identical, SHA-256 `EA44077F...0A10D5`. |
| Monitoring signals | Every alert and dashboard string is emitted by app code (`fintech.check.outcome`, `fintech.wallet_ledger_drift`, `fintech.audit.unavailable`, `fintech.available_balance_guard.refused`, `fintech:withdrawal-holds-expiry-monitor: expired_on_pending_withdrawal`, `fintech.holds.active_while_disabled`). The datasource uid `loki` exists, and the provisioning folders are mounted by `docker-compose.monitoring.yml`. Grafana is still not running and no grafana, loki or prometheus image is pulled locally, so the dashboard and alerts remain "not verified live". |
| Governed routes | `governed.can` sits on 7 routes (freeze, unfreeze, adjust, approve, mark-processing, complete, reject), as reported. Release and repair use `can:` permissions. |
| Test and dev DB state | 0 wallets, holds, withdrawals, cases and approval requests on both. |

### Fixes (docs only, no behavior change)

1. `PHASE2-FINAL-REPORT.md` section 1.1 said "`git apply --check --reverse` against the working tree passed". Today that check fails on `PHASE2-ACTIVATION-GATES.md`, because `4af36c0` edited that file after the diff was cut at `03e905c`. I replaced the claim with the byte-identity check and explained the expected reverse-apply failure.
2. `PHASE2-FINAL-REPORT.md` section 0 said every `phase2b3-runs/*` file came from the app image with PHP 8.4.28. That was inaccurate in three ways:
   - The database-only files (schema compare, test-DB restores, canary query) ran in `postgres:16-alpine` and record that image.
   - The host-side checks ran no PHP.
   - The 2B-2 full suite and the 2B-2 review-iteration runs report PHP 8.4.28 but never recorded an image id, so "same image" was an inference.

   I split the table to say which image each evidence item came from, labelled the inference, and corrected the "each step 4 file has an image header" sentence.

Nothing required a product decision. No flag was enabled, and no production, test, guest, `Dockerfile`, `docker-compose.yml`, `phpunit.xml` or `.env*` file was touched.

## Iteration 2 (review `review-phase2b3.json`, verdict CHANGES_REQUESTED)

HEAD at the start: `b2c2dd6`. Every run file is under `phase2b3-runs/iter2-*`, produced one at a time by `phase2b3-runs/iter2-run.ps1` (a copy of `run.ps1` with its own header). Each file records git HEAD, container image `sha256:e55e6f7ee78e5fe6184c75b4bb50c7d88a35f395bed0a4116c4e519eaa2a6ebf` and `php -v` (PHP 8.4.28).

### P2B3-R1 (blocking): global `wallet:` audit stream deadlocks with multi-wallet transactions

Status: fixed with the reviewer's preferred option (commit `4a36389`).

- Change: `WalletLedgerService::auditStreamId(int $walletId)` returns `wallet:{id}:YYYY-MM`. `record()` (credit/debit rows), `freeze/unfreeze` and `Api\Admin\WalletController::adjust` (`wallet.adjusted`) use it. Every one of these writers already holds that wallet's row lock when it calls the writer, so the advisory lock follows a lock the transaction already has and adds no new lock ordering. Audit off: nothing is written, so behavior is identical. Nothing user-visible changes; only the stream id of wallet audit rows (audit is off everywhere).
- New real-process test `tests/Feature/Ledger/Concurrency/AuditStreamLockOrderTest.php` with worker `tests/Support/audit_lock_order_worker.php` (audit on in the workers):
  1. One transaction credits wallet A, sleeps 8 s, credits wallet B (the lock sequence of deposit bulk confirm and exchange buy completion). An admin adjust of wallet B starts 0.5 s after T1 signals that it holds A. Both must succeed, each wallet's rows must be on its own stream, and `fintech:audit-verify` must pass for both streams.
  2. The same long transaction plus a credit of unrelated wallet C. The credit must commit before the long transaction does (ordering by absolute timestamps, not a fixed duration).
- Test ordering, final version (`5899fd5`): T1 writes a signal file once it holds wallet A. T2 waits for that file and then 0.5 s more. A timestamp version had failed its own precondition once, because T1's process started slowly (`iter2-r1-lock-order-AFTER-fix-attempt-timing-precondition-flake.txt`).
- Proof that the test detects the finding: `iter2-r1-lock-order-BEFORE-fix.txt` ran the final test with `auditStreamId()` temporarily returning the old `wallet:YYYY-MM`. The edit was in place before the run started.
  - Test 1 got `SQLSTATE[40P01] deadlock detected` ("waits for ExclusiveLock on advisory lock ... blocked by process ...").
  - In test 2, the unrelated credit finished after the long transaction.
  - The temporary line was reverted right after. `git diff --quiet -- app` then exited 0, and the line is in no commit.
- Earlier attempts are kept and labelled. None of them is evidence:
  - `...-INVALID-worker-read-host.txt`: the worker emptied the read-host list.
  - `...-attempt1-cold-start-timing.txt`: cold process start hid the race.
  - `...-attempt2-precondition-timing.txt`, `...-attempt3-threshold-version.txt` and `...-attempt4-ordering-by-timestamps.txt`: earlier timing versions, all already showing the 40P01.
  - `...-INVALID-temp-edit-applied-during-run.txt`: the temporary edit landed while that run was starting.
  - `iter2-r1-lock-order-AFTER-fix-threshold-version.txt` and `...-AFTER-fix-working-tree.txt`: earlier versions, passed.
- `iter2-r1-lock-order-AFTER-fix.txt`: 2 passed (24 assertions), audit on, final test.
- `AuditCoverageTest` now asserts the per-wallet stream id on the adjust, credit, freeze and unfreeze rows, and verifies the freeze stream chain.
- Residual paths, documented rather than changed:
  - `deposit:YYYY-MM` is still month-wide. `DepositRequestController::bulkAction` writes it after each item's wallet credit, inside one transaction over several wallets. A single deposit confirm that already holds the second wallet's row lock then waits for the `deposit:` stream: the same cycle shape. This stream predates Phase 2B-3 (m03, `77d0213`), and the deposit area is protected, so I did not change it.
  - `hashtext()` maps stream ids to 32-bit keys. Two different streams can share a key and then serialize, or in rare cases form a cycle.
  - A deadlock raised inside the writer is still reported as `AUDIT_UNAVAILABLE`. With per-wallet streams the writer no longer waits on a wallet stream lock that another wallet transaction holds, so this needs one of the residual paths above. Mapping 40P01/55P03 to a retryable conflict would change the HTTP response, so it is recorded as an open owner decision, not implemented.

- Docs: `FINTECH_ENGINEERING_AUDIT_FRAMEWORK.md` now covers R1 in several places:
  - Section 2.5 no longer says deadlock risk "is eliminated". It explains the advisory-after-row-lock cycle and the per-entity stream rule.
  - The stream table (2.4), the observer map (6), the stream list (11.5) and the lock orders (11.6) use `wallet:{wallet_id}:YYYY-MM`.
  - Section 11.6 lists the remaining paths and the open 40P01/55P03 classification decision.
  - Section 11.4 lists the audit-on runs of this iteration.
- Final report: risk 2 and section 7.2 also record the remaining paths and the open classification decision.

### P2B3-R2 (non-blocking): readiness commands pass with the AUDIT_REQUIRED gate DISABLED

Status: fixed (commit `ac0550d`). Both options in the finding change command behavior, so I asked with a warning message. The workflow lead answered with an owner-delegated decision: **A**.

- Code: `AuditActivationGate::failsReadiness()` is true for FAILED and DISABLED. `fintech:withdrawal-holds-rollback-check` and `fintech:migration-rollback-preflight` use it, so DISABLED now exits 1. In the preflight, the early "nothing evaluated" path is never SKIPPED, even with `--allow-skip`. `fintech:wallet-integrity-check` is unchanged: it prints DISABLED and keeps its exit, so its alert does not fire constantly. With every activation flag off, the gate is NOT_APPLICABLE and nothing changes. The runtime refusal stays switchable.
- Tests: two new tests in `AuditRequiredGateTest`:
  - `test_gate_disabled_fails_the_rollback_check_and_the_migration_preflight_with_exit_1` asserts exit 1 for both commands, never SKIPPED, integrity check exit 0 with DISABLED printed, and exit 0 for both with audit on.
  - `test_gate_not_applicable_keeps_the_exit_of_both_commands_for_either_gate_setting` asserts exit 0/0/3 for `required_for_activation` true and false.
- Four existing characterizations expected exit 0 from the rollback check with holds on and audit off: `CommandOutcomeTest`, `ActivationGatesTest` (stop/verify/drain/resume), `RecoveryMatrixGapsTest` (DISPUTED hold) and `WithdrawalHoldCommandsTest`. `iter2-r2-command-callers-before-test-update.txt` shows those 4 failing on the new code. They now assert exit 1 with `DISABLED` first, set audit off explicitly so that an audit-on run sees the same thing, and then assert exit 0 with audit on.
- Docs:
  - `COMMAND_OUTCOMES.md` has a new section, "AUDIT_REQUIRED gate sub-check", with the decision, the per-command table and the note that B is an optional follow-up.
  - `PHASE2-ACTIVATION-GATES.md` has a new gate 13 row.
  - The runbook says audit must be on for the drain: section 4 items 3 and 6, and section 9 step 4.
  - The audit framework doc section 11.3 is updated.

### Superseded and invalid run files (not evidence)

- `iter2-new-groups-INVALID-comma-group-syntax.txt`: a comma-separated `--group` found no tests.
- `iter2-new-groups-SUPERSEDED-before-R2.txt` (91 passed) and `iter2-audit-on-groups-SUPERSEDED-before-R2.txt` (325 passed): ran after R1 but before R2.
- `iter2-concurrency-dir-audit-on-attempt1-1-timing-failure.txt`: 52 passed and 1 failed. The failure was the first version of the R1 test, with a fixed 3 s threshold, on a slow run. The unrelated credit took 3.2 s and did not wait for the other transaction. The test was then changed to check ordering. The DB state around that run is in `iter2-concurrency-audit-on-db-state.txt`.
- `iter2-r2-command-callers-SUPERSEDED-before-explicit-audit-off.txt` and `iter2-r2-command-callers.txt` / `...-audit-on.txt`: R2 runs before the commit. They are superseded by the `iter2-final-*` runs.

### Agent restart (2026-12-13T22:0xZ)

The owner closed the agent session at about 22:01Z. Two runs that this session had started 11 s apart (`iter2-new-groups.txt` and `iter2-phase2-groups.txt`) kept running in the container as orphans and overlapped on the test DB, with no host side capturing their output. After the restart I terminated both, confirmed 0 test-DB sessions and 0 leftover rows, and renamed the files `...-INVALID-overlapping-orphaned.txt`. They are not evidence. Every later run went through one sequential driver.

### Post-fix verification (HEAD `5899fd5`, driver `iter2-sequence.ps1`, log `iter2-sequence-log.txt (copy of the git-ignored iter2-sequence.log)`, 22:23Z to 00:23Z, one docker exec at a time)

| Run | Result |
|---|---|
| `iter2-final-r2-command-callers.txt` (7 files that call the two commands) | 73 passed (584 assertions) |
| `iter2-final-r2-command-callers-audit-on.txt` | 73 passed (584 assertions) |
| `iter2-final-audit-on-groups.txt` (phase2b3 + Phase 2 groups, audit on) | 327 passed (3006 assertions) |
| `iter2-final-concurrency-dir-audit-on.txt` (real processes, audit on) | 53 passed (1074 assertions) |
| `iter2-final-concurrency-audit-on-db-cleanup.txt` | removed 536 audit rows and 2 orphan `activity_log` rows that the harness tearDowns leave; test DB back to 0 |
| `iter2-final-concurrency-dir.txt` (audit off) | 53 passed (1075 assertions) |
| `iter2-final-full-suite-attempt1.txt` (attempt 1 of 2) | OK: 1923 tests, 1917 passed, 6 skipped, 0 failed, 16,830 assertions, 129 tests / 132 notices (same split as step 4), 53:34, exit 0 |

Earlier in this iteration:
- `iter2-audit-on-dirs.txt`, after R1: 364 passed (2818 assertions).
- `iter2-pint-new-files.txt`: PASS.

After the full suite, the test DB had 0 audit rows, users, wallets, holds, withdrawals and `activity_log` rows, and 0 other sessions.

`PHASE2-FINAL-REPORT.md` was updated:
- a review update note in the header;
- section 2.0 with the post-fix runs, with section 2.1 kept and labelled pre-fix;
- section 2.2 with the post-fix full suite, keeping the pre-fix record;
- section 5 with the post-fix concurrency results and the `AuditStreamLockOrderTest` row;
- section 6 with a note that the all-flags-off command outcomes are unaffected;
- risks 2 and 20, and section 7.2;
- sections 1.3 and 1.4, plus the new `phase2b3-runs/iter2-review-fixes.diff` (`b2c2dd6..5899fd5` for `app/`, `tests/` and `docs/`: 17 files, +557/-32, SHA-256 `B794C310...FB84585`), which together with `phase2-final-complete.diff` forms the complete Phase 2 diff.

Scope check: `git diff --name-only b2c2dd6 5899fd5` contains no `Dockerfile`, `docker-compose.yml`, `phpunit.xml`, `.env*`, guest, order or frontend path. The owner's uncommitted `Dockerfile` edit and the commits `fe081a7` and `03e905c` were not touched. Every flag stays off: no config default changed, and `FINTECH_AUDIT_ENABLED=true` was set only per `docker exec` process.
