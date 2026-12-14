# Phase 2B-2 step 3 (compare-commands-followups): implementation notes for the step 4 report

Design items implemented: 3 (O5 continuous ledger comparison), 4 (fix 4 SKIPPED vs PASSED), 5 (2B-1 review follow-ups a-d, OD-12 runbook wording). All flags stay OFF; no `.env*`, `config/fintech.php`, `phpunit.xml`, `docker-compose.yml`, guest, provider, quote, pricing, exchange or order file changed; no migration.

## Production files changed

| File | Change | Justification |
|---|---|---|
| `app/Console/Concerns/ReportsCheckOutcome.php` (new) | trait: `EXIT_PASSED=0`, `EXIT_FAILED=1`, `EXIT_SKIPPED=3`; `skipped()` prints `SKIPPED: <reason>` first (JSON: `outcome: skipped`, `skip_reason`), `--allow-skip` -> 0; `passed()`/`failed()` append `OUTCOME:` | design 4.1 |
| `app/Services/Fintech/WalletLedgerComparator.php` (new) | read-only comparison (REPEATABLE READ READ ONLY snapshot when it owns the transaction), MATCH/DRIFT/NOT_COMPARABLE, idempotent drift case (advisory lock) + outbox event for a new case | design 3.1, 3.2 |
| `app/Console/Commands/Fintech/WalletLedgerCompareCommand.php` (new) | `fintech:wallet-ledger-compare {--wallet=} {--json} {--allow-skip}`; exits 0/1/2/3; structured log lines after the output | design 3.1, 3.2 |
| `app/Console/Commands/Fintech/WalletIntegrityCheckCommand.php` | skip -> 3 (was 0), outcome lines, `--allow-skip` | design 4.2 (required) |
| `app/Console/Commands/Fintech/DetectOrphanHoldsCommand.php` | skip -> 3 (was 0), suspects -> 1 (was 0, OD-B2-6), `--allow-skip` | design 4.2 (required) |
| `app/Console/Commands/Fintech/WithdrawalHoldsRollbackCheckCommand.php` | skip -> 3 when the wallet-hold columns of `balance_holds` are missing (was an SQL error); outcome lines; approved-withdrawal resolution text points at `fintech:withdrawal-holds-repair` / `HOLD_REPAIR` | design 4.2 (required), 5d |
| `app/Console/Commands/Fintech/MigrationRollbackPreflightCommand.php` | nothing evaluated (empty list or no registered Phase 2 migration) -> 3 (was 0); outcome lines; usage stays 2 | design 4.2 (required) |
| `app/Console/Commands/Fintech/ExpireHoldsCommand.php` | skip -> 3 (was 0), `--allow-skip` | design 4.2 (action command) |
| `app/Console/Commands/Fintech/ReconcileCommand.php` | disabled -> 3 (was 2, same as a failed run), `--allow-skip`; unknown type and run failure stay 2 | design 4.2 |
| `app/Services/Fintech/ManualHoldReleaseService.php` | message text and docblock for an approved withdrawal point at the repair procedure; error code `requires_finance_investigation` unchanged (OD-B2-10) | design 5d |
| `config/outbox_schemas.php` | `wallet.ledger_drift_detected` v1.0 registered (additive `required_fields` key; `EventSchemaRegistry` ignores unknown keys) | design 3.2 |
| `routes/console.php` | `fintech:expire-holds` -> `fintech:expire-holds --allow-skip` (OD-B2-9) | design 4.2 |

Docs: new `docs/fintech/LEDGER_AUTHORITY.md`, new `docs/fintech/COMMAND_OUTCOMES.md`; updated `WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md` (sections 1, 2, 4.2, 4.6 incl. the OD-12 single-step rule, 5, 8), `WALLET_RESERVATION.md` 8.1-8.3, `RECONCILIATION.md` section 7 and 8.

## Deviations from the design text (documented)

- Ledger balance: raw posting sums signed by the account's normal side (the `LedgerBalanceReader` convention) instead of calling `LedgerBalanceReader::balance()`. Reason: `balance()` needs a canonical asset key per currency via `LedgerAssetResolver`; the dev database has 0 of 1598 currencies with `asset_key`, so every legacy wallet would be `NOT_COMPARABLE (asset_unresolved)` and the comparison would never run. Postings are `numeric(40,18)`, so the BCMath sums are exact. The `asset_unresolved` reason therefore does not exist.
- `--json` exists only on `fintech:wallet-ledger-compare` (design 4.1 says "commands with --json"). The other commands report the outcome by the `SKIPPED:` first line, the `OUTCOME:` last line and the exit code; no `--json` was added to them.
- The case amount columns (`amount_a`, `amount_b`, `difference_amount`) are scale 8; the exact scale-18 figures are stored in `evidence` (`expected_amount`/`actual_amount` are `numeric(20,8)` and are not used).
- Log lines are written after the command output, so a log channel that writes to the console (the dev `local` channel goes to stderr) never precedes the `SKIPPED:` first line.
- `PhaseTwoRollbackGuardTest::test_preflight_usage_and_non_phase_two_migrations_are_reported_honestly` (`--steps=9` exit 0) and `StagingRollbackDrillTest` did not need a change: their lists contain registered Phase 2 migrations, so they are evaluated, not skipped (phase2b1 group: 83 passed).

## Existing tests changed (intended semantic change)

- `tests/Feature/WithdrawalHolds/WithdrawalHoldCommandsTest.php::test_orphan_command_detects_each_defect_and_never_corrects`: `assertSame(0, ...detect-orphan-holds)` -> `assertSame(1, ...)`. The test plants at least 4 suspects; suspects are now FAILED (OD-B2-6).
- `tests/Unit/Architecture/HoldSingleWriterTest.php`: scanner extended (new patterns, closure-collapsed second pass, assigned-builder check) and two new methods (group `phase2b2`); the existing tests and the five-entry allow-list are unchanged.
- `tests/Feature/Ledger/Concurrency/Phase2b2ConcurrencyTest.php` + `tests/Support/phase2b2_worker.php`: new `compare` worker action and one new parallel test; tearDown also removes the drift cases and events of the test wallet.
- No existing test asserted exit 0 for a skipped required check (checked: `WalletIntegrityCheckCommandTest`, `OrphanDetectionCommandTest`, `HoldExpiryCommandTest`, `InvariantEnforcementTest`, `WithdrawalHoldLifecycleTest`, the concurrency harness: all run with holds on).

## Follow-ups

- (a) Scanner: new patterns `WalletHold builder chain write` (`WalletHold::<any static>(...)...->update|delete|forceDelete|increment|decrement|upsert|insert|save|...`), `hold relation write` (`->holds()|walletHolds()|balanceHolds()...->create|update|delete|...`), a closure-collapsed second pass (balanced-brace anonymous function bodies replaced by `function(){}`) so `DB::table('balance_holds')` / `HoldStore::wallet()` chains across lines and closures stay one statement, and `assigned hold builder write` (`$q = HoldStore::wallet()|WalletHold::x()|DB::table('balance_holds')` or an arrow fn returning one, later `$q->...->update(`). Self-test: 18 write samples, 8 read samples taken from current app/ read shapes. Full app/ scan: clean (no new offender; allow-list unchanged, explicit test).
- (b) `tests/Feature/Phase2b2/GuestHoldIsolationTest.php` (new, 4 tests): guest orders (create, read, cancel, deposit detected/confirmed), legacy guest exchange (create, show, proof, admin approve + complete of the `user_id NULL` request), guest reconciliation, and HoldService refusing `guest_exchange`; all with `holds_enabled`, `withdrawal_holds.enabled`, `repair_enabled` and every other fintech flag on. Asserts zero wallet-kind `balance_holds` and zero `wallet_holds` rows for guest references and unchanged wallet/hold/transaction counts. Note: `guest_exchange` is the only guest reference type HoldService refuses by name (pre-existing; not changed).
- (c) Notices: see below.
- (d) Messages: done (rollback-check resolution, ManualHoldReleaseService message and docblock). Tests: `CommandOutcomeTest::test_rollback_check_passes_fails_and_points_approved_withdrawals_at_the_repair_procedure`, `::test_manual_release_refusal_for_an_approved_withdrawal_points_at_the_repair_procedure`.
- OD-12: runbook section 4 item 6 states the preflight is mandatory before any rollback and rollbacks are single-step (`--step=1`, preflight before every step) while `PARTIAL ROLLBACK RISK` is reported. No migration changed.

## Follow-up (c): the 129 PHPUnit notices

The 2B-1 log (`phase2b1-runs/step4-full-suite.txt`) has only the count. Inventory run: `vendor/bin/phpunit --display-phpunit-notices` on the whole default suite, raw output `step3-notices-inventory-full.txt`. This run was for the notice inventory only: it started on HEAD `68b1cca` while step 3 files were being edited, so its pass/fail result is not counted as evidence (it reported `OK, but there were issues!`, 1800 tests, 15878 assertions, 129 PHPUnit notices, 6 skipped; the `EXIT=True` line is a PowerShell quoting artifact, not the exit code).

Result: 129 tests triggered 132 notices, all of one kind: "No expectations were configured for the mock object for <class>. Consider refactoring your test code to use a test stub instead." (PHPUnit 12.5 reports `createMock()` objects that are only stubbed with `->method()`).

| Mocked class | Notices | Created in (pre-existing file, introducing commit) |
|---|---|---|
| `App\Exchange\ProviderAdapterFactory` | 101 | `tests/Concerns/StubsLiveProviders.php:86` (`0d6a543`, guest live orders), `tests/Unit/MultiProviderRouterTest.php:150` (`209c0fe`), `tests/Feature/QuoteOrderFlowTest.php:488` (`e6410d5`) |
| `App\Services\Blockchain\BlockchainScannerManager` | 30 | `tests/Feature/Blockchain/TatumWebhookControllerTest.php:116` (`2517c25`), `tests/Feature/Webhooks/WebhookDedupTest.php:182` and `RawPayloadCaptureTest.php:187` (`66dd8e8`), `tests/Feature/GuestExchange/GuestReconciliationGuardsTest.php:163` (`4521d49`), `tests/Feature/GuestExchange/GuestManualReviewTest.php:328` (`79f9686`) |
| `App\Services\OutboxPublisherService` | 1 | `tests/Feature/Outbox/OutboxRelayLoggingTest.php:57` (`017507f`) |

Reporting test files (count): TatumWebhookControllerTest 20, GuestLiveOrderTest 18, GuestManualReviewTest 17, MultiProviderRouterTest 14, ScreeningGateGuestPauseTest 12, GuestSupportedPairsPreservedTest 9, GuestReviewGuestFacingTest 5, GuestWalletHardeningIsolationTest 4, RawPayloadCaptureTest 3, QuoteOrderFlowTest 3, MonitoringGuestFlowIdenticalTest 3, GuestPerTransactionHandlingTest 3, WebhookDedupTest 3, GuestGovernanceIsolationTest 3, GuestLedgerBoundaryWithFlagsTest 2, GuestNoRegistrationNoKycTest 2, GuestControlsBaselineTest 2, GuestLegacyExchangeDeprecationTest 2, GuestReconciliationGuardsTest 1, OutboxRelayLoggingTest 1, WantsAccountOptionalTest 1, LegacySunsetRetirementTest 1.

Phase 2/2B attribution: none of the 9 mock-creating files and none of the 22 reporting test files is in `git diff --name-only d70e4e7..HEAD -- tests` (the Phase 2 program starts at `936d5cf`, after `d70e4e7`). So 0 of the 132 notices come from this program; all are pre-existing and none was fixed (most sit in guest test infrastructure, which is protected). The new `GuestHoldIsolationTest` uses `StubsLiveProviders` and would have added notices; it carries `#[AllowMockObjectsWithoutExpectations]` instead of editing the helper. The step 3 `phase2b2` group run reports no notice.

## Test runs in this step (executed, sequential; raw outputs in this directory)

| Run | File | Result |
|---|---|---|
| `--group phase2b2 --list-tests` | `step3-list-tests-phase2b2.txt` | 62 tests selected (32 from step 2 + 30 new: HoldSingleWriter 2, CommandOutcome 14, GuestHoldIsolation 4, WalletLedgerCompare 10). The concurrency directory is excluded from the default testsuite; run by path |
| `--group phase2b2 --display-phpunit-notices` | `step3-group-phase2b2.txt` | OK, 62 tests, 830 assertions, 0 notices |
| `tests/Feature/Ledger/Concurrency/Phase2b2ConcurrencyTest.php` | `step3-concurrency-phase2b2.txt` | OK, 5 tests, 103 assertions (4 from step 2 + parallel compare) |
| `--group withdrawal-holds` | `step3-group-withdrawal-holds.txt` | OK, 78 tests, 724 assertions |
| `--group phase2b1` | `step3-group-phase2b1.txt` | OK, 83 tests, 669 assertions (81 + the 2 new HoldSingleWriter methods, whose class is in phase2b1) |
| `tests/Feature/Fintech tests/Unit/Fintech tests/Unit/Architecture tests/Feature/Admin/WalletHoldsTest.php tests/Unit/Outbox` | `step3-fintech-architecture-outbox.txt` | OK, 278 tests, 1357 assertions |
| `--group guest-exchange-regression` | `step3-group-guest-exchange-regression.txt` | OK, 97 tests (96 passed, 1 skipped), 810 assertions, 53 pre-existing notices |
| `--group guest-reconciliation` | `step3-group-guest-reconciliation.txt` | OK, 44 tests, 180 assertions, 1 pre-existing notice |
| `--group guest-manual-review-ops` | `step3-group-guest-manual-review-ops.txt` | OK, 59 tests, 1020 assertions, 5 pre-existing notices |
| `--filter Reconcil` | `step3-filter-reconcil.txt` | OK, 218 tests (217 passed, 1 skipped), 942 assertions, 1 pre-existing notice |
| `tests/Feature/Monitoring tests/Feature/Compliance tests/Feature/Investigation tests/Feature/Ledger --exclude-group ledger-concurrency` | `step3-monitoring-compliance-investigation-ledger.txt` | OK, 268 tests, 5049 assertions, 15 pre-existing notices |
| `tests/Feature/Ledger/Concurrency` (whole directory) | `step3-concurrency-all.txt` | OK, 51 tests, 1051 assertions |
| `tests/Feature/Governance tests/Feature/Hotfix tests/Feature/Admin` | `step3-governance-hotfix-admin.txt` | OK, 194 tests, 2011 assertions |
| `pint --test` on the 6 new PHP files | `step3-pint-new-files.txt` | PASS |
| dev-DB command outcomes (flags off) | `step3-dev-command-outcomes.txt` | integrity 3 (0 with `--allow-skip`), orphans 3, rollback-check 0, preflight `--steps=1` 0, compare 3 / JSON `skipped` / `--allow-skip` 0 / `--wallet=abc` 2, expire-holds 3, reconcile 3 |

Post-run check of the test database: 0 leftover concurrency users (`whc-%`), 0 `wallet_ledger_drift` cases, 0 `wallet.ledger_drift_detected` events, 0 wallets, 0 wallet-kind holds. The full backend suite is step 4.
