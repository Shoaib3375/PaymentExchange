# FE-M01 Start Gate and Baseline (Step 1)

Date of run: 2026-11-16 (container clock). Scope: start-gate check and baseline only. No feature code, migration, staging or commit was made in this step. Working tree is unchanged from the FE-M00.1 state (same 12 modified files, plus untracked `.agents/tasks/fintech-m00/`, `docs/fintech/`, `tests/Feature/Hotfix/`).

## 1. Verdict

**GATE: PASS WITH CONDITIONS. Proceed with the additive, shadow-only parts of FE-M01. Nothing is hard-blocked.**

Blocked or restricted items are listed in section 5. Behaviour-changing work stays off or is skipped.

## 2. Test database target (a)

| Check | Result |
|---|---|
| `phpunit.xml` | forces `DB_CONNECTION=pgsql`, `DB_DATABASE=paymentexchange_test`, empty read hosts, `CACHE_STORE/QUEUE/SESSION` array/sync |
| `tests/TestCase.php` | `DatabaseTransactions` (rollback per test, no `migrate:fresh`). Exits if `DB_DATABASE=paymentexchange`; throws if config resolves to it after boot |
| Observed in run | `Database: paymentexchange_test` (artisan `db:show` with `DB_DATABASE=paymentexchange_test`: PostgreSQL 16.15, user `dbuser`) |
| Test DB state | 62 migrations applied (matches the 62 files in `database/migrations`), 0 rows in `currencies`, `networks`, `asset_networks`, `wallets`, `ledger_accounts`. Fixtures come from tests only |
| Residual risk | Test DB is a second database on the same server (`payment-exchange-db-primary`) with the same credentials as the dev-named DB `paymentexchange` (1262 currencies, 1258 `source=live`; read-only counts taken). Writes in tests roll back |

**Hazard for later steps (verified):** inside the container, `DB_DATABASE=paymentexchange` is set in the environment. `php artisan ... --env=testing` still connects to `paymentexchange` (the dev/production-named DB), because container env wins over `.env.testing`. So `php artisan migrate` without an override would hit the wrong DB. Every non-phpunit artisan command in this milestone MUST be run as
`docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan <cmd>`
and verified first with `... php artisan db:show` (must print `paymentexchange_test`). No migration has been run in this step. The dev-named DB is never a migration target for this milestone. Applying migrations to any non-test DB needs the backup/restore test (start gate 4) and owner action.

## 3. Baseline test run (b)

Command: `docker exec payment-exchange-app php artisan test --compact --log-junit /tmp/m01-baseline.xml` (phpunit forces the test DB). PHP 8.4.26, Laravel 13, PostgreSQL 16.15.

| | Tests | Passed | Failed | Skipped | Assertions | Duration |
|---|---|---|---|---|---|---|
| FE-M00.1 final report | 396 | 349 (report) / 348 (integration re-run) | 47 (report) / 48 (re-run) | 0 | n/a | 555 s |
| **This baseline** | **396** | **348** | **48** | **0** | **2286** | **460 s** |
| Original pre-FE-M00.1 baseline | 352 | 305 | 47 | | 959 | |

Classification of the difference against the 47 pre-existing failures (compared by name, `m001-final-failed-names.txt` vs `m01-baseline-failed-names.txt`):
- 47 names identical.
- **1 extra:** `Tests\Feature\ReferralSystemTest::test_user_registration_with_referral_code_sets_referrer`. Environmental: `POST /api/v1/auth/register` tries to send mail through the configured external SMTP account, which rejects authentication (`Failed to authenticate on SMTP server`). It is the same test the FE-M00.1 report lists in its later integration re-run (48). Not caused by FE-M00.1 or FE-M01. `ReferralSystemTest::test_user_registration_with_username_sets_referrer` fails in both lists. Treat the accepted baseline as **48 known failures**.
- **New failures vs baseline: 0** (relative to the 48).
- The 44 hotfix tests in `tests/Feature/Hotfix` pass.

Failing groups (full list: `m01-baseline-failed-names.txt`): `Unit\OrderServiceTest` (12), `Unit\ChangellyProviderTest` (about 22 incl. data sets), `Unit\ChangeNowProviderTest` (5), `Feature\SwapFailureTest` (3), `Feature\SwapLifecycleTest` (2), `Feature\SwapMinimalTest` (1), `Feature\WebhookTest` (1), `Feature\ReferralSystemTest` (2), `Feature\BackendArchitectureJobsTest` (1), others per file. Root causes were analysed in `m001-baseline.md`; none relate to money or assets. Not fixed here (out of scope).

Guest Exchange regression subset, run separately: `--filter 'GuestLiveOrderTest|QuoteOrderFlowTest|LedgerServiceTest|QuoteServiceTest'` -> **71 passed, 0 failed** (275 assertions, 152 s). Start gate 7 is met for the tests that exist. A test literally named AT-QA-08 does not exist yet (FE-QA creates it): NEEDS_VERIFICATION.

Artifacts: `m01-baseline.xml` (JUnit), `m01-baseline-run.txt` (console output; SMTP username redacted), `m01-baseline-failed-names.txt`.

## 4. Inventory of existing code (c)

**Money library.** `brick/money` 0.14.2 and `brick/math` 0.18.0 are in `composer.json` (line 14), `composer.lock` and `vendor/`. They are not used anywhere in `app/` (grep for `Brick\` returns nothing). `bcmath` is loaded; `gmp` is not (brick/math falls back to its pure-PHP calculator, which is fine). No `app/Domain/`, `app/Support/Money.php`, `Rate`, `RoundingPolicy` or `rate_snapshots`. `brick/money` `Currency` supports custom currency objects (code, numeric code, name, default fraction digits), so non-ISO assets are possible without a new dependency.

**Models** (`app/Models`): `Currency`, `Network`, `AssetNetwork`, `Wallet`, `WalletAddress`, `WalletTransaction`, `Quote`, `ProviderQuote`, `ExchangeRateHistory`, `LedgerAccount`, `JournalEntry`, `LedgerPosting`, `BalanceHold`.

**Services** (`app/Services`): `FeeCalculator`, `QuoteService`, `ExchangeRateService` (modified by H2), `ExchangeService`, `OrderService`, `LedgerService`, `WalletLedgerService` (modified by H1), `ReconciliationService`, `QuoteRevalidationService`, `ReferralService`, `MarketService`, `SettingService`, `Blockchain/TatumBlockchainScanner`, `Exchange/QuoteEngine` and providers (`FixedFloatProvider`).

**Schema (verified on `paymentexchange_test`).**
- `currencies`: `id, code (unique, varchar), name, symbol, type (varchar), rate_to_base, conversion_rate, reserve, min/max buy/sell, status, decimal_places (int), fee and percent columns, wallet_fields json, source (varchar; `live` = synced), timestamps`. Indexes: pkey, `currencies_code_unique`, `currencies_status_idx`. No `asset_key`, `asset_type`, `underlying_currency_id`, `legacy_pooled`.
- `networks`: `id, name, identifier (unique), chain_id, required_confirmations, deposit_enabled, withdrawal_enabled, active, timestamps`. No `code`, `family`. Dev DB rows: `TRC20, ERC20, BEP20, SOL`. No Bitcoin, no Polygon (G1: needs owner approval).
- `asset_networks`: `id, currency_id, network_id, contract_address (nullable varchar), decimals (default 6), min/max deposit/withdrawal, withdrawal_fee, deposit_enabled, withdrawal_enabled, timestamps`. Unique `(currency_id, network_id)` only. No normalized contract, no `is_native`, no unique `(network, contract)`, no status, confirmation policy or metadata columns.
- Ledger (`2026_08_31_140000_create_ledger_tables.php`): `ledger_accounts` (`code` unique, `owner_type/id`, `currency_id` FK cascade, `account_type` enum incl. `customer_asset`, `customer_liability`, `platform_treasury`, `provider_receivable/payable`, `fee_revenue`, `network_expense`, `provider_expense`, `refund_liability`, `suspense`), `journal_entries`, `ledger_postings`, `balance_holds`. Account type enum has no rounding or fx_clearing account (FE-M02 scope).
- `quotes.pricing_version` hook exists (roadmap says `'v1'`): NEEDS_VERIFICATION of the column default.
- 62 migration files; the latest is `2026_11_20_000001_add_guest_support_to_orders_table.php`. New migrations must sort after it.

**Float use in money paths** (grep, `(float)`/`floatval`/`number_format((float)`): `ExchangeRateService` (lines 61-94), `QuoteService` (404-408), `FixedFloatProvider` (205, 329), `TatumBlockchainScanner` (527), `ExchangeCalculateController` (35, 45, 47), `ExchangeEstimateController`, `ExchangeMinAmountController`, `ReferralService` (41, 63-64, 266, 336-338), `MarketService` (display), `SyncSimpleSwapCurrencies` (185), `QuoteRevalidationService` (log only). These are existing code. `bcabs()` location (L-2) was not re-verified.

**Existing tests relevant to this work:** `tests/Unit/QuoteServiceTest`, `LedgerServiceTest`, `tests/Feature/GuestLiveOrderTest`, `QuoteOrderFlowTest`. `TestCase` helpers `makeStablecoins`, `makeTrc20Network`, `linkAssetNetwork` create fixtures in the test DB.

**Protected module.** Guest notes at `.agents/tasks/guest-live-exchange/` (plan, decisions, report). Guest uses live-synced `currencies` (GX-5). All FE-M01 columns on `currencies`, `networks` and `asset_networks` must be nullable or defaulted so guest reads and writes are unaffected.

## 5. Start-gate checklist (d)

Gates from roadmap section 3:

| # | Gate | Status |
|---|---|---|
| 1 | Owner approved FE-M00 and this milestone in writing | Owner message "next" after the FE-M00.1 report authorizes FE-M01 only (per the task). The signed block in roadmap section 12 was not re-checked: NEEDS_VERIFICATION. Proceeding on the owner's instruction |
| 2 | Predecessors done | M01 has none. It may run in parallel with M09a in shadow only. FE-M00.1 is done and uncommitted |
| 3 | NEEDS_VERIFICATION items resolved on a staging copy | **Not met.** No staging copy exists (Q19). Items are carried as open; read-only checks against the dev DB are allowed, and nothing is written to it |
| 4 | Fresh backup and restore test for milestones with migrations | **Not met.** Not verified. Consequence: migrations are written and applied to the local test DB only, with `down()` and a backfill plan; no run on any other DB |
| 5 | Baseline suite recorded | **Met** (section 3) |
| 6 | M09a enforced before a "yes" flag leaves shadow | M09a not signed off. All M01 behaviour changes stay off. No new financial operation is enabled |
| 7 | Guest regression green | **Met** for existing tests (71 pass) |

Open decisions and their effect:

| Decision | Blocks | Treatment in FE-M01 |
|---|---|---|
| **Q4 rounding policy** (per operation/asset, residual recipient) | Any change of today's rounding in live paths | Implement `RoundingPolicy` enum/class and registry **PROPOSED**. Default per operation = today's behaviour (truncate, i.e. FLOOR for positive values). Residual to a rounding account is PROPOSED; `rounding_adjustments` recorded only by new code. No existing path is switched. Per-asset overrides stay empty until the owner answers |
| **Q22 pooled USDT remainder** | Reclass (S5, runs in M02) | M01 does **not** migrate or rewrite any balance. Add `legacy_pooled` column (default false, nothing set). Deliver S0 read-only audit queries and the backfill plan (S1 to S4 stages) as docs/queries. Proposed option (b), pending owner |
| **Q23 wrapped/bridged support** | Enabling any wrapped/bridged asset | Data model only: `asset_type` values and `underlying_currency_id`. No rows created, no flag |
| **G1 network and asset list** | Seeding Bitcoin and Polygon `networks` rows, backfilling `asset_key` on live data | Columns only. No seeded networks and no data backfill on non-test DBs. Backfill is a documented, idempotent command that is not run |
| **API decimal-string serialization** (no Q number; gap 1.11 and Q-less) | Changing existing responses | Document decimal-string as the standard. `Money::toString()`/serialization is additive. Changing `ExchangeCalculateController` (`rate`, `fee_pct` floats) or other live responses breaks the "no change to existing API contracts" constraint: **skipped, REQUIRES OWNER DECISION** |
| **Q21, Q7, Q5, Q9** | Not M01 | No effect |

Skipped as REQUIRES EXPLICIT OWNER AUTHORIZATION or behaviour-changing (not done in M01 unless the owner approves):
1. Rewriting `FeeCalculator`, `QuoteService`, `WalletWithdrawalController`, `ReferralService`, `Currency::convertToBdt/FromBdt`, `ExchangeCalculateController`, `FixedFloatProvider`, `TatumBlockchainScanner::normalizeAmountStr` arithmetic. The roadmap lists these, but they change cent-level results, shared quote paths used by Guest, or response types. The new `Money` is built so they can adopt it later.
2. Strict amount validation on existing endpoints (rejects input today's API accepts). A new reusable rule class may be added, unused.
3. Mandatory `rate_snapshot_id` on executed exchanges (AT-M01-04 "after the flag is on"). Only the table, nullable FK and a flag-off writer service are in scope. No change to exchange execution.
4. Any change to Guest Exchange files, `currencies` guest-used rows, or `code` values (GX-5).
5. Moving `bcabs()` out of the model file: touches an existing file, NEEDS_VERIFICATION of location; decide when reached, only if it does not alter behaviour.

## 6. PROPOSED defaults (pending owner approval, disabled by default)

- Rounding: default mode FLOOR (truncate, matches today) for every operation; HALF_UP, HALF_EVEN, CEILING available by configuration; intermediate precision kept at 18 decimals, rounding only at the declared boundary. Marked `PROPOSED` in code docblocks and config. Flag `fintech.money.rounding_policies` default `false` (no existing code reads it).
- Residual: recorded to `rounding_adjustments` (PROPOSED recipient: rounding account, Q4). No ledger posting in M01 (ledger is M02).
- Decimals: `asset_networks.decimals` is authoritative (D-15); `currencies.decimal_places` is a display hint, checked for equality in a read-only audit, not enforced on write.
- `asset_key` format: `fiat:<ISO>`, `<NETWORK_CODE>:native`, `<NETWORK_CODE>:<normalized contract>`. Normalisation per family (D-16): EVM lower-case with EIP-55 check on mixed case, Tron and Solana case preserved.
- Pooled USDT: classic `USDT` row is only flagged by a future backfill (`legacy_pooled`); balances untouched; Q22 option (b) is the proposed interim, executed in M02.
- Rate snapshots: new immutable `rate_snapshots` table, nullable `rate_snapshot_id` FKs (restrict) on `exchange_requests` and `orders`; no writer wired into execution. Old rows stay NULL ("legacy").
- API serialization: decimal strings, no exponent, scale at most the asset decimals.

## 7. Plan for the following steps (not started)

1. `app/Domain/Money/` (`Money`, `AssetId`, `Rate`, `RoundingPolicy`, `RoundingAdjustment`, FX/quote value objects) wrapping brick/money. Unused by existing code.
2. Additive migrations (nullable/defaulted columns; `rate_snapshots`; `rounding_policies`; `rounding_adjustments`), each with `down()`; unique indexes created only after the S0 audit returns clean on the target DB; applied to `paymentexchange_test` only.
3. Registry service (normalisation, `asset_key` derivation), S0 audit queries, backfill plan doc and idempotent dry-run command (not run on non-test DBs).
4. Unit, property-style and golden tests; doc `docs/fintech/` serialization note; milestone report `docs/fintech/milestone-reports/FE-M01-REPORT.md`. No commit, no staging.

## 8. Commands to rerun (e)

```
# Safety check of the target before any artisan command other than phpunit
docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan db:show

# Full suite (baseline: 396 tests, 348 passed, 48 failed)
docker exec payment-exchange-app php artisan test --compact --log-junit /tmp/m01-after.xml
docker cp payment-exchange-app:/tmp/m01-after.xml .agents/tasks/fintech-m00/m01-after.xml

# Guest and ledger regression subset (baseline: 71 passed)
docker exec payment-exchange-app php artisan test --compact --filter "GuestLiveOrderTest|QuoteOrderFlowTest|LedgerServiceTest|QuoteServiceTest"

# Hotfix tests (44)
docker exec payment-exchange-app php artisan test --compact tests/Feature/Hotfix

# Migrations (test DB only; use --pretend first)
docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan migrate --pretend
docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan migrate
```

Compare failures by name against `m01-baseline-failed-names.txt` (normalise `.` to `\` in JUnit classnames). Any name not in that file is a new failure.

## 9. NEEDS_VERIFICATION (carried)

Signed approval block (roadmap section 12). Whether `SyncExchangeRates` runs in production. Callers of `Currency::convertToBdt`. Whether live-synced currencies quote without `asset_networks` rows. `MarketService` simulated payouts. Pooled USDT data and attribution coverage on real data (S0 queries, needs a production-like copy). Content of the cleanup migration restoring the `code` unique constraint. `quotes.pricing_version` default. Location of `bcabs()`. Existence of a Guest regression test named AT-QA-08.
