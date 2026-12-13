# Phase 2 finance sign-off: withdrawal fund reservations

Gate status: **NOT PASSED**. Finance has not reviewed or signed anything. This sheet lists what finance is asked to approve before the owner can consider production activation. Signing it does not activate anything: production activation needs the owner's separate written approval. All reservation flags are OFF and `FINTECH_GOVERNANCE_ENFORCE` is false.

## 1. What finance approves

| # | Item | Proposal / where it is defined | Finance decision |
|---|---|---|---|
| 1 | Canary wallet list (ids, currency), balance cap, volume cap, window, canary lead, abort authority | `PHASE2-CANARY-PROPOSAL.md` sections 2-8 (no wallet is pre-selected; the dev database has no candidate) | |
| 2 | Limits: large-withdrawal threshold for maker-checker (`fintech.governance.large_withdrawal_threshold`, env `FINTECH_GOVERNANCE_LARGE_WITHDRAWAL_THRESHOLD`, default 10000, commented as USD) and its currency basis | today the threshold is compared with the amount in the withdrawal's own currency, not converted to USD (known risk) | |
| 3 | Hold TTL (`FINTECH_WALLET_WITHDRAWAL_HOLDS_TTL_MINUTES`): unset = holds never expire; otherwise expired holds are terminal (O3) and the user resubmits | runbook section 5 | |
| 4 | Expiry warning window (`..._EXPIRY_WARN_MINUTES`, default 60) and scheduling of the expiry monitor | runbook section 5 | |
| 5 | Repair procedure (O4): branches A / B / C, maker-checker with `repair-wallet-hold`, repair switch only for the duration of a repair | runbook section 8, `ACTIVE_HOLD_RECOVERY.md` row 11 | |
| 6 | Manual release procedure: maker-checker with `release-wallet-hold`, reason of at least 10 characters, withdrawal reference, stranded holds only | runbook section 6, `ACTIVE_HOLD_RECOVERY.md` rows 14-15 | |
| 7 | Named staff: at least two holders of `release-wallet-hold` and two of `repair-wallet-hold` (maker and checker are different people; the seeder grants both to `finance_admin` and `super_admin`) | `RolesAndPermissionsSeeder` | |
| 8 | Refund semantics: rejecting a pending hold-backed withdrawal releases the reservation and posts nothing (no refund, nothing was debited); rejecting an approved or processing withdrawal posts a refund credit; a fee is retained inside the gross amount reserved and debited | `WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md` section 6 | |
| 9 | Mixed mode: legacy pending withdrawals finish through the old workflow, never backfilled; may be refused at approval with `INSUFFICIENT_AVAILABLE_BALANCE` when newer holds reserve the funds (OD-B2-1); recommended: drain the pending queue before the canary | runbook section 3 | |
| 10 | Reporting: daily `fintech:withdrawal-holds-status` populations, `fintech:wallet-integrity-check` and `fintech:detect-orphan-holds` outcomes, open `hold_repair_ambiguous` and `wallet_ledger_drift` cases, the Grafana dashboard "PaymentExchange — Wallet Holds and Governance" | `ACTIVE_HOLD_RECOVERY.md` section 1, `PHASE2-ACTIVATION-GATES.md` | |
| 11 | Recovery matrix and the "never allowed" list | `ACTIVE_HOLD_RECOVERY.md` | |
| 12 | Archive procedure for operation records (`MANUAL_HOLD_RELEASE` / `HOLD_REPAIR` approvals, `hold_repair_ambiguous` cases) if a schema rollback is ever needed: none exists; the records block the rollback (OD-9, OD-12) | runbook section 4 | |

## 2. Evidence finance should look at

- `docs/fintech/milestone-reports/PHASE2-FINAL-REPORT.md` (tests, concurrency, reconciliation outputs, outstanding risks).
- Staging-equivalent drills on the test database (not a real staging environment): `.agents/tasks/fintech-m00/phase2b3-runs/drill-emergency-stop.txt`, `drill-rollback-*.txt`.
- `docs/fintech/PHASE2-LEDGER-REVIEW-REQUEST.md` (the independent ledger review is also NOT PASSED).

## 3. Sign-off (blank)

| Field | Value |
|---|---|
| Finance approver | |
| Role | |
| Items approved (numbers from section 1) | |
| Items rejected or changed | |
| Conditions | |
| Signature | |
| Date | |
