# Phase 2B-3 Part A.1: financial audit coverage matrix (state at base `8ada553`)

Read-only inventory, written in step 1 by reading the code. No code was changed to produce it. Citations are `path:line` at base `8ada5532a9ce43baf7f4d448b9d043bb0d8c13ec`. "Audited" means a `financial_audit_entries` row is written when `fintech.audit.enabled = true` (the flag is false in dev, `config/fintech.php:62`). Spatie `activity_log` rows are listed separately because they are not the financial audit trail.

## How the writer behaves today

`App\Domain\Audit\FinancialAuditWriter::write()` (`app/Domain/Audit/FinancialAuditWriter.php:51-76`):

- audit flag off: logs debug, returns 0, writes nothing (`:53-60`);
- flag on and driver not `pgsql`: logs a warning, returns 0, writes nothing (`:62-65`). This is a silent skip while audit is on (fail-open);
- flag on, pgsql: joins the caller's transaction if one is open, otherwise opens its own (`:71-75`). An SQL failure propagates as `QueryException` (no catch). There is no stable error type or code.

So for every caller below, "thrown" means a raw `QueryException`/`Throwable` reaches the caller. No caller maps it to a stable code today, and no HTTP endpoint returns `AUDIT_UNAVAILABLE` (the code does not exist).

Legend for "Failure behavior today": **thrown** (exception propagates, the caller's transaction rolls back); **thrown, partial** (exception propagates but the financial write was already committed outside any shared transaction, so the effect stays); **n/a** (nothing is written, so nothing can fail).

## Matrix: required financial actions

| # | Action | Writer / entry point | Audited (flag on)? | Same DB transaction as the financial effect? | Failure behavior today |
|---|---|---|---|---|---|
| 1 | Wallet credit/debit (every `wallets.balance` change) | `WalletLedgerService::record()` `app/Services/WalletLedgerService.php:43-95` (txn `:45`) | **NO.** `record()` writes `wallets` + `wallet_transactions` and the legacy journal bridge, never a financial audit row | n/a | n/a. Note: the legacy journal bridge `emitJournalEntry()` swallows its own failures (`:243-247`, `Log::error`). That is the ledger bridge, not audit; unchanged by this workflow (ledger is not authoritative) |
| 1a | Callers of `record()` | deposit confirm/bulk `DepositRequestController.php:128,233`; registered-user exchange `ExchangeService.php:71,131,163,174`; referral credits `ReferralService.php:105,168`; withdrawal approve `WithdrawRequestController.php:263,274`; withdrawal refund on reject `:486`; repair branch A `RepairWithdrawalHold.php:285`; admin adjust `WalletController.php:82` | inherit row 1 (no wallet-level audit row) | | |
| 2 | Admin wallet adjust | `Api\Admin\WalletController::adjust()` `WalletController.php:63-99` | **NO** financial audit row. Only Spatie `activity()->log('Wallet adjusted')` at `:91-93` | activity row is written AFTER `record()` committed, outside the transaction | activity failure = **thrown, partial** (balance already changed) |
| 3 | Wallet freeze / unfreeze | `WalletController.php:49,56` -> `WalletLedgerService::freeze/unfreeze` `:157,163` | **NO** (doc `FINTECH_ENGINEERING_AUDIT_FRAMEWORK.md` section 6 claims `wallet.frozen`, `wallet.unfrozen`, `wallet.adjusted`; no such code exists) | no transaction, no row lock | n/a |
| 4 | Withdrawal submit (registered user) | `WalletWithdrawalController.php:200-242` (txn), `WithdrawRequest::create` `:213`, reserve `:235` | **NO.** `WithdrawRequestAuditObserver` handles only `updated` (`app/Domain/Audit/Observers/WithdrawRequestAuditObserver.php:31`). Spatie `LogsActivity` on the model writes `activity_log` | activity row in txn | n/a for financial audit |
| 5 | Withdrawal approve (single and bulk) | `WithdrawRequestController::approveLocked()` `:185`; debit `:263`/`:274`; status update `:291` fires the observer | YES `withdrawal.approved` (observer `:31-64`, write `:51`) | YES (Eloquent `updated` event fires synchronously inside the approve transaction `:131` / bulk item txn `:544`) | single: **thrown** (rolls back debit, hold settle, outbox) -> HTTP 500 with framework message; bulk: caught by `catch (\Throwable)` `:562`, item reported `ITEM_ERROR`, other items continue. Financial effect rolled back in both cases |
| 6 | Withdrawal reject (single and bulk) | `reject()` `:426` (txn `:432`); `applyReject()` `:460`, refund credit `:486`, update `:498` | YES `withdrawal.rejected` (observer) | YES | as row 5 (refund credit and hold release roll back) |
| 7 | Withdrawal mark-processing | `markProcessing()` `:352` (txn `:359`), update `:368` | YES `withdrawal.processing` | YES | **thrown** -> 500 |
| 8 | Withdrawal complete | `complete()` `:389` (txn `:396`), update `:405` | YES `withdrawal.completed` | YES | **thrown** -> 500 |
| 9 | Hold reserve | `HoldService::reserve()` `app/Services/Fintech/HoldService.php:88`, audit `:183`; called from `WithdrawalHoldCoordinator::reserveFor()` `:87` inside the submit txn | YES `hold.reserved` | YES | **thrown** (withdrawal row, outbox, hold roll back) -> 500 |
| 10 | Hold partial/full settle (approve) | `partialSettle()` `:213` audit `:272`; `settleFully()` `:318` audit `:349`; via `coordinator::settleOnApprove()` `:243` | YES `hold.settled` / `hold.partially_settled` / `hold.settled_reconciled` | YES (nested txn = savepoint inside approve txn) | **thrown** (approve rolls back) |
| 11 | Hold release (reject) | `release()` `:376` audit `:407`; via `coordinator::releaseOnReject()` `:261` | YES `hold.released` | YES | **thrown** |
| 12 | Hold expire | `expire()` `:434` audit `:456`; caller `ExpireHoldsCommand.php:75-96` | YES `hold.expired` | YES (per hold) | per hold: exception caught at `ExpireHoldsCommand.php:90-95`, logged (`Log::error`), loop continues, **command exits 0** (`:104`). The failed hold's expiry is rolled back (no effect); the failure is only logged |
| 13 | Manual hold release (maker files) | `ManualHoldReleaseService::submit()` `:41-79` -> `ApprovalRequestService::submit()` | YES `approval_request.submitted` (row 18) | NO (see row 18) | **thrown, partial** possible (approval row committed before audit; see row 18) |
| 14 | Manual hold release (checker executes) | `approveAndExecute()` `:83-145` txn `:85`; `approvals->approve` `:92`; `holds->release` `:112`; own audit `wallet_hold.manual_release` `:119` | YES (`approval_request.approved` + `hold.released` + `wallet_hold.manual_release`) | YES (one txn) | **thrown** -> controller catches only `ManualHoldReleaseException`/`DomainException` (`WalletHoldReleaseController.php:62-66`), so a `QueryException` becomes 500 |
| 15 | Hold repair (maker files) | `RepairWithdrawalHold::submit()` `:109` -> `ApprovalRequestService::submit()` | YES via row 18 | NO | **thrown, partial** possible |
| 16 | Hold repair (checker approves and executes, branches A/B/C) | `approveAndExecute()` `:170` txn `:175`; `executeApproved()` `:207` txn `:229`; branch A debit `:285`; audits `hold.repair.settled_with_debit` `:307`, `hold.repair.reconciled` `:340`, `hold.repair.case_created` `:388`, writer `:638-662` | YES | YES | **thrown** -> 500 (controller catches only domain exceptions, `WalletHoldRepairController.php:62-66`) |
| 17 | Withdrawal hold expiry ALERT (no money) | `WithdrawalHoldsExpiryMonitorCommand.php:57-92` | no audit row (log + outbox only) | n/a | n/a (alert only, not a financial action) |
| 18 | approval_requests submit / approve / reject / escalate / emergency override / expire | `ApprovalRequestService` `app/Services/ApprovalRequestService.php`: submit `:43` (audit `:64`), approve `:78` (`:109`), reject `:121` (`:141`), escalate `:159` (`:183`), emergencyOverride `:199` (`:226`), expireStale `:245` (`:259`); writer `:352` | YES (`approval_request.*`, stream `governance:YYYY-MM`) | **NO.** The service opens no transaction. `update()`, the approval callback, the audit write and the outbox write each autocommit unless the caller wrapped them. Only `ManualHoldReleaseService::approveAndExecute` and `RepairWithdrawalHold::approveAndExecute` wrap `approve()` | generic endpoints (`Admin\ApprovalRequestController.php` store `:87`, approve `:128`, reject `:159`, escalate `:184`, emergencyOverride `:211`): **thrown, partial** (status APPROVED/REJECTED/ESCALATED already committed, callback already ran, then audit fails -> 500). Also: `approve`/`reject`/`escalate` read the row without a lock (`findOrFail`), and `emergencyOverride` does not check that the request is PENDING (`:199-218`) |
| 19 | Ledger v2 posting / reversal / correction / adjustDifference | `LedgerPostingService::post/reverse/correct/adjustDifference` `app/Domain/Ledger/LedgerPostingService.php:70,89,110,152`; txn `:177`; audit `:302` via `LedgerAuditWriter::write()` `app/Domain/Ledger/LedgerAuditWriter.php:73` | YES (`ledger.journal.*` in `financial_audit_entries` plus `ledger_audit_events`) | YES | **thrown** (journal, lines, audit, outbox roll back). The only catch (`:248-253`) maps one unique violation to `ReversalException` and rethrows everything else |
| 20 | Ledger period close | `AccountingPeriodService::close` `app/Domain/Ledger/AccountingPeriodService.php:105-140`, audit `:131` | YES | YES | **thrown** |
| 21 | Legacy ledger `LedgerService::post/reverse` (journal_entries) | `app/Services/LedgerService.php:59,121` | NO | n/a | n/a (called from the wallet bridge, failures swallowed there, row 1) |
| 22 | Maker-checker decisions | = row 18 (generic) and rows 14, 16 (dedicated) | see rows | see rows | see rows |
| 23 | Permission changes: role attach/detach | `RoleChangeAuditListener` `app/Domain/Audit/Listeners/RoleChangeAuditListener.php:41-79`, registered `AuditServiceProvider.php:58-65`; triggers `RoleController::storeAdmin` `assignRole` `RoleController.php:55`, `UserGovernanceController::revokeRole` `removeRole` `UserGovernanceController.php:36` | YES `permission.role_assigned` / `permission.role_revoked` | **NO.** Spatie attaches/detaches in autocommit, then fires the event; no controller wraps it in a transaction | **thrown, partial** (role already changed, then 500) |
| 24 | Permission changes: direct permission grant/revoke | `UserGovernanceController::revokePermission` `revokePermissionTo` `:66`; Spatie `PermissionAttached/DetachedEvent` | **NO** financial audit row. Only `permission_changes` rows via `PermissionChangeListener` `app/Listeners/PermissionChangeListener.php:70-108` (auto-discovered) | permission_changes row: not in a txn with the change | thrown, partial (permission_changes write failure after the change) |
| 25 | Reconciliation case status (FE-M08 engine) | `Admin\ReconciliationController::updateCaseStatus()` `app/Http/Controllers/Admin/ReconciliationController.php:181`, `$case->update` `:240` | **NO** (no audit, no activity, no transaction, no row lock) | n/a | n/a |
| 26 | Reconciliation case status (legacy order cases) | `Api\Admin\ReconciliationCasesController::resolve/escalate/investigate` `:129,155,176` -> `ReconciliationCase::resolve/escalate/investigate` `app/Models/ReconciliationCase.php:280,313,327` | **NO** financial audit; Spatie `activity()` after the update (`:141,163,184`) | no | activity failure = thrown, partial. These cases belong to orders (`order_id`), i.e. the guest/orders domain: inventory only, see design note |
| 27 | Monitoring case status | `Admin\MonitoringController::updateStatus` `:90` -> `MonitoringCaseService` txn `app/Domain/Monitoring/MonitoringCaseService.php:79-100`, `MonitoringAuditWriter` | own hash chain `monitoring_audit_entries`, always on (independent of `fintech.audit.enabled`, `MonitoringAuditWriter.php:10-14`) | YES | **thrown** |
| 28 | Deposit confirm / reject status | `DepositRequestAuditObserver::updated` `app/Domain/Audit/Observers/DepositRequestAuditObserver.php:31-64` | YES `deposit.confirmed` / `deposit.rejected` | YES (inside `DepositRequestController` txns `:106,163,211`) | thrown. Deposit code is protected; listed for completeness only |
| 29 | Guest manual review decisions (refund recommend/approve/reject/record, compliance decision, cancel, resolve) - READ-ONLY, guest code is not changed | `GuestManualReviewWorkflowService` `app/Domain/GuestReview/GuestManualReviewWorkflowService.php:131` (txn), audits `:226,434,501` via `GuestReviewAuditWriter` (own chain `guest_review_audit_entries`, not flag-gated) | YES (own chain) | YES | **thrown** for the decision itself. Rejected attempts (SoD violation, refund amount mismatch) are audited AFTER the rollback inside `try { } catch (\Throwable) { Log::error }` `:134-149`: swallowed, but the state is unchanged (no financial effect) |

## Swallowed audit failures that guard money

Only one place converts an audit failure into a "continue" for a money path:

1. `WithdrawRequestController::bulkAction()` `:562` (`catch (\Throwable) { report($e); ITEM_ERROR }`). The item's transaction has already rolled back, so no money moved, but the failure is reported as a generic `ITEM_ERROR` and the batch continues against a broken audit store.
2. `ExpireHoldsCommand::handle()` `:90-95` + `return 0` `:104`: the expiry rolls back, the failure is logged and the command still exits 0.

Everything else either throws (rows 5-11, 14, 16, 19, 20) or commits the money effect before the audit write (rows 2, 13, 15, 18, 23, 24: **fail-open by ordering**, not by a catch), or writes no audit at all (rows 1, 3, 4, 25).

## Swallowed audit/log writes that do NOT guard money (left as they are)

| Location | What is swallowed | Why it stays |
|---|---|---|
| `GuestManualReviewWorkflowService.php:147-149` | audit of a REJECTED attempt (after rollback) | guest code is protected; the attempt changed no state |
| `AuditServiceProvider.php:79-84` | `PermissionHistoryHealth::warnIfBroken()` | health report only |
| `RepairWithdrawalHold.php:599-601` | severity classifier error -> HIGH | not an audit write; fails to the stricter severity |
| `WalletLedgerService.php:243-247` | legacy journal bridge post | ledger bridge, not audit; ledger not authoritative (O5) |
| `PublishOutboxEvents.php:219-231` | dead-letter audit (gated by `outbox.audit.enabled`) | not swallowed (throws inside the relay txn); outbox relay is not a money movement |
| Spatie `activity()` calls (`WalletController.php:91`, `ReconciliationCasesController.php:141,163,184`, `ExchangeRequestController.php:53,69,83`, `KycController.php:114,149`, others) | not swallowed, but outside the money transaction | `activity_log` is not the financial audit trail; unchanged |
| `FinancialAuditLogController` / `ActivityLogController` reads | read/access events | read-only |

## Summary of gaps to close in step 2 (Part A.2)

| Gap | Rows |
|---|---|
| No financial audit row at all | 1 (all wallet movements), 2 (adjust as such), 3 (freeze/unfreeze), 4 (submit), 24 (direct permission grant/revoke), 25 (M08 case status) |
| Audit written outside the money transaction (fail-open by ordering) | 2 (activity only), 13, 15, 18 (ApprovalRequestService has no transaction), 23 (role changes) |
| Writer skips silently while audit is on | non-pgsql branch `FinancialAuditWriter.php:62-65` |
| No stable error code / HTTP 503 | every row; bulk maps to `ITEM_ERROR`; expire command exits 0 |
| Legacy order reconciliation cases (row 26) and guest review (row 29) | inventory only, not changed (guest/orders protection) |
