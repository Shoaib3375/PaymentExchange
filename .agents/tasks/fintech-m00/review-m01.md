# FE-M01 money and canonical asset foundation: additive, shadow-only, not wired

FE-M01 adds an immutable `Money` type with explicit rounding, FX value objects, an insert-only `rate_snapshots` table, and a canonical asset registry (new nullable columns, a read-only resolver, a dry-run backfill command). Nothing in the production code path calls the new classes. The three existing models change only by `$hidden` and casts, so the serialised shape is unchanged. Wiring, FKs on Guest-linked tables, backfill and endpoint validation are blocked or skipped and documented as such.

Watch for: the `rate_snapshots` immutability trigger does not stop TRUNCATE (confirmed, documented in the report). Both migrations ran only on `paymentexchange_test`; start gate 4 (backup/restore test) is unmet (confirmed). AT-M01-03, 04, 06 and 08 are only partly met (confirmed, stated honestly in the roadmap and report).

**Verdict**: APPROVED

## High-level view

The change is shadow-only. The `Money` and `AssetRegistry` code lives under `app/Domain`, uses decimal strings and `brick/math`, and has no float conversion (grep over `app/Domain` found no matches). Rounding values and `config/fintech.php` are marked PROPOSED, and the flags default to off.

Both migrations are additive. Existing columns, rows and balances are untouched. The only constraint on an existing column (`decimals` range) is NOT VALID. Both have a `down()`, and the verification evidence shows rollback of two steps and re-apply on the test database. The pooled USDT is not touched, and the backfill is a command that refuses `--apply`.

Guest Exchange is untouched. No guest-named file or route appears in `git diff`. Nothing is staged. The existing API shape is preserved because the new columns are hidden and not fillable. The test suite shows 559 tests, 511 passed and 48 failed, the same 48 names as the baseline, so 0 new failures.

## Issues (non-blocking)

<details>
<summary>Issues (4)</summary>

1. **TRUNCATE bypasses `rate_snapshots` immutability (confirmed)**: the trigger covers row-level UPDATE and DELETE only. Add a statement-level TRUNCATE trigger or revoke the privilege when the table is wired in.
2. **Migrations not run beyond the test DB (confirmed)**: complete the backup/restore test (start gate 4) before running them anywhere else.
3. **Unrelated modified file (confirmed)**: `agio-investigation/PaymentExchange.code-workspace` is modified by an IDE setting. The owner should decide whether to keep it, and it must not be committed with FE-M01.
4. **FE-M00.1 file count mismatch (possible)**: the report notes a count difference of one (probably `.env.docker`) as NEEDS_VERIFICATION. Resolve it at commit time so `.env.docker` changes are not committed by accident.

</details>

<details>
<summary>Details</summary>

## Acceptance traceability

The evidence file `m01-verification.md` section 5 and the roadmap status table agree on each ID. Partial items name their blocker.

AT-M01-01 passes for Money, and the `bcabs()` move is skipped (location NEEDS_VERIFICATION). AT-M01-02 passes. AT-M01-03 passes at class level, and endpoint application is skipped because it would change existing API contracts. AT-M01-04 passes for table, immutability and rehydration, and "mandatory per exchange" is blocked behind the Guest-table FK authorization. AT-M01-05 and AT-M01-07 pass. AT-M01-06 passes for the decimals source, and the payload-mismatch case is blocked (FE-M06, AT-M06-10). AT-M01-08 passes as tooling with 0 rows on the test DB, and the real-data report is blocked. AT-M01-09 passes at registry and money level, and balance level is FE-M02. AT-M01-10 passes: the Guest subset is 71 passed and the same as baseline.

The skips and blocks do not claim more than the evidence shows. The roadmap states that two FE-M01 acceptance bullets are not met.

## Migration safety

Registry migration: all new columns are nullable or defaulted, partial unique indexes apply only to rows that set the new columns, and the decimals CHECK is NOT VALID, so existing rows are neither scanned nor rejected. The new `required_confirmations` is on `asset_networks`, while the pre-existing one is on `networks`, so there is no collision. The `down()` drops indexes, constraints, FK and columns in reverse order. Data in the new columns is lost on rollback, as documented. The code is PostgreSQL-specific (partial indexes, jsonb, CHECK NOT VALID), as documented. The `rate_snapshots` migration guards trigger creation with a driver check. It uses unconstrained `numeric`, so no digit is rounded.

## API contract

`$hidden` entries on `Currency`, `Network` and `AssetNetwork` keep the serialised output unchanged. This includes `asset_networks.status`, a new column defaulting to 'active' that is hidden. The casts apply only to new columns. A registry test asserts unchanged serialisation. No change under `routes/`.

## Policy decisions

Rounding mode, residual recipient, pooled USDT treatment (Q22) and wrapped/bridged support (Q23) are PROPOSED. Pooled flags and backfill are blocked. The rate snapshot flag defaults off. Nothing is guessed as approved.

## Scope

No FE-M02 or later work is present. The `rounding_policies` and `rounding_adjustments` tables are deliberately skipped. No staged changes (`git diff --cached` is empty).

## Not re-verified

I did not re-run the suite or migrations, as instructed. The evidence is present and internally consistent: 396 + 115 + 48 = 559 tests, and 348 + 163 = 511 passed.

</details>

<details>
<summary>File map</summary>

Modified models: `Currency`, `Network`, `AssetNetwork` (hidden and casts). New: `app/Domain/Money/**`, `app/Domain/Assets/**`, `RateSnapshot` model, `AssetRegistryBackfillPlan` command, `config/fintech.php`, two migrations, tests under `Money` and `Assets`, and `docs/fintech` files. Full diff: `git -C e:\laravel\payments\PaymentExchange diff` and untracked files.

</details>
