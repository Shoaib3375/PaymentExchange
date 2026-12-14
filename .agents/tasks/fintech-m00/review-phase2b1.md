# Hold storage moved onto balance_holds, terminal expiry with new-attempt retries, and controlled hold repair (Phase 2B-1)

Wallet holds now live in the existing `balance_holds` table under a `hold_kind = 'wallet'` discriminator. `HoldService` stays the lifecycle writer, and an architecture test enforces that. Expired, released and settled holds are terminal, and a retry inserts a new row with `attempt + 1`. A maker-checker repair operation handles "approved withdrawal with active hold" in three branches, and a shared guard is called first in every Phase 2 `down()`, backed by a read-only preflight command. The base is `9fa7843`.

I did not re-run any suites. I cross-checked the report against the recorded run logs, read the guard, the single-writer test, the repair service header and `HoldService.reserve`, and diffed config, `.env*` and guard tests.

Watch for: (1) a multi-step rollback can still partially apply when terminal wallet-hold history exists (confirmed, the coder's own drill steps 09-11, owner decision OD-12). The brief asked for "refuses before changing anything" for any first-run migration, and this case is not met. The preflight now says so honestly. (2) The single-writer scanner does not cover `WalletHold::where(...)->update()`-style writes (likely, no current offender found). (3) No isolation test proves that guest data never reaches wallet-kind `balance_holds` (confirmed gap, owner decision OD-3).

**Verdict**: APPROVED

## High-level view

Storage reuses `balance_holds` additively. Legacy rows default to `hold_kind = 'ledger_account'`. Global scopes keep legacy and wallet code from seeing each other's rows. `LedgerGatesTest` and the guest guard tests are not in the diff. `wallet_holds` is frozen and never deleted from, and a verified, idempotent data-migration command copies it across.

Single-writer enforcement rests on a regex scanner over `app/` with an explicit, justified allow-list and a scanner self-test. A DB trigger additionally makes terminal rows immutable, but the DB cannot prove who wrote. The scanner has blind spots around builder chains that start from the model class.

Retries on an expired or released reference create a new row with the next attempt number, recomputed under the wallet lock, with its own audit and outbox entry. The repair service debits once in branch A, posts no debit and leaves the balance unchanged in branch B, and in branch C only creates a reconciliation case. It runs only after approval and behind a switch that defaults to false.

The rollback guard is the first statement in all seven Phase 2 `down()` methods and covers active holds, operation records, hold-backed pending withdrawals and repair cases. Two conditions are migration-specific, so a multi-step rollback can still commit the newer safe migrations before an older one refuses. This is disclosed, and the preflight prints `PARTIAL ROLLBACK RISK`.

Every flag is off. The only config line added is `repair_enabled` with default false. `phpunit.xml`, `.env*`, guest, provider, quote and deposit production files are not in the diff. The only matches in the diff are raw test-output files under `phase2b1-runs/`.

<details>
<summary>Issues (6)</summary>

1. **Partial multi-step rollback (OD-12)**: after a drain, terminal wallet-hold history makes `2027_06_02_000001` refuse only after `..._000003` and `..._000002` have been rolled back and committed (confirmed). Get an owner decision. Options are making the newer migrations refuse on history too, or making the runbook mandate the preflight and single-step rollbacks.
2. **Scanner blind spot**: `WalletHold::where/whereKey/lockForUpdate(...)->update|delete|increment` and `$model->holds()->create` do not match any write pattern (likely). Add patterns plus self-test cases. A manual grep found no current offender.
3. **No guest-isolation count for wallet-kind balance_holds**: old guest guard tests count the frozen `wallet_holds` (OD-3, confirmed). Add a guard asserting zero wallet-kind rows for guest references, in a new test file, without touching existing guard tests.
4. **Full suite predates the preflight change**: the full suite ran before the step 4 preflight fix, and only the affected groups were rerun (confirmed in the report). Rerun the full suite once before any acceptance package.
5. **129 PHPUnit notices not analysed**: the notices are unanalysed (confirmed). Confirm they are pre-existing and not caused by this diff.
6. **Stale operator messages**: `withdrawal-holds-rollback-check` and `ManualHoldReleaseService` still say "finance investigation" for approved withdrawals with active holds. Point them at the repair procedure.

</details>

<details>
<summary>Details</summary>

## Evidence cross-check: report counts match the run logs

I compared every count in report sections 3 and 4 against the tail of the matching `step4-*` file. They agree:

- `phase2b1` group: 81 tests, 632 assertions.
- `withdrawal-holds`: 78 tests, 719 assertions.
- FE-M04: 224 tests, 950 assertions.
- Governance and hotfix: 153 tests, 1851 assertions.
- Guest regression: 97 tests, 810 assertions, 1 skipped.
- Guards: 67 tests, 368 assertions, 1 skipped.
- `--filter=Reconcil`: 216 tests, 931 assertions.
- Recon, monitoring, compliance and admin: 194 tests, 1956 assertions.
- Phase2b1 concurrency: 7 tests, 142 assertions. Crash: 8 tests, 174 assertions. Withdrawal-holds crash: 10 tests, 308 assertions.
- `LedgerGatesTest::test_posting_does_not_change_balance_holds`: 1 test, 12 assertions.
- `EnsureUserIsAdminTest`: 17 tests, 31 assertions.
- Full suite: 1767 tests, 15292 assertions, 129 notices, 6 skipped, "OK, but there were issues!", 1h08m.

The report says "68 min", which matches. The invalid overlapping runs are kept as `step4-INVALID-*` and are not counted, as the report states. The report's "135 files changed" is scoped to `e94b1d6`. The full diff to HEAD is 211 files, and most of the difference is the recorded run outputs. No invented results found.

## Multi-step rollback still partially applies

The guard registry gives `STORAGE_HISTORY` only to `2027_06_02_000001` and `WALLET_HOLDS_ROWS` only to `2026_12_01_000001`. In the test-DB drill (steps 09 and 11), after all holds were drained, wallet-kind history rows remained. A `--step=5` rollback would therefore commit the rollback of `2027_06_02_000003` and `..._000002` before `..._000001` refuses. That is the acceptance-package finding the brief wanted closed ("whichever migration runs first refuses before changing anything"). The coder found it, fixed the preflight so it no longer claims otherwise, and logged OD-12. The coder's reasoning is sound: extending those conditions to every migration would block every Phase 2 rollback once any hold exists, since rows are never deleted. It is still a residual gap against the brief. It is non-blocking only because production holds are zero, every flag is off and the preflight is honest. Treat the preflight as mandatory in the runbook until OD-12 is decided.

## Single-writer enforcement

The architecture test is real. It strips comments, matches builder, raw SQL, static and instance write shapes, and has a self-test with write and read samples plus a fake offender file. The allow-list is five files, each with a justification and an existence check. I grepped `app/` for `WalletHold::where|lockForUpdate|whereKey|whereIn` chains ending in `update|delete|increment`. I also grepped for `HoldStore::` uses outside `HoldService`. None write. The `HoldStore` uses are reads. The gap is in the scanner patterns only (issue 2).

## Terminal states, retries and repair

`HoldService::reserve` reads the latest attempt after the wallet lock. It returns an active hold idempotently and refuses SETTLED or DISPUTED. For EXPIRED or RELEASED it never touches the old row and inserts `attempt + 1`, then writes outbox and audit entries. The hold-reserved outbox payload carries the attempt and the previous hold id. The DB trigger makes terminal rows immutable and blocks deletes. The report documents the drill's purge using `session_replication_role=replica`, a test-only bypass.

The repair service header and code match the branch design. Branch A debits through `WalletLedgerService`, settles via `HoldService::fullSettle`, and checks that the balance dropped by exactly the amount, using `bccomp` and `bcsub` strings. Branch B calls `settleReconciled`, which settles without a debit. Branch B balance and transaction-count assertions are recorded in the `phase2b1` group (28 repair tests). Branch C creates a case only. The checker must differ from the maker, and the approval payload's withdrawal id is re-verified. A diff scan of added `app/` lines for `(float)`, `floatval` and `round(` found nothing.

## Flags and protected areas

`config/fintech.php` adds one line, `repair_enabled`, defaulting to false. `phpunit.xml`, `.env*`, `docker-compose.yml` and `LedgerGatesTest` are not in the diff. No guest, provider, quote or deposit production file is in the diff. The test files changed under `tests/Feature/Ledger/Concurrency/` are hold-concurrency harness files, not guest tests. Guest guard tests are unchanged.

## Assumptions

The report lists OD-1 to OD-12 and the remaining risks: no real-staging drill, a v2 ledger path not modelled, `--seal` never run on a real DB, and the investigation data contract still naming `wallet_holds`. OD-5, OD-8 and OD-10 change behavior and need owner confirmation. They are not blockers.

</details>

<details>
<summary>File map</summary>

Full diff: `git diff 9fa7843359ca7a196504fa9d77e2bc1e60b213ef`.

- `database/migrations/2027_06_02_00000{1,2,3}_*`: balance_holds extension, HOLD_REPAIR operation type, `hold_repair_ambiguous` case type.
- Four older Phase 2 migrations: `down()` guard call added first, `up()` unchanged.
- `app/Support/Fintech/PhaseTwoRollbackGuard.php`: shared guard.
- `app/Console/Commands/Fintech/{HoldsMigrateStorage,MigrationRollbackPreflight,WithdrawalHoldsRepair}Command.php`: new commands.
- `app/Services/Fintech/{HoldService,HoldStore,RepairWithdrawalHold,...}`: attempt-based reserve, read-only builder, repair service and repointed reads.
- `app/Models/{WalletHold,BalanceHold}.php`: scopes and repoint.
- `config/fintech.php`, `routes/api.php`, `RolesAndPermissionsSeeder.php`: repair switch (off), routes, permission.
- `tests/Feature/Phase2b1/*`, `tests/Unit/Architecture/*`, `tests/Feature/Ledger/Concurrency/*`: new and updated tests.
- `docs/fintech/*`, the milestone report and `.agents/tasks/fintech-m00/phase2b1-*`: docs and run evidence.

</details>
