# Phase 2B-1 Report: hold storage on `balance_holds`, terminal expiry, hold repair, rollback guard

Branch `fintechEngineeringIntegration`, base `9fa7843359ca7a196504fa9d77e2bc1e60b213ef` (`.agents/tasks/fintech-m00/phase2b1-base-sha.txt`). Not pushed. Commits: `e90adfa` (brief, base sha, design), `2770926` (storage migration), `e94b1d6` (repair and rollback guards), plus the step 4 commit with this report, docs and one preflight fix. Raw outputs: `.agents/tasks/fintech-m00/phase2b1-runs/` (files `step4-*` for this step).

Plain statements:
- Reservation flags are OFF (`fintech.wallet.holds_enabled`, `fintech.wallet.withdrawal_holds.enabled` and the new `fintech.wallet.withdrawal_holds.repair_enabled` all default false; no `.env*` file was changed).
- Governance enforce is false (`FINTECH_GOVERNANCE_ENFORCE` untouched).
- Guest Exchange is untouched: no guest, guest/orders, legacy guest exchange, provider, quote/pricing or deposit file is in the diff.
- Production activation is NOT approved.
- PHPStan is not configured in this repository; no static analysis beyond Pint and the project's own scanner tests was run.

## 1. Design and mapping

Full design: `.agents/tasks/fintech-m00/phase2b1-design.md`. Storage reference: `docs/fintech/HOLD_STORAGE_MIGRATION.md`.

- O1 storage. Migration `2027_06_02_000001` extends `balance_holds` with a discriminator `hold_kind` (default `ledger_account`, so legacy rows and the legacy `LedgerService` writer are unchanged) and the wallet-hold columns (wallet_id, user_id, asset_id, purpose, reference_key, settled_amount, state, expires_at, settled_at, released_reason, actor_id, metadata, attempt, source_wallet_hold_id). It adds 9 CHECKs, partial unique indexes `bh_wallet_unique_attempt` and `bh_wallet_one_active_per_ref`, lookup and expiry indexes, a row trigger (terminal rows immutable, identity frozen, no delete, legacy `status` synced from `state`) and a TRUNCATE guard. Two lossless relaxations: `ledger_account_id` nullable (CHECK keeps it required for legacy rows) and `amount` numeric(30,8) to (40,18).
- `WalletHold` keeps its class name and points at `balance_holds` with a global scope `hold_kind = 'wallet'`. `BalanceHold` (legacy) has the opposite scope. `HoldStore` is the read-only builder. `wallet_holds` is deprecated, frozen, never deleted from.
- Single writer: `tests/Unit/Architecture/HoldSingleWriterTest` (scanner plus self-test). Allow-list: `HoldService`, `HoldsMigrateStorageCommand`, legacy `LedgerService` and `BalanceHold` (legacy kind, no `app/` caller, OD-1).
- O3: SETTLED, RELEASED, EXPIRED are terminal in `HoldService` and in the DB trigger. A retry on the same reference inserts a new row with `attempt + 1` after funds are recomputed under the wallet lock, with its own audit and outbox entry. No operator retry path (OD-4).
- O4: `RepairWithdrawalHold` with branches A (debit once and settle), B (settle as reconciled, no debit, balance unchanged) and C (one `hold_repair_ambiguous` reconciliation case, no financial change). It runs only after a maker-checker `HOLD_REPAIR` approval (`repair-wallet-hold` permission for `finance_admin` and `super_admin`) and behind the switch `repair_enabled` (default false). The command `fintech:withdrawal-holds-repair` defaults to a dry-run and uses distinct exit codes (0, 1, 2, 3, 4, 5, 6 = SKIPPED).
- Fix 1: `PhaseTwoRollbackGuard::assertSafe()` is the first statement of all 7 Phase 2 and 2B-1 `down()` methods, including the MANUAL_HOLD_RELEASE migration. It refuses with active holds, MANUAL_HOLD_RELEASE/HOLD_REPAIR approval rows in any status, hold-backed pending withdrawals or `hold_repair_ambiguous` cases. Read-only `fintech:migration-rollback-preflight --steps=N` runs the same checks without changing anything.

## 2. Production files changed vs base (git diff --name-only 9fa7843..HEAD plus this step)

Added:

| File | Justification |
|---|---|
| `app/Console/Commands/Fintech/HoldsMigrateStorageCommand.php` | data migration `wallet_holds` to `balance_holds` (dry-run default, idempotent, verified) |
| `app/Console/Commands/Fintech/MigrationRollbackPreflightCommand.php` | read-only rollback preflight (fix 1); step 4 adds the PARTIAL ROLLBACK RISK warning (section 6) |
| `app/Console/Commands/Fintech/WithdrawalHoldsRepairCommand.php` | O4 repair command |
| `app/Exceptions/Fintech/HoldRepairException.php` | O4 error codes |
| `app/Http/Controllers/Admin/WalletHoldRepairController.php` | O4 maker-checker endpoints |
| `app/Services/Fintech/HoldStore.php` | read-only builder over wallet rows |
| `app/Services/Fintech/RepairWithdrawalHold.php` | O4 service |
| `app/Support/Fintech/PhaseTwoRollbackGuard.php` | shared rollback guard (step 4: docblock corrected only) |
| `database/migrations/2027_06_02_000001_extend_balance_holds_for_wallet_holds.php` | O1 schema |
| `database/migrations/2027_06_02_000002_extend_approval_requests_operation_type_hold_repair.php` | HOLD_REPAIR operation type |
| `database/migrations/2027_06_02_000003_extend_reconciliation_cases_case_type_hold_repair.php` | `hold_repair_ambiguous` case type |

Modified:

| File | Justification |
|---|---|
| `app/Models/WalletHold.php` | repoint to `balance_holds`, scope, attempt, `reference_id` to `reference_key` mapping |
| `app/Models/BalanceHold.php` | legacy-kind global scope (legacy code never sees wallet rows) |
| `app/Models/ReconciliationCase.php` | new case type constant |
| `app/Services/Fintech/HoldService.php` | attempt-based reserve, `settleReconciled()` for O4 branch B |
| `app/Services/Fintech/WalletBalanceReader.php`, `WithdrawalHoldCoordinator.php`, `ManualHoldReleaseService.php` | repointed reads (latest attempt), docblocks |
| `app/Services/Reconciliation/Sources/WalletBalanceSource.php` | repointed; lowercase states that never matched replaced by real states and `amount - settled_amount` (OD-5) |
| `app/Console/Commands/Fintech/{DetectOrphanHolds,WalletIntegrityCheck,WithdrawalHoldsExpiryMonitor,WithdrawalHoldsRollbackCheck,WithdrawalHoldsStatus}Command.php` | repointed reads |
| `app/Http/Controllers/Admin/{FinanceDashboard,WalletHolds}Controller.php` | repointed reads |
| `app/Http/Controllers/Api/Internal/Investigation/WalletHoldController.php` | repointed read; response field `reference_id` kept by alias |
| `app/Http/Controllers/Admin/ApprovalRequestController.php` | generic endpoints refuse HOLD_REPAIR (as for MANUAL_HOLD_RELEASE) |
| `config/fintech.php` | `repair_enabled` added, default false (only config change) |
| `database/seeders/RolesAndPermissionsSeeder.php` | permission `repair-wallet-hold` |
| `routes/api.php` | `admin/wallet-holds/repair-requests` routes behind `can:repair-wallet-hold` |
| `database/migrations/2026_12_01_000001`, `2026_12_01_000002`, `2027_06_01_000001`, `2027_06_01_000002` | `down()` only: shared guard call first; `up()` unchanged |

Violation scan (`step4-d70e4e7-and-violation-scan.txt`): changed paths matching guest, provider, quote, pricing, deposit, orders, `.env` or `docker-compose` are only raw test-output files under `phase2b1-runs/`. No production violation. Flag check: the only config line added is `repair_enabled` with default false; `phpunit.xml` and `.env*` are not in the diff. Diff size: 135 files changed, 10549 insertions, 245 deletions through `e94b1d6` (before this step's commit).

## 3. Tests (executed in this step, sequentially, inside `payment-exchange-app`, test DB `paymentexchange_test`)

| Suite | Result | File |
|---|---|---|
| `--list-tests --group=phase2b1` | 81 tests selected (80 before the step 4 test) | `step4-seq-list-phase2b1.txt` |
| `--group=phase2b1` (after the step 4 fix) | 81 passed, 632 assertions | `step4-seq-phase2b1-group.txt` |
| `--group=withdrawal-holds` | 78 passed, 719 assertions | `step4-seq-withdrawal-holds.txt` |
| FE-M04 hold tests (`tests/Unit/Fintech`, `tests/Feature/Fintech`) | 224 passed, 950 assertions | `step4-fe-m04-run.txt` |
| Governance, hotfix, bulk (`tests/Feature/Governance`, `tests/Feature/Hotfix`, `tests/Unit/Governance`) | 153 passed, 1851 assertions | `step4-governance-hotfix-run.txt` |
| `guest-exchange-regression` group | 97 tests, 96 passed, 1 skipped, 810 assertions | `step4-guest-exchange-regression.txt` |
| `guest-reconciliation` group | 44 passed, 180 assertions | `step4-guest-reconciliation.txt` |
| `guest-manual-review-ops` group | 59 passed, 1020 assertions | `step4-guest-manual-review-ops.txt` |
| Guards: `tests/Unit/Architecture`, GuestNoRegistrationNoKycTest, GuestWalletHardeningIsolationTest, Ledger/GuestRegressionTest, LedgerGatesTest, EnsureUserIsAdminTest | 67 tests, 66 passed, 1 skipped, 368 assertions | `step4-guards.txt` |
| `LedgerGatesTest::test_posting_does_not_change_balance_holds` alone | 1 passed, 12 assertions | `step4-balance-holds-gate-run.txt` |
| Compliance, Monitoring, Unit/Reconciliation, Audit, Admin | 194 passed, 1956 assertions | `step4-recon-monitoring-compliance-admin.txt` |
| `--filter=Reconcil` | 216 tests, 215 passed, 1 skipped, 931 assertions | `step4-filter-reconcil.txt` |
| After the docblock edit: PhaseTwoRollbackGuardTest + `tests/Unit/Architecture` | 46 passed, 267 assertions | `step4-seq-guard-and-architecture-after-docblock.txt` |
| **Full backend suite** (`phpunit`, once) | **1767 tests: 1761 passed, 6 skipped, 0 failed, 15292 assertions**, 129 PHPUnit notices, 68 min | `step4-full-suite.txt` |

Baseline: 1681 passed, 6 skipped, 0 failed, 14665 assertions. Difference: +80 passed (the 80 `phase2b1` tests outside `tests/Feature/Ledger/Concurrency`, which `phpunit.xml` excludes), skipped unchanged, 0 failed. The full suite ran before the step 4 preflight fix and its 1 new test; after the fix, the `phase2b1` group (81 passed) and the guard and architecture tests were rerun. The full suite was not rerun.

Run hygiene, reported as it happened:
- The first full-suite attempt was killed by the tool's 30-minute timeout at 1586/1767 with no failures shown up to that point. It was discarded and rerun detached inside the container. The rerun is the result above.
- The first `phase2b1` and `withdrawal-holds` runs of this step overlapped with duplicate background invocations on the same test DB. One overlapping run had 1 error: a deadlock between two concurrent `StagingRollbackDrillTest` rollbacks. Those four outputs are kept as `step4-INVALID-concurrent-*.txt` and are not counted. Both groups were rerun strictly sequentially (rows above). The FE-M04 run and every later run started only after the previous one finished.
- Guest guard tests were not changed in this phase (OD-3).

super_admin (fix 3): `tests/Feature/Admin/EnsureUserIsAdminTest.php` ran on its own (17 passed, 31 assertions, `step4-ensure-admin.txt`) and in the guards batch. `d70e4e7` is an ancestor of the base. `git diff 9fa7843..HEAD` is empty for every production file it touched (`app/Http/Middleware/EnsureUserIsAdmin.php`, `app/Models/Order.php`, `docker-compose.yml`, `phpunit.xml`, the test), and the working tree has no change to them (`step4-d70e4e7-show.txt`, `step4-d70e4e7-and-violation-scan.txt`). No change was made.

Static checks:
- Pint `--test` on the 24 PHP files added since base: PASS (`step4-pint-test-new-files.txt`). Pint was applied only to the two new files edited in this step (`MigrationRollbackPreflightCommand.php`, `PhaseTwoRollbackGuardTest.php`); afterwards `--test` on those and `PhaseTwoRollbackGuard.php` passed (`step4-pint-apply-fix.txt`, `step4-pint-test-after-fix.txt`). Existing files were not reformatted.
- No float money: a scan of the lines added in the 33 changed `app/` and `database/` PHP files for `(float)`, `floatval(`, float type hints, `round($`, `number_format(`, `floor(`, `ceil(` found nothing (`step4-static-no-float-scan.txt`). `Phase2b1NoFloatMoneyTest` passed in the group run.

## 4. Concurrency and crash evidence (real parallel PHP processes, by path)

| File | Result |
|---|---|
| `Phase2b1ConcurrencyTest` | 7 passed, 142 assertions |
| `Phase2b1CrashTest` | 8 passed, 174 assertions |
| `WithdrawalHoldsConcurrencyTest` | 8 passed, 192 assertions |
| `WithdrawalHoldsCrashTest` | 10 passed, 308 assertions |
| `BulkWithdrawalApprovalConcurrencyTest` | 3 passed, 33 assertions |
| `ConcurrencyTest` | 3 passed, 18 assertions |
| `GuestManualReviewConcurrencyTest` | 4 passed, 45 assertions |
| `WithdrawalApprovalConcurrencyTest` | 3 passed, 32 assertions |

Files: `step4-conc-*.txt`. What they prove, against `balance_holds` (from the test code, see `phase2b1-repair-notes.md`):
- 7 parallel submits of 20.00 against 100.00 reserve exactly 5, leaving available at exactly 0.
- When approve races reject, exactly one wins.
- 3 parallel repairs on branch A produce 1 debit.
- 2 parallel repairs on branch B produce no debit and leave the balance unchanged.
- 3 parallel repairs on branch C produce 1 case.
- When a retry races expiry, the expired hold is never reactivated and at most 1 attempt is active.
- 4 concurrent retries after expiry create exactly 1 new attempt.
- Crash tests (SIGKILL or an exception at points around reserve, settle, repair, case insert, retry and expiry) leave nothing partial and no idle-in-transaction backend, and a re-run completes exactly once.

## 5. Migration and rollback evidence

Dev DB (`paymentexchange`), files `step4-mig-0*`. All Phase 2 and 2B-1 migrations were already applied in steps 2 and 3:
- `migrate:status` lists all 5 of them as Ran.
- `migrate --pretend` and `migrate` both report "Nothing to migrate".
- `fintech:migration-rollback-preflight --steps=5` reports all 5 SAFE, exit 0.
- `fintech:holds-migrate-storage`: the dry-run and `--execute` both report `source_rows=0 to_copy=0`, verified, exit 0. A second `--execute` gives the same result.
- The dev DB has no wallet holds.

Test DB (`paymentexchange_test`), files `step4-tdb-*`. Helper scripts: `migration-demo.php`, `run.ps1`.

| # | Step | Result |
|---|---|---|
| 01-02 | counts and schema fingerprint before | all financial tables empty; fingerprint `cc62ca00…a6cf` (25 `balance_holds` columns, 33 constraints, 21 indexes, 2 triggers) |
| 03 | active hold created through the HTTP submit flow (flags on only inside that PHP process) | 201, `hold_reserved=true`, hold row in `balance_holds` with `hold_kind=wallet`, state RESERVED, legacy status `active`, attempt 1, `ledger_account_id` NULL. A duplicate invocation created a second identical demo hold (withdrawals 213 and 214, holds 256 and 257). |
| 04 | preflight `--steps=5` | all 5 UNSAFE (2 active holds, 2 hold-backed pending withdrawals), exit 1 |
| 05 | `migrate:rollback --step=5` | the FIRST migration to run (`2027_06_02_000003`) refused with the guard message, exit 1 |
| 06-07 | fingerprint and counts after the refusal | fingerprint identical (`cc62ca00…`), the 5 migrations are still recorded, holds still active. Nothing was changed. |
| 08 | drain through the admin reject endpoint | both 200; withdrawals rejected; holds RELEASED; wallet balance 100.00000000 (nothing was debited, nothing refunded) |
| 09 | preflight `--steps=5` after the drain | 000003, 000002, 000001 (MHR), funds_reserved_at SAFE; `2027_06_02_000001` UNSAFE (2 wallet rows are not copies of `wallet_holds` rows), exit 1 |
| 10 | preflight `--steps=2` | SAFE, exit 0 |
| 11 | preflight `--steps=5` with the step 4 fix | same table plus `PARTIAL ROLLBACK RISK: the first 2 Phase 2 migration(s) ... would be rolled back and committed before the first UNSAFE migration refuses`, exit 1 |
| 12 | purge of the 2 RELEASED demo rows (test-only bypass `session_replication_role=replica`, the same one the drill test uses) | a normal DELETE was refused by the trigger ("wallet-kind holds are never deleted"), then the bypass removed the rows |
| 13 | preflight `--steps=5` | all SAFE, exit 0 |
| 14 | `migrate:rollback --step=5` | all 5 DONE, exit 0 |
| 15 | fingerprint after the rollback | 10 `balance_holds` columns, no triggers, HOLD_REPAIR, MANUAL_HOLD_RELEASE, `hold_repair_ambiguous` and `funds_reserved_at` all gone |
| 16 | `migrate --pretend` | prints the SQL of all 5 migrations (56 lines) |
| 17 | `migrate` (re-apply) | all 5 DONE |
| 18 | fingerprint after the re-apply | identical to before (`cc62ca00…a6cf`) |
| 19-22 | data migration with 4 seeded historical `wallet_holds` rows (SETTLED 10.0, RELEASED 25.5 and 1.000000000000000001, EXPIRED 7.123456789012345678) | dry-run: `to_copy=4`, nothing written. Execute: per state EXPIRED 1 / 7.123456789012345678, RELEASED 2 / 26.500000000000000001, SETTLED 1 / 10.000000000000000000 (settled 10.0), all EQUAL, exit 0. Second execute: `to_copy=0 already_migrated=4`, EQUAL, exit 0. |
| 23 | preflight after the copy | all SAFE (copied rows are exact copies) |
| 24-26 | test DB reset (`migrate:fresh`, as in the Phase 2 acceptance package) | all tables empty, fingerprint `cc62ca00…` |

The staging drill test (`StagingRollbackDrillTest`, 3 tests, real `migrate:rollback --step=5`) passed inside the `phase2b1` group run.

## 6. Fix made in this step

Finding (test DB steps 09-11): after a drain, wallet holds created directly in `balance_holds` remain as terminal history. Only `2027_06_02_000001` checks that history condition. A `--step=5` rollback would therefore roll back and commit `2027_06_02_000003` and `..._000002` (HOLD_REPAIR disallowed) before `..._000001` refuses. That is a partial rollback. The preflight already reported UNSAFE and exited 1, but its footer said "the first Phase 2 migration to run refuses before changing anything", which is false in this case. The brief requires an honest preflight.

Change: `MigrationRollbackPreflightCommand` now states which conditions every migration checks and prints `PARTIAL ROLLBACK RISK` when SAFE migrations precede the first UNSAFE one. Exit codes are unchanged. The `PhaseTwoRollbackGuard` docblock was corrected; its logic was not changed. New test `test_preflight_warns_when_newer_safe_migrations_would_roll_back_before_a_migration_specific_refusal` (group `phase2b1`, passed). The runbook, invariants, storage doc and wallet reservation doc were corrected to match.

Not changed (owner decision OD-12): making the newer migrations also refuse on the older migrations' specific conditions. That would close the gap, but it would also block a `--step=2` rollback whenever any hold history exists. Because `wallet_holds` rows are never deleted, the same rule applied to `WALLET_HOLDS_ROWS` would block every Phase 2 rollback permanently once any hold was ever stored there.

## 7. Repair-operation evidence

From the `phase2b1` group run (`RepairWithdrawalHoldTest`, 28 tests) and the concurrency and crash files above:
- Branch A debits once and settles (500.00 becomes 400.00).
- Branch B settles as reconciled. The wallet balance string is byte-identical and the wallet transaction count is unchanged.
- 6 branch C scenarios each create one case with no financial write.
- Re-runs are idempotent: NOTHING_TO_DO, or the open case is returned.
- Maker ≠ checker is enforced at service and DB level. Permission and seeder are tested.
- Dry-run is the default, the switch defaults to off, and stale confirm tokens are refused.
- Guest holds and non-withdrawal references are not repairable.
- An injected failure rolls everything back.

The dev DB dry-run from step 3 is in `step3-repair-command-dryrun-dev.txt`. The repair was not executed on the dev DB.

## 8. Remaining risks

- OD-12 partial rollback with history rows (section 6). The preflight catches it; nothing in code stops someone who skips the preflight.
- OD-9: once real holds exist in `balance_holds`, the storage migration cannot be rolled back without an approved archive step. A code rollback with the flags OFF is always possible.
- The DB cannot prove which application code wrote a hold row. The single-writer rule rests on the architecture test (regex scanner over `app/`). A database superuser can disable triggers.
- Audit and outbox payloads written before the move reference `wallet_holds` ids. The mapping is `source_wallet_hold_id`; the payloads are not rewritten.
- The investigation data contract in `agio-investigation` still names `wallet_holds` (OD-2, not changed).
- Old guest and monitoring guard tests count `wallet_holds`, which is now frozen (OD-3). No new guest `balance_holds` isolation count test was added in this phase.
- `fintech:withdrawal-holds-rollback-check` and `ManualHoldReleaseService` messages still say "finance investigation" for approved withdrawals with active holds. The runbook now points to the repair procedure; the command text was not changed.
- The repair's journal evidence models the legacy engine reference only (`journal_entries.reference_type = 'withdraw_request'`). The v2 ledger path is not modelled; the ledger flag is OFF.
- `--seal` (read-only trigger on `wallet_holds`) is implemented and tested but has not been run on any real database.
- The independent security review, independent ledger review, finance sign-off, canary list, dashboards and alerts, and the staging rollback drill on a real staging environment are not done. Only the test-DB drill exists.
- The full suite ran before the small step 4 preflight change; the affected groups were rerun, the full suite was not.
- The full suite reports 129 PHPUnit notices (not failures). They were not analysed in this step.

## 9. Owner decisions open

| ID | Decision | Default taken |
|---|---|---|
| OD-1 | keep the legacy `LedgerService` hold methods (allow-listed writer of `ledger_account` rows) | kept |
| OD-2 | `agio-investigation` data contract still names `wallet_holds` | not changed |
| OD-3 | old guest guard tests count `wallet_holds` | unchanged |
| OD-4 | no operator retry path after expiry | none built |
| OD-5 | `WalletBalanceSource` state and amount fix | applied, confirm |
| OD-6 | break-glass CLI repair without approval | not built (approval always required) |
| OD-7 | legacy `status` synced by trigger from `state` | applied |
| OD-8 | `amount` widened to numeric(40,18) | applied |
| OD-9 | storage migration not reversible once real holds exist | documented |
| OD-10 | `repair_enabled` also gates submit and approve; repair also needs `holds_enabled` | applied, confirm |
| OD-11 | SKIPPED exit code 6 (design said 1) | 6 |
| OD-12 | newer migrations to also refuse on older migration-specific conditions | not done; preflight warns |

Also open from the earlier phases: governance gaps and independent security sign-off, `FINTECH_AUDIT_ENABLED` verification, ledger authority (O5), and every production activation gate. Production activation needs the owner's separate written approval.
