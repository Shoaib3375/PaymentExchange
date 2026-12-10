# Phase 2 implementation notes (step 2: implement items 1-9 and tests)

Base: `936d5cf` (design commit on top of `d70e4e7`, see `phase2-base-sha.txt`). Branch `fintechEngineeringIntegration`. Nothing pushed.
All flags stay OFF. No `.env`, config default or fixture enables anything; tests set flags explicitly.
Guest Exchange, provider, quote, exchange-execution and deposit files are untouched. Ledger authoritative mode untouched.
Owner-held uncommitted files (`EnsureUserIsAdmin.php`, `Order.php`, `phpunit.xml`, `docker-compose.yml` and the untracked owner tests/notes) were not staged, modified or reverted.

## What was implemented (brief items 1-9, owner decisions applied)

| Item | Files | Notes |
|---|---|---|
| 1 Config | `config/fintech.php` | `fintech.wallet.withdrawal_holds.{enabled=false, ttl_minutes=null, expiry_warn_minutes=60, manual_release_min_reason_length=10}` |
| Schema | `database/migrations/2027_06_01_000001_add_funds_reserved_at_to_withdraw_requests.php`, `..._000002_extend_approval_requests_operation_type_manual_hold_release.php`, `app/Models/WithdrawRequest.php` | Additive, idempotent, pgsql-guarded. Both `down()` refuse while active holds / hold-backed pending withdrawals / `MANUAL_HOLD_RELEASE` rows exist. No new reservation table; `wallet_holds` reused via `HoldService`; `balance_holds` untouched |
| 2 Submit | `app/Http/Controllers/Api/WalletWithdrawalController.php`, `app/Services/Fintech/WithdrawalHoldCoordinator.php` | Both flags on: available-based check under the wallet lock, then `WithdrawRequest::create` + outbox, then `HoldService::reserve` (gross `amount`, `withdraw_request`/id/WITHDRAWAL) and `funds_reserved_at`, all one transaction. Additive `hold_reserved: true`. `InsufficientFundsException` maps to the existing 422 `Insufficient balance` |
| 3 Approve | `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` (`approveLocked`) | Hold classification after all existing lock/pending/self-approval/gate/policy/amount checks; amount verified with `bccomp(...,8)`; debit then `fullSettle` in the same transaction; settle result asserted. New 409 codes `HOLD_SERVICE_DISABLED`, `HOLD_EXPIRED`, `HOLD_AMOUNT_MISMATCH`, `HOLD_MISSING`, `HOLD_STATE_INVALID`, `HOLD_NOT_ACTIVE` (bulk: per-item codes) |
| 4 Reject | same controller (`applyReject`, single and bulk share it, now returns the item result) | Pending hold-backed: release in the same transaction, no refund. Approved/processing: today's refund, SETTLED hold untouched |
| 5 Other paths | none changed | mark-processing/complete never touch holds (hold already SETTLED). No cancel/fail path exists (status enum has none); documented in design section 8 |
| 6 Balances | `app/Http/Resources/WalletResource.php` | `available_balance`/`reserved_balance` decimal strings only when `holds_enabled` is on. `getCurrencies` legacy `available_balance` unchanged |
| 7 Operations | `DetectOrphanHoldsCommand`, `WalletIntegrityCheckCommand` (extended), new `WithdrawalHoldsStatusCommand`, `WithdrawalHoldsRollbackCheckCommand`, `WithdrawalHoldsExpiryMonitorCommand`, `config/outbox_schemas.php` (`withdrawal_hold.expiry_alert`) | Report-only; detect defects (a)-(g). Expiry monitor not scheduled |
| Manual release (owner decision 4) | `app/Services/Fintech/ManualHoldReleaseService.php`, `app/Http/Controllers/Admin/WalletHoldReleaseController.php`, `app/Exceptions/Fintech/ManualHoldReleaseException.php`, `routes/api.php`, `database/seeders/RolesAndPermissionsSeeder.php` (`release-wallet-hold` for `finance_admin`; `super_admin` via `__all__`), `app/Http/Controllers/Admin/ApprovalRequestController.php` (generic store/approve/emergency-override refuse `MANUAL_HOLD_RELEASE`) | Maker-checker through `ApprovalRequestService`; execution + `HoldService::release` + audit row in one transaction |
| 8 Guest isolation | no guest file changed | guard tests below unchanged and passing |
| 9 Audit/outbox | via `HoldService` only | `hold.*` events/audits are written inside the caller's transaction (savepoints); tests assert exactly one `hold.reserved/settled/released` per hold and no duplicates on repeats |

Docs (brief item 10) are not part of this step.

## Existing tests changed (intentional semantic changes only)

1. `tests/Feature/Governance/BulkWithdrawalApprovalTest.php::test_controller_has_no_hold_or_reservation_references`: the controller now delegates to `WithdrawalHoldCoordinator`, so the words "reserv"/"release" are allowed. The guard still forbids `HoldService`, `WalletHold`, `frozen_balance`, `pending_balance` in the controller.
2. `tests/Feature/Fintech/WalletIntegrityCheckCommandTest.php`: three FE-M04 fixtures inserted `withdraw_request` holds with no withdrawal row. The extended integrity check now (correctly) flags those as defect (e) hold-without-withdrawal and, for the SETTLED one, defect (b). The fixtures now use reference type `manual` so they keep testing INV-HOLD-1/2 only. The INV-HOLD-1 failure fixture (20002) is unchanged.

## Migrations applied (needed: marker column and operation type)

- `docker exec payment-exchange-app php artisan migrate --env=testing --pretend` printed the SQL (ADD COLUMN IF NOT EXISTS ... timestamptz NULL; CREATE INDEX IF NOT EXISTS ...; DROP/ADD CHECK `approval_requests_operation_type_check` with the 9 existing values plus `MANUAL_HOLD_RELEASE`).
- `docker exec payment-exchange-app php artisan migrate --env=testing` applied both. Note: inside the container this resolved to the DEV database `paymentexchange` (batch 18), not the test DB. The change is additive and nullable; no data was written.
- `docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan migrate --force` applied both to the test DB.
- Rollback refusal, clean rollback and re-apply are exercised in `WithdrawalHoldMigrationTest` (inside a transaction). The full pretend/migrate/rollback-with-active-hold report for the acceptance package is still to be produced in the report step.

## Commands executed and results (all sequential, this run)

Output files are in `.agents/tasks/fintech-m00/phase2-runs/`.

| # | Command (`docker exec payment-exchange-app php artisan test ...`) | Result |
|---|---|---|
| list | `--group=withdrawal-holds --list-tests` | lists 78 tests from `tests/Feature/WithdrawalHolds/*` (`list-group-withdrawal-holds.txt`) |
| 01 | `--group=withdrawal-holds` | 78 passed (726 assertions) |
| 02 | `tests/Feature/Governance` | 91 passed (482 assertions) |
| 03 | `tests/Feature/Hotfix` | 44 passed (1331 assertions) |
| 04 | holds suites: `WalletIntegrityCheckCommandTest`, `HoldExpiryCommandTest`, `HoldAuditEventTest`, `HoldOutboxAtomicityTest`, `HoldConcurrencyTest`, `PropertyBasedHoldTest`, `Admin/WalletHoldsTest`, `Unit/Fintech/HoldService*` | first run 1 failed, 33 passed (fixture 20003 not yet migrated to `manual`; fixed) |
| 04b | `tests/Feature/Fintech/WalletIntegrityCheckCommandTest.php` | 3 passed after the fixture fix |
| 05 / 05b | `tests/Feature/Ledger/Concurrency/WithdrawalHoldsConcurrencyTest.php` | 8 passed (195 assertions), both runs |
| 06 | `tests/Feature/Ledger/Concurrency/WithdrawalHoldsCrashTest.php` | first run 10 failed: worker closure did not capture `$faultPoint` for the new `FAULT_FIRED` proof line (test-worker bug, no production impact) |
| 06b | same, after the worker fix | 10 passed (308 assertions) |
| 07 / 07b | `tests/Feature/Ledger/Concurrency/WithdrawalApprovalConcurrencyTest.php` (existing) | 3 passed, both runs |
| 08 / 08b | `tests/Feature/Ledger/Concurrency/BulkWithdrawalApprovalConcurrencyTest.php` (existing) | 3 passed, both runs |
| 09 | `tests/Feature/Ledger/Concurrency/ConcurrencyTest.php` (existing) | 3 passed |
| 10 | `--group=guest-exchange-regression` | 96 passed, 1 skipped (existing by-design skip) |
| 10 | `--group=guest-reconciliation` | 44 passed |
| 10 | `--group=guest-manual-review-ops` | 59 passed |
| 11 | `tests/Feature/GuestExchange tests/Unit/Architecture` (incl. `GuestWalletHardeningIsolationTest`, `GuestNoRegistrationNoKycTest`, `GuestFilesDoNotReferenceGovernanceTest`, `NoDirectBalanceUpdateTest`) | 96 passed, 1 skipped (existing SUPERSEDED skip) |
| 12 | full default suite (no args) | **1681 passed, 6 skipped, 0 failed (14665 assertions)**, 2073 s. Baseline 1603 passed / 6 skipped: +78 = the new group exactly |

Concurrency/crash tests live in `tests/Feature/Ledger/Concurrency` (excluded by `phpunit.xml`, which was not modified) and carry `#[Group('withdrawal-holds')]` too, but `--group` only selects from the default suites, so they are run by path (rows 05/06).

Pint: `vendor/bin/pint --test` on the 19 new PHP files found 6 style issues; `vendor/bin/pint` was applied to those NEW files only; re-check `PASS 19 files`. Pint was not run on modified existing files. PHPStan is not configured in this project.

## Characterization evidence: flag-off behavior unchanged

- `FlagOffCharacterizationTest` (7 tests, all pass): defaults are off; submit/approve/repeat-approve/reject/bulk with both flags off issue **zero SQL statements touching `wallet_holds`** (captured with `DB::listen`), return the same keys and messages, create no hold rows, leave `funds_reserved_at` NULL, keep the legacy balance-based submit check (2 x 60 on a 100 balance still both accepted), keep reject-after-approve refunds, and `WalletResource` JSON keys are exactly the base set. `holds_enabled=true` with the withdrawal flag off is also legacy.
- Code path: with the flag off `submitWithdrawal` takes `$wallet->balance` exactly as before and never calls the coordinator's write methods; `WithdrawalHoldCoordinator::classify` returns LEGACY before any query when the marker is NULL and `holds_enabled` is off.
- Every pre-existing withdrawal, governance, hotfix, bulk, hold, concurrency and guest suite passes; only the two tests listed above were edited, for the documented reasons.

## Concurrency and crash evidence (real parallel processes)

`tests/Support/withdrawal_governance_worker.php` was extended with `submit` and `bulk_reject` actions, test-only per-process config overrides, and an env/job-driven fault hook (`after_withdrawal_insert`, `after_reserve`, `after_debit`, `after_settle`, `after_release`; modes `kill` = SIGKILL, `throw`). The hook exists only in the test worker.

- 6 parallel submits of 40 on 100: exactly 2 x 201 and 4 x 422 `Insufficient balance`; reserved 80, available 20, balance unchanged.
- 9 parallel submits of 10 on 50: exactly 5 accepted; available 0, never negative.
- Submit racing approve; submit racing reject; 4 approvers on one hold-backed withdrawal (one winner, one debit, one `hold.settled`); approve vs reject (single winner; either SETTLED + debit + one refund or RELEASED + no debit; balance back to 100); racing bulk rejects (each hold released exactly once); racing bulk approves (each hold settled once).
- Crash tests: for each fault point the parent asserts the fault fired (`FAULT_FIRED` on worker stderr), the worker was killed by a signal (kill mode) or returned 500 (throw mode), no `idle in transaction` backend remains, and atomicity holds (no orphan withdrawal, no hold without withdrawal, no debit without settle, hold still RESERVED and request still pending after approve/reject faults), then a normal retry succeeds exactly once.
- Every concurrency/crash test ends with `fintech:wallet-integrity-check` exit 0 and `fintech:detect-orphan-holds` "Found 0 suspect holds"; committed rows are removed in `tearDown`.
