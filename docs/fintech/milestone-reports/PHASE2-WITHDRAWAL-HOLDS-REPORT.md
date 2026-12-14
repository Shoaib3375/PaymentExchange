# Phase 2 report: HoldService in the registered-user withdrawal flow

Branch `fintechEngineeringIntegration`, base `d70e4e77e48be4b79dfb36530249f8d8ef922c9f`. Not pushed. Development and testing scope only.

**Plain status.** The flag is OFF and nothing is enabled anywhere (no `.env`, config default or fixture). Guest Exchange is untouched. No ledger authoritative mode. No command corrects data. Production activation needs a separate explicit written owner approval. This report stops here and waits for owner review.

## 1. Design summary

Funds for a registered-user withdrawal are reserved in the existing `wallet_holds` table through the existing `HoldService`. No new reservation table; `balance_holds` is untouched (open decision O1). Hold reference: `withdraw_request` / withdrawal id / purpose `WITHDRAWAL`. Amount reserved = gross `withdraw_requests.amount`, which is exactly what approval debits (the fee is inside it, never added). `withdraw_requests.funds_reserved_at` marks hold-backed withdrawals (NULL = legacy).

Lock order: withdrawal, wallet, hold. Submit: wallet lock, available check, insert withdrawal, reserve, set marker, one transaction. Approve: debit and `fullSettle` in one transaction. Reject of a pending hold-backed withdrawal: release in the same transaction as the status change, no refund. Repeat approve: 200 `already_approved`, no write of any kind.

Worked example (balance 100):

| Step | total | reserved | available | Result |
|---|---|---|---|---|
| Submit W1 = 60 | 100 | 60 | 40 | hold RESERVED 60 |
| Submit W2 = 60 | 100 | 60 | 40 | 422 Insufficient balance, no row |
| Approve W1 | 40 | 0 | 40 | debit 60 and SETTLED in one transaction |
| Alt: reject W1 | 100 | 0 | 100 | RELEASED, no debit |
| Repeat approve | 40 | 0 | 40 | 200 already_approved, zero new rows |

Full design: `.agents/tasks/fintech-m00/phase2-design.md`.

## 2. Flags and how to enable (all default false; nothing enabled)

| Flag | Default | Effect |
|---|---|---|
| `FINTECH_WALLET_HOLDS_ENABLED` | false | master switch for `HoldService` |
| `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED` | false | creates holds at submit; also needs the master switch |
| `FINTECH_WALLET_WITHDRAWAL_HOLDS_TTL_MINUTES` | unset | unset = no automatic expiry |
| `FINTECH_WALLET_WITHDRAWAL_HOLDS_EXPIRY_WARN_MINUTES` | 60 | expiry monitor threshold |

Enabling order, preconditions, abort criteria and rollback: `docs/fintech/WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md`. Governance enforce is a separate flag and unchanged.

## 3. D1-D7 and added defaults (assumed; owner to confirm)

| ID | Assumed default |
|---|---|
| D1 | Two flags, both false; withdrawal flag requires the master switch |
| D2 / owner 3 | Pending withdrawals at activation stay legacy (`funds_reserved_at` NULL), never backfilled; status command reports both populations |
| D3 | Governance enforce independent; gate, ownership policy, self-approval, pending recheck and idempotency not weakened |
| D4 / owner 2 | Repeat approve returns 200 `already_approved` with no new rows (asserted on wallet_transactions, outbox_events, financial_audit_entries, activity_log, wallet_holds) |
| D5 | Superseded by owner 4: manual release via maker-checker; no TTL by default; expired hold on pending withdrawal gives `HOLD_EXPIRED`, operator rejects; re-reservation not built |
| D6 | Bulk reject uses the same core as single reject; refund of an earlier debit kept |
| D7 | Active hold with the master switch off gives 409 `HOLD_SERVICE_DISABLED`, no write |
| Added | Reserve gross amount; hold-backed settle needs only the master switch; manual release only for ACTIVE holds whose withdrawal is missing or rejected; one pending release request per maker; `finance_admin` and `super_admin` hold `release-wallet-hold`; expiry monitor not scheduled |

## 4. Path inventory

| Path | Handling |
|---|---|
| Submit `POST /wallet/withdrawal/withdraw` | reserve (flag-gated) |
| Approve single and bulk (`approveLocked`) | settle with debit; per-item codes in bulk |
| Reject single and bulk (`applyReject`) | release; one core; refund only for approved/processing |
| Mark processing, complete | no hold work (hold already SETTLED) |
| User cancel, fail state, auto-expiry of withdrawals | do not exist; documented |
| Admin wallet adjust, `ExchangeService` debits | do not look at holds, so `available` can go negative; detected by the integrity check, not changed (O2) |
| Guest flows | never create holds (`HoldService` refuses `guest_exchange`) |

## 5. Test results (executed this run, sequentially; outputs in `.agents/tasks/fintech-m00/phase2-runs/final/`)

| Run | Result |
|---|---|
| `--group=withdrawal-holds` | 78 passed (726 assertions) (`01b-group-rerun.txt`) |
| `tests/Feature/Governance` + `Hotfix` | 135 passed (1813) |
| `tests/Feature/Fintech` + `tests/Unit/Fintech` (holds, integrity, reconciliation commands) | 224 passed (950) |
| Concurrency by path: `WithdrawalHoldsConcurrencyTest` | 8 passed (192) |
| `WithdrawalHoldsCrashTest` | 10 passed (308) |
| `WithdrawalApprovalConcurrencyTest` / `BulkWithdrawalApprovalConcurrencyTest` / `ConcurrencyTest` | 3 / 3 / 3 passed |
| `--group=guest-exchange-regression` | 96 passed, 1 skipped (existing) |
| `--group=guest-reconciliation` | 44 passed |
| `--group=guest-manual-review-ops` | 59 passed |
| `tests/Feature/GuestExchange` + `tests/Unit/Architecture` (guards, unchanged) | 96 passed, 1 skipped (existing) |
| Reconciliation + Monitoring + Compliance (`tests/Feature/Fintech/Reconciliation`, `tests/Unit/Reconciliation`, `tests/Feature/Monitoring`, `tests/Feature/Compliance`) | 281 passed (2334) |
| **Full backend suite** | **1681 passed, 6 skipped, 0 failed, 14665 assertions** (1647 s) |
| Baseline | 1603 passed, 6 skipped, 0 failed, 13932 assertions. Difference: +78 passed (the new group exactly), +733 assertions, skipped unchanged |
| Pint `--test` on the 19 new PHP files | PASS (style fixes were applied to new files only) |
| Frontend | not changed, Jest and tsc not run |
| PHPStan | not configured |

Run-hygiene disclosure: in this step I accidentally started two test scripts overlapping on the shared test DB. The `--group=withdrawal-holds` output from that overlap (`final/01-group-withdrawal-holds.txt`) shows 7 failed, 71 passed. I treated that as contamination, not a result, and reran the group alone with nothing else running: 78 passed (`01b-group-rerun.txt`). The `final/13-recon-monitoring.txt` file is a wrong-path error; the valid run is `13b`. The full-suite result was identical in the earlier implementation run (`phase2-runs/12-full-suite.txt`) and in `final/14-full.txt`. No "relation already exists" errors occurred and no DB reset was needed.

Existing tests changed (intentional semantics only): `BulkWithdrawalApprovalTest::test_controller_has_no_hold_or_reservation_references` (controller now delegates to the coordinator; still forbids `HoldService`/`WalletHold` in the controller) and three fixtures in `WalletIntegrityCheckCommandTest` (use reference type `manual` because the extended check now flags hold-without-withdrawal).

## 6. Concurrency evidence (real parallel processes)

6 parallel submits of 40 on 100 give exactly 2 accepted and 4 rejected with reserved 80; 9 parallel submits of 10 on 50 give exactly 5 accepted; submit racing approve/reject, 4 approvers on one withdrawal (one debit, one `hold.settled`), approve vs reject (single winner), racing bulk approve and bulk reject. Crash tests kill or throw at `after_withdrawal_insert`, `after_reserve`, `after_debit`, `after_settle`, `after_release` and prove atomicity, no `idle in transaction` backend, and a clean retry. Each test ends with `fintech:wallet-integrity-check` exit 0 and zero suspect holds. The fault hook exists only in the test worker.

## 7. Behavior change table

| Behavior | Flag OFF (default) | Flag ON |
|---|---|---|
| Submit balance check | `amount <= balance` | `amount <= available` (balance minus reserved) |
| Submit side effects | none | hold reserved, `funds_reserved_at` set, `hold_reserved: true` in response |
| Approve | debit | debit and settle in one transaction; new 409 codes |
| Reject pending | status change | status change and release, no refund |
| Wallet JSON | unchanged | `available_balance`, `reserved_balance` when the master switch is on |
| Wallet_holds queries | none (asserted with `DB::listen`) | as above |

## 8. Security and financial implications

Holds are off-ledger encumbrances; available is computed, never stored. Debit and settle are atomic; any failure rolls back both. Manual release requires `release-wallet-hold`, a reason of at least 10 characters, the withdrawal reference, maker different from checker (service and DB check), re-validation under locks and an audit row; generic approval endpoints refuse the type. The hold path adds no float math and no PII in hold metadata. Existing checks (gate, ownership, self-approval, large-withdrawal binding, pending recheck) run before hold logic and are not relaxed. Security review: `docs/fintech/PHASE2-SECURITY-REVIEW.md` (internal engineering review, written in the acceptance step; it needs independent review before activation).

## 9. Rollback and drain

Turn off `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED` first, run `fintech:withdrawal-holds-rollback-check` (exit 1 while active holds exist), approve, reject or manually release each, and only then turn off the master switch. Turning the master switch off early gives 409 `HOLD_SERVICE_DISABLED` with no write. Both migrations refuse `down()` while active holds, hold-backed pending withdrawals or `MANUAL_HOLD_RELEASE` rows exist (`WithdrawalHoldMigrationTest`). Note: the implementation step ran both migrations on the dev database `paymentexchange` (batch 18) and on `paymentexchange_test`; both are additive and nullable.

## 10. Production files changed (vs base `d70e4e7`)

| File | Why |
|---|---|
| `config/fintech.php`, `config/outbox_schemas.php` | flag/TTL config; `withdrawal_hold.expiry_alert` event |
| 2 migrations in `database/migrations/2027_06_01_*` | `funds_reserved_at` marker; `MANUAL_HOLD_RELEASE` operation type |
| `app/Models/WithdrawRequest.php` | marker attribute |
| `app/Services/Fintech/WithdrawalHoldCoordinator.php` (new) | only caller of `HoldService` for withdrawals |
| `app/Http/Controllers/Api/WalletWithdrawalController.php` | reserve at submit (flag-gated) |
| `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` | settle at approve, release at reject, new codes |
| `app/Http/Resources/WalletResource.php` | additive balances behind the master switch |
| `DetectOrphanHoldsCommand`, `WalletIntegrityCheckCommand` | withdrawal defect checks (a)-(g), report only |
| 3 new `WithdrawalHolds*Command` files | status, rollback-check, expiry monitor |
| `ManualHoldReleaseService`, `WalletHoldReleaseController`, `ManualHoldReleaseException` (new), `routes/api.php`, `RolesAndPermissionsSeeder.php`, `Admin/ApprovalRequestController.php` | maker-checker manual release; generic approval refuses the new type |

Violation scan of the diff: no Guest Exchange, provider, quote, exchange-execution or deposit file, no ledger authoritative toggle, and none of the owner-held files (`EnsureUserIsAdmin.php`, `Order.php`, `phpunit.xml`, `docker-compose.yml`) appear. Diff stat (corrected in the acceptance step; `git diff --shortstat d70e4e7 62da3ec`): 86 files changed, 12903 insertions, 26 deletions. By kind: production 20 files (+1183 / -12), tests 13 files (+2556 / -13), docs 5 files (+248 / -1), evidence and run logs under `.agents/` 48 files (+8916 / -0). The earlier figure of 62 files / 7465 insertions was stale. The complete base-to-HEAD diff is `.agents/tasks/fintech-m00/phase2-acceptance/phase2-complete.diff` (stat in `phase2-diffstat.txt`); the production-only diff stays at `.agents/tasks/fintech-m00/phase2-full.diff`.

## 11. Remaining risks

Admin wallet adjust and exchange debits ignore holds, so `available` can go negative (detected, not prevented). Mixed mode leaves legacy pending withdrawals unencumbered. Hold audit rows exist only when `fintech.audit.enabled` is on. An expired hold on a pending withdrawal needs an operator to reject it. Approved-but-still-active-hold defects are detected but have no repair tool. The marker migration takes a brief ACCESS EXCLUSIVE lock. The security review (`docs/fintech/PHASE2-SECURITY-REVIEW.md`) and the migration pretend, rollback and refusal transcript (`docs/fintech/milestone-reports/PHASE2-MIGRATION-ROLLBACK-REPORT.md`) were produced in the acceptance step. The owner entry point is `docs/fintech/milestone-reports/PHASE2-ACCEPTANCE-SUMMARY.md`.

## 12. Open owner decisions

1. O1 Confirm `wallet_holds` (via `HoldService`) instead of `balance_holds`.
2. O2 Should admin adjust and exchange debits respect `available`?
3. O3 Re-reservation of an expired hold (not built).
4. O4 Repair path for an approved withdrawal whose hold is still active.
5. O5 Ledger-enabled `WalletBalanceReader` total versus wallet balance (coordinator uses the smaller available).
6. O6 Enable `fintech.audit.enabled` before activation.
7. TTL value (default none) and expiry-monitor schedule.
8. Backfill of legacy pending withdrawals (documented only).
9. Activation approval, canary scope and abort criteria in the runbook.
