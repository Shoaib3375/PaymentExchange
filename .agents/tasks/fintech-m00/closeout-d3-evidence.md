# D3 evidence: reconciliation severity normalization

## Rate infrastructure inspected
- `currencies.rate_to_base` / `conversion_rate`: direction/base inconsistent in the codebase (ExchangeRateService stores crypto as 1/usdPrice, FeeCalculator documents USD-per-unit, Currency::convertToBdt treats it as BDT-per-unit). Not usable as a generic USD rate.
- `rate_snapshots` (FE-M01): immutable, per-quote, expiring customer pricing. Not a valuation feed. Not used.
- No staleness column on currencies; `currencies.updated_at` used as the rate timestamp (classic stablecoins are admin-set and never auto-updated).

## Design chosen (hybrid, fail-safe)
1. `asset_thresholds[ASSET]` (raw units of that asset) wins. Legacy `amount_thresholds.assets` still honored.
2. USD-equivalent only for assets with a trustworthy rate: fiat `USD` (identity) or `stablecoin` whose conversion_rate (fallback rate_to_base) is within peg band 0.90-1.10 and updated_at within `usd_rate.max_age_hours` (default 720, env FINTECH_RECONCILIATION_USD_RATE_MAX_AGE_HOURS). BCMath scale 16.
3. Otherwise fail safe: no amount comparison; base severity bumped one level, capped at `high` (never auto-critical); evidence reason `unnormalized_amount` + detail code (no_asset, unknown_asset, not_usd_pegged, rate_missing, rate_outside_peg_band, rate_stale, no_rate_resolver); structured warning `reconciliation.severity.unnormalized_amount` (asset, case type, run type, detail, severity; no amounts).
Zero and malformed amounts are not bumped. With no usable default thresholds configured, amounts do not affect severity.
Evidence: `{"match_evidence": [...], "severity_normalization": {method, rate, rate_source, rate_timestamp, normalized_amount (string), normalized_unit}}`, stored with the existing json_encode path.

## Test results (docker payment-exchange-app, run sequentially)
- Focused: `--filter="SeverityClassifierTest|ReconciliationSeverityTest"`: 23 passed (90 assertions).
- Groups: tests/Unit/Reconciliation, tests/Feature/Fintech/Reconciliation, tests/Unit/Architecture, tests/Feature/Investigation: 185 passed, 0 failed (3087 assertions).
- Static analysis: phpstan not installed in container; `php -l` clean on changed PHP files.

## Notes / risks
- Existing evidence column is double-encoded (json_encode + array cast); preserved, not corrected.
- Non-USD assets without an `asset_thresholds` entry only get the fail-safe bump. Operators should add entries for BTC/ETH etc.
- Classic stablecoin rates older than 30 days fail safe until the row is touched; tune max_age_hours.
