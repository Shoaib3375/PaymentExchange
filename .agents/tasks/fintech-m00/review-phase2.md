# Phase 2: HoldService reservation for registered-user withdrawals (flag-gated, default off)

Adds a `WithdrawalHoldCoordinator` that reserves the gross withdrawal amount in `wallet_holds` at submit, settles it in the approve transaction and releases it in the reject transaction. Everything sits behind `FINTECH_WALLET_HOLDS_ENABLED` plus `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED`, both default false. The change also adds an additive marker column, a `MANUAL_HOLD_RELEASE` approval type with maker-checker release, report-only ops commands and a concurrency/crash test harness. Review was done from the diff (base d70e4e7 to HEAD 62da3ec) and the recorded run outputs, with no suites re-run.

Watch for: the report's diff-stat sentence is stale (62 files / 7465 insertions versus 86 files / 12903 actual), **confirmed**. The security review document and a standalone migration pretend/rollback transcript are disclosed as not yet produced, **confirmed**. Neither blocks the code.

**Verdict**: APPROVED

## High-level view

Reservation uses the existing `HoldService` and `wallet_holds`; no new table. The coordinator is the only caller, and the two controllers delegate to it. The reserved amount is the gross `withdraw_requests.amount`, which is exactly what approval debits, so the fee is never added twice. Available is computed (balance minus reserved), never stored, so it cannot be reduced twice. The report's worked example (100 balance, W1=60 reserved, W2=60 rejected, approve gives total 40/reserved 0/available 40) is asserted in the lifecycle tests.

Flag-off behavior is a structural no-op. `classify()` returns LEGACY without querying `wallet_holds` when the marker is null and the master flag is off. Submit takes the old `balance` comparison and the response body has no new key. Characterization tests (`FlagOffCharacterizationTest`) assert zero hold queries via `DB::listen`. Legacy pending withdrawals (marker null, no hold row) stay legacy and are never backfilled.

Atomicity follows the documented lock order withdrawal, wallet, hold. Reserve runs in the submit transaction, so a failed reservation rolls back the withdrawal row and outbox event. `settleOnApprove` runs after the debit in the same transaction and throws, rolling back the debit, unless the hold ends SETTLED with settled_amount equal to the amount and the debited amount. Reject releases in the status-change transaction and refunds nothing for a pending hold-backed withdrawal. A hold present with the master flag off returns 409 `HOLD_SERVICE_DISABLED` before any write (classification precedes writes in both approve and reject).

Governance gate, ownership policy and self-approval checks run before hold logic and are not edited. Bulk approve and reject keep per-item transactions and codes. Guest code, guard tests, `EnsureUserIsAdmin.php`, `Order.php`, `phpunit.xml` and `docker-compose.yml` do not appear in the diff. The working tree is clean.

<details>
<summary>Issues (4)</summary>

1. **Stale diff stat in report** — section 10 says 62 files / 7465 insertions; actual base..HEAD is 86 files / 12903 insertions (later commits added run logs and docs). Correct the figure. Non-blocking, confirmed.
2. **Security review document missing** — report section 8 points to `docs/fintech/PHASE2-SECURITY-REVIEW.md`, which the report itself says is not written. Write it or remove the pointer before owner sign-off. Non-blocking, confirmed.
3. **Migration pretend/rollback transcript not produced** — the notes record a `--pretend` run and `WithdrawalHoldMigrationTest` covers refusal and clean rollback, but no standalone transcript exists for the acceptance package. Produce it before activation review. Non-blocking, confirmed.
4. **Available can go negative via unaware debit paths** — admin wallet adjust and `ExchangeService` debits ignore holds (O2). Detected by the integrity check, not prevented. Needs an owner decision before activation. Non-blocking, disclosed by the author.

</details>

<details>
<summary>Details</summary>

## Flag defaults and fixtures

`config/fintech.php` reads both flags with default false, TTL defaults null (no automatic expiry) and warn minutes 60. A grep of `.env`, `.env.example`, `phpunit.xml` and `docker-compose.yml` finds no `HOLDS` entries, and none of those files is in the diff. Test fixtures enable flags per test through config overrides rather than defaults, and the report's section 5 records that the guard and regression groups pass unchanged. **Confirmed.**

## Fee handling and no double reduction

`reserveFor` refreshes the withdrawal and reserves the persisted decimal string, not the request value. Approve compares the hold amount to the withdrawal amount with `bccomp` at 8 decimals and returns `HOLD_AMOUNT_MISMATCH` otherwise. For hold-backed withdrawals the approve balance check runs against total `wallet->balance`, since the withdrawal's own reservation is already inside reserved. Using `available` there would count the reservation twice and wrongly reject. The code comment documents this, and the lifecycle test asserts the numeric example. **Confirmed** from the diff and the 78-test group rerun.

## Idempotency and fail-safe states

Repeat approve returns 200 `already_approved` with no writes, asserted against five tables (wallet_transactions, outbox_events, financial_audit_entries, activity_log, wallet_holds). Concurrency tests cover four approvers on one withdrawal (one debit, one `hold.settled`) and approve versus reject (single winner). Expired, missing, released, invalid and duplicate holds each map to a 409 code with no write. Reject treats an expired hold as releasable by the operator and leaves a SETTLED hold alone for approved/processing withdrawals, which keep today's refund path.

## Concurrency and crash evidence

`04-conc-new.txt` shows 8 passed (192 assertions) and `05-conc-crash.txt` shows 10 passed (308 assertions) with real parallel worker processes. The crash tests kill or throw at five fault points and assert no `idle in transaction` backend, no orphan hold, no debit without settle, then a clean retry. Each test ends with `fintech:wallet-integrity-check` exit 0 and zero suspect holds. The fault hook lives in the test worker only. The full suite in `14-full.txt` reads 1681 passed, 6 skipped, 0 failed, 14665 assertions, which matches the report and the baseline delta (+78 tests exactly the new group). The report discloses the overlapped-run contamination (7 failed in `01-group...`) and the clean rerun, which is the honest handling. **Confirmed.**

## Commands and money handling

The new commands are status, rollback-check, expiry monitor, orphan detection and the integrity check extension. They are report-only: no writes or repairs appear in the diff. The only float mention in the new service code is a comment. Amounts are BCMath strings throughout.

## Assumed defaults D1-D7

Report section 3 lists D1 to D7 plus the added defaults as owner-to-confirm, and section 12 lists O1 to O6 and activation items. The list is complete against the design.

## Existing tests modified

`BulkWithdrawalApprovalTest` (controller now delegates to the coordinator; the test still forbids `HoldService`/`WalletHold` in the controller) and three fixtures in `WalletIntegrityCheckCommandTest` (reference type changed to `manual` because the extended check flags hold-without-withdrawal). Both changes track intended semantics and weaken no guard. No guest guard or architecture test was touched.

</details>

<details>
<summary>File map</summary>

Production: `config/fintech.php`, `config/outbox_schemas.php`, two additive migrations, `WithdrawRequest` model, `WithdrawalHoldCoordinator`, `ManualHoldReleaseService` and controller/exception, `WalletWithdrawalController`, `Admin/WithdrawRequestController`, `Admin/ApprovalRequestController`, `WalletResource`, five ops commands, `routes/api.php`, `RolesAndPermissionsSeeder`. Tests: `tests/Feature/Fintech/WithdrawalHolds/*`, `Concurrency/*`, support worker. Docs and run logs under `docs/fintech` and `.agents/tasks/fintech-m00`. Full diff: `git diff d70e4e7 HEAD`.

</details>
