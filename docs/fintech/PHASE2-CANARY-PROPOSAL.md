# Phase 2 canary proposal: withdrawal fund reservations

Status: PROPOSAL for the owner. Nothing is enabled. Every reservation flag is OFF, `FINTECH_GOVERNANCE_ENFORCE` is false, the ledger is not authoritative. Production activation is NOT approved and needs the owner's separate written approval. The owner picks the canary wallets; this document does not select any. Guest Exchange is out of scope: guest orders never get holds, and the canary mechanism is only read by the registered-user withdrawal submit.

## 1. Mechanism (implemented in Phase 2B-3, flag-safe)

| Item | Value |
|---|---|
| Config key | `fintech.wallet.withdrawal_holds.canary_wallet_ids` |
| Environment variable | `FINTECH_WALLET_WITHDRAWAL_HOLDS_CANARY_WALLET_IDS` (comma-separated wallet ids, for example `412,587`) |
| Default | empty list (`config/fintech.php`; no `.env` sets it) |
| Read by | `WithdrawalHoldCoordinator::appliesToWallet()`, called from `WalletWithdrawalController` (registered-user submit) inside the submit transaction, on the wallet row locked `FOR UPDATE` |
| Read only when | `fintech.wallet.holds_enabled` AND `fintech.wallet.withdrawal_holds.enabled` are both true. With either flag off the list is never read and behavior is unchanged. |
| Non-empty list | only listed wallets reserve funds at submit (`hold_reserved: true` in the response). Every other wallet takes the legacy path (no hold, no marker, debit at approval), exactly as with `withdrawal_holds.enabled=false`. |
| Empty list | no restriction: every wallet reserves (the pre-2B-3 flag-on behavior). **Open owner decision OD-C1**: the alternative is "empty = no wallet", which would make a forgotten list fail safe but would change the meaning of the flag. |
| Settle / release | unaffected: approve, reject, manual release, repair and expiry follow `withdraw_requests.funds_reserved_at` and the hold itself. Removing a wallet from the list never strands its existing holds. |
| Spending guard | unaffected: `AvailableBalanceGuard` protects active holds on every wallet while the master switch is on. |

Tests: `tests/Feature/Phase2b3/ActivationGatesTest.php` (`#[Group('phase2b3-gates')]`): listed wallet reserves and settles, unlisted wallet takes the legacy path and still approves with one debit, comma-string form from the environment (invalid entries ignored), empty list means all, flags off ignore the list, the default is empty.

## 2. Selection criteria (in priority order)

1. Internal staff or test wallets first (owner `is_admin`, or an internal account the owner names). Real customer wallets only in a second wave, after the first wave met the success metrics.
2. Low balance: the owner sets a cap per currency (suggestion: the equivalent of a few hundred USD).
3. Single currency: the owner has one funded wallet, so a defect cannot spread across currencies.
4. No pending legacy withdrawal for that wallet (avoids the mixed-mode refusal OD-B2-1 and keeps the two populations apart).
5. No open reconciliation case referencing the wallet (`internal_ref = 'wallet:<id>'`).
6. Wallet status `active`, not frozen.
7. Maker and checker finance staff available who are not the wallet owner (self-action rules apply under governance enforcement).

## 3. Candidate listing (read-only, dev database)

Query: `.agents/tasks/fintech-m00/phase2b3-runs/drill-scripts/canary-candidates.sql` (SELECT only; opaque ids, currency code, balance, the criteria columns; no names, emails or addresses). Output: `.agents/tasks/fintech-m00/phase2b3-runs/canary-candidates-dev.txt`.

Result on the local dev database: **0 candidate rows**. The dev database holds 5 users, 0 wallets, 0 pending withdrawals and 0 open reconciliation cases. It is tiny local data, so this run proves only that the query works. The owner must run the same query against the target environment (read-only) and pick the wallets from its output.

## 4. Size and duration

| Wave | Wallets | Duration | Volume cap |
|---|---|---|---|
| 1 | 2 to 5 internal wallets, one currency | 3 to 5 business days, submissions only inside staffed hours | owner-set maximum number of hold-backed withdrawals (suggestion: 20) and maximum total amount |
| 2 (separate approval) | up to 20 low-balance customer wallets | 1 to 2 weeks | owner-set |

There is no automatic volume cap in code. The person watching the canary counts hold-backed withdrawals with `php artisan fintech:withdrawal-holds-status`.

## 5. Activation sequence for the canary (each step needs its own approval)

1. Preconditions of `WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md` section 1, plus every gate in `milestone-reports/PHASE2-ACTIVATION-GATES.md` that applies.
2. `FINTECH_AUDIT_ENABLED=true` in the environment (the AUDIT_REQUIRED gate refuses hold paths otherwise).
3. `FINTECH_WALLET_WITHDRAWAL_HOLDS_CANARY_WALLET_IDS=<approved ids>` set BEFORE any hold flag.
4. `FINTECH_WALLET_HOLDS_ENABLED=true`; `fintech:wallet-integrity-check` exit 0.
5. `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED=true`. Verify one canary submit returns `hold_reserved: true` and one non-canary submit does not.

## 6. Success metrics (all must hold for every check during the window)

- `fintech:wallet-integrity-check` exit 0 (PASSED, never 3 SKIPPED) at every run.
- `fintech:detect-orphan-holds` exit 0.
- Every hold-backed pending withdrawal has exactly one active hold; every approved one has a SETTLED hold and exactly one debit; every rejected one has a RELEASED or EXPIRED hold and no debit.
- No `fintech.audit.unavailable`, `fintech.audit.required_refused` or `fintech.holds.active_while_disabled` log line.
- No `HOLD_MISSING`, `HOLD_STATE_INVALID` or `HOLD_AMOUNT_MISMATCH` response.
- No negative available balance; reserved balance equals the sum of active holds.
- Non-canary wallets show no hold at all.

## 7. Abort criteria

Any one of: integrity check FAILED; any orphan or duplicate hold; an approved withdrawal whose hold is still active; any unexplained `HOLD_*` 409; any `AUDIT_UNAVAILABLE`; a wallet-ledger DRIFT on a canary wallet (once the ledger is enabled); a user or finance report of wrong available balance; the volume cap reached.

## 8. Who can abort and how

- Who: the owner, the named canary lead (named in the approval), or either finance staff member on shift. Any one of them can abort alone; resuming needs the owner.
- How (emergency stop, `WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md` section 9): set `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED=false` (new submissions stop reserving at once; existing holds stay approvable and rejectable), then drain, then `fintech:withdrawal-holds-rollback-check` exit 0 before the master switch may go off. Never turn the master switch off first. Drilled on the test database (staging-equivalent): `.agents/tasks/fintech-m00/phase2b3-runs/drill-emergency-stop.txt`.

## 9. Open owner decisions

| Id | Decision |
|---|---|
| OD-C1 | Empty canary list = no restriction (implemented) vs empty = no wallet |
| OD-C2 | Wave 1 wallet ids, currency, balance cap, volume cap, window dates, canary lead |
| OD-C3 | Whether wave 2 (customer wallets) happens at all before full activation |
| OD-C4 | Scheduling of `wallet-integrity-check`, `detect-orphan-holds`, `withdrawal-holds-expiry-monitor` during the canary (required for the Grafana alerts to fire; not scheduled today) |
