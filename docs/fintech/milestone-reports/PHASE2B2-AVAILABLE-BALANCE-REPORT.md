# Phase 2B-2 Report: available-balance guard (O2), balance fields (O5, fix 5), ledger comparison (O5), command outcomes (fix 4), 2B-1 follow-ups

Branch `fintechEngineeringIntegration` (local, not pushed). Base `25889aa` (`.agents/tasks/fintech-m00/phase2b2-base-sha.txt`). Commits: `e806157` (brief, base sha, design), `68b1cca` (guard and balance fields), `393ce65` (ledger compare, command outcomes, follow-ups), plus the step 4 commit with this report, the runbook text, Pint on two new test files and the raw outputs. Brief: `.agents/tasks/fintech-m00/phase2b2-brief.md`. Design: `.agents/tasks/fintech-m00/phase2b2-design.md`. Raw outputs: `.agents/tasks/fintech-m00/phase2b2-runs/` (`step4-*` for this step; `step2-notes.md` and `step3-notes.md` record the implementation steps).

Plain statements:
- All reservation flags are OFF: `fintech.wallet.holds_enabled`, `fintech.wallet.withdrawal_holds.enabled` and `fintech.wallet.withdrawal_holds.repair_enabled` are false in `config/fintech.php` defaults and at runtime in the dev container (`step4-flags-dev-runtime.txt`). No `.env*`, config default or fixture enables anything; tests set flags with `config([...])`.
- `FINTECH_GOVERNANCE_ENFORCE` is false (`fintech.governance.enforce = false`).
- The ledger is not authoritative: `fintech.ledger.authoritative = false` and `fintech.ledger.enabled = false`. The operational `wallets.balance` stays the source of truth.
- `fintech.audit.enabled` is false. O6 requires it on, with every required financial action verified as audited, before production activation. That is not done in this phase.
- Guest Exchange is untouched: no guest, guest/orders, legacy guest exchange, provider, quote, pricing, exchange, order or deposit file changed (section 7). There are no guest holds and no guest reservation behavior.
- Production activation is NOT approved. It needs the owner's separate written authorization.

## 1. Debit-path inventory and how each path is guarded

Every write to `wallets.balance` in `app/` goes through `WalletLedgerService::record()`, which locks the wallet row `FOR UPDATE`. The new `App\Services\Fintech\AvailableBalanceGuard` is called from exactly one place: `record()`, for every negative amount, after the existing negative-total and frozen checks. Error precedence and existing messages are therefore unchanged. The guard is active only while `fintech.wallet.holds_enabled` is true. With holds off it returns before issuing any query.

Inside the guard, `total` is the locked `wallets.balance`, `reserved` is the remaining amount of active wallet-kind `balance_holds` rows for the wallet and currency, and `available = total - reserved` (BCMath, scale 18). A debit greater than `available` throws `InsufficientAvailableBalanceException` (code `INSUFFICIENT_AVAILABLE_BALANCE`). The exception extends `InvalidArgumentException`, so every existing catch still returns 422 and rolls the transaction back.

| # | Path | Debit call | Who | Lock order | Guard |
|---|---|---|---|---|---|
| D1 | Admin manual adjustment (negative) | `WalletLedgerService::adjust` via `Admin\WalletController::adjust` | admin | wallets -> (read) balance_holds | GUARDED. 422 `{message, code}` |
| D2 | Registered-user exchange SELL create | `ExchangeService.php:71` (`createForUser(User)`) | registered user | wallets -> (read) balance_holds; exchange_requests row inserted after the debit | GUARDED via the shared `record()`. 422 `{message}` (existing shape), rolled back, no exchange row |
| D3 | Registered-user exchange BUY completion | `ExchangeService.php:174`, inside `if ($request->user_id)` `:161` | admin action on a registered user's request | wallets(to) -> wallets(from) -> (read) balance_holds | GUARDED via the shared `record()`. 422 `{message}`, whole transaction rolled back, request stays `approved` |
| D4 | Withdrawal approval, legacy population (no hold) | `WithdrawRequestController::approveLocked` | admin (single and bulk) | withdraw_requests -> wallets -> (read) balance_holds | GUARDED. Pre-check `shortfall()` on the locked wallet; single: 422 `{message, errors.amount, code}`; bulk: per-item `failed / INSUFFICIENT_AVAILABLE_BALANCE`, other items unaffected |
| D5 | Withdrawal approval, hold-backed | `approveLocked` -> `debitConsumingHold` then `settleOnApprove` | admin | withdraw_requests -> wallets -> balance_holds -> wallets (re-lock) -> HoldService settle | EXEMPT (a): consumes its own hold, compared against total |
| D6 | O4 repair branch A | `RepairWithdrawalHold::repairA` -> `debitConsumingHold` then `fullSettle` | finance checker after HOLD_REPAIR approval | approval_requests -> withdraw_requests -> wallets -> balance_holds -> wallets (re-lock) | EXEMPT (b): same rule as D5 |

Exemptions by design:
- (a), (b): `WalletLedgerService::debitConsumingHold()` passes the hold id into `record()`. The guard verifies under the wallet lock that the hold is wallet-kind, active, on this wallet and currency, and that its remaining amount equals the debit. Any mismatch throws `LogicException` and rolls back. An arbitrary id cannot buy an exemption (`test_debit_consuming_hold_refuses_a_missing_foreign_terminal_or_mismatched_hold`).
- (c) Credits (exchange reject refund, exchange completion credit, withdrawal reject refund, deposits, referral rewards, positive admin adjustments) never reach the guard. Deposit behavior is unchanged.
- (d) Guest Exchange never touches wallets: guest code does not reference `WalletLedgerService` or `ExchangeService`, `ExchangeService::complete/reject` skip the wallet block when `user_id` is null, and the existing guard tests plus the new `GuestHoldIsolationTest` pass (section 6).

Fee debits: none exist as separate wallet movements. Exchange fees are inside `fee`/`receive_amount` (`FeeCalculator`); withdrawal fees are inside the gross amount. Orders, quotes, `LiquidityRouter`, provider jobs and `OrderService` never touch `wallets`. Withdrawal SUBMIT does not move `wallets.balance`; it already checks available balance and reserves through `HoldService` when holds are on (unchanged).

Race safety: every writer of wallet-kind holds locks the wallet row first, and two debits on one wallet serialize on the same row lock. No path locks `balance_holds` before `wallets`, so the guard adds no new lock edge. Proven by real parallel processes (section 8).

## 2. Balance API before and after, and the compatibility strategy

One presenter: `App\Http\Resources\Concerns\PresentsWalletBalances`, fed by `WalletBalanceReader::operationalView()` (per wallet) and `operationalViews()` (batch, one grouped query). It produces `total_balance`, `reserved_balance`, `available_balance` as JSON strings with exactly 8 decimals (the `wallets.balance` storage scale, every currency; OD-B2-3). `total_balance` is always the operational `wallets.balance`, never the ledger. `reserved_balance` is `0.00000000` with no query while holds are off.

| Endpoint | Before | After |
|---|---|---|
| `GET wallets`, `GET wallets/{currency}` (user) | `balance`, `frozen_balance`, `pending_balance`; `available_balance`/`reserved_balance` only while holds were on, with the total taken from the ledger when `fintech.ledger.enabled` | existing keys unchanged (value, type, order); `total_balance`, `reserved_balance`, `available_balance` always present, operational total |
| `GET admin/wallets`, `admin/wallets/{wallet}`, `admin/users/{user}/wallets`, freeze/unfreeze/adjust responses | same as user wallets | same as user wallets |
| `GET withdrawal/currencies` | `available_balance` = raw `wallets.balance` (TOTAL); `"0.00000000"` without a wallet | `available_balance` = total - reserved; added `total_balance`, `reserved_balance`, `legacy_total_balance` (old meaning, deprecated) |
| Finance dashboard per-asset aggregates, internal investigation wallet contract, admin search badge, ledger account browse | not per-wallet balance APIs or owned elsewhere | unchanged |

Fix 5 strategy: option (ii), correct in place. `available_balance` now means total minus reserved on every endpoint. With holds off, reserved is zero, so the value is byte-identical to the old one (tested). `legacy_total_balance` carries the old meaning and is marked `deprecated: true` in `docs/fintech/openapi/wallet-balances-v1.yaml`. Option (i), a versioned field or route, was rejected because the unversioned response would keep `available_balance` meaning total for every client that does not opt in.

Activation implication: once `fintech.wallet.holds_enabled` is on, `available_balance` shrinks by the reserved amount for wallets with pending hold-backed withdrawals. Clients that need the gross figure read `total_balance`. The user withdrawal page reads `available_balance` for "has balance", the input `max` and "Use max"; under option (ii) it shows the spendable amount, which is correct, so no frontend file changed (Jest and tsc were not required and not run).

Timeline (proposed, OD-B2-12):

| When | Event |
|---|---|
| Phase 2B-2 (now) | three standardized keys added everywhere; `legacy_total_balance` added and deprecated on arrival |
| Production holds activation (separately approved) | `available_balance` starts to differ from `total_balance` where funds are reserved |
| Not before 90 days after production holds activation | `legacy_total_balance` may be removed, as a separate owner-approved change |

Docs: `docs/fintech/API_BALANCE_FIELDS.md` (field meanings, table, timeline) and `docs/fintech/openapi/wallet-balances-v1.yaml` (user wallets, admin wallets, adjust/freeze/unfreeze, withdrawal currencies; all balances `type: string`, pattern `^-?\d+\.\d{8}$`; the adjust 422 documents `code: INSUFFICIENT_AVAILABLE_BALANCE`).

## 3. Continuous ledger comparison

`fintech:wallet-ledger-compare {--wallet=} {--json} {--allow-skip}` with the read-only service `App\Services\Fintech\WalletLedgerComparator`. Reference: `docs/fintech/LEDGER_AUTHORITY.md`.

- Source of truth: operational `wallets.balance`. Nothing is corrected, posted or overwritten.
- Reads run in one `REPEATABLE READ READ ONLY` transaction, so wallet and ledger figures come from one snapshot.
- Mapping per wallet to the user's customer account: legacy `account_type = 'customer_asset'` or v2 `account_type_code = 'USER_LIABILITY'`. The ledger figure is the sum of postings signed by the account's normal side, scale 18. `LedgerBalanceReader::balance()` is not called because it needs a canonical asset key per currency and 0 of 1598 dev currencies have one (deviation documented in `step3-notes.md`).
- Statuses: `MATCH`; `DRIFT` with `difference = operational - ledger`; `NOT_COMPARABLE` with reason `ledger_disabled`, `no_ledger_account` or `ambiguous_ledger_mapping`. NOT_COMPARABLE is never a pass.
- Exit codes: 0 PASSED (at least one wallet compared, all MATCH), 1 FAILED (any DRIFT), 2 USAGE, 3 SKIPPED (nothing comparable), `--allow-skip` turns 3 into 0.
- DRIFT opens ONE `wallet_ledger_drift` reconciliation case per wallet (existing case type, no migration), idempotent through `pg_advisory_xact_lock` plus an open-status check; a re-run reports the same case id and writes nothing. A NEW case also writes one outbox event `wallet.ledger_drift_detected` v1.0 (registered in `config/outbox_schemas.php`) and structured log lines `fintech.wallet_ledger_compare` and `fintech.wallet_ledger_drift`. Output carries ids, currency codes and amounts only, no PII.
- Not scheduled. Recommended cadence (OD-B2-5): hourly and after the daily `fintech:reconcile WALLET_BALANCE` (01:00), once the ledger is enabled. Scheduling is an owner/ops decision.

Outputs:
- Dev DB, flags off (`step4-dev-command-outcomes.txt`, run after the full suite): the dev DB has 0 wallets. The plain run gives `SKIPPED: ... no wallet could be compared with the ledger (no wallet exists)`, exit 3. `--json` gives `outcome: "skipped"`, `corrections: "none"`, exit 3. `--allow-skip` exits 0, and its first line is still `SKIPPED:`. `--wallet=abc` gives `USAGE`, exit 2. No case was opened.
- Test DB, by test (`WalletLedgerCompareTest`, 10 tests, in the `phase2b2` group run): MATCH when the mirrored legacy account equals the wallet; injected DRIFT opens one case with evidence and one outbox event and corrects nothing; a re-run writes nothing; ledger disabled gives NOT_COMPARABLE for every wallet and exit 3; no account and ambiguous mapping are NOT_COMPARABLE with no case; a v2 `USER_LIABILITY` account is mapped; mixed runs give the right exit codes and the `--wallet` filter works; text and JSON carry no PII; nothing outside drift cases is written and the command is not scheduled.
- Parallel processes (`Phase2b2ConcurrencyTest::test_parallel_ledger_compare_runs_open_exactly_one_drift_case`): every run reports DRIFT 100 with exit 1, all runs report the same case id, exactly one run created it, one case row and one outbox event exist, and the wallet balance is unchanged.

Preconditions for `fintech.ledger.authoritative = true` (none met; `LEDGER_AUTHORITY.md`): written owner approval, governance enforced and independently signed off, a sustained clean comparison window with zero DRIFT and zero ambiguous mappings, reviewed opening balances, independent ledger review, finance sign-off, and a reviewed change that switches balance reads to the ledger.

## 4. Command outcomes (fix 4)

Shared trait `App\Console\Concerns\ReportsCheckOutcome`: PASSED exit 0, FAILED exit 1, SKIPPED exit 3 with `SKIPPED: <reason>` as the first output line (JSON `outcome: "skipped"`, `skip_reason`), and `OUTCOME: ...` as the last line. `--allow-skip` turns SKIPPED into exit 0 for callers that intentionally run a command with its feature off; monitoring, activation preconditions and rollback evidence must never use it. Reference: `docs/fintech/COMMAND_OUTCOMES.md`.

Required operational checks (never exit 0 when skipped unless `--allow-skip`): `wallet-integrity-check`, `detect-orphan-holds`, `withdrawal-holds-rollback-check`, `migration-rollback-preflight`, `wallet-ledger-compare`.

| Command | Skips when | Old exit (skip / findings) | New exit (skip / findings) |
|---|---|---|---|
| `fintech:wallet-integrity-check` | holds disabled | 0 / 1 | 3 / 1 |
| `fintech:detect-orphan-holds` | holds disabled | 0 / 0 (suspects only printed) | 3 / 1 (OD-B2-6) |
| `fintech:withdrawal-holds-rollback-check` | wallet-hold columns of `balance_holds` missing | SQL error / 1 | 3 / 1 |
| `fintech:migration-rollback-preflight` | nothing to evaluate (empty list or no registered Phase 2 migration) | 0 / 1 | 3 / 1 (usage stays 2) |
| `fintech:wallet-ledger-compare` (new) | ledger disabled or nothing comparable | - | 3 / 1 (usage 2) |
| `fintech:expire-holds` | holds disabled | 0 | 3; the schedule entry now passes `--allow-skip` (OD-B2-9) |
| `fintech:reconcile` | reconciliation disabled | 2 (same as a failed run) | 3; run failure and unknown type stay 2 |
| `fintech:withdrawal-holds-repair` | `--execute` while `repair_enabled` is off | 6 | 6 (unchanged, OD-B2-8: 3 already means NOTHING_TO_DO there) |
| Guest reconciliation / SLA commands | guest flags | unchanged | unchanged (Guest Exchange protection, `GuestReconciliationGuardsTest`, OD-B2-7) |
| Status, monitoring, compliance, ledger, outbox, audit, workflow, investigation, `holds-migrate-storage`, guest readiness | no flag skip | unchanged | unchanged |

Dev DB evidence with flags off (`step4-dev-command-outcomes.txt`, executed in step 4 after the full suite, on the rebuilt container):

| Command | Exit | First line |
|---|---|---|
| `fintech:wallet-integrity-check` | 3 | `SKIPPED: ... holds are disabled ...` |
| `fintech:wallet-integrity-check --allow-skip` | 0 | `SKIPPED: ...` then `OUTCOME: SKIPPED (allowed by --allow-skip, exit 0)` |
| `fintech:detect-orphan-holds` | 3 | `SKIPPED: ... holds are disabled ...` |
| `fintech:withdrawal-holds-rollback-check` | 0 | `No active withdrawal holds.`, then `OUTCOME: PASSED` (no flag skip, the check ran) |
| `fintech:migration-rollback-preflight --steps=1` | 0 | `2027_06_02_000003` SAFE, `OUTCOME: PASSED - 1 Phase 2 migration(s) SAFE` |
| `fintech:wallet-ledger-compare` / `--json` / `--allow-skip` / `--wallet=abc` | 3 / 3 / 0 / 2 | `SKIPPED:` / `outcome: "skipped"` / `SKIPPED:` / `USAGE:` |
| `fintech:expire-holds --dry-run` | 3 | `SKIPPED: ... no hold was examined or expired.` |
| `fintech:reconcile WALLET_BALANCE --dry-run` | 3 | `SKIPPED: Reconciliation is disabled ...` |

Runtime flags after the container rebuild (`step4-flags-dev-runtime-after-rebuild.txt`): every holds, repair, ledger, governance and audit flag is false.

## 5. Phase 2B-1 review follow-ups

- (a) Single-writer scanner (`tests/Unit/Architecture/HoldSingleWriterTest.php`): new patterns for `WalletHold::<builder>(...)...->update|delete|forceDelete|increment|decrement|upsert|insert|save`, relation writes (`->holds()|walletHolds()|balanceHolds()...->create|update|delete...`), `DB::table('balance_holds')` and `HoldStore::wallet()` chains across lines and closures (closure-collapsed second pass), and builders assigned to a variable that is later written. Self-test: 18 write samples that must match, 8 read samples taken from current `app/` read shapes that must not. The five-entry allow-list is unchanged and asserted explicitly. The full `app/` scan is clean.
- (b) New `tests/Feature/Phase2b2/GuestHoldIsolationTest.php` (4 tests) with every hold flag on: guest orders (create, read, cancel, deposit detected and confirmed), legacy guest exchange (create, show, proof, admin approve and complete of a `user_id NULL` request), guest reconciliation, and `HoldService` refusing `guest_exchange`. It asserts zero wallet-kind `balance_holds` rows and zero `wallet_holds` rows for guest references and unchanged wallet, hold and transaction counts. Existing guard tests were not edited.
- (c) The 129 PHPUnit notices: an inventory run with `--display-phpunit-notices` (`step3-notices-inventory-full.txt`) showed one kind only, "No expectations were configured for the mock object for <class>" (PHPUnit 12.5 on `createMock()` objects used as stubs): `ProviderAdapterFactory` 101, `BlockchainScannerManager` 30, `OutboxPublisherService` 1, created in 9 pre-existing files (guest live-provider stubs, blockchain webhook tests, router and quote tests, outbox relay test). None of the creating or reporting files is in the Phase 2 program's diff, so 0 notices come from this program and none was changed (most sit in protected guest test infrastructure). The new `GuestHoldIsolationTest` uses the guest stub helper and carries `#[AllowMockObjectsWithoutExpectations]` instead of editing the helper. Notice count in this step's completed full run (attempt 3): 129 PHPUnit notices (129 tests, 132 notices), the same as the baseline and with the same per-class split. None comes from a Phase 2B-2 file.
- (d) Stale operator messages: `fintech:withdrawal-holds-rollback-check` and `ManualHoldReleaseService` now point an approved withdrawal with an active hold at the repair procedure (`fintech:withdrawal-holds-repair` dry-run, then a `HOLD_REPAIR` maker-checker approval; runbook section 8). The error code `requires_finance_investigation` is unchanged (stable API value, OD-B2-10).
- OD-12: migration semantics unchanged. `WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md` section 4 item 6 states that `fintech:migration-rollback-preflight` is mandatory before any rollback and that rollbacks must be single-step (`--step=1`, preflight before each step) whenever the preflight reports `PARTIAL ROLLBACK RISK`.

## 6. Tests (all executed in step 4, strictly sequential, one at a time)

PHPUnit 12.5.34, test DB `paymentexchange_test` (forced by `phpunit.xml`). No run overlapped another. The targeted runs used PHP 8.4.26; the completed full-suite run used PHP 8.4.28 on a rebuilt app image (see run hygiene).

Run hygiene, reported as it happened (three full-suite attempts, one completed):
1. Attempt 1 (started 2026-12-12T00:02Z) stopped writing output at 00:19Z at about test 1150 of 1830, with no failure shown up to that point. At 01:32Z the Docker Desktop engine answered every API call with "500 Internal Server Error". Discarded, kept as `step4-INTERRUPTED-full-suite-docker-engine-500.txt`. After the owner restarted Docker Desktop, the test DB had no pending migrations and no leftover rows (`step4-testdb-precheck-after-restart.txt`).
2. Attempt 2 (started 01:46Z) stopped writing output at 02:03Z at test 901 of 1830. The last progress character was `E`, but PHPUnit never printed its summary, so the error details do not exist. The containers were later recreated: the app container at 06:59:48Z from an image built at 06:59:23Z (PHP 8.4.28, `sockets` loaded, so it was built from the uncommitted working-tree `Dockerfile`), and Postgres restarted at 07:00Z. Discarded, kept as `step4-INTERRUPTED-full-suite-run2.txt`.
   - By execution order (`step4-list-tests-full-order.txt`), test 901 is `Tests\Feature\Governance\PermissionChangeListenerTest::test_role_level_permission_changes_do_not_write_user_history`. That test passed in this step's governance run (153 passed) and in attempt 3, and attempt 3 had no `E` anywhere. The most likely cause is the environment failing (database or engine going away) at that moment, not a code defect. This is an inference: the error text was never written.
3. Before attempt 3, `paymentexchange_test` did not exist any more (`SQLSTATE[08006] database "paymentexchange_test" does not exist`; only `paymentexchange`, `postgres` and the templates were present). I recreated the test DB only, with `CREATE DATABASE paymentexchange_test OWNER dbuser` followed by `php artisan migrate:fresh --force` (APP_ENV=testing, the repo's normal reset). Result: 116 migrations, no pending migrations, zero rows in users, wallets, balance_holds, wallet_holds, withdraw_requests, exchange_requests, reconciliation_cases, orders, outbox_events and currencies (`step4-testdb-recreate-before-run3.txt`). The dev DB was not touched.
4. Attempt 3 (started 11:38:48Z, finished 12:21:09Z, 41:59) completed with nothing else running. It is the only full-suite result in this report: `step4-full-suite-run3.txt`, plus a per-test event log `step4-full-suite-run3-events.txt` (0 `Test Errored`, 0 `Test Failed` events).

All targeted runs in the table below completed before the first engine crash.

| Run | Result | File |
|---|---|---|
| `--group phase2b2 --list-tests` | 62 tests selected (concurrency directory is excluded from the default suite; run by path below) | `step4-list-tests-phase2b2.txt` |
| `--group phase2b2` | OK, 62 tests, 830 assertions, 0 notices | `step4-group-phase2b2.txt` |
| `--group withdrawal-holds` | OK, 78 tests, 724 assertions | `step4-group-withdrawal-holds.txt` |
| `--group phase2b1` | OK, 83 tests, 669 assertions | `step4-group-phase2b1.txt` |
| FE-M04 hold tests (`tests/Unit/Fintech`, `tests/Feature/Fintech`) | OK, 224 tests, 950 assertions | `step4-fe-m04.txt` |
| Governance, hotfix, bulk (`tests/Feature/Governance`, `tests/Feature/Hotfix`, `tests/Unit/Governance`) | OK, 153 tests, 1851 assertions | `step4-governance-hotfix-bulk.txt` |
| `tests/Feature/Ledger/Concurrency` (whole directory, by path) | OK, 51 tests, 1058 assertions | `step4-concurrency-all.txt` |
| `Phase2b2ConcurrencyTest` with testdox (before Pint) | OK, 5 tests, 103 assertions | `step4-concurrency-phase2b2-testdox.txt` |
| `Phase2b2ConcurrencyTest` with testdox (after Pint on the test and worker) | OK, 5 tests, 103 assertions | `step4-concurrency-phase2b2-after-pint.txt` |
| `--group guest-exchange-regression` | OK, 97 tests (96 passed, 1 skipped), 810 assertions, 53 pre-existing notices | `step4-group-guest-exchange-regression.txt` |
| `--group guest-reconciliation` | OK, 44 tests, 180 assertions, 1 pre-existing notice | `step4-group-guest-reconciliation.txt` |
| `--group guest-manual-review-ops` | OK, 59 tests, 1020 assertions, 5 pre-existing notices | `step4-group-guest-manual-review-ops.txt` |
| Guards: `tests/Unit/Architecture`, GuestNoRegistrationNoKyc, GuestWalletHardeningIsolation, GuestGovernanceIsolation, GuestReconciliationGuards, Ledger/GuestRegression, LedgerGates, WithdrawalHoldGuards, EnsureUserIsAdmin, Phase2b2/GuestHoldIsolation | OK, 94 tests (93 passed, 1 skipped), 572 assertions, 10 pre-existing notices | `step4-guards.txt` |
| Monitoring, Compliance, Investigation, Audit, Unit/Reconciliation | OK, 216 tests, 4472 assertions, 15 pre-existing notices | `step4-recon-monitoring-compliance-investigation.txt` |
| `--filter Reconcil` | OK, 218 tests (217 passed, 1 skipped), 942 assertions, 1 pre-existing notice | `step4-filter-reconcil.txt` |
| **Full backend suite** (`vendor/bin/phpunit --display-phpunit-notices`, attempt 3, the only completed attempt) | **OK, but there were issues: 1830 tests, 1824 passed, 6 skipped, 0 failed, 0 errors, 16132 assertions, 129 PHPUnit notices (129 tests triggered 132 notices)**, exit 0, 41:59 | `step4-full-suite-run3.txt` |

Counts vs baseline (2B-1 full run: 1767 tests, 1761 passed, 6 skipped, 0 failed, 15292 assertions, 129 notices):
- Tests +63 (1830 vs 1767): the 62 `phase2b2` tests in the default suite, plus 1 test added in 2B-1 step 4 after its full-suite run (the preflight fix test; the 2B-1 report says its full suite was not rerun). The 5 `Phase2b2ConcurrencyTest` tests are in `tests/Feature/Ledger/Concurrency`, which `phpunit.xml` excludes from the default suite; they were run by path above.
- Passed +63 (1824 vs 1761). Skipped 6, unchanged. Failed 0, unchanged.
- Assertions +840 (16132 vs 15292).
- PHPUnit notices: 129, unchanged (129 tests, 132 notices). All are "No expectations were configured for the mock object for ...": `App\Exchange\ProviderAdapterFactory` 101, `App\Services\Blockchain\BlockchainScannerManager` 30, `App\Services\OutboxPublisherService` 1. That is the same split as the step 3 inventory. No Phase 2B-2 test file appears in the notice list.

Existing tests changed (intended semantic changes only):
- `WithdrawalHoldLifecycleTest::test_wallet_resource_gains_available_and_reserved_only_while_holds_are_on` renamed to `test_wallet_resource_reports_reserved_funds_only_while_holds_are_on`. The holds-off part asserted the keys were absent; it now asserts `reserved_balance = 0.00000000` and `available_balance = total_balance = balance` (O5: keys always present).
- `FlagOffCharacterizationTest::test_wallet_resource_json_is_identical_when_holds_are_off`: the exact key list has the three standardized keys appended after the unchanged existing keys, with values asserted.
- `WithdrawalHoldCommandsTest::test_orphan_command_detects_each_defect_and_never_corrects`: exit 0 -> 1 for `detect-orphan-holds` with suspects present (OD-B2-6).
- `HoldSingleWriterTest`: scanner extended and two methods added (follow-up a); existing tests and allow-list unchanged.
- No existing test asserted exit 0 for a skipped required check.

Static checks:
- Pint `--test` on the 13 PHP files added since base: first run FAILED on 2 test-support files edited after the step 3 Pint run (`Phase2b2ConcurrencyTest.php`: fully qualified class name; `phase2b2_worker.php`: import order) (`step4-pint-test-new-files.txt`). Pint was applied to those 2 new files only (`step4-pint-apply-fix.txt`); the rerun of `--test` on all 13 passed (`step4-pint-test-after-fix.txt`), and the concurrency test was rerun after the change (5 passed). Existing files were not reformatted.
- PHPStan is not configured in this repository (no `phpstan.neon`, no Larastan dependency). It was not run.
- Migrations: none in this phase. No file under `database/` changed, so there is no pretend/migrate/preflight/rollback evidence to produce.
- Frontend: no file under `frontend/` changed, so Jest and tsc were not required and were not run.

## 7. Diff review vs base (`git diff --name-only 25889aa..HEAD`, `step4-diff-review.txt`)

72 files changed through `393ce65` (6402 insertions, 86 deletions), plus this step's commit. Production files and justification:

| File | Justification |
|---|---|
| `app/Services/WalletLedgerService.php` | `record()`: guard call for negative amounts after the existing checks; new `debitConsumingHold()` (O2, exemptions a/b) |
| `app/Services/Fintech/AvailableBalanceGuard.php` (new) | the single spending check (O2) |
| `app/Exceptions/Fintech/InsufficientAvailableBalanceException.php` (new) | stable code, fixed message, decimal figures, no PII |
| `app/Services/Fintech/WalletBalanceReader.php` | `reserved()`, `operationalView()`, `operationalViews()`; `getBalance()` unchanged |
| `app/Http/Controllers/Api/Admin/WalletController.php` | one extra catch: 422 `{message, code}` for D1 |
| `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` | D4 pre-check and response mapping, D5 via `debitConsumingHold`; withdrawal statuses and transitions unchanged |
| `app/Services/Fintech/RepairWithdrawalHold.php` | D6: one call switched to `debitConsumingHold` |
| `app/Services/Fintech/ManualHoldReleaseService.php` | message text and docblock (follow-up d); error code unchanged |
| `app/Http/Resources/Concerns/PresentsWalletBalances.php` (new) | the one balance presenter (O5) |
| `app/Http/Resources/WalletResource.php` | existing keys unchanged; three standardized keys appended |
| `app/Http/Controllers/Api/WalletWithdrawalController.php` | `getCurrencies()` only: fix 5 option (ii) |
| `app/Services/Fintech/WalletLedgerComparator.php` (new), `app/Console/Commands/Fintech/WalletLedgerCompareCommand.php` (new) | O5 comparison |
| `config/outbox_schemas.php` | `wallet.ledger_drift_detected` v1.0 (additive) |
| `app/Console/Concerns/ReportsCheckOutcome.php` (new) | fix 4 convention |
| `app/Console/Commands/Fintech/{WalletIntegrityCheck, DetectOrphanHolds, WithdrawalHoldsRollbackCheck, MigrationRollbackPreflight, ExpireHolds, Reconcile}Command.php` | fix 4 outcomes and `--allow-skip`; rollback-check message (follow-up d) |
| `routes/console.php` | `fintech:expire-holds` scheduled with `--allow-skip` (OD-B2-9) |

Files committed in step 4, all by explicit path, with no production code among them:
- `tests/Feature/Ledger/Concurrency/Phase2b2ConcurrencyTest.php` and `tests/Support/phase2b2_worker.php`: Pint style fixes only (an import in place of a fully qualified name, and import order). Both are new files in this phase, and they were rerun after the change (5 passed).
- `docs/fintech/WITHDRAWAL_HOLDS_ACTIVATION_RUNBOOK.md`: precondition 1 now references the 2B-2 decisions. Section 6 no longer says the balance keys appear only while holds are on, and it describes the `INSUFFICIENT_AVAILABLE_BALANCE` refusal.
- `docs/fintech/FINTECH_IMPLEMENTATION_ROADMAP.md`: Phase 2B-2 status entry.
- This report, plus the raw outputs and `run.ps1` under `.agents/tasks/fintech-m00/phase2b2-runs/`.
- The OpenAPI file and `API_BALANCE_FIELDS.md` were already complete from step 2 and needed no change in this step.

Not committed: the unrelated `Dockerfile` working-tree change (section 10), and the five untracked files that predate this workflow (`phase2b1-runs/migration-demo-state.json`, `review-phase2*.json/md`).

Violation check: the only changed paths matching guest, provider, quote, pricing, order, deposit, exchange, `.env`, `docker-compose`, `phpunit.xml`, `config/fintech.php`, migrations or frontend are raw test-output files under `phase2b2-runs/` and the new test `tests/Feature/Phase2b2/GuestHoldIsolationTest.php`. No production violation; nothing needed fixing. `ExchangeService.php`, both `ExchangeRequestController`s, every guest file, providers, quotes, pricing, orders and deposits have an empty diff. The added config and route lines are the outbox schema entry and the `--allow-skip` schedule argument; no flag is set to true anywhere.

Exchange code: the registered-user exchange guard is not an edit to exchange code. D2 (`ExchangeService.php:71`) and D3 (`:174`) already call `WalletLedgerService::debit()`, which reaches `record()`; the only new lines on that path are the guard block in `record()`:
- `if (bccomp($amount, '0', 8) < 0)`: only debits are checked; credits (refunds, completion credits, deposits) never are.
- `app(AvailableBalanceGuard::class)->assertCanDebit($locked, $amount, $consumesHoldId, $type)`: runs on the already locked wallet row, returns immediately while holds are off, throws `InsufficientAvailableBalanceException` (an `InvalidArgumentException`) when the debit exceeds available. The existing exchange catches return it as 422 `{message}` and the surrounding `DB::transaction` rolls back, which is the same end state as today's "Insufficient wallet balance." path (tested for D2 and D3).
- `consumes_hold_id` is only set by `debitConsumingHold()`, which exchange code never calls.

No order or exchange state machine changed: exchange request statuses, transitions and the guest `user_id NULL` branch are untouched.

## 8. Concurrency evidence (real parallel PHP processes)

`tests/Feature/Ledger/Concurrency/Phase2b2ConcurrencyTest.php` with worker `tests/Support/phase2b2_worker.php` (separate processes, separate DB connections, committed data). Run in step 4 three times: inside the whole directory (51 passed) and twice by file with testdox (5 passed each, before and after Pint).

| Test | Setup | Asserted |
|---|---|---|
| two debits racing on reserved funds never both pass | total 100, hold-backed withdrawal reserves 60 (available 40); three parallel debits of 30 (two admin adjusts, one exchange sell) | exactly one succeeds, two refused by the guard (adjusts carry `INSUFFICIENT_AVAILABLE_BALANCE`); balance 70; one wallet transaction; reserved still 60; available 10, never negative |
| admin adjust racing withdrawal submit has exactly one winner | total 100; adjust -60 vs submit 60 | either adjust wins (balance 40, submit 422 "Insufficient balance", no withdrawal) or submit wins (hold 60, adjust refused with the code, balance 100); available is 40 either way |
| exchange debit racing withdrawal settle, both fit | settle of a hold-backed withdrawal vs an exchange debit that fits in available | both succeed; balance 0; one withdrawal debit, one exchange debit; hold SETTLED with one `hold.settled` event; reserved 0, available 0 |
| exchange debit racing withdrawal settle, does not fit | exchange debit 41 vs settle leaving 40 | settle always succeeds; exchange refused 422 (guard message before the settle commits, total check after); balance 40; no exchange debit or request; hold SETTLED |
| parallel ledger compare runs open exactly one drift case | three parallel compare processes on one drifting wallet | section 3 |

The four debit tests end with `assertConsistent()` (no negative available, holds and transactions consistent).

## 9. Behavior change (holds off vs holds on)

| Area | Holds OFF (default, today) | Holds ON (not enabled anywhere) |
|---|---|---|
| D1 admin negative adjust | unchanged; no hold query | refused 422 `{message, code: INSUFFICIENT_AVAILABLE_BALANCE}` when debit > available |
| D2 exchange sell create | unchanged | refused 422 `{message}` (existing shape), rolled back, no exchange row |
| D3 exchange buy complete | unchanged | refused 422 `{message}`, rolled back, request stays `approved` |
| D4 legacy withdrawal approve | unchanged | single: 422 `{message, errors.amount, code}`; bulk: item `failed / INSUFFICIENT_AVAILABLE_BALANCE` |
| D5 hold-backed approve, D6 repair A | refused earlier as today (`HOLD_SERVICE_DISABLED`; repair needs holds on) | exempt, consumes its own hold |
| Wallet APIs | three keys added; `available = total = balance`, `reserved = 0.00000000` | `available = total - reserved` |
| `withdrawal/currencies` `available_balance` | byte-identical to the old value | total - reserved; `legacy_total_balance` keeps the old value |
| Required checks with features off | exit 3 SKIPPED instead of 0 | run and exit 0/1 |
| `fintech:wallet-ledger-compare` | ledger off: SKIPPED exit 3 | (depends on `fintech.ledger.enabled`, not on holds) |

## 10. Remaining risks

- D3 does not lock the `exchange_requests` row (pre-existing double-complete race). The exchange state machine is out of scope and unchanged.
- `WalletBalanceReader::getBalance()` (used by the Phase 2 hold checks) sums every user-owned ledger account when the ledger is on and would double count if both engines held an account for one wallet. The comparison reports such wallets as `ambiguous_ledger_mapping`.
- With holds on, a legacy (pre-activation) pending withdrawal can be refused at approval when newer holds reserve the funds (OD-B2-1). Draining the pending queue before activation avoids it.
- (Added in Phase 2B-3, review follow-up C1.) With the holds master switch (`fintech.wallet.holds_enabled`) off, the guard returns before any query, so leftover active holds are ignored: an admin negative adjustment or a registered-user exchange debit can spend funds that are still reserved for a pending withdrawal if the drain was skipped. Mitigation: the runbook (section 4 step 3) makes `fintech:withdrawal-holds-rollback-check` exit 0 a hard precondition for turning the master switch off, and the status and rollback-check commands log `fintech.holds.active_while_disabled` for the Grafana alert. There is no code-level block on turning the switch off.
- Clients that read `withdrawal/currencies` `available_balance` as "total" will see smaller numbers once holds are on (intended meaning; `legacy_total_balance` and `total_balance` exist).
- The ledger comparison cannot run until `fintech.ledger.enabled` is on; until then it reports SKIPPED, so it gives no assurance today.
- `fintech.audit.enabled` is false; O6 audit coverage is not verified.
- Governance enforcement is off and the governance gaps (fix 2) and independent security review remain open from Phase 2.
- The 132 PHPUnit mock notices remain (pre-existing test code, mostly protected guest test infrastructure).
- Static analysis is limited to Pint and the project's architecture scanners; PHPStan is not configured.
- Environment risk for long runs: the local Docker Desktop has 4 GB RAM and 4 CPUs. Two of the three full-suite attempts in this step were lost mid-run: the engine crashed in attempt 1, and the stack was recreated during attempt 2, after which `paymentexchange_test` no longer existed. One full run takes about 42 minutes. Long verification runs on this machine can be lost, so release-candidate evidence should come from a staging or CI runner with more memory.
- Environment drift: the completed full run used a rebuilt app image (PHP 8.4.28 with `sockets`) built from an uncommitted `Dockerfile`. The targeted runs used the earlier image (PHP 8.4.26). The results agree, but the two sets of evidence come from different images.
- Unrelated working-tree change: `Dockerfile` is modified in the working tree. The change adds the PHP `sockets` extension and replaces `npm run build` with `npx next build --no-lint`. It is not part of this task and was not staged, committed, reverted or edited.
- Historical reports (`PHASE2-WITHDRAWAL-HOLDS-REPORT.md`, `PHASE2-ACCEPTANCE-SUMMARY.md`, `PHASE2-SECURITY-REVIEW.md`) still describe O2 and the withdrawal-currencies name clash as open; they were not rewritten. This report supersedes them on those points.

## 11. Owner decisions

| ID | Decision | Default taken in this phase |
|---|---|---|
| OD-B2-1 | Legacy (non-hold) withdrawal approvals guarded against available while holds are on | guarded |
| OD-B2-2 | Admin override to spend reserved funds | none; refusal only. A future audited path would be a maker-checker approval type that first releases the specific hold through `HoldService` |
| OD-B2-3 | Balance string scale | 8 (storage scale) for every currency |
| OD-B2-4 | Fix 5 strategy | option (ii): corrected in place, `legacy_total_balance` added and deprecated |
| OD-B2-5 | Ledger compare cadence | not scheduled; recommended hourly and after the 01:00 reconcile once the ledger is on |
| OD-B2-6 | `detect-orphan-holds` exit 1 when suspects are found | applied |
| OD-B2-7 | Guest reconciliation/SLA commands keep their skip exit codes | unchanged (Guest Exchange protection) |
| OD-B2-8 | `withdrawal-holds-repair` keeps SKIPPED = 6 | kept |
| OD-B2-9 | Scheduled `fintech:expire-holds` runs with `--allow-skip` | applied |
| OD-B2-10 | Manual release keeps code `requires_finance_investigation` with the new message | applied |
| OD-B2-11 | Exchange endpoints return the refusal in their existing `{message}` shape without a `code` key | applied (adding one would mean editing exchange controllers) |
| OD-B2-12 | Client migration for balance fields | `legacy_total_balance` removal not before 90 days after production holds activation, as a separate approved change |
| OD-12 | Partial multi-step rollback | unchanged migration semantics; runbook mandates the preflight and `--step=1` on `PARTIAL ROLLBACK RISK` |

Production activation gates still open (owner message of Phase 2): canary wallet proposal, monitoring dashboards and alerts, tested emergency stop, staging rollback drill, independent security review, independent ledger review, finance sign-off, complete active-hold recovery procedure, `FINTECH_AUDIT_ENABLED` decision and audit verification (O6).

All flags are OFF. Governance enforce is false. The ledger is not authoritative. Guest Exchange is untouched. Production activation is NOT approved.
