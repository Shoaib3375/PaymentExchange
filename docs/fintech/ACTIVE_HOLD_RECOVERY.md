# Active-hold recovery procedure (Phase 2B-3, Part D.6)

Status: PREPARED, needs finance sign-off (`PHASE2-FINANCE-SIGNOFF.md`). Applies to registered-user withdrawal holds only (`balance_holds.hold_kind = 'wallet'`, `reference_type = 'withdraw_request'`, purpose `WITHDRAWAL`). Guest orders never have holds (`HoldService` refuses `guest_exchange` with `GuestExchangeHoldException`), so nothing here applies to Guest Exchange. All reservation flags are OFF today; nothing in this document enables anything.

Every row below was cross-checked against the code path that decides it and the test that exercises it. Rows that had no test before Phase 2B-3 now have one in `tests/Feature/Phase2b3/RecoveryMatrixGapsTest.php` (`#[Group('phase2b3-gates')]`); rows without a test are listed in section 5.

## 1. How to find each case (all read-only)

| Command | What it shows |
|---|---|
| `php artisan fintech:withdrawal-holds-rollback-check` | every ACTIVE withdrawal hold (`PENDING`, `RESERVED`, `PARTIALLY_SETTLED`) with `withdrawal_id`, `hold_id`, `withdrawal_status` and the permitted resolution. Exit 1 while any exists. |
| `php artisan fintech:withdrawal-holds-status` | hold-backed and legacy populations by status, active holds, expired-but-pending holds, orphan active holds |
| `php artisan fintech:wallet-integrity-check` | defects (a) active hold on approved withdrawal / double debit, (b) settled hold without debit, (c) debit without hold consumption, (d) active hold on rejected withdrawal, (e) hold without withdrawal, (f) duplicate holds, (g) negative available. Exit 3 (SKIPPED) while the master switch is off. |
| `php artisan fintech:detect-orphan-holds` | suspect, duplicate and unknown-reference holds |
| `php artisan fintech:withdrawal-holds-expiry-monitor` | holds approaching expiry and expired holds on pending withdrawals (not scheduled today) |
| `php artisan fintech:withdrawal-holds-repair <withdrawal_id>` | dry-run of the repair: branch A / B / C, evidence ids, confirm token. Writes nothing; works with the repair switch off. |

## 2. Recovery matrix

Classes are those of `WithdrawalHoldCoordinator::classify()` (`app/Services/Fintech/WithdrawalHoldCoordinator.php`). "Admin" means the `admin` alias, plus `approve-withdrawal` / `reject-withdrawal` when `FINTECH_GOVERNANCE_ENFORCE` is true. 409 responses come from `WithdrawRequestController::HOLD_CODES` and write nothing.

| # | Withdrawal | Hold | Class / detection | Permitted resolution | Who | Code path | Tests |
|---|---|---|---|---|---|---|---|
| 1 | pending, legacy (`funds_reserved_at` NULL) | none | LEGACY; status "legacy" | approve (debit once at approval) or reject. With the master switch on, approve is refused 422 `INSUFFICIENT_AVAILABLE_BALANCE` if it would spend funds reserved by other holds (OD-B2-1); reject it or wait. | admin | `WithdrawRequestController::approveLocked` D4 pre-check, `applyReject` | `WithdrawalHoldLifecycleTest::test_pending_legacy_withdrawals_stay_legacy_after_activation_and_are_never_backfilled`, `Phase2b2/AvailableBalanceGuardTest` D4, `Phase2b3/FollowupsTest` C2 |
| 2 | pending, hold-backed | RESERVED, not expired, master on | ACTIVE; rollback-check "approve OR reject" | approve: one debit and the hold SETTLED in one transaction; reject: hold RELEASED once, no debit, no refund. Repeat approve returns `already_approved`. | admin | `settleOnApprove`, `releaseOnReject` | `WithdrawalHoldLifecycleTest` (worked example, reject, repeat approve, bulk), `tests/Feature/Ledger/Concurrency` |
| 3 | pending, hold-backed | RESERVED/PENDING with `expires_at` passed, expire job not yet run | EXPIRED_PENDING; status `expired_pending`, expiry monitor | approve refused 409 `HOLD_EXPIRED`; reject releases the hold | admin | `approveFailure`, `needsRelease` | `test_expired_hold_with_ttl_blocks_approve...`, `test_reject_of_expired_pending_hold_releases_it_before_the_job_runs` |
| 4 | pending, hold-backed | EXPIRED | EXPIRED; expiry monitor `expired_on_pending_withdrawal` | approve refused 409 `HOLD_EXPIRED`; reject (nothing to release). Never reactivate (O3); the user submits a new withdrawal. | admin | `approveFailure`, `rejectFailure` | `test_expired_hold_with_ttl_blocks_approve...` |
| 5 | pending, hold-backed | active, master switch OFF | DISABLED; `fintech.holds.active_while_disabled`, rollback-check exit 1 | approve and reject 409 `HOLD_SERVICE_DISABLED`. Turn the master switch back on, then row 2. While it is off the spending guard ignores the hold (reserved funds unprotected). | owner/ops (switch), then admin | `classify`, `approveFailure`, `rejectFailure` | `test_master_flag_off_with_an_active_hold_returns_409...`, `ActivationGatesTest`, drill `drill-emergency-stop.txt` |
| 6 | pending, hold-backed | no hold row | MISSING; integrity / 409 | approve and reject 409 `HOLD_MISSING`. Finance investigation and a reconciliation case; never recreate a hold by hand. | finance | `classify` | `test_missing_invalid_and_released_hold_states_fail_safe` |
| 7 | pending, hold-backed | RELEASED (defect) | RELEASED; 409 on approve | approve 409 `HOLD_NOT_ACTIVE`; reject proceeds (no money moves) | admin | `approveFailure`, `rejectFailure` | `test_missing_invalid_and_released_hold_states_fail_safe` |
| 8 | pending, hold-backed | SETTLED (defect: settled without approval) | INVALID; integrity (b) | approve and reject 409 `HOLD_STATE_INVALID`; finance investigation and a reconciliation case | finance | `approveFailure`, `rejectFailure` default | `test_missing_invalid_and_released_hold_states_fail_safe` |
| 9 | pending, hold-backed | PARTIALLY_SETTLED (no code path creates it for withdrawals) | ACTIVE; integrity | approve fails safe (no write, but a server error, finding R-1); reject releases the remaining amount, no debit. Recommended: investigate first. | finance, then admin | `debitConsumingHold` guard (`AvailableBalanceGuard::assertConsumesOwnHold`) | `RecoveryMatrixGapsTest::test_approve_of_a_pending_withdrawal_with_a_partially_settled_hold_writes_nothing` (added) |
| 10 | pending | two active holds | INVALID; unreachable | the partial unique index `bh_wallet_one_active_per_ref` refuses a second active hold | none | migration `2027_06_02_000001` | `RecoveryMatrixGapsTest::test_a_second_active_hold_for_one_withdrawal_is_refused_by_the_database` (added) |
| 11 | approved, processing or completed | RESERVED or PARTIALLY_SETTLED | defect; rollback-check "hold repair procedure", integrity (a) | HOLD_REPAIR maker-checker (runbook section 8). Branch A (no debit): one debit and settle in one transaction. Branch B (exactly one matching debit): settle as reconciled, no debit, balance unchanged. Branch C (anything else, incl. partial settlement, duplicate or mismatched debit, insufficient balance): one `hold_repair_ambiguous` case, no money moves. Manual release refused (`requires_finance_investigation`). | `repair-wallet-hold`, maker != checker, repair switch on for the duration | `RepairWithdrawalHold` | `Phase2b1/RepairWithdrawalHoldTest` (A, B, C data provider, HTTP, CLI), `Phase2b1ConcurrencyTest`, `Phase2b1CrashTest`, `RecoveryMatrixGapsTest::test_processing_and_completed_withdrawals_with_an_active_hold_are_repair_candidates` (added) |
| 12 | approved, processing, completed | SETTLED | normal end state | none | - | - | `WithdrawalHoldLifecycleTest` |
| 13 | approved, hold-backed | RELEASED / EXPIRED / missing while a debit exists | defect; integrity (c) | finance investigation and a reconciliation case. Never re-debit, never release funds that were paid out. | finance | integrity check (report only) | `WithdrawalHoldCommandsTest::test_defect_c_debit_without_hold_consumption_is_detected` |
| 14 | rejected (no debit) | RESERVED / PARTIALLY_SETTLED (stranded) | rollback-check "maker-checker manual release", integrity (d) | MANUAL_HOLD_RELEASE maker-checker: `POST admin/wallet-holds/release-requests` (hold id, withdrawal id, matching reference, reason of at least 10 characters), a different person approves; release and approval in one transaction; idempotent. | `release-wallet-hold`, maker != checker | `ManualHoldReleaseService` | `WithdrawalHolds/ManualHoldReleaseTest` |
| 15 | withdrawal row missing | RESERVED | integrity (e), `detect-orphan-holds` | manual release (as row 14) | `release-wallet-hold` | `ManualHoldReleaseService` | `ManualHoldReleaseTest::test_missing_withdrawal_is_eligible` |
| 16 | rejected with a debit (approved, then rejected: refund) | SETTLED | normal refund path | none (the reject posted the refund credit) | admin | `applyReject` | `BulkWithdrawalApprovalTest::test_bulk_reject_is_independent_idempotent_and_refunds_when_debited` |
| 17 | rejected | RESERVED and a debit exists | defect | repair branch C (`rejected_with_debit`): one ambiguous case, no money moves | `repair-wallet-hold` | `RepairWithdrawalHold` | `RepairWithdrawalHoldTest` branch C data set `rejected_with_debit` |
| 18 | rejected | RELEASED or EXPIRED | normal end state | none | - | - | `WithdrawalHoldLifecycleTest` |
| 19 | any | DISPUTED (no code path creates it) | not counted as reserved; rollback-check does NOT list it; the migration rollback guard counts it as active (finding R-2) | no operational path: manual release refuses it (`hold_not_active`). Reconciliation case and an owner decision. | owner, finance | `WalletHold::ACTIVE_STATES` vs `PhaseTwoRollbackGuard::ACTIVE_STATES` | `RecoveryMatrixGapsTest::test_a_disputed_hold_is_refused_by_manual_release_and_blocks_only_the_schema_rollback` (added) |
| 20 | guest order | any | impossible | `HoldService` refuses `guest_exchange` references | - | `HoldService::assertNotGuestExchange` | `Phase2b2/GuestHoldIsolationTest`, guest regression groups |

## 3. Evidence to record for every recovery action

- Withdrawal id and reference; hold id; hold state before and after.
- Wallet `total_balance`, `reserved_balance`, `available_balance` before and after (`GET admin/wallets/{id}`).
- Transcripts of `fintech:withdrawal-holds-rollback-check` and `fintech:wallet-integrity-check` before and after.
- For maker-checker actions: approval request id, maker id, checker id, both reasons, timestamps.
- `financial_audit_entries` row ids of the action (written in the same transaction while `FINTECH_AUDIT_ENABLED=true`; an audit failure aborts the action with 503 `AUDIT_UNAVAILABLE`).
- Reconciliation case id for every investigation row (6, 8, 9, 11C, 13, 17, 19).

## 4. Never allowed

- Direct database edits of `balance_holds`, `wallet_holds`, `wallets`, `wallet_transactions` or `withdraw_requests` as a recovery mechanism (the hold guard trigger refuses most edits anyway).
- Automatic correction by any command: every check command is report-only.
- A second debit for one withdrawal, or a debit without consuming the withdrawal's own hold.
- Releasing a hold whose funds were paid (approved, processing or completed withdrawal): use the repair procedure.
- Reactivating an expired hold (O3) or backfilling holds for legacy withdrawals.
- Maker approving their own request (refused by the service and by the `chk_maker_checker_differ` DB constraint).
- Deleting `MANUAL_HOLD_RELEASE` / `HOLD_REPAIR` approval records or `hold_repair_ambiguous` cases: they are financial audit trail. They also block a schema rollback; removing them needs an owner and finance approved archive procedure that does not exist yet (the staging-equivalent drill used a drill-only stand-in and says so).
- Turning the master switch off while active holds exist (row 5).

## 5. Gaps and findings

| Id | Finding | Status |
|---|---|---|
| R-1 | Row 9: approving a pending withdrawal whose hold is PARTIALLY_SETTLED fails safe (nothing is written) but returns a server error instead of a stable `HOLD_STATE_INVALID` 409. No code path creates this state for withdrawals. Mapping it to a 409 would be a behavior change: owner decision. | open, characterized by a test |
| R-2 | Row 19: `WalletHold::ACTIVE_STATES` (reserved sum, rollback-check, guard) excludes DISPUTED; `PhaseTwoRollbackGuard::ACTIVE_STATES` includes it. A DISPUTED hold does not reserve funds and passes the rollback-check but blocks a schema rollback. No code path creates DISPUTED (there is no `dispute()` method). | open, characterized by a test; owner decision whether DISPUTED reserves funds |
| R-3 | Rows 6, 8, 13, 19 have no dedicated tooling beyond detection: the resolution is a finance investigation with a manually opened reconciliation case. | open, finance procedure |
| R-4 | Reject of a hold-backed pending withdrawal with a PARTIALLY_SETTLED hold releases the remainder without forcing an investigation (row 9). | open, characterized by a test |
