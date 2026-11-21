# Money and Precision (FE-M01)

Status: implemented as additive code, **not wired into any live path**. Every policy below marked PROPOSED needs written owner approval (roadmap Q4) before it changes existing behaviour. Sources: `.agents/tasks/fintech-m00/m01-baseline.md`, `m01-impl-money.md`, and the files under `app/Domain/Money/` read on this date. Anything not confirmed in code is marked NEEDS_VERIFICATION.

## 1. Scope and constraints

- Add-only. No existing API contract, response field, controller, service or Guest Exchange file was changed. `FeeCalculator`, `QuoteService`, `ExchangeRateService`, `ExchangeCalculateController` and others still use their current arithmetic (float and bc math, see baseline section 4). Adoption is a later, owner-approved step.
- Guest Exchange is protected. It is neither modified nor extended by this work.
- No new package. The arithmetic engine is `brick/math` `BigDecimal` (already installed, as the core of `brick/money` 0.14.2).

## 2. Money model (`app/Domain/Money/`)

| Class | Role |
|---|---|
| `AssetId` | Canonical `asset_key` plus registry decimals (0..36). Two `AssetId`s are the same asset only if key and decimals both match. |
| `Money` | Immutable amount bound to an `AssetId`. Operations: `of`, `ofMinorUnits`, `ofExact`, `zero`, `fromArray`, `add`, `subtract`, `multiply`, `divide`, `convertTo`, `round`, `roundWith`, `allocate`, comparisons, sign checks, `toString`, `toExactString`, `toMinorUnits`, `toArray`, `jsonSerialize`. |
| `DecimalString` | Strict parser, validator and formatter for decimal strings. |
| `RoundingMode`, `RoundingPolicy`, `RoundingAdjustment`, `RoundingResult` | Rounding choice, resolver and recorded residual. |
| `Fx\{Direction, Rate, CustomerQuote, RateSnapshotRecorder}` | Rate, customer quote and snapshot recorder. |

Rules enforced in code:
- **No floats.** Every input must be a PHP string. Floats, ints, bool and null are rejected. A unit test greps the new sources for float casts and `number_format`.
- **Same asset only.** `add`, `subtract` and comparisons throw `AssetMismatchException` for a different `asset_key`, and also for the same key with different decimals. USDT on two networks therefore cannot be combined (INV-ASSET-2, AT-M01-09).
- **Rounded vs intermediate.** `of()`, `round()` and `allocate()` return amounts at scale = asset decimals. `multiply`, `divide` and `convertTo` keep full precision and return an intermediate amount. Only a rounded amount can be serialized (`toString`, `toArray`, `toMinorUnits`). An intermediate amount throws, so un-rounded values cannot leak into an API.
- **Large values.** Tested above `PHP_INT_MAX` and with 30+ digits, and with 6 and 18 decimal tokens.

## 3. Rounding policies

All values here are **PROPOSED, pending owner approval (Q4)**. Config lives in `config/fintech.php` and is read only by `RoundingPolicy::fromConfig`; no existing code reads it.

| Policy | Definition | Status |
|---|---|---|
| FLOOR (default) | Round toward negative infinity. Equals today's truncation for positive values. Differs for negative values (today's behaviour for negatives: NEEDS_VERIFICATION, no existing code uses FLOOR). | PROPOSED default |
| HALF_UP | Nearest, ties away from zero (as defined in `RoundingMode`; exact tie semantics for negatives are covered by the golden tests, NEEDS_VERIFICATION of wording against the enum). | PROPOSED, available by configuration |
| HALF_EVEN | Nearest, ties to even. | PROPOSED, available by configuration |
| CEILING | Round toward positive infinity. | PROPOSED, available by configuration |

Resolution order in `RoundingPolicy::resolve(operation, assetKey)`: `"operation|asset_key"`, then `"operation"`, then the default. Flags:

| Config key | Default | Effect |
|---|---|---|
| `fintech.money.rounding_policies` | `false` | While false, `fromConfig` ignores all overrides and returns the default only. |
| `fintech.money.default_rounding_mode` | `FLOOR` | PROPOSED default mode. |
| `fintech.money.rounding_overrides` | `[]` | Empty until the owner answers Q4. |

Open owner decisions (Q4): the default mode per operation, per-asset overrides, and the recipient of the rounding residual.

## 4. Intermediate precision

- Intermediate results of `multiply`, `divide` and `convertTo` keep full precision. Rounding happens once, at the declared boundary, through `round`/`roundWith`.
- The baseline proposes 18 decimals of intermediate precision (baseline section 6). Whether `divide` applies a fixed scale of 18 or another value: NEEDS_VERIFICATION against `Money::divide`.
- Registry decimals (0..36) are the rounded scale. They come from `asset_networks.decimals` (D-15), see `ASSET_REGISTRY.md`.

## 5. Rounding adjustment records

- `RoundingAdjustment` holds `operation`, `mode`, `exact`, `rounded`, `residual`, with `residual = exact - rounded`. A positive residual means the rounded amount is smaller than the exact one.
- `toArray()` returns `operation, mode, asset_key, exact, rounded, residual` as strings.
- In FE-M01 adjustments are **value objects only**. The `rounding_policies` and `rounding_adjustments` tables were not created (skipped). No ledger posting is made. The residual recipient (a rounding account) is PROPOSED, decided under Q4, and posted in FE-M02.

## 6. FX, quote and rate snapshot

- `Rate`: direction (`BUY`/`SELL`), bid, ask, mid, provider rate, source, observed timestamp.
- `CustomerQuote`: customer rate, spread in basis points, fee, expiry, pricing version, rounding mode and operation, base and quote amounts, and the exact (unrounded) quote amount.
- `RateSnapshotRecorder` writes one row to `rate_snapshots`; it can rehydrate a quote from stored values without a rate lookup. Nothing calls the recorder in production code. Flag `fintech.rate_snapshots.enabled` defaults to `false`.
- Table `rate_snapshots` (migration `2026_11_21_000001`, applied to `paymentexchange_test` only):
  - Stores asset keys and decimals as strings. No foreign key to `currencies`.
  - Amount and rate columns are unconstrained PostgreSQL `numeric`, so the database cannot round silently. The application enforces precision.
  - CHECK constraints: positive rates, `bid <= mid <= ask`, direction in (`BUY`,`SELL`), `expires_at > quoted_at`.
  - A trigger blocks UPDATE and DELETE. `TRUNCATE` is not blocked. PostgreSQL only.
  - Optional unique `idempotency_key`; optional `subject_type`/`subject_id` for a later link.
  - Trailing zeros of stored numerics are not significant after a round trip; comparison is numeric.
- **Not done (blocked, needs owner authorization):** `rate_snapshot_id` columns on `exchange_requests` and `orders` (Guest-linked tables), and wiring the recorder into exchange execution. AT-M01-04 "mandatory per executed exchange after the flag is on" is therefore not met.

## 7. Decimal-string API serialization format (PROPOSED)

Applies to new code and any future endpoint, add-only. **No existing endpoint was changed.** Switching a live response (for example `rate` and `fee_pct` in `ExchangeCalculateController`) would alter an existing contract and needs an explicit owner decision.

Canonical form, enforced by `DecimalString` (pattern `\A-?(0|[1-9][0-9]*)(\.[0-9]+)?\z`):

| Rule | Accepted | Rejected |
|---|---|---|
| Type | PHP string | float, int, bool, null |
| Exponent | none | `1e3`, `1E-8` |
| Sign | optional leading `-` | leading `+` |
| Leading zeros | single `0` only | `007`, `00.5` |
| Whitespace and separators | none | spaces, `1,000.00` |
| Fraction | at least one digit after `.` | `1.`, `.5` |
| Scale | at most the asset decimals | any digit beyond the asset decimals, including trailing zeros |
| Length | at most 60 digits | longer |

Output: `Money::toString()` prints exactly the asset decimals (rounded amounts only). JSON uses strings, never numbers. `toMinorUnits()` returns an integer string. Frontend helper: skipped, not started.

## 8. Tests (see `FE-M01-REPORT.md` for results)

Unit golden tests (every mode at boundaries, positive and negative; allocation; serialization), property-style tests with fixed seeds (300 iterations: `a+b-b=a`, commutativity, split conservation; 200 for FLOOR = truncation), large integers, 6 and 18 decimal tokens, asset mismatch, a 25-case invalid input data set, and database tests for persistence, idempotency, precision, immutability (model and trigger) and CHECK constraints. 115 tests in `tests/Unit/Money` and `tests/Feature/Money`.

## 9. Risks and approvals

- FLOOR differs from truncation for negative numbers. No existing code uses it.
- Unconstrained `numeric` columns accept any scale.
- Immutability trigger is PostgreSQL only.
- Migration timestamp must sort after the latest migration if another branch merges first.
- brick/math runs its pure-PHP calculator (no `gmp`); slower for very large loops.

Approvals required: Q4 (finance owner), choice of `BigDecimal` core vs a strict `Brick\Money\Money` wrapper, approval of the decimal-string standard before any live endpoint changes, approval to add `rate_snapshot_id` to Guest-linked tables and to wire the recorder, and a backup/restore test (start gate 4) before the migration runs on any non-test database.

Rollback: `php artisan migrate:rollback --step=1` on the same database (run with `DB_DATABASE` set explicitly, see `FE-M01-REPORT.md`). Code: delete `app/Domain/Money`, `app/Models/RateSnapshot.php`, `config/fintech.php`, the migration and `tests/*/Money`.
