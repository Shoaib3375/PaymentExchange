# Phase 2 independent ledger review: request

Gate status: **NOT PASSED**. No independent ledger reviewer has looked at Phase 2. This document prepares the review; the implementer cannot sign it. Production activation is NOT approved. All reservation flags are OFF, `fintech.ledger.enabled` and `fintech.ledger.authoritative` are false, `FINTECH_GOVERNANCE_ENFORCE` is false.

## 1. Scope

Diff range: `d70e4e77e48be4b79dfb36530249f8d8ef922c9f..HEAD` on branch `fintechEngineeringIntegration` (the Phase 2 final report lists every production file). The reviewer should cover:

1. **Off-ledger encumbrance model.** A withdrawal hold (`balance_holds`, `hold_kind = 'wallet'`) reserves funds without any journal entry. Reserve and release post nothing; approval posts the existing withdrawal debit (`WalletLedgerService::record()`, type `withdrawal`) and settles the hold in the same transaction. `available = total - reserved` is computed, never stored. Files: `app/Services/Fintech/HoldService.php`, `WithdrawalHoldCoordinator.php`, `WalletBalanceReader.php`, `AvailableBalanceGuard.php`, `docs/fintech/WALLET_RESERVATION.md` sections 13-14.
2. **Operational vs ledger source of truth (O5).** `wallets.balance` is the operational source; the ledger is the target. `docs/fintech/LEDGER_AUTHORITY.md` lists the seven preconditions for `fintech.ledger.authoritative = true`; none is met.
3. **`fintech:wallet-ledger-compare`.** Mapping of a wallet to customer accounts (legacy `customer_asset` or v2 `USER_LIABILITY`), sign convention, `MATCH` / `DRIFT` / `NOT_COMPARABLE`, one idempotent `wallet_ledger_drift` case per wallet, never a correction. `app/Services/Fintech/WalletLedgerComparator.php`, `app/Console/Commands/Fintech/WalletLedgerCompareCommand.php`.
4. **Chart of accounts proposals.** `docs/fintech/CHART_OF_ACCOUNTS.md` (seeded PROPOSED account types and mappings, FX clearing approach D-M02-4). Whether a reservation should ever be represented on the ledger (for example a customer "reserved" sub-account) instead of off-ledger.
5. **Trial balance.** `fintech:ledger-trial-balance` (read-only per-asset trial balance and integrity checks).
6. **Reconciliation cases.** Case types `wallet_ledger_drift` and `hold_repair_ambiguous`, the O4 repair branches (A debit and settle, B settle reconciled without a debit, C open a case), `docs/fintech/RECONCILIATION.md`, `fintech:reconciliation-status`.

Out of scope: Guest Exchange (no holds, no reservation behavior, untouched), deposits, provider integrations, pricing.

## 2. Evidence

| Evidence | Location |
|---|---|
| Phase 2 final report (tests, migrations, rollback, concurrency, reconciliation outputs, risks) | `docs/fintech/milestone-reports/PHASE2-FINAL-REPORT.md` (Part E of Phase 2B-3) |
| Ledger and reconciliation command outputs | final report section 6; earlier runs in `PHASE2-ACCEPTANCE-SUMMARY.md` and `PHASE2B2-AVAILABLE-BALANCE-REPORT.md` |
| Repair procedure and tests | `WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md` section 8, `tests/Feature/Phase2b1/RepairWithdrawalHoldTest.php`, `tests/Feature/Ledger/Concurrency/Phase2b1*` |
| Recovery matrix | `docs/fintech/ACTIVE_HOLD_RECOVERY.md` |
| Staging-equivalent drills | `.agents/tasks/fintech-m00/phase2b3-runs/drill-*.txt` (test database inside Docker, not a real staging environment) |
| Comparison tests | `tests/Feature/Phase2b2/WalletLedgerCompareTest.php`, concurrency `Phase2b2ConcurrencyTest.php` |

## 3. Questions for the reviewer

1. Is an off-ledger encumbrance acceptable for withdrawals, given that approval is the only ledger event? Is a reserved sub-account required before `fintech.ledger.authoritative` can be switched on?
2. Repair branch B settles a hold as reconciled against an existing debit (`reconciled_debit_ref`) without any ledger posting. Is the matching rule (exactly one debit of the same amount and reference, plus one journal when the ledger is on) sufficient?
3. `WalletLedgerService::record()` mirrors every wallet movement into the legacy `customer_asset` journal and, when that posting fails, logs `WalletLedgerService: failed to emit journal entry ...` and lets the wallet movement commit (`app/Services/WalletLedgerService.php:319-323`). The staging-equivalent emergency-stop drill hit this path: the drill wallet was seeded without an opening posting, so the mirror refused a negative balance while the wallet debit committed. Should a mirror failure fail closed (like the audit write since Phase 2B-3), and how should opening balances be posted before the comparison is trusted?
4. `WalletBalanceReader::getBalance()` sums every user-owned account of the wallet's user and currency when the ledger is on and could double count if both engines hold an account; the comparison reports such wallets as `ambiguous_ledger_mapping`. Which engine is authoritative per currency?
5. What drift window and tolerance (zero?) should precondition 3 of `LEDGER_AUTHORITY.md` use?
6. Are the `wallet_ledger_drift` case fields (operational, ledger, difference, evidence at scale 18) enough for finance to resolve a case?
7. Trial balance: which accounts must net to zero per asset, and how should FX clearing be checked?

## 4. Sign-off (blank)

| Field | Value |
|---|---|
| Reviewer (independent of the implementer) | |
| Organisation / role | |
| Diff range reviewed | |
| Findings (attach) | |
| Decision (PASSED / PASSED WITH CONDITIONS / NOT PASSED) | |
| Signature | |
| Date | |
