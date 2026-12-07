# Phase 1b, Owner Decision 4: governance gate and approve() hardening
Scope: `WithdrawRequestController::approve` only. No HoldService, reservations, settlement or release (Phase 2 not touched). No Guest Exchange or provider files touched. `ApprovalRequestService` binding validation (submit side) was already in place and is unchanged.

## Behavior (inside ONE DB transaction)
1. `lockAndRefresh`: `SELECT ... FOR UPDATE` on `withdraw_requests` (H7 locking present: same helper used by markProcessing/complete/reject/bulk).
2. status `approved` -> idempotent HTTP 200 `{success:true, already_approved:true, withdrawal:{...}}`; no debit, ledger row, outbox event or activity-log row.
3. status not `pending` (rejected/completed/processing) -> 422 as before, no side effect.
4. Governance gate (only when `fintech.governance.enforce` and locked amount > threshold): approval-request lookup and bound-match (withdrawal_id, user_id, amount bccomp scale 8, optional reference) run on the LOCKED, refreshed row. No match -> 403.
5. Wallet row locked second (`FOR UPDATE`), then revalidated: wallet user_id and currency_id equal the withdrawal's; amount is a positive decimal string. Otherwise 422.
6. Balance check, debit, status update, outbox event as before.

## Lock order evidence
withdraw_requests (lockAndRefresh) -> wallets (`Wallet::...lockForUpdate()`) -> `WalletLedgerService::debit` re-locks the same wallet row (already held; no new lock). Same order in reject(), bulkAction(). `WalletLedgerService` line ~46 `Wallet::whereKey(...)->lockForUpdate()`. The concurrency test (two withdrawals on one wallet) completed without deadlock.

## Behavior deltas
- enforce=false: only added idempotency (repeat approve of an `approved` row now 200 + `already_approved:true` instead of 422) and the in-lock wallet-ownership / positive-amount checks.
- Gate now runs after the status checks, inside the lock. A rejected/completed withdrawal that lacks a governance approval now returns 422 (status) instead of 403 when enforce is on. Pending withdrawals still get 403.
- If the amount/owner changes between route binding and the lock, the locked values are what is gated and debited (previously the gate used the stale pre-lock values).
- "Consumed" bound approvals: an APPROVED approval is bound to one withdrawal_id, so it cannot authorise a second withdrawal (tested). There is no consumed flag; a repeat approve of the same withdrawal is idempotent.
- "Audit record" = Spatie activity_log row on WithdrawRequest (the only audit write in approve; financial audit writer is disabled by config).

## Tests (executed, sequentially, in payment-exchange-app)
| Run | Result |
|---|---|
| tests/Feature/Governance/WithdrawalApprovalRecheckTest.php (new, 11 tests) | 11 passed (57 assertions) |
| tests/Feature/Ledger/Concurrency/WithdrawalApprovalConcurrencyTest.php (new, real parallel processes) | 3 passed (32 assertions), 91.84s. Output: phase1b-d4-conc-final.txt |
| tests/Feature/Governance (all) | 62 passed (309 assertions) |
| tests/Feature/Admin (all) | 32 passed (127 assertions) |
| pint --test on 3 new files | pass |
Concurrency cases: 4 workers approve one withdrawal at the same instant (barrier) -> 4x HTTP 200, exactly one non-repeat, 1 debit, 1 outbox event, balance 9600 from 10000, one new activity-log row. Approve vs reject -> reject 200, approve 200 or 422 (either order), final status rejected, balance back to 5000, debits == refunds. Two 1000 withdrawals on a 1500 wallet -> one 200, one 422 "insufficient", balance 500, never negative. tearDown deletes committed rows; verified afterwards in paymentexchange_test: withdraw_requests=0, wallets=0, conc users=0.
Stale-snapshot recheck tests simulate a concurrent change after route binding (status->rejected/approved, amount->9000/0, user_id changed).

## Notes
- One earlier Governance+Admin combined run failed 90 tests with `relation "migrations" does not exist` / duplicate table errors on the shared test DB (same infra flake noted in phase1b-d1.md). Rerunning the directories separately was clean. Not a code failure.
- Pre-existing non-fatal log noise: `WalletLedgerService: failed to emit journal entry` (shadow ledger not enabled) appears in tests; unchanged.
- Pre-existing pint style issues in WithdrawRequestController.php were left alone (not a new file).
- bulkAction() has no governance gate or idempotency changes (out of the requested scope: approve and its gate). Flag for owner: bulk approve bypasses the large-withdrawal gate when enforce is on.
