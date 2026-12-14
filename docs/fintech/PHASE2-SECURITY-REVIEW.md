# Phase 2 security review: withdrawal fund reservation (holds)

**Status: internal engineering review, written by the implementing side. It is not an independent review, not a penetration test and not a certification. It makes no compliance or legal claim.** The owner's activation checklist (`WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md` section 7) requires an independent review before activation.

Scope: branch `fintechEngineeringIntegration`, base `d70e4e77`, HEAD `62da3ec` (before the acceptance-package commit). Reservation flags are OFF everywhere. Citations are `path:line` at HEAD, verified by reading the code in this step. Test evidence is from this run (`.agents/tasks/fintech-m00/phase2-acceptance/test-*.txt`, counts in `PHASE2-ACCEPTANCE-SUMMARY.md`).

## 1. What the feature does (trust boundaries)

| Step | Actor | Entry point | Code |
|---|---|---|---|
| Reserve | authenticated end user | `POST /api/v1/withdrawal/withdraw` | `app/Http/Controllers/Api/WalletWithdrawalController.php:180-242`, `app/Services/Fintech/WithdrawalHoldCoordinator.php:87` |
| Settle | admin | `POST admin/withdraw-requests/{id}/approve` and `bulk-action` | `app/Http/Controllers/Api/Admin/WithdrawRequestController.php:175-277`, coordinator `:243` |
| Release | admin | `.../reject` and `bulk-action` | controller `:430-480`, coordinator `:261` |
| Manual release | finance staff, maker and checker | `POST admin/wallet-holds/release-requests[/{id}/approve|reject]` | `routes/api.php:568-573`, `app/Services/Fintech/ManualHoldReleaseService.php:40,82` |
| Read-only ops | operators (CLI) | `fintech:withdrawal-holds-status`, `-rollback-check`, `-expiry-monitor`, `fintech:detect-orphan-holds`, `fintech:wallet-integrity-check` | `app/Console/Commands/Fintech/*` |

Data touched: `wallet_holds` (existing table, no new reservation table), `withdraw_requests.funds_reserved_at` (new nullable marker), `approval_requests` (new `MANUAL_HOLD_RELEASE` type), `outbox_events`, `financial_audit_entries`.

## 2. Authorization and permissions

| Action | Who can do it | Control | Reference |
|---|---|---|---|
| Submit withdrawal (reserve) | any authenticated user for their own wallet | `auth:sanctum` route group; the wallet row is looked up by `user_id` of the caller | `routes/api.php:264-270`; controller `:184-192` |
| Approve, reject, bulk (settle, release) | anyone passing the `admin` middleware | `auth:sanctum`, `admin`, `throttle:admin` on the whole admin group. The `admin` alias is `EnsureUserIsAdmin`: `is_admin` flag or role `admin`, `super-admin` or `super_admin`. **No `can:` permission on the withdraw-request routes.** | `routes/api.php:279`, `:545-554`; `bootstrap/app.php:31`; `app/Http/Middleware/EnsureUserIsAdmin.php:13` |
| Self-approval | denied only when `fintech.governance.enforce` is true and the actor id equals the withdrawal's `user_id` | evaluated under the row lock, before any hold logic | controller `:190-194` |
| Large withdrawal over threshold | requires an APPROVED `LARGE_WITHDRAWAL` request bound to withdrawal id, user and amount, only when enforce is true | unchanged by Phase 2; runs before hold logic | controller `:200-210`, `:290` |
| Wallet ownership | centralized `bindWallet` policy on the locked wallet row | runs before hold logic; a denial keeps the hold | controller `:222-226` |
| Create or approve a manual hold release | permission `release-wallet-hold`, seeded to `finance_admin` and `super_admin` only | route middleware `can:release-wallet-hold`; maker and checker must differ | `routes/api.php:569`; `database/seeders/RolesAndPermissionsSeeder.php:44,131`; service `:82-91` |
| Generic approval endpoints for the new type | refused with `use_dedicated_endpoint` | prevents filing or executing a release outside the dedicated service | `app/Http/Controllers/Admin/ApprovalRequestController.php:26-33` |

Manual release controls (`ManualHoldReleaseService`): reason of at least 10 characters (`config/fintech.php:131`, service `:42-46`), withdrawal reference and id must match the hold (`:147-160`), only ACTIVE holds whose withdrawal is missing or rejected are eligible (`:162-171`; pending withdrawals must be rejected instead, approved ones are escalated), one pending request per maker (`:55-60`), approval and release and audit row in one transaction with the request, hold, wallet and withdrawal rows locked (`:84-104`), maker equal to checker refused at service level and by the `chk_maker_checker_differ` database constraint (service docblock `:25`; test `test_maker_cannot_approve_their_own_request_at_service_and_database_level`). Step-up token is passed through to `ApprovalRequestService::approve` (`:91`).

Gaps stated plainly:
- Any admin-middleware user, not only finance staff, can approve or reject a withdrawal and run bulk actions. This was true before Phase 2 and Phase 2 did not change it. Permission-based gating of these routes is a governance gap (`PHASE2-ACCEPTANCE-SUMMARY.md`, open decisions).
- Self-approval is denied only under governance enforce, which is OFF by design until the owner decides.
- Reject has no ownership or self-reject check by design (rejecting only returns funds to the owner).

## 3. Replay and idempotency

| Threat | Control | Reference and test |
|---|---|---|
| Double submit creating two holds for one withdrawal | database unique constraint `wh_unique_ref_purpose` on (wallet, asset, reference type, reference id, purpose); `reserve` takes the wallet lock first, then returns the existing non-terminal hold | `database/migrations/2026_12_01_000002_fix_wallet_holds_unique_constraint.php:36-37`; `app/Services/Fintech/HoldService.php:111-129`; `test_one_hold_per_withdrawal_is_enforced_by_idempotent_reserve` |
| Repeat approve | under the row lock an `approved` status returns `already_approved` and writes nothing (200) | controller `:179-182`, `:150-157`; `test_repeat_approve_produces_no_new_rows_anywhere` (five tables unchanged); concurrent version: `test_two_approvers_racing_on_one_hold_backed_withdrawal_settle_and_debit_once` |
| Repeat reject | single reject on `rejected` raises 422; bulk reports `ALREADY_REJECTED` with no write; a RELEASED hold is never released twice | controller `:402-407`, `:521-524`; `test_reject_releases_without_debit_or_refund_and_is_idempotent` |
| Replay of manual release execution | second execution fails in `ApprovalRequestService::approve` (not PENDING) and writes no second event | service `:90`; `test_double_execution_is_a_no_op_with_no_second_event` |
| Replay of stale manual release request | eligibility is re-checked at execution under locks | service `:100-110`; `test_state_changed_since_filing_is_rechecked_at_execution` |
| Duplicate ids in bulk | de-duplicated, extra ids reported `DUPLICATE_ID` | controller `:506-508`, `:539` |

Not covered: there is no client idempotency key on the withdrawal submit endpoint. Two separate submits with the same amount are two withdrawals and two holds by design (each reserves its own funds). This is unchanged behavior.

## 4. Races and crashes

Lock order is withdrawal row, then wallet row, then hold row. Approve: `lockAndRefresh` (`controller :44-50`, called at `:177`), wallet lock (`:212-216`), hold lock inside `classify` (`coordinator :143-150`). Submit: wallet lock (`WalletWithdrawalController.php:186-190`), then insert, then `HoldService::reserve` which re-locks the same wallet row (`HoldService.php:111`), so there is no wallet-then-withdrawal inversion on the submit path because the withdrawal row does not exist until after the wallet lock. `HoldService` settle and release lock wallet then hold (`:214-218`, `:345-348`).

Atomicity: reserve runs inside the submit transaction, so a failed reservation rolls back the withdrawal row and the outbox event (`WalletWithdrawalController.php:217-221`). Settle runs after the debit inside the approve transaction and throws, rolling back the debit, unless the hold ends SETTLED for exactly the debited amount (`coordinator :243-258`). Release shares the transaction with the status change (`controller :443-445`). `assertInTransaction` guards the coordinator against use outside a transaction (`coordinator :273-277`).

Evidence executed in this step (real parallel worker processes, not mocks):
- `tests/Feature/Ledger/Concurrency/WithdrawalHoldsConcurrencyTest.php`: 8 passed (195 assertions), `test-02-conc-holds.txt`. Covers parallel submits capped at the balance, submit racing approve, submit racing reject, two approvers on one withdrawal, approve versus reject, racing bulk reject and bulk approve.
- `tests/Feature/Ledger/Concurrency/WithdrawalHoldsCrashTest.php`: 10 passed (308 assertions), `test-03-conc-crash.txt`. Kills and throws at `after_withdrawal_insert`, `after_reserve`, `after_debit`, `after_settle`, `after_release`; asserts atomicity, no `idle in transaction` backend and a clean retry. The fault hook lives only in `tests/Support/withdrawal_governance_worker.php`.
- Rollback tests inside the lifecycle group: `test_reserve_failure_leaves_no_withdrawal_row_hold_or_outbox_event`, `test_debit_failure_rolls_back_and_leaves_the_request_pending_with_an_active_hold`, `test_settle_failure_after_the_debit_rolls_the_debit_back`, `test_release_failure_rolls_back_the_reject`.

Residual: tests run on a single PostgreSQL primary. Behavior behind replicas or PgBouncer in transaction mode was not exercised. A kill of the whole database host mid-commit is a database durability matter, not tested here.

## 5. Privilege escalation paths

| Path | Assessment |
|---|---|
| Admin alias on routes involved | The `admin` alias gates all withdraw-request and hold-release routes (`routes/api.php:279`). Hold release additionally needs `can:release-wallet-hold` (`:569`). Approve, reject and bulk need only the alias (gap in section 2). |
| `super_admin` middleware change | The change admitting the seeded `super_admin` role is no longer uncommitted: it is in the base commit `d70e4e77` (`fix(auth): admit seeded super_admin role through admin middleware`), and the working tree showed no modification of `EnsureUserIsAdmin.php` in this run. Phase 2 does not touch it (`guest-untouched-filter.txt`). Effect for this feature: a `super_admin` can approve and reject withdrawals and, because the seeder gives it every permission, create and approve manual releases (break-glass use should be audited). Because `super_admin` holds both maker and checker capabilities, two different `super_admin` accounts are needed for a release (same-account approval is refused). |
| Maker equals checker | refused in service and by a DB constraint (section 2). |
| Bulk paths | `bulkAction` runs the same cores per item, each in its own transaction, after the same gate, ownership and self-approval checks (`controller :513-534`). There is no weaker bulk branch. A guard test forbids hold references in the controller body (`BulkWithdrawalApprovalTest::test_controller_has_no_hold_or_reservation_references`). |
| Direct database edits as an operational release | forbidden by policy and runbook; the only code path that releases a stranded hold is `ManualHoldReleaseService` -> `HoldService::release` (`test_no_release_path_exists_that_bypasses_hold_service`). A database administrator can still edit rows; that is outside application control. |
| Guest flows | `HoldService` refuses `reference_type = guest_exchange` (`HoldService.php:440-444`); a guard test asserts guest code never references holds or the coordinator (`WithdrawalHoldGuardsTest`). |
| Mass assignment of `funds_reserved_at` | the column is in `$fillable` (`app/Models/WithdrawRequest.php:33`). The submit controller builds the row from server-side values, not from request input; only the coordinator sets the marker (`coordinator :111`). Worth an independent check that no request field can reach `WithdrawRequest::create`. |

## 6. Data exposure

| Item | Finding | Reference |
|---|---|---|
| New API fields | `hold_reserved: true` in the submit response when a hold was created; `available_balance` and `reserved_balance` on the wallet resource only while the master switch is on; decimal strings, no floats | `WalletWithdrawalController.php:242`; `app/Http/Resources/WalletResource.php:23-29` |
| Name clash | the legacy withdrawal currencies endpoint already returns an `available_balance` that equals the total balance (`WalletWithdrawalController.php:55`). With holds on, the same word means different things on two endpoints. Not changed. | |
| Hold metadata | only `withdrawal_reference` (an opaque reference), no name, email, address or IP | `coordinator :108` |
| Ops commands | status and rollback-check print counts and ids only; no user data | `WithdrawalHoldsStatusCommand.php:12` |
| Integrity check output | ids only | `WalletIntegrityCheckCommand.php:129` |
| Admin withdrawal responses | already load `user:id,name,email`; unchanged | `WithdrawRequestController.php:155` |
| Bulk errors | contain the withdrawal reference and a fixed message; unexpected exceptions are reported to the log and a generic text is returned | `:514-534` |
| Logs | no new log line carries amounts or PII in the coordinator; `report($e)` on bulk item errors goes to the application log | `:530` |

## 7. Integrity

- Available is never stored. It is computed as total minus the sum of `amount - settled_amount` over active holds (`app/Services/Fintech/WalletBalanceReader.php:14-20`, `:68`), so it cannot be reduced twice.
- The hold is an off-ledger encumbrance: it does not post to the ledger and does not change `wallets.balance`. The debit still happens once at approval. With `fintech.ledger.enabled` the coordinator takes the smaller of the ledger-based and balance-based available figure (`coordinator :73-82`; open decision O5).
- Reserved amount is the persisted gross amount (`coordinator :92-95`); approve compares hold amount to withdrawal amount with `bccomp` at 8 decimals (`:208-209`). Money is BCMath strings; a guard test scans changed files for float math (`WithdrawalHoldGuardsTest`).
- Database constraints: `amount > 0`, `settled_amount` between 0 and `amount`, state and purpose CHECKs, unique reference key (`2026_12_01_000001_create_wallet_holds_table.php:104-123`).
- Reconciliation checks (report-only) in `WalletIntegrityCheckCommand.php:129-190` plus INV-HOLD-1 to 3: (a) active hold on an approved withdrawal or a double debit, (b) settled hold without a debit, (c) debit without hold consumption, (d) active hold on a rejected or otherwise terminal non-approved withdrawal, (e) hold without a withdrawal, (f) more than one hold per withdrawal, (g) negative available (INV-HOLD-1). Each is exercised by a test in `WithdrawalHoldCommandsTest`. `fintech:detect-orphan-holds` and `fintech:withdrawal-holds-status` cover orphans and populations.
- Both integrity commands and the orphan detector skip when `fintech.wallet.holds_enabled` is false. They therefore report nothing on a system where the feature has never been enabled (see the dev DB output in the acceptance summary).

## 8. Denial of service and lock contention

| Risk | Assessment |
|---|---|
| Lock contention on a hot wallet | submit, approve and release all lock the wallet row for the short duration of the transaction; parallel tests show serialization, not deadlock (section 4). |
| Deadlock | one global order (withdrawal, wallet, hold). `ManualHoldReleaseService` locks request, withdrawal, wallet, hold in that order (`:85-104`). No deadlock appeared in the parallel and crash tests. |
| Bulk without a size cap | `bulk-action` validates `withdrawal_ids` as an array with `min:1` and no maximum (`controller :497-498`). A large array runs one transaction per item for the whole HTTP request and can exhaust request time. **Batch-size cap is absent.** Recommended follow-up: a configurable maximum; not implemented (outside the Phase 2 approved scope for this step). Mitigation today: `throttle:admin` on the group and the admin-only audience. |
| Per-item transactions | no lock is held across items; one slow item delays only the loop (`:513-534`). |
| User fills their own available balance with holds | each hold needs funds; a user can reserve their own balance and block their own other uses only. No cross-user effect. There is no per-user cap on pending withdrawals. |
| Stranded holds | with no TTL (default) a hold stays until approve, reject or manual release, so an unattended pending queue holds funds indefinitely. The expiry monitor is not scheduled (`routes/console.php` schedules only `fintech:expire-holds`). |

## 9. Fail-safe behavior (HTTP 409 and refusals)

Single approve and reject return 409 with a code and write nothing (`controller :29-38`, `:131-133`): `HOLD_SERVICE_DISABLED` (active hold while the master switch is off, `coordinator :160-165`), `HOLD_EXPIRED`, `HOLD_AMOUNT_MISMATCH`, `HOLD_MISSING`, `HOLD_NOT_ACTIVE`, `HOLD_STATE_INVALID` (`coordinator :188-219`). In bulk the same codes appear as per-item `failed` results with the rest of the batch unaffected. Insufficient funds at submit returns the existing 422 validation error (`WalletWithdrawalController.php:194,221`). Classification runs before any write in both approve and reject. Tests: `test_missing_invalid_and_released_hold_states_fail_safe`, `test_master_flag_off_with_an_active_hold_returns_409_for_approve_and_reject_and_writes_nothing`, `test_hold_amount_mismatch_blocks_approve_with_no_write`, `test_expired_hold_with_ttl_blocks_approve_and_pending_withdrawal_is_never_silently_approvable`.

Migrations refuse destructive rollback: the marker migration's `down()` throws while active withdrawal holds or hold-backed pending withdrawals exist, and the operation-type migration's `down()` throws while `MANUAL_HOLD_RELEASE` rows exist (transcript in `PHASE2-MIGRATION-ROLLBACK-REPORT.md`). **Finding from the transcript:** the operation-type migration's `down()` does not check for active holds, and `migrate:rollback --step=2` runs it first and commits it before the marker migration refuses. Result: no money data changed, but the database was left with the CHECK constraint reverted, so a manual hold release could not be filed until `php artisan migrate` re-applied it. Mitigation is procedural (run `fintech:withdrawal-holds-rollback-check` first; re-apply after any refused rollback; runbook section 4). Making the second migration refuse as well is a code change left to the owner.

## 10. Residual risks and what is NOT covered

| ID | Risk | Status |
|---|---|---|
| O2 | Admin wallet adjust (`app/Http/Controllers/Api/Admin/WalletController.php:62-82`) and `ExchangeService` debits (`app/Services/ExchangeService.php:71,174`) go through `WalletLedgerService::record`, which only rejects a negative total (`app/Services/WalletLedgerService.php:49-52`) and ignores holds. `available` can go negative; INV-HOLD-1 detects it, nothing prevents it. | Open owner decision. Exchange purchases are explicitly out of Phase 2 scope. |
| O3 | A hold that expires (only when a TTL is configured) blocks approval with `HOLD_EXPIRED`; the operator must reject. No re-reservation. | Not built, open decision. |
| O4 | An approved withdrawal whose hold is still active (check (a)) is detected but no repair tool exists; manual release refuses it and points to finance investigation (`ManualHoldReleaseService.php:171`). | Open decision. |
| O6 | Hold audit rows are written only when `fintech.audit.enabled` is true (`HoldService.php:522-560`); the manual release audit write goes through the same gated writer. With the flag off, the `approval_requests` row, activity log and outbox events are the only trail. | Open decision before activation. |
| Mixed mode | Legacy pending withdrawals are not encumbered; approval can fail safe on insufficient funds. | Documented in the runbook section 3. |
| Governance | Approve, reject and bulk have no per-permission gate; self-approval and large-withdrawal gate depend on `FINTECH_GOVERNANCE_ENFORCE`, which is OFF. `config/fintech.php:111-114` says holds should be enabled only after governance is enforced. | Owner decision (activation checklist items 2 and 3). |
| No batch cap | Section 8. | Open. |
| Partial rollback | A refused `migrate:rollback --step=2` leaves the operation-type CHECK reverted (section 9). Procedural mitigation only. | Open; owner decision on a code fix. |
| Marker migration lock | brief ACCESS EXCLUSIVE lock on `withdraw_requests` (metadata-only add of a nullable column). | Documented in the runbook. |
| Not reviewed | Frontend display of reserved balances (frontend unchanged); network and infrastructure hardening; secrets handling; database role privileges; rate limiting design; any provider or blockchain payout step (hold is SETTLED at approval, before payout). | Out of scope here. |

## 11. Conclusion

In the reviewed code the hold path is atomic with the debit and the status change, idempotent under a unique key and row locks, and fails closed with 409 codes. Open items that need an owner decision or a change before activation are the admin-route permission gap, governance enforcement, O2 to O6, the missing batch cap and the audit flag. This document is an internal review and needs independent review before any activation approval.
