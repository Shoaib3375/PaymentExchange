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
    'default_fee_bps'   => (int) env('DEFAULT_PLATFORM_FEE_BPS', 20),   // 0.20 %
    'min_platform_fee'  => env('MIN_PLATFORM_FEE', '0.50'),
    'max_platform_fee'  => env('MAX_PLATFORM_FEE', '50.00'),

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
    | Feature flags
    |--------------------------------------------------------------------------
    */
    'features' => [
        'second_provider'  => env('ENABLE_SECOND_PROVIDER', false),
        'auto_routing'     => env('ENABLE_AUTO_ROUTING', false),
        'new_asset'        => env('ENABLE_NEW_ASSET', false),
        'new_network'      => env('ENABLE_NEW_NETWORK', false),
    ],

];
