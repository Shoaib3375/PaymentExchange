# Phase 2 acceptance summary (owner entry point)

Branch `fintechEngineeringIntegration`, base `d70e4e77e48be4b79dfb36530249f8d8ef922c9f`, code HEAD before this package `62da3ec`. Nothing pushed. Local development only.

**Reservation flag OFF. Nothing is enabled anywhere (no `.env`, no config default, no fixture). Production activation requires the owner's SEPARATE explicit written approval, which has not been given. Guest Exchange is untouched.** This package changed documentation and evidence only; no production or test code was modified in this step. Nothing in it is a compliance or legal claim, and the security review is an internal engineering review that needs independent review.

## 1. Acceptance checklist (owner decisions, item 10)

| # | Item | Status | Where |
|---|---|---|---|
| 1 | Complete Git diff | DONE | `.agents/tasks/fintech-m00/phase2-acceptance/phase2-complete.diff` (base..`62da3ec`, 86 files, +12903 / -26), `phase2-diffstat.txt` (shortstat, name-status, stat); production-only diff kept at `.agents/tasks/fintech-m00/phase2-full.diff`. Stat by kind: production 20 files (+1183/-12), tests 13 (+2556/-13), docs 5 (+248/-1), evidence 48 (+8916/-0) |
| 2 | Migration and rollback report (pretend SQL, migrate, rollback, refusal with an active hold, re-apply) | DONE | `PHASE2-MIGRATION-ROLLBACK-REPORT.md`; raw output `phase2-acceptance/migration-*.txt`. Refusal demonstrated on the test DB, not the dev DB (reason in the report). One finding: a refused two-step rollback leaves the second migration rolled back (section 5 below) |
| 3 | Full automated test results | DONE | section 3 below; `phase2-acceptance/test-*.txt` |
| 4 | Real parallel-process concurrency results | DONE | section 3 below (`test-02`, `test-03`, `test-04`) |
| 5 | Ledger integrity and reconciliation results | DONE, with limits | section 4 below; `phase2-acceptance/ledger-*.txt`. Two commands skip while the flag is off, and the reconciliation engine refuses while its flag is off, so the evidence for those comes from the test suite |
| 6 | Security review document | DONE (internal) | `docs/fintech/PHASE2-SECURITY-REVIEW.md`. Independent review NOT done |
| 7 | Feature-flag rollout plan (flags, order, preconditions, staged activation, success metrics, abort criteria) | DONE (draft, owner must fill canary list) | `docs/fintech/WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md` sections 1 to 3; canary scope added; unsigned approval checklist in section 7 |
| 8 | Rollback procedure | DONE | runbook section 4 (drain, then flag off, then migration refusal, plus the partial-rollback warning) |
| 9 | Confirmation that Guest Exchange remains untouched | DONE | section 6 below; `phase2-acceptance/guest-untouched-filter.txt` |
| 10 | Statement: flag OFF, production activation needs separate written approval | DONE | top of this page |

## 2. Flags (all OFF)

| Flag | Default | Value in dev `.env` / config at run time |
|---|---|---|
| `FINTECH_WALLET_HOLDS_ENABLED` | false | false (`ledger-10-flag-state.txt`) |
| `FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED` | false | false |
| `FINTECH_WALLET_WITHDRAWAL_HOLDS_TTL_MINUTES` | unset (no expiry) | unset |
| `FINTECH_GOVERNANCE_ENFORCE` | false (separate flag, unchanged) | false |
| `FINTECH_AUDIT_ENABLED` | false | false |
| `FINTECH_LEDGER_ENABLED` | false | false |
| `FINTECH_RECONCILIATION_ENABLED` | false | false (the reconcile dry run refused, see section 4) |

Tests switch flags on inside each test through `config()` only. The migration demo did the same inside one process on the test DB. No `.env` was edited.

## 3. Test results (executed in this step, strictly sequential, nothing else using the test DB)

| Run | Result | Assertions | File |
|---|---|---|---|
| `--group=withdrawal-holds` | 78 passed | 726 | `test-01-group-withdrawal-holds.txt` |
| `WithdrawalHoldsConcurrencyTest` (real parallel worker processes) | 8 passed | 195 | `test-02-conc-holds.txt` |
| `WithdrawalHoldsCrashTest` (kill and throw at five fault points) | 10 passed | 308 | `test-03-conc-crash.txt` |
| `tests/Feature/Ledger/Concurrency` (whole directory: bulk approval, ledger, guest manual review, withdrawal approval, holds, crash) | 31 passed | 631 | `test-04-conc-dir.txt` |
| `--group=guest-exchange-regression` | 96 passed, 1 skipped (existing skip) | 810 | `test-05-guest-regression.txt` |
| `--group=guest-reconciliation` | 44 passed | 180 | `test-06-guest-recon.txt` |
| `--group=guest-manual-review-ops` | 59 passed | 1020 | `test-07-guest-manual-ops.txt` |
| `tests/Feature/GuestExchange` + `tests/Unit/Architecture` (guard tests) | 96 passed, 1 skipped | 691 | `test-08-guards.txt` |
| **Full backend suite** (`php artisan test`, one run) | **1681 passed, 6 skipped, 0 failed** | **14665** | `test-09-full-suite.txt` (1978 s) |

Baseline of the last measured run: 1681 passed, 6 skipped, 0 failed, 14665 assertions. The full suite is identical. The concurrency file shows 195 assertions this run against 192 in the earlier report (same 8 tests, all passed); the parallel tests loop over a variable number of worker results, so a small assertion-count difference is expected and is not a behavior change. No "relation already exists / does not exist" error occurred in any run and no test DB reset was needed between runs. Pint was not run because no PHP file was created. Frontend was not changed and was not run. PHPStan is not configured.

Order note: the migration refusal demo (which created rows in the test DB and then reset it with `migrate:fresh`) ran AFTER the test runs above, so it could not affect them. The suite was not rerun after the reset; the reset restored the DB to the same empty state it had before the demo (only migration-seeded `ledger_account_*` rows remain).

## 4. Ledger integrity and reconciliation (dev DB `paymentexchange`, 4 users, 0 withdrawals, 0 holds; and the test DB)

| Command | Dev DB result | Test DB result | Meaning |
|---|---|---|---|
| `fintech:ledger-trial-balance` | exit 0, `Status: OK`, no assets listed, all 13 integrity counters 0 (`ledger-01`) | same (`ledger-11`) | The dev ledger is empty, so the trial balance is trivially balanced. It proves nothing about volume. |
| `fintech:wallet-integrity-check` | exit 0 but **skipped**: "holds are disabled" (`ledger-02`) | skipped (`ledger-14`) | Not a pass. The check only runs when the master flag is on. Real runs of this check, with flags on, are inside the concurrency and crash tests (each ends with exit 0 and zero suspect holds) and `WithdrawalHoldCommandsTest` (defects a to g each detected). I did not enable the flag to run it by hand. |
| `fintech:withdrawal-holds-status` | exit 0, both populations all zeros, 0 active holds, 0 orphans (`ledger-03`) | same (`ledger-12`) | Clean because no withdrawal exists on dev. |
| `fintech:withdrawal-holds-rollback-check` | exit 0, "No active withdrawal holds" (`ledger-04`) | exit 1 with the demo hold, exit 0 after cleanup (`migration-12`, `-19`) | Works as designed. |
| `fintech:detect-orphan-holds` | exit 0 but **skipped**: holds disabled (`ledger-05`) | not run | Same reason as the integrity check; covered by tests. |
| `fintech:withdrawal-holds-expiry-monitor` | exit 0, 0 new alerts (`ledger-09`) | not run | Alert only, no financial action. |
| `fintech:reconciliation-status` | exit 0; flag DISABLED, shadow mode, 0 open cases, dead-man OK (`ledger-06`) | no runs, 0 cases (`ledger-13`) | The "last completed run" shown on dev (0 breaks, 2 minutes old at the time) is a legacy scheduled scope run (`settlement_pending_too_long`, `deposit_mismatch`, `provider_status_mismatch`; table `reconciliation_runs`, 31108 rows) that appears to be written by the dev scheduler (I did not inspect the scheduler). It is not the FE-M08 engine and not a withdrawal-hold check. |
| `fintech:reconcile WALLET_BALANCE --dry-run` | exit 2: "Reconciliation is disabled. Set FINTECH_RECONCILIATION_ENABLED=true" (`ledger-08`) | not run | The command refuses while its flag is off and I did not enable it. Reconciliation behavior is covered by the full-suite Reconciliation, Monitoring and Compliance tests (281 passed in the Phase 2 report; the full suite above includes them). |

Honest limit: there is no hold-versus-balance reconciliation result on real data, because no hold exists outside tests. The dev database cannot show the checks catching anything.

## 5. Findings from this step (new)

1. **Partial rollback after a refusal.** `migrate:rollback --step=2` with an active hold refused as designed, but only after the newer migration (`..._000002`, operation-type CHECK) was already rolled back and committed. No money data changed; `MANUAL_HOLD_RELEASE` could not be filed until `migrate` re-applied it. Procedural fix is in the runbook; a code change (make `..._000002` refuse too) is an owner decision. See `PHASE2-MIGRATION-ROLLBACK-REPORT.md` section 5.
2. **Admin withdrawal routes have no per-permission gate.** Approve, reject and bulk need only the `admin` middleware (`routes/api.php:279,545-554`). Self-approval and the large-withdrawal gate apply only when `FINTECH_GOVERNANCE_ENFORCE` is true. Pre-existing, not changed by Phase 2. `config/fintech.php:111-114` says holds should be enabled after governance is enforced.
3. **No batch-size cap on `bulk-action`** (`withdrawal_ids` has `min:1` and no maximum).
4. **The `super_admin` middleware change is no longer uncommitted.** It is in the base commit (`d70e4e7`, `fix(auth): admit seeded super_admin role through admin middleware`). The working tree showed no modification of `EnsureUserIsAdmin.php`, `Order.php`, `phpunit.xml` or `docker-compose.yml`, and none of the untracked test files named in the brief existed as untracked. Only `.agents/tasks/fintech-m00/review-phase2.md` and `review-phase2.json` (the reviewer's files, not mine) were untracked; I did not touch or commit them.
5. `fintech:wallet-integrity-check` and `fintech:detect-orphan-holds` skip silently (exit 0) while the master flag is off. An operator who runs them before activation sees a green exit that means "not run".
6. The legacy `available_balance` field of the withdrawal currencies endpoint equals total balance, while the wallet resource's new `available_balance` (flag on) is total minus reserved. Same name, two meanings (`PHASE2-SECURITY-REVIEW.md` section 6).

## 6. Guest Exchange untouched

`git diff --name-only d70e4e7 62da3ec` filtered case-insensitively for `guest|GuestExchange|GuestOrder|ExchangeRequest|provider|quote|pricing|deposit|exchange|legacy|HoldService`: 7 matches, all of them run-log text files under `.agents/tasks/fintech-m00/phase2-runs/` whose names contain "guest" (outputs of guest test runs). Zero application, config, migration, route or test files match. The owner-held paths (`EnsureUserIsAdmin`, `app/Models/Order.php`, `phpunit.xml`, `docker-compose.yml`) do not appear in the diff either. Raw filter output: `phase2-acceptance/guest-untouched-filter.txt`. `HoldService` still refuses `guest_exchange` references (`HoldService.php:440-444`) and `WithdrawalHoldGuardsTest` asserts guest code never references holds. Guest regression results this run: 96 passed (1 existing skip), reconciliation 44 passed, manual-review-ops 59 passed, guards 96 passed (1 existing skip).

## 7. Reviewer findings (review-phase2.md, verdict APPROVED, 4 non-blocking)

| # | Finding | Status |
|---|---|---|
| 1 | Stale diff stat in the report (62 files / 7465 insertions) | FIXED: report section 10 now says 86 files, +12903 / -26, split by kind |
| 2 | Security review document missing | DONE: `docs/fintech/PHASE2-SECURITY-REVIEW.md` (internal) |
| 3 | Migration pretend and rollback transcript missing | DONE: report plus `migration-*.txt` |
| 4 | Available can go negative through unaware debit paths (O2) | OPEN, owner decision. Detected, not prevented; cited in the security review section 10 |

## 8. Open owner decisions

| ID | Decision |
|---|---|
| O1 | Confirm `wallet_holds` (via `HoldService`) instead of `balance_holds` |
| O2 | Should admin wallet adjust and exchange debits respect `available`? |
| O3 | Re-reservation of an expired hold (not built; only matters if a TTL is set) |
| O4 | Repair path for an approved withdrawal whose hold is still active |
| O5 | Ledger-enabled `WalletBalanceReader` total versus wallet balance (coordinator uses the smaller available) |
| O6 | Enable `fintech.audit.enabled` before activation (hold audit rows exist only when on) |
| Others | TTL value and expiry-monitor schedule; backfill of legacy pending withdrawals (documented only); `FINTECH_GOVERNANCE_ENFORCE` and the governance gaps in section 5; batch-size cap on bulk actions; code change for the partial-rollback finding; canary wallet list, window and abort authority; monitoring dashboards and alerts (none created); rollback drill on staging; independent security review; finance sign-off. The unsigned sheet is in the runbook, section 7. |

## 9. Not done, and why

Nothing in the ten acceptance items is NOT DONE. Items 5 and 2 carry the limits stated above (flag-off skips, refusal demonstrated on the test DB). Activation is not requested and not approved; Phase 2 production activation, enabling any flag, a backfill, and any code change remain out of this package.
