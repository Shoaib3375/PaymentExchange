<?php

/**
 * Exchange platform configuration.
 *
 * All values have safe defaults. Override via environment variables.
 * See update/20_config_matrix.md for the full configuration reference.
 *
 * IMPORTANT: Financial limits must be reviewed by legal/compliance before
 * production launch (update/09_risk_compliance.md).
 */
return [

    /*
    |--------------------------------------------------------------------------
    | Exchange enabled
    |--------------------------------------------------------------------------
    | Master switch. When false, all quote and order endpoints return 503.
    */
    'enabled' => env('EXCHANGE_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Quote TTL
    |--------------------------------------------------------------------------
    | How long (in seconds) a quote remains valid after creation.
    | After this window expires the customer must request a new quote.
    | Default: 30 seconds (from 03_exchange_flows.md).
    */
    'quote_ttl_seconds' => (int) env('DEFAULT_QUOTE_TTL_SECONDS', 30),

    /*
    |--------------------------------------------------------------------------
    | Platform fee defaults (basis points)
    |--------------------------------------------------------------------------
    | 1 bps = 0.01 %.  These are fallback values; per-currency fee config
    | on the Currency model takes precedence when set.
    */
    'default_fee_bps'       => (int) env('DEFAULT_PLATFORM_FEE_BPS', 20),   // 0.20 %
    'min_platform_fee_pct'  => env('MIN_PLATFORM_FEE_PCT', '0.09'),          // 0.09 %
    'max_platform_fee_pct'  => env('MAX_PLATFORM_FEE_PCT', '0.40'),          // 0.40 %

    /*
    |--------------------------------------------------------------------------
    | Risk / order limits
    |--------------------------------------------------------------------------
    | Soft limits only. Hard limits live in asset_networks and currencies.
    | Actual values must be determined by legal/compliance/provider policy.
    */
    'max_order_amount'      => env('MAX_ORDER_AMOUNT', '5000'),
    'max_daily_volume'      => env('MAX_DAILY_VOLUME', '25000'),
    'max_customer_exposure' => env('MAX_CUSTOMER_EXPOSURE', '5000'),

    /*
    |--------------------------------------------------------------------------
    | Guest (no-account, no-KYC) live exchange
    |--------------------------------------------------------------------------
    | guest_max_order_usd         Platform-wide USD cap per guest order. The
    |                             effective cap is min(this, the selected
    |                             provider's no_kyc_limit_usd).
    | trust_country_header        Read the guest's country from the header below.
    |                             Only enable behind a CDN/proxy that overwrites it
    |                             (e.g. Cloudflare); otherwise it is forgeable.
    | guest_country_header        Header carrying the ISO-2 country.
    | guest_unknown_country_policy  'allow' | 'deny' when the country is unknown
    |                             (missing header, XX, T1). Use 'deny' in production.
    */
    'guest_max_order_usd'          => env('GUEST_MAX_ORDER_USD', env('MAX_ORDER_AMOUNT', '5000')),
    'trust_country_header'          => (bool) env('TRUST_COUNTRY_HEADER', false),
    'guest_country_header'          => env('GUEST_COUNTRY_HEADER', 'CF-IPCountry'),
    'guest_unknown_country_policy'  => env('GUEST_UNKNOWN_COUNTRY_POLICY', 'allow'),

    /*
    |--------------------------------------------------------------------------
    | Feature flags
    |--------------------------------------------------------------------------
    */
    'features' => [
        'second_provider'  => env('ENABLE_SECOND_PROVIDER', false),
        'auto_routing'     => env('ENABLE_AUTO_ROUTING', false),
        'new_asset'        => env('ENABLE_NEW_ASSET', false),
        'new_network'      => env('ENABLE_NEW_NETWORK', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | M5 Platform fee percent
    |--------------------------------------------------------------------------
    | Platform spread charged on top of the provider output.
    | Expressed as a percentage (e.g. 0.5 = 0.5 %).
    | Set to 0 during growth phase — no fee charged to customers.
    | The computed fee is only applied when this value is > 0.
    */
    'platform_fee_percent' => env('PLATFORM_FEE_PERCENT', '0'),

    /*
    |--------------------------------------------------------------------------
    | M6 Quote revalidation
    |--------------------------------------------------------------------------
    | tolerance_percent: if the fresh provider quote differs from the accepted
    |   quote by more than this %, the order is rejected and the customer must
    |   re-quote. Default 1.0 % (100 bps).
    |
    | grace_seconds: number of seconds AFTER quote expiry during which we still
    |   accept the order (allows for clock skew / slow networks). Default 0.
    */
    'quote_revalidation' => [
        'tolerance_percent' => env('QUOTE_REVALIDATION_TOLERANCE_PERCENT', '1.0'),
        'grace_seconds'     => (int) env('QUOTE_REVALIDATION_GRACE_SECONDS', 0),
    ],

    /*
    |--------------------------------------------------------------------------
    | M9 Blockchain deposit confirmation thresholds
    |--------------------------------------------------------------------------
    | Number of on-chain confirmations required before a deposit is considered
    | confirmed and the swap proceeds to provider execution.
    |
    | Keys are network identifiers (uppercase) matching the networks table.
    | 'default' is the fallback for any network not listed explicitly.
    |
    | Values here are conservative starting points; adjust per risk policy
    | and provider requirements before production launch.
    */
    'confirmation_thresholds' => [
        'default'   => (int) env('CONFIRM_THRESHOLD_DEFAULT', 1),
        'BTC'       => (int) env('CONFIRM_THRESHOLD_BTC',     1),
        'ETH'       => (int) env('CONFIRM_THRESHOLD_ETH',     12),
        'ERC20'     => (int) env('CONFIRM_THRESHOLD_ERC20',   12),
        'TRC20'     => (int) env('CONFIRM_THRESHOLD_TRC20',   20),
        'BEP20'     => (int) env('CONFIRM_THRESHOLD_BEP20',   15),
        'SOL'       => (int) env('CONFIRM_THRESHOLD_SOL',     1),
        'MATIC'     => (int) env('CONFIRM_THRESHOLD_MATIC',   128),
        'ARB'       => (int) env('CONFIRM_THRESHOLD_ARB',     12),
        'OP'        => (int) env('CONFIRM_THRESHOLD_OP',      12),
        'LTC'       => (int) env('CONFIRM_THRESHOLD_LTC',     3),
        'XRP'       => (int) env('CONFIRM_THRESHOLD_XRP',     1),
        'TON'       => (int) env('CONFIRM_THRESHOLD_TON',     1),
    ],

    /*
    |--------------------------------------------------------------------------
    | M9 Amount mismatch tolerance
    |--------------------------------------------------------------------------
    | How far the received blockchain amount may deviate from the expected
    | amount before the deposit is flagged as 'amount_mismatch'.
    |
    | tolerance_percent: e.g. 0.01 means ±0.01 % tolerance.
    |   Amounts within this range are treated as matching (handles dust/fee
    |   rounding on some networks).
    | allow_overpayment: when true, overpayments within tolerance are treated
    |   as matches. Amounts above tolerance are still flagged.
    */
    'deposit_amount_tolerance' => [
        'tolerance_percent' => env('DEPOSIT_AMOUNT_TOLERANCE_PERCENT', '0.01'),
        'allow_overpayment' => env('DEPOSIT_ALLOW_OVERPAYMENT', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | M10 Provider sync polling interval
    |--------------------------------------------------------------------------
    | How often (in seconds) the SyncProviderStatuses job polls active orders.
    */
    'provider_sync_interval_seconds' => (int) env('PROVIDER_SYNC_INTERVAL_SECONDS', 60),

    /*
    |--------------------------------------------------------------------------
    | M14 Idempotency key TTL
    |--------------------------------------------------------------------------
    | How long (in seconds) a processed idempotency key response is cached.
    | Duplicate requests within this window return the cached response.
    | Default: 86400 (24 hours).
    */
    'idempotency_ttl_seconds' => (int) env('IDEMPOTENCY_TTL_SECONDS', 86400),

    /*
    |--------------------------------------------------------------------------
    | Native coin aliases
    |--------------------------------------------------------------------------
    | Native coins are stored with a network suffix (ETH-ERC20, ...). A bare
    | ticker resolves to the suffixed code when no exact currency row exists.
    */
    'native_coin_aliases' => [
        'ETH' => ['code' => 'ETH-ERC20', 'network' => 'Ethereum'],
        'BNB' => ['code' => 'BNB-BEP20', 'network' => 'BNB Smart Chain'],
        'TRX' => ['code' => 'TRX-TRC20', 'network' => 'Tron'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Ticker pairs (GET /api/v1/market/ticker)
    |--------------------------------------------------------------------------
    | Ordered display pairs. Codes resolve through Currency::resolveActiveByCode,
    | so ETH maps to ETH-ERC20 via native_coin_aliases. Rate = usd(base) / usd(quote)
    | from currencies.rate_to_base. A pair whose currency is missing, inactive or
    | unpriced is skipped; no value is ever invented.
    */
    // A currency whose rate_to_base was not refreshed within this many minutes is treated as stale
    // and its ticker pairs are skipped (never show placeholder or outdated numbers as live).
    'ticker_max_age_minutes' => (int) env('TICKER_MAX_AGE_MINUTES', 30),
    'ticker_pairs' => [
        ['base' => 'USD', 'quote' => 'EUR'],
        ['base' => 'GBP', 'quote' => 'USD'],
        ['base' => 'USD', 'quote' => 'JPY'],
        ['base' => 'BTC', 'quote' => 'USD'],
        ['base' => 'ETH', 'quote' => 'USD'],
        ['base' => 'EUR', 'quote' => 'GBP'],
        ['base' => 'USD', 'quote' => 'AED'],
    ],

];
