# FE-M01 Part A: Money, rounding, FX and rate-snapshot value objects

Scope: additive code, tests and one additive migration. No commit, no staging. No existing application file was modified. Guest Exchange untouched.

## 1. Files created (all untracked, no existing file modified)

| File | Purpose |
|---|---|
| `app/Domain/Money/Money.php` | Immutable amount per asset. `of`, `ofMinorUnits`, `ofExact`, `zero`, `fromArray`, `add`, `subtract`, `multiply`, `divide`, `convertTo`, `round`, `roundWith`, `allocate`, `compareTo/equals/greaterThan/lessThan`, sign checks, `toString`, `toExactString`, `toMinorUnits`, `toArray`, `jsonSerialize` |
| `app/Domain/Money/AssetId.php` | Canonical `asset_key` + registry decimals (0..36). Same asset only if key and decimals match |
| `app/Domain/Money/DecimalString.php` | Strict decimal-string parser/validator and formatter (serialization helper) |
| `app/Domain/Money/RoundingMode.php` | HALF_UP, HALF_EVEN, FLOOR, CEILING |
| `app/Domain/Money/RoundingPolicy.php` | Resolver by operation and asset, default FLOOR, `fromConfig()` ignores overrides while the flag is off |
| `app/Domain/Money/RoundingAdjustment.php`, `RoundingResult.php` | Recorded residual (exact - rounded) |
| `app/Domain/Money/Exceptions/{MoneyException,InvalidAmountException,AssetMismatchException}.php` | Typed errors |
| `app/Domain/Money/Fx/{Direction,Rate,CustomerQuote,RateSnapshotRecorder}.php` | BUY/SELL; bid/ask/mid/provider rate/source/timestamp; customer quote with rate, spread (bps), fee, expiry, pricing version, rounding; insert-only recorder and rehydration from stored values |
| `app/Models/RateSnapshot.php` | Insert-only Eloquent model (update/delete throw) |
| `config/fintech.php` | `money.rounding_policies=false`, `default_rounding_mode=FLOOR`, `rate_snapshots.enabled=false`. All PROPOSED. Nothing reads them yet except `RoundingPolicy::fromConfig` |
| `database/migrations/2026_11_21_000001_create_rate_snapshots_table.php` | New table `rate_snapshots`, `down()` included |
| `tests/Unit/Money/MoneyTest.php`, `FxTest.php`, `tests/Feature/Money/RateSnapshotTest.php` | 115 tests |

## 2. Design decisions

- **Library: brick/math `BigDecimal` (the arithmetic engine of brick/money 0.14.2), not `Brick\Money\Money`.** brick/money keys amounts by an ISO-style `Currency` object and fixed contexts. This domain keys by canonical `asset_key` with registry decimals up to 36, and needs intermediate precision. Wrapping would add a translation layer with no gain. Same installed dependency, no new package. If the owner wants a strict brick/money wrapper, that is a small follow-up.
- **Rounded vs intermediate.** `of()`, `round()`, `allocate()` give scale = asset decimals. `multiply`, `divide`, `convertTo` keep full precision. Only a rounded amount can be serialized (`toString`, `toArray`, `toMinorUnits`); an intermediate one throws, so un-rounded values cannot leak into an API.
- **No floats.** Every input must be a PHP string (floats, ints, null rejected). A test greps the new source for float casts and `number_format`.
- **Decimal-string standard (PROPOSED).** No exponent, no `+`, no leading zeros, no whitespace, digits after the point at most the asset decimals (trailing zeros beyond it are rejected too).
- **Rounding.** FLOOR equals today's truncation for positive values and differs for negatives (rounds toward negative infinity). PROPOSED default, owner decision Q4. Residual sign: exact - rounded.
- **Rate snapshot.** Stores asset keys and decimals as strings, no FK to `currencies`, unconstrained `numeric` columns (Postgres cannot silently round), CHECK constraints (positive rates, bid <= mid <= ask, valid direction, expiry after quote), trigger blocking UPDATE and DELETE, optional unique `idempotency_key`, optional `subject_type/subject_id` for a later link. Trailing zeros of numeric values are not significant after a round trip (compared numerically).

## 3. Not done on purpose (REQUIRES EXPLICIT OWNER AUTHORIZATION or later part)

1. `rate_snapshot_id` FK columns on `exchange_requests` and `orders`: both tables are linked to Guest Exchange (`guest_exchange_id`, guest order columns). The roadmap lists them, but they were not added. The `subject_type/subject_id` pair avoids altering them. Wiring the recorder into execution also needs owner approval (AT-M01-04 "after the flag is on").
2. Adopting `Money` in `FeeCalculator`, `QuoteService` (shared with Guest), controllers, `ExchangeRateService` and others. No existing response contract changed.
3. `rounding_policies` and `rounding_adjustments` tables. Adjustments are value objects only; ledger recipient is Q4.
4. Part B items: registry columns (`asset_key`, `asset_type`, ...), normalisation, S0 audit queries, AT-M01-05 to 08, `bcabs()` move (L-2, so AT-M01-01 is only partly covered), CI float grep across touched money paths.
5. Frontend decimal helper and any API serialization changes in live endpoints.

## 4. Tests run (container `payment-exchange-app`, phpunit forces `paymentexchange_test`)

Migration safety: `db:show` with `DB_DATABASE=paymentexchange_test` printed `paymentexchange_test`. Then `migrate --pretend` (only the new migration pending), `migrate`, `migrate:rollback --step=1`, `migrate` again, all on `paymentexchange_test` only. No other DB was touched. Do not run this migration on any other DB before the backup/restore gate (start gate 4).

| Run | Result |
|---|---|
| `php artisan test tests/Unit/Money tests/Feature/Money` | **115 passed**, 1786 assertions (about 33 s) |
| Guest and ledger subset (`GuestLiveOrderTest\|QuoteOrderFlowTest\|LedgerServiceTest\|QuoteServiceTest`) | **71 passed**, 0 failed (baseline 71) |
| Full suite (`m01-after.xml`) | 511 tests: **463 passed, 48 failed** (baseline 396 tests, 348 passed, 48 failed; 396 + 115 new = 511, 348 + 115 = 463) |
| Failed names vs `m01-baseline-failed-names.txt` | identical set, **0 new failures** |

Test types: unit golden (rounding table at boundaries, positive and negative, all four modes; allocation; serialization), property-style with fixed seeds (300 iterations each: `a+b-b=a`, commutativity, split conservation; 200 for FLOOR = truncation), large integers (30+ digits, above `PHP_INT_MAX`), token decimals (6 and 18), currency mismatch (add, subtract, compare, same key with different decimals), invalid-input data set (25 cases), DB tests for persistence, idempotency, precision, immutability (model and trigger), CHECK constraints.

## 5. Traceability IDs covered

| ID | Coverage |
|---|---|
| AT-M01-01 | Covered for Money: unit and property tests, mismatch rejection, no float. **Not covered:** moving `bcabs()` out of the model (L-2) |
| AT-M01-02 | Covered: every mode at boundary values, residual recorded |
| AT-M01-03 | Partly: strict validator, serialization and a data set of invalid input exist at class level. Not applied to any endpoint ("every money endpoint" is open) |
| AT-M01-04 | Partly: table exists, immutable (model + trigger), stored values rehydrate without a rate lookup. **Not covered:** "mandatory per executed exchange after the flag is on" (no wiring) |
| AT-M01-09 | Unit level only (different asset keys cannot be added, compared or equal). Registry/balance level is part B and M02 |
| AT-M01-05..08, 10 | Not in part A |

## 6. Risks

- `FLOOR` default differs from truncation for negative numbers. No existing code uses it.
- Unconstrained `numeric` columns accept any scale; the application enforces precision.
- `RateSnapshot` immutability trigger is PostgreSQL only; `TRUNCATE` is not blocked.
- Migration timestamp `2026_11_21_000001` must sort after the latest migration. If another branch adds a later one first, rename before merge.
- The pure-PHP brick/math calculator is used (no `gmp`); fine for this size, slower for very large loops.

## 7. Rollback

`php artisan migrate:rollback --step=1` (on the same DB) drops the trigger, function and table; tested on `paymentexchange_test`. Code rollback: delete `app/Domain/Money`, `app/Models/RateSnapshot.php`, `config/fintech.php`, the migration and `tests/*/Money`. Nothing else references them.

## 8. Approvals needed

- Q4: default rounding mode FLOOR, per-asset overrides, residual recipient (finance owner).
- Owner choice: brick/math `BigDecimal` core versus a strict `Brick\Money\Money` wrapper.
- Owner approval to add `rate_snapshot_id` to `exchange_requests` and `orders` (Guest-linked tables), and to wire the recorder into execution.
- Owner approval of the decimal-string API standard before any live endpoint changes.
- Backup/restore test (start gate 4) before the migration runs on any non-test DB.
