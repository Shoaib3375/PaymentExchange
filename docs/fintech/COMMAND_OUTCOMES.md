# Fintech command outcomes: PASSED, FAILED, SKIPPED (Phase 2B-2, fix 4)

Owner decision (fix 4): feature-flagged commands must say clearly when a check was not executed, and a required operational check must not return a misleading success exit code when it was skipped.

## Convention

Shared trait: `app/Console/Concerns/ReportsCheckOutcome.php`.

| Outcome | Exit | Meaning | Output |
|---|---|---|---|
| PASSED | 0 | The check ran and found nothing wrong. | last line `OUTCOME: PASSED - <summary>` |
| FAILED | 1 | The check ran and found a problem. | last line `OUTCOME: FAILED - <summary>` |
| SKIPPED | 3 | The check did NOT run (feature flag off, nothing to evaluate, schema missing). | FIRST line `SKIPPED: <reason>`, then `OUTCOME: SKIPPED (exit 3) ...` |

- With `--json` (commands that have it, today `fintech:wallet-ledger-compare`) the JSON document carries `outcome: "passed" | "failed" | "skipped"` and, for a skip, `skip_reason`. No text line is printed in JSON mode, so the output stays valid JSON.
- `--allow-skip`: every command that uses the convention accepts it. With it a SKIPPED run exits `0`. The output still starts with `SKIPPED: <reason>` and says `OUTCOME: SKIPPED (allowed by --allow-skip, exit 0)`. Use it only when running a command with its feature off is intended (for example a scheduler entry or a dev cron). Never use it for monitoring, activation preconditions or rollback evidence.
- Command-specific codes stay: `2` USAGE (`migration-rollback-preflight`, `wallet-ledger-compare`), `2` run failure (`reconcile`), and the `withdrawal-holds-repair` codes (see below).
- Existing output lines that tests and operators rely on (`Found N suspect holds`, `Pairs checked`, `OVERALL: SAFE/UNSAFE`, `Expired N holds`) are unchanged; the `OUTCOME:` line is appended.

## Required operational checks

These never exit `0` when skipped (only with `--allow-skip`):

- `fintech:wallet-integrity-check`
- `fintech:detect-orphan-holds`
- `fintech:withdrawal-holds-rollback-check`
- `fintech:migration-rollback-preflight`
- `fintech:wallet-ledger-compare`

## Inventory (old vs new exit codes)

| Command | Skips when | Old exit (skip / findings) | New exit (skip / findings) | Notes |
|---|---|---|---|---|
| `fintech:wallet-integrity-check` | `fintech.wallet.holds_enabled` false | 0 / 1 | 3 / 1 | required |
| `fintech:detect-orphan-holds` | `fintech.wallet.holds_enabled` false | 0 / 0 (suspects only logged) | 3 / 1 | required; suspects are now FAILED (OD-B2-6) |
| `fintech:withdrawal-holds-rollback-check` | wallet-hold columns of `balance_holds` missing (previously an SQL error) | error / 1 | 3 / 1 | required; approved withdrawals point at the repair procedure |
| `fintech:migration-rollback-preflight` | nothing to evaluate: empty rollback list or no registered Phase 2 migration in it | 0 ("No migrations would be rolled back" or "OVERALL: SAFE") / 1 | 3 / 1 | required; usage stays 2 |
| `fintech:wallet-ledger-compare` (new) | ledger disabled or no wallet comparable | - | 3 / 1 | required; usage 2; see `LEDGER_AUTHORITY.md` |
| `fintech:expire-holds` | `fintech.wallet.holds_enabled` false | 0 | 3 | action command; the schedule entry runs it with `--allow-skip` (OD-B2-9) |
| `fintech:reconcile` | `fintech.reconciliation.enabled` false | 2 (same as a failed run) | 3 | run failure and unknown type stay 2; daily schedule unchanged (still non-zero while off) |
| `fintech:withdrawal-holds-repair` | `repair_enabled` false with `--execute` | 6 SKIPPED | 6 SKIPPED | unchanged: 3 already means NOTHING_TO_DO there; both documented and tested (OD-B2-8) |
| `fintech:guest-reconcile`, `fintech:guest-reconciliation-report`, `fintech:guest-manual-review-sla --emit-breaches` | reconciliation / guest manual review flags | 2 / 0 / 0 | unchanged | Guest Exchange is protected and `GuestReconciliationGuardsTest` asserts these codes (OD-B2-7) |
| `fintech:withdrawal-holds-status`, `withdrawal-holds-expiry-monitor`, `reconciliation-status`, `monitoring-report`, `monitoring-self-check`, `compliance-integrations-status`, `permission-history-check`, `access-review`, ledger, outbox, audit, workflow and investigation-token commands, `holds-migrate-storage`, guest readiness commands | no flag skip (they report flags, run regardless, or fail on missing schema) | unchanged | unchanged | not flag-skippable |

## AUDIT_REQUIRED gate sub-check (Phase 2B-3, review R2)

`fintech:withdrawal-holds-rollback-check`, `fintech:migration-rollback-preflight` and `fintech:wallet-integrity-check` print `AUDIT_REQUIRED gate: PASSED | FAILED | NOT_APPLICABLE | DISABLED` (`App\Support\Fintech\AuditActivationGate::checkLine()`). DISABLED means an activation flag (`fintech.wallet.holds_enabled`, `fintech.wallet.withdrawal_holds.enabled` or `fintech.governance.enforce`) is on, `fintech.audit.enabled` is false, and `fintech.audit.required_for_activation` is false, so the runtime refusal is off.

**Decision (review R2, option A; owner-delegated, recorded 2026-12-13):** a readiness check must not pass while reservations could run unaudited (O6). The decision was delegated to the workflow lead, who chose A. Option B (also failing `wallet-integrity-check` on DISABLED) is a follow-up the owner may request.

| Command | PASSED | FAILED | NOT_APPLICABLE | DISABLED |
|---|---|---|---|---|
| `fintech:withdrawal-holds-rollback-check` | exit unchanged | FAILED, exit 1 | exit unchanged | **FAILED, exit 1** (was: exit unchanged) |
| `fintech:migration-rollback-preflight` | exit unchanged | FAILED, exit 1 (never SKIPPED) | exit unchanged | **FAILED, exit 1, never SKIPPED, also with `--allow-skip`** (was: exit unchanged) |
| `fintech:wallet-integrity-check` | exit unchanged | violation, exit 1 | exit unchanged | line printed, exit unchanged (so its monitoring alert does not fire continuously) |
| `fintech:withdrawal-holds-status` | exit 0 | exit 0 | exit 0 | exit 0 (report only) |

- With every activation flag off (the default everywhere today) the gate is NOT_APPLICABLE and no exit code changes.
- The runtime refusal stays switchable: `required_for_activation=false` still lets hold and governance paths run with audit off. Only the two readiness outcomes changed.
- Consequence for operations: while the master switch is on, the drain verification (`withdrawal-holds-rollback-check` exit 0) needs `FINTECH_AUDIT_ENABLED=true` (runbook sections 4 and 9).
- Tests: `tests/Feature/Phase2b3/AuditRequiredGateTest.php` (`test_gate_disabled_fails_the_rollback_check_and_the_migration_preflight_with_exit_1`, `test_gate_not_applicable_keeps_the_exit_of_both_commands_for_either_gate_setting`). Four existing tests that expected exit 0 from the rollback check with holds on and audit off now assert exit 1 with `DISABLED` and then exit 0 with audit on: `CommandOutcomeTest`, `ActivationGatesTest` (stop/verify/drain/resume), `RecoveryMatrixGapsTest` (DISPUTED hold), `WithdrawalHoldCommandsTest`.

## Callers changed

- `routes/console.php`: `fintech:expire-holds` is scheduled as `fintech:expire-holds --allow-skip`.
- Runbooks: `WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md` (sections 1, 2, 4, 5, 8), `WALLET_RESERVATION.md` 8.1-8.3, `RECONCILIATION.md` section 7.
- Tests: `WithdrawalHoldCommandsTest::test_orphan_command_detects_each_defect_and_never_corrects` now expects exit 1 (suspects found). No existing test asserted exit 0 for a skipped required check.

## Outcome log line (Phase 2B-3)

Every `passed()`, `failed()` and `skipped()` call of `App\Console\Concerns\ReportsCheckOutcome` also writes one structured log line: `fintech.check.outcome command=<command name> outcome=<PASSED|FAILED|SKIPPED>` (info for PASSED and SKIPPED, warning for FAILED; context `summary`). Console output and exit codes are unchanged. The Grafana alert rules in `.docker/monitoring/grafana/provisioning/alerting/wallet-holds-governance.yml` match this line. Only runs of the in-container scheduler reach Loki; a command started with `docker exec` writes the line to that session only.
