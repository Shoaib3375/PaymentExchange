# FE-M01 integration verification (iteration 1)

Run on 2026-11-16 (container clock). No commit, no staging. No code change was needed: all checks passed. Test DB only (`paymentexchange_test`).

## 1. Commands and results

| # | Command | Result |
|---|---|---|
| 1 | `docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan db:show` | `Database: paymentexchange_test` (PostgreSQL 16.15) |
| 2 | `... migrate:status` | `2026_11_21_000001_create_rate_snapshots_table` and `2026_11_21_000002_add_asset_registry_columns` Ran |
| 3 | `... migrate:rollback --step=2` | both `down()` ran DONE (000002 first, then 000001); status showed both Pending |
| 4 | `... migrate` | both `up()` ran DONE; status Ran |
| 5 | `... fintech:assets-backfill-plan` | `Database: paymentexchange_test \| writes: none`; networks 0, collisions 0, failures 0, pooled candidates 0 |
| 6 | `docker exec payment-exchange-app php artisan test --compact --log-junit /tmp/m01-verify.xml` (copied to `m01-verify.xml`) | **559 tests, 511 passed, 48 failed (4 failures + 44 errors), 0 skipped**, 4230 assertions, 357 s |

## 2. Failure comparison against baseline

Failed names (JUnit classname `.` normalised to `\`) compared with `m01-baseline-failed-names.txt` (48 names).
- Baseline failures still failing: **48**.
- **New failures: 0.** Previously failing now passing: 0.
- Count check: baseline 396 tests / 348 passed; plus 115 money and 48 registry tests = 559; 348 + 163 = 511 passed.
- The 44 Hotfix tests and all 163 FE-M01 tests are inside the 511 passing (no failed name belongs to them).

## 3. Seams and static checks

- **Registry to Money:** `ResolvedAsset::assetId()` returns `AssetId::of($assetKey, $decimals)` with registry decimals; `money()` and `moneyFromMinorUnits()` call `Money::of` / `Money::ofMinorUnits`. Covered by registry tests (USDT on two networks is two `AssetId`s; Money of one cannot combine with the other; over-precision rejected). Passing.
- **No float money:** pattern search (`(float)`, `floatval`, `(double)`, `number_format`, `is_float`, `float`) over `app/Domain/**`, `RateSnapshot.php`, `AssetRegistryBackfillPlan.php` matched one docblock comment (`DecimalString.php:14`). A test also greps the new sources.
- **Migrations additive with working `down()`:** both migrations rolled back and re-applied (rows 3 and 4). Registry migration has an existing-data test (down, insert legacy rows, up, down, up; old columns identical). No existing column, index or FK is altered; new constraints are nullable/defaulted/partial (decimals CHECK is NOT VALID).
- **No existing API response change:** `git diff --stat` of the 3 modified models: `AssetNetwork` +15, `Currency` +4, `Network` +3, 22 insertions, 0 deletions (`$hidden`, casts only; not in `$fillable`). No change under `routes/`. A registry test asserts unchanged serialisation.

## 4. Guest Exchange and workspace file

- Every tracked file with "guest" in its path: `git status --short` empty. `git status --short -- routes app/Services/QuoteService.php app/Models/Order.php`: empty. No untracked guest-named files. Guest/ledger subset passes inside the full run (same names as baseline, none failing).
- **`agio-investigation/PaymentExchange.code-workspace` is modified** (`git diff`: adds `"chat.agent.sandbox.enabled": "on"` under `settings`; file timestamp 2026-11-16 03:45, an IDE/agent sandbox setting). It is not touched by any FE-M01 work and not by this step. I did not revert it because it appears to be a tool/user setting, and reverting could undo the user's configuration. Owner to confirm whether to keep or `git checkout` it.

## 5. FE-M01 roadmap acceptance traceability

| ID | Status | Evidence |
|---|---|---|
| AT-M01-01 | passing (Money); `bcabs()` move SKIPPED (location NEEDS_VERIFICATION, touches existing file) | `tests/Unit/Money/MoneyTest.php` |
| AT-M01-02 | passing | rounding golden tests |
| AT-M01-03 | passing at class level; endpoint application SKIPPED (would change existing API) | `DecimalString` tests, 25-case data set |
| AT-M01-04 | passing (table, immutability, rehydration); mandatory-per-exchange BLOCKED (Guest-linked tables, owner approval) | `tests/Feature/Money/RateSnapshotTest.php` |
| AT-M01-05 | passing | `tests/Feature/Assets/AssetRegistryTest.php` |
| AT-M01-06 | passing (decimals source); payload-mismatch case BLOCKED (FE-M06, AT-M06-10) | registry tests |
| AT-M01-07 | passing | `tests/Unit/Assets/ContractAddressTest.php` |
| AT-M01-08 | passing (tooling, test DB 0 rows); real-data report BLOCKED (needs production-like copy) | command run, row 5 |
| AT-M01-09 | passing (unit/registry level); balance level is FE-M02 | registry and money tests |
| AT-M01-10 | passing | Guest subset names not in failed list; no Guest file changed |

## 6. Not verified

CI float grep over existing money paths (existing code still uses floats; out of scope). Performance. Behaviour on non-test DBs (not run, start gate 4 unmet).
