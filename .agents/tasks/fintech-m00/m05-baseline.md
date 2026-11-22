# FE-M05 Baseline Snapshot

Recorded before any FE-M05 implementation work begins.

## Branch and HEAD

| Field       | Value                                      |
|-------------|--------------------------------------------|
| Branch      | `fintechEngineeringIntegration`            |
| HEAD commit | `81a3702`                                  |
| Commit msg  | `docs(m04): add fix-iteration-1 summary and update verify log` |

## Test Counts (pre-M05)

Tests run on host PHP 8.4 against `paymentexchange_test` DB (127.0.0.1:5436).
Command: `php artisan test --no-coverage` (env override `DB_HOST=127.0.0.1 DB_PORT=5436`)

| Suite / Group                                      | Passed | Failed |
|----------------------------------------------------|--------|--------|
| Unit: Architecture, Assets, Blockchain×2, Money×2, Example | 191 | 1 |
| Unit: Fintech (HoldService×2, Invariant, WalletBalanceReader) | 0 | 19 |
| Unit: Other (Jurisdiction, Ledger, MultiProvider, Order, ProviderFactory, Quote, Changelly, ChangeNow, SimpleSwap) | 149 | 19 |
| Feature: Assets + Blockchain + Money              | 53  | 0  |
| Feature: Audit                                    | 24  | 0  |
| Feature: Fintech                                  | 0   | 19 |
| Feature: Hotfix + TwoFactor                       | 65  | 0  |
| Feature: Ledger                                   | 96  | 3  |
| Feature: Root (11 files)                          | 79  | 8  |
| **TOTAL**                                         | **657** | **69** |

Total test count: **726** (657 passed, 69 failed)

## Pre-existing Failures (not introduced by M05)

All 69 failures fall into two root-cause categories:

### 1. Architecture guard regression (1 test)
- `Tests\Unit\Architecture\NoDirectBalanceUpdateTest` — `new code does not write ledger tables or balances outside the frozen baseline`
- **Cause:** `app/Services/Fintech/WalletBalanceReader.php` was flagged as a `balance_write` by the scanner but is not in the baseline allowlist.
- This is a pre-M05 finding left by M04 work.

### 2. Missing `username` in raw DB inserts (68 tests)
- Affects all Fintech Unit tests (19) and all Fintech Feature tests (19), plus some root Feature tests (8) and other Unit tests (19) + Ledger (3).
- **Cause:** Test setUp() methods use `DB::table('users')->insertGetId([...])` without supplying `username`, which is NOT NULL. The `UserFactory` correctly provides `username`, but these test classes bypass the factory.
- These failures pre-date M05 and are a baseline defect from M04 test authoring.

## Notes

- The `username` NOT NULL issue must be fixed in M05 as part of test-infrastructure repair (or confirmed pre-existing and tracked).
- DB hostname `db` does not resolve from the host; use `DB_HOST=127.0.0.1 DB_PORT=5436` for all host-side test runs.
- Full suite run time exceeds 30 minutes on host due to connection-timeout accumulation when `DB_HOST=db`; with the override, runs complete in under 10 minutes total across batches.
