# Phase 2B-2 step 2 (guard-and-balances): implementation notes for the step 4 report

Design items implemented: 1 (O2 spending guard) and 2 (O5 balance fields, fix 5). Items 3-5 are step 3.

## Production files changed

| File | Change | Justification |
|---|---|---|
| `app/Services/Fintech/AvailableBalanceGuard.php` (new) | single spending check; `shortfall()`, `assertCanDebit()`, own-hold verification | design 1.2, 1.3 |
| `app/Exceptions/Fintech/InsufficientAvailableBalanceException.php` (new) | extends `InvalidArgumentException`, `CODE = INSUFFICIENT_AVAILABLE_BALANCE`, fixed message, decimal figures | design 1.2 |
| `app/Services/WalletLedgerService.php` | `record()` calls the guard for negative amounts after the existing negative-total and frozen checks; new `debitConsumingHold()` | design 1.2, 1.3 (a)(b) |
| `app/Services/Fintech/WalletBalanceReader.php` | new `reserved()`, `operationalView()`, `operationalViews()`; `getBalance()` unchanged | design 1.2, 2.2 |
| `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` | D4 pre-check (legacy population, holds on) -> `failed/INSUFFICIENT_AVAILABLE_BALANCE`; single approve maps it to 422 `{message, errors.amount, code}`; D5 uses `debitConsumingHold` | design 1.3 (a), 1.4 |
| `app/Services/Fintech/RepairWithdrawalHold.php` | branch A uses `debitConsumingHold` (one call changed) | design 1.3 (b) |
| `app/Http/Controllers/Api/Admin/WalletController.php` | extra `catch (InsufficientAvailableBalanceException)` -> 422 `{message, code}` | design 1.4 D1 |
| `app/Http/Resources/Concerns/PresentsWalletBalances.php` (new) | the one presenter of the three standardized keys | design 2.2 |
| `app/Http/Resources/WalletResource.php` | existing keys unchanged; always appends `total_balance`, `reserved_balance`, `available_balance` (operational total) | design 2.2 |
| `app/Http/Controllers/Api/WalletWithdrawalController.php` | `getCurrencies()` only: option (ii) | design 2.3 |

NOT changed (verified by `git diff --name-only`): `ExchangeService.php`, both `ExchangeRequestController`s, every guest file, providers, quotes, pricing, orders, deposits, `config/*`, `.env*`, `phpunit.xml`, `docker-compose.yml`, migrations, frontend.

The registered-user exchange debits (D2 `ExchangeService.php:71`, D3 `:174`) reach the guard only through the shared `WalletLedgerService::record()`; no exchange file was edited. D2 is `createForUser(User)`; D3 is inside `if ($request->user_id)`. No guest-shared code path needed a change, so the brief's STOP condition did not apply.

## Deviations from the design text (documented)

- Design 2.2 says the batch `operationalViews()` is used "by index endpoints and withdrawal-currencies". It is used by withdrawal-currencies (one grouped `balance_holds` query, tested). `WalletResource` (user/admin index and show) uses the per-wallet `operationalView()` with the model's balance: zero queries with holds off (unchanged from today), one reserved query per wallet with holds on (the same count as the Phase 2 `WalletResource`, which called `getBalance()` per wallet). Feeding a batch view into `JsonResource::collection()` would need shared state in the resource; not done.
- `debitConsumingHold()` verifies the hold only while `fintech.wallet.holds_enabled` is true (the guard is a no-op otherwise). With holds off the hold-backed paths are already refused before the debit (`approveFailure` returns `HOLD_SERVICE_DISABLED`; repair `fullSettle` requires holds on), and no exemption is granted because no available check exists.

## Existing tests changed (intended semantic change, O5)

- `tests/Feature/WithdrawalHolds/WithdrawalHoldLifecycleTest.php`: `test_wallet_resource_gains_available_and_reserved_only_while_holds_are_on` renamed to `test_wallet_resource_reports_reserved_funds_only_while_holds_are_on`; the holds-off part asserted the keys were ABSENT, now asserts `reserved_balance = 0.00000000` and `available_balance = total_balance = balance`.
- `tests/Feature/WithdrawalHolds/FlagOffCharacterizationTest.php::test_wallet_resource_json_is_identical_when_holds_are_off`: the exact key list now has the three standardized keys appended after the unchanged existing keys (same order), with values asserted (`balance` unchanged).

## Behavior change table (holds off vs on)

| Path | Holds OFF (default) | Holds ON |
|---|---|---|
| D1 admin negative adjust | unchanged (total check only, no hold query) | refused 422 `{message, code}` when debit > available |
| D2 exchange sell create | unchanged | refused 422 `{message}` (existing shape), rolled back, no exchange row |
| D3 exchange buy complete | unchanged | refused 422 `{message}`, rolled back, request stays `approved` |
| D4 legacy withdrawal approve | unchanged | refused 422 `{message, errors.amount, code}`; bulk item `failed/INSUFFICIENT_AVAILABLE_BALANCE` |
| D5 hold-backed approve, D6 repair A | n/a (refused earlier as today) | exempt: consumes its own hold, compared against total |
| Wallet APIs | three keys added; `available = total = balance`, `reserved = 0` | `available = total - reserved` |
| withdrawal-currencies `available_balance` | byte-identical to the old value | total - reserved (smaller where reserved); `legacy_total_balance` = old value |

## Test runs in this step (executed, sequential; raw outputs in this directory)

| Run | File | Result |
|---|---|---|
| `--group phase2b2 --list-tests` | `step2-list-tests-phase2b2.txt` | 32 tests selected (the concurrency directory is excluded from the default testsuite by `phpunit.xml`; run by path) |
| `--group phase2b2` | `step2-group-phase2b2.txt` | 32 passed (576 assertions) |
| `tests/Feature/Ledger/Concurrency/Phase2b2ConcurrencyTest.php` | `step2-concurrency-phase2b2.txt` | 4 passed (83 assertions) |
| `--group withdrawal-holds` | `step2-group-withdrawal-holds.txt` | 78 passed (724 assertions) |
| `--group phase2b1` | `step2-group-phase2b1.txt` | 81 passed (632 assertions) |
| `tests/Feature/Fintech tests/Unit/Fintech tests/Unit/Architecture tests/Feature/Admin/WalletHoldsTest.php` | `step2-fintech-architecture.txt` | 262 passed (1122 assertions) |
| `tests/Feature/Governance tests/Feature/Hotfix tests/Feature/Admin` + exchange/referral tests + `tests/Feature/Ledger --exclude-group ledger-concurrency` | `step2-governance-hotfix-exchange.txt` | 303 passed, 4 skipped (2852 assertions) |
| `--group guest-exchange-regression` | `step2-group-guest-exchange-regression.txt` | 96 passed, 1 skipped (810 assertions) |
| `--group guest-reconciliation` | `step2-group-guest-reconciliation.txt` | 44 passed (180 assertions) |
| `--group guest-manual-review-ops` | `step2-group-guest-manual-review-ops.txt` | 59 passed (1020 assertions) |
| `tests/Feature/Ledger/Concurrency` (whole directory, by path) | `step2-concurrency-all.txt` | 50 passed (1031 assertions) |

Pint `--test` on the 7 new PHP files: PASS (Pint applied only to new files). Frontend not changed, so Jest/tsc not run. The full backend suite is step 4.
A post-run check of the test database found 0 leftover concurrency fixtures (users `whc-%`, tagged currencies, exchange_requests).
