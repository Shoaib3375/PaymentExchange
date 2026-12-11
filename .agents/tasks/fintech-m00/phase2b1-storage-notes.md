# Phase 2B-1 step 2: storage migration notes

Base: `9fa7843`. All flags OFF. Guest, provider, quote, deposit files, `.env*` and `docker-compose.yml` untouched. Production activation NOT approved.

## Design re-verification against the live schema (Docker, dev DB `paymentexchange`)
Live `balance_holds` matched the design inventory exactly: 10 columns (`ledger_account_id` NOT NULL FK cascade, `amount numeric` (30,8), `status` CHECK), indexes `(ledger_account_id,status)` and `(reference_type,reference_id)`, no triggers, 0 rows. `wallet_holds`: 0 rows, no triggers. No contradiction, so the design was not changed.
Legacy writer confirmed: only `LedgerService::placeHold/releaseHold/consumeHold` (allow-listed, OD-1 default).
Additional reader found that the design did not list: `Api/Internal/Investigation/WalletHoldController` (reads `wallet_holds`). Repointed to wallet-kind `balance_holds` and aliased `reference_key AS reference_id`, so the investigation response shape is unchanged. `agio-investigation` not touched (OD-2).

## Added
- `database/migrations/2027_06_02_000001_extend_balance_holds_for_wallet_holds.php`: additive columns (hold_kind default `ledger_account`, wallet_id, user_id, asset_id, purpose, reference_key, settled_amount, state, expires_at, settled_at, released_reason, actor_id, metadata, attempt, source_wallet_hold_id), FKs (restrict, actor set null), 9 CHECKs, partial unique indexes (`bh_wallet_unique_attempt`, `bh_wallet_one_active_per_ref`), lookup/expiry indexes, trigger `balance_holds_wallet_guard` (legacy `status` sync from `state`, terminal rows immutable, identity columns frozen, wallet rows never deleted), TRUNCATE guard. Two relaxations: `ledger_account_id` nullable (legacy rows keep a CHECK) and `amount` widened to numeric(40,18). `down()` refuses with active wallet holds, with wallet rows that are not exact copies of `wallet_holds` rows, or when legacy amounts do not fit (30,8). (The shared Phase 2 guard and the other migrations are step 3.)
- `app/Services/Fintech/HoldStore.php`: read-only builder over wallet-kind rows.
- `app/Console/Commands/Fintech/HoldsMigrateStorageCommand.php` (`fintech:holds-migrate-storage`): dry-run default, `--execute`, optional `--seal` (read-only trigger on `wallet_holds`), idempotent by `source_wallet_hold_id`, refuses while `holds_enabled` is true, per-state count and sum verification, exit 1 on mismatch, never deletes from `wallet_holds`. Skipped state prints SKIPPED and exits 1.
- Tests (group `phase2b1`): `tests/Feature/Phase2b1/{HoldStorageTestCase,HoldStorageMappingTest,HoldTerminalAndRetryTest,HoldDataMigrationTest}.php`, `tests/Unit/Architecture/HoldSingleWriterTest.php` (scanner plus self-test), `tests/Support/HoldFixtureBypass.php` (test-only helper that sets `session_replication_role=replica` to fabricate states the guard forbids).

## Changed (production)
- `WalletHold`: `$table='balance_holds'`, global scope `hold_kind='wallet'`, `creating` sets kind/attempt/reason, `reference_id` accessor/mutator mapped to `reference_key`, `scopeReference()`, `attempt` cast.
- `BalanceHold` (legacy): global scope `hold_kind='ledger_account'`.
- `HoldService`: reserve reads the LATEST attempt `FOR UPDATE` after the wallet lock. Active, so return it. EXPIRED or RELEASED, so a new row with `attempt+1` after fresh funds validation. SETTLED or DISPUTED, so `InvalidHoldTransitionException`. Outbox payload and audit `after_state` carry `attempt` and `previous_hold_id`. Lock order unchanged (withdrawal, wallet, hold).
- `WithdrawalHoldCoordinator::classify`: uses `reference()` scope, orders by latest attempt, and reports INVALID only when more than one ACTIVE attempt exists.
- Repointed reads: `WalletBalanceReader`, `WalletIntegrityCheckCommand`, `DetectOrphanHoldsCommand` (duplicate check now counts ACTIVE attempts only), `WithdrawalHolds{Status,RollbackCheck,ExpiryMonitor}Command`, `FinanceDashboardController`, `Investigation/WalletHoldController`, `WalletBalanceSource`, docblocks in `ManualHoldReleaseService`/`WalletHoldsController`.
- `WalletBalanceSource` (OD-5): it used lowercase states `active/pending`, which never matched, and summed gross amount. Now uses `PENDING/RESERVED/PARTIALLY_SETTLED` and `amount - settled_amount`. Flagged for owner confirmation.

## Existing tests updated (each one)
| File | Change | Why |
|---|---|---|
| Fintech/HoldConcurrencyTest, HoldExpiryCommandTest, OrphanDetectionCommandTest, OverdraftFlaggingTest, PropertyBasedHoldTest, WalletIntegrityCheckCommandTest; Unit/Fintech/HoldServiceReserveTest, HoldServiceTransitionsTest, WalletBalanceReaderTest, InvariantEnforcementTest | `DB::table('wallet_holds')` inserts to `balance_holds` with `hold_kind='wallet'` and `reference_id` to `reference_key`; reads via `HoldStore::wallet()` | storage moved |
| WalletBalanceReaderTest | SETTLED fixture now has `settled_amount = amount` | DB CHECK `bh_wallet_settled_coherent` rejects a SETTLED hold that is not fully settled (HoldService never produces one). Test was wrong, code is right. |
| InvariantEnforcementTest | `assertDatabaseHas('balance_holds')`. Its update of a RESERVED row's `updated_at` still works. | storage moved |
| Investigation/InvestigationFixtures | holds inserted into `balance_holds` | investigation endpoint repointed |
| Investigation/InvestigationPythonClientTest | FINANCIAL_TABLES `wallet_holds` changed to `balance_holds` | the seeded hold table moved |
| Investigation/InvestigationArchitectureTest | read-only snapshot list also includes `balance_holds` | the endpoint now reads it |
| Ledger/Concurrency/WithdrawalHolds{ConcurrencyHarness,ConcurrencyTest,CrashTest} | table and `reference_key` | storage moved |
| Fintech/HoldConcurrencyTest, WithdrawalHolds/{ManualHoldReleaseTest,WithdrawalHoldCommandsTest,WithdrawalHoldLifecycleTest,WithdrawalHoldMigrationTest} | fixture updates/deletes of hold rows wrapped in `HoldFixtureBypass::run()` | DB guard now refuses terminal-row changes and deletes, which these fixtures fabricate on purpose |
| WithdrawalHolds/{WithdrawalHoldFixtures,FlagOffCharacterizationTest,WithdrawalHoldLifecycleTest} | row counts and fingerprint read `balance_holds`; SQL-matchers `"balance_holds"`; `holdOf` uses `reference()` | storage moved |
| WithdrawalHolds/WithdrawalHoldGuardsTest | single-writer regex also covers `balance_holds`, allow-lists `HoldsMigrateStorageCommand`; dropped the assertion that new files never mention `balance_holds` | O1 inverts that Phase 2 rule (HoldStore legitimately names the table) |
| tests/Support/withdrawal_governance_worker.php | fault-point SQL matchers `"balance_holds"` | storage moved |

NOT changed (OD-3 default): guest/review/monitoring/investigation-arch guard tests that count `wallet_holds`. They still pass but now guard the frozen deprecated table. New `balance_holds` guest-isolation counts are step 3 or 4 work (not done here).

## Results actually executed (test DB `paymentexchange_test` in Docker, sequential; raw output in `phase2b1-runs/`)
- `migrate --pretend`, `migrate` on dev DB and test DB: DONE (`step2-migrate*.txt`). Dev data-migration dry-run: 0 source rows.
- `--group=phase2b1`: 24 passed, 158 assertions (`step2-phase2b1-2.txt`). First run had 5 failures (my fixtures: holds enabled during the copy test, and legacy `placeHold` needing a funded account); fixed in the tests.
- `--group=withdrawal-holds`: 78 passed, 720 assertions (`step2-withdrawal-holds-3.txt`). Earlier runs: 43 failed (before `reference()` scope in fixtures), then 1 failed (RollbackCheck alias); both fixed.
- `tests/Unit/Fintech` + `tests/Feature/Fintech` (all FE-M04 hold tests): 224 passed, 950 assertions (`step2-fe-m04-2.txt`). First run 1 failed (WalletBalanceReaderTest, explained above).
- `LedgerGatesTest` + `NoDirectBalanceUpdateTest`: 11 passed, 94 assertions (`step2-ledger-gates.txt`).
- `tests/Feature/Ledger/Concurrency` + admin holds + bulk governance + investigation (`step2-concurrency-admin-investigation.txt`): the first run had 18 failures in `WithdrawalHoldsConcurrencyTest` and `WithdrawalHoldsCrashTest`, all in tearDown. Cause: my `HoldFixtureBypass` reset `session_replication_role` to `origin` inside the harness teardown, which already ran as `replica`, so the later `users` delete hit the `permission_changes` FK. This was a test-helper bug, not a product bug. The helper now restores the previous value. After the fix, those two classes ran 18 passed, 500 assertions (`step2-holds-concurrency-crash.txt`, real parallel worker processes against `balance_holds`). The other classes in that run passed: BulkWithdrawalApprovalConcurrency, Concurrency, GuestManualReviewConcurrency, WithdrawalApprovalConcurrency. That invocation's output stopped after the hold classes, so I reran the remaining files on their own.
- Admin WalletHoldsTest + FinanceSummaryTest + Governance/BulkWithdrawalApprovalTest + Investigation (`step2-admin-gov-investigation.txt`): 2 failed, 105 passed. Both failures came from my repoint. (1) `InvestigationArchitectureTest` forbids `App\Services` in investigation controllers. `WalletHoldController` now queries `balance_holds` with `hold_kind='wallet'` directly instead of using HoldStore. (2) `InvestigationPythonClientTest` requires each snapshot table to be seeded, and `wallet_holds` is no longer seeded. Its FINANCIAL_TABLES now uses `balance_holds`. `InvestigationArchitectureTest`'s read-only snapshot list adds `balance_holds` and keeps `wallet_holds`. Rerun of `tests/Feature/Investigation`: 81 passed, 2707 assertions (`step2-investigation-rerun.txt`).
- Final sequential reruns after the last code change: `--group=withdrawal-holds` 78 passed, 720 assertions; `--group=phase2b1` 24 passed, 158 assertions; LedgerGatesTest + NoDirectBalanceUpdateTest + GuestFilesDoNotReferenceGovernanceTest + GuestWalletHardeningIsolationTest 18 passed, 190 assertions (`step2-final-*.txt`).
- Side effect of the failed teardowns: `paymentexchange_test` keeps 1 committed `whc-%` user and 1 `W%` stablecoin currency (checked by query; wallets, holds and withdrawals are 0). Not cleaned in this step. Step 4 should reset the test DB through the normal setup before the full suite.
- `phpunit --list-tests --group=phase2b1`: 24 tests selected. After pint on the new files only: `--group=phase2b1` 24 passed, 158 assertions (`step2-phase2b1-3-postpint.txt`).

## Not done in this step (by design, later steps)
Real parallel-process tests against the new storage for retry vs expiry (the DB-level one-active-attempt index is tested single-process here), repair service/approval/permission, rollback guard and preflight, staging drill, guest `balance_holds` isolation counts, docs, full-suite run.

## Open issues / owner decisions
OD-1 keep legacy `LedgerService` hold methods (allow-listed). OD-2 investigation data contract still names `wallet_holds`. OD-3 old guest guard tests untouched. OD-5 `WalletBalanceSource` fix. OD-7 legacy `status` is trigger-synced. OD-8 `amount` widened. Also: DISPUTED counts as active in the unique index but not in `ACTIVE_STATES` (balance math unchanged). `--seal` is implemented but not run anywhere.
