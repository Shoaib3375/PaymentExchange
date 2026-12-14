# Per-wallet audit stream and fail-closed readiness gate (Phase 2B-3 review iteration 2 fixes)

This pass reviews `b2c2dd6..41548de`, the coder's response to the two findings of the previous pass. P2B3-R1 (the month-wide `wallet:YYYY-MM` advisory lock taken after wallet row locks) is fixed by keying the stream per wallet, `wallet:{id}:YYYY-MM`, in every writer of that stream. A new real-process test reproduces the 40P01 deadlock on the old key and passes on the new one. P2B3-R2 is fixed with owner-delegated decision A: an AUDIT_REQUIRED gate of `DISABLED` now fails `withdrawal-holds-rollback-check` and `migration-rollback-preflight` with exit 1, while `wallet-integrity-check` keeps its exit. Docs, the final report, the gates table and the runbook were corrected. The reported results match the recorded run files, and the regenerated fix diff is byte-identical to the recorded one.

Watch for: two residuals are disclosed as open owner decisions and remain unfixed. The month-wide `deposit:YYYY-MM` stream can still form the R1 cycle inside deposit bulk confirm (likely). That stream predates Phase 2B-3 and lives in the protected deposit area. A deadlock raised inside the audit writer is still reported as `AUDIT_UNAVAILABLE` (confirmed). Both are recorded in framework section 11.6 and final report section 7.2, and neither blocks development sign-off.

**Verdict**: APPROVED

## High-level view

The per-wallet stream follows a row lock the writer already holds. `record()`, `freeze/unfreeze` and the admin `adjust` audit row all go through `WalletLedgerService::auditStreamId()`. No other production writer uses a `wallet:` stream. A multi-wallet transaction no longer blocks on an advisory lock that another single-wallet transaction needs, and unrelated wallets stop serializing. `AuditStreamLockOrderTest` covers both properties with real processes and audit on in the workers. The concurrency directory now also has an audit-on run: 53 passed, 1074 assertions, on committed HEAD `5899fd5`.

`AuditActivationGate::failsReadiness()` treats FAILED and DISABLED alike, so the two drain and activation gates no longer pass while an activation flag is on and audit is off. NOT_APPLICABLE, the all-flags-off state that applies today, changes no exit code, so local behavior is unchanged. In the preflight, the early "nothing evaluated" path cannot turn a DISABLED gate into SKIPPED, even with `--allow-skip`. The four characterization tests that expected exit 0 in this state were updated, and their pre-update failure is recorded. The runbook now requires audit on for the drain. The emergency-stop drill already ran with audit on, so its transcripts still reflect current behavior.

The external gates are still NOT PASSED: independent security review, independent ledger review, finance sign-off and a real staging drill. The new gate 13 row is labelled PASSED with the owner-delegated decision cited. No config default changed in this pass, and every activation flag stays off. Apart from the two disclosed owner commits from earlier in the range, no commit touches `Dockerfile`, `docker-compose.yml`, `phpunit.xml`, `.env*`, or the guest, provider, quote, pricing, deposit or order-state code. The uncommitted `Dockerfile` edit in the working tree is the owner's and is not in any commit.

<details>
<summary>Issues (0)</summary>

No new action items. The `deposit:` stream residual and the 40P01/55P03 classification are recorded as open owner decisions in `PHASE2-FINAL-REPORT.md` section 7.2 and need no further engineering action before activation review.

</details>

<details>
<summary>Details</summary>

### Lock-order evidence for the per-wallet stream

The test follows the deposit bulk confirm and exchange buy completion sequence. T1 credits wallet A, signals, sleeps 8 s, then credits wallet B, all in one transaction. T2 adjusts B 0.5 s after the signal. With the old key, `iter2-r1-lock-order-BEFORE-fix.txt` shows T1 dying with `DeadlockException` after 11.1 s, so the test detects the original finding. The order is set by a signal file rather than by timing thresholds. That fixes the flake seen in the earlier attempts, which are labelled INVALID or SUPERSEDED.

The standalone AFTER-fix run used an uncommitted test edit on top of `ac0550d`, so it does not count as evidence for the committed test. The committed test is covered by `iter2-final-concurrency-dir-audit-on.txt` on `5899fd5`, which includes both R1 tests.

### Residual advisory-after-row-lock paths

`DepositRequestController::bulkAction` still writes the month-wide `deposit:` stream after each item's wallet credit, inside one transaction over several wallets. That is the same cycle shape R1 had (likely; traced from the call order, not reproduced). The stream dates from m03 and the deposit area is excluded from Phase 2. With audit on, a deadlock on this path surfaces as `AUDIT_UNAVAILABLE`: the writer still wraps 40P01 and 55P03 that way, which fires the critical alert and stops a bulk withdrawal batch even though the audit store is healthy. Operators can therefore read lock contention as an audit outage. The 32-bit `hashtext()` key collision risk is also disclosed. All three items appear in framework section 11.6 and final report section 7.2 as open owner decisions.

### Evidence reconciliation

The final report figures match the run files and the sequential driver log `iter2-sequence-log.txt`:

- 73/584 for the R2 command callers, both audit off and audit on.
- 327/3006 for the audit-on groups.
- 53/1074 for the concurrency directory with audit on, and 53/1075 with audit off.
- Full suite at `5899fd5`: 1923 tests, 1917 passed, 6 skipped, 16,830 assertions, 129 tests with 132 notices, exit 0, 53:34.

Each file records git HEAD, image `sha256:e55e6f7e...a6ebf` and PHP 8.4.28. Regenerating `git diff b2c2dd6 5899fd5 -- app tests docs` gives SHA-256 `B794C310...FB84585`, the hash the report records. The orphaned overlapping runs from the agent restart are labelled INVALID and excluded.

</details>

<details>
<summary>File map</summary>

- `app/Services/WalletLedgerService.php`: `auditStreamId()`; `record()`, freeze and unfreeze use the per-wallet stream.
- `app/Http/Controllers/Api/Admin/WalletController.php`: the `wallet.adjusted` row uses the per-wallet stream.
- `app/Support/Fintech/AuditActivationGate.php`: `failsReadiness()` and `readinessReason()`.
- `app/Console/Commands/Fintech/{WithdrawalHoldsRollbackCheckCommand,MigrationRollbackPreflightCommand}.php`: DISABLED fails the check.
- `tests/Feature/Ledger/Concurrency/AuditStreamLockOrderTest.php`, `tests/Support/audit_lock_order_worker.php` (new): real-process R1 test.
- `tests/Feature/Phase2b3/AuditRequiredGateTest.php`: DISABLED and NOT_APPLICABLE exit tests.
- `tests/Feature/{Phase2b2/CommandOutcomeTest,Phase2b3/ActivationGatesTest,Phase2b3/RecoveryMatrixGapsTest,WithdrawalHolds/WithdrawalHoldCommandsTest}.php`: exit 1 with audit off, then exit 0 with audit on.
- `tests/Feature/Phase2b3/AuditCoverageTest.php`: per-wallet stream assertions.
- `docs/fintech/FINTECH_ENGINEERING_AUDIT_FRAMEWORK.md`: section 2.5 corrected; stream tables and lock orders; residual paths.
- `docs/fintech/COMMAND_OUTCOMES.md`, `WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md`, `milestone-reports/PHASE2-ACTIVATION-GATES.md`, `PHASE2-FINAL-REPORT.md`: R2 decision, drain precondition, gate 13, post-fix results and risks.
- `.agents/tasks/fintech-m00/phase2b3-runs/iter2-*`, `phase2b3-fix-notes.md`: run evidence and fix notes.

Full diff: `git diff b2c2dd6 HEAD`. Review-fix diff: `.agents/tasks/fintech-m00/phase2b3-runs/iter2-review-fixes.diff`.

</details>
