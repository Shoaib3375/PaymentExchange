<?php

/**
 * Liquidity provider configuration.
 *
 * Rules (08_liquidity_provider.md / 10_security.md):
 *   - ALL credentials must come from environment variables (or a secrets manager).
 *   - NEVER commit real API keys or secrets to source control.
 *   - Keep sandbox and production credentials separate.
 *   - Rotate credentials regularly; use least-privilege API keys.
 *
 * See update/20_config_matrix.md for the full variable reference.
 */
return [

    /*
    |--------------------------------------------------------------------------
    | Sandbox provider (development / testing only)
    |--------------------------------------------------------------------------
    */
    'sandbox' => [
        'enabled'         => env('PROVIDER_SANDBOX_ENABLED', false),
        'deposit_address' => env('PROVIDER_SANDBOX_DEPOSIT_ADDRESS', ''),
        'capabilities'    => [
            'lookup_by_client_reference' => true,
            'webhooks_enabled'           => false,
            'fixed_rate_supported'       => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Provider A
    |--------------------------------------------------------------------------
    | Replace with the real provider's connection values.
    | PROVIDER_A_ENABLED must be false until full onboarding is complete.
    */
    'provider_a' => [
        'enabled'          => env('PROVIDER_A_ENABLED', false),
        'base_url'         => env('PROVIDER_A_BASE_URL', ''),
        'api_key'          => env('PROVIDER_A_API_KEY', ''),         // never log this
        'api_secret'       => env('PROVIDER_A_API_SECRET', ''),      // never log this
        'webhook_secret'   => env('PROVIDER_A_WEBHOOK_SECRET', ''),  // for webhook verification
        'max_unsettled'    => env('PROVIDER_A_MAX_UNSETTLED_EXPOSURE', '500'),
        'timeout_ms'       => (int) env('PROVIDER_TIMEOUT_MS', 10000),
        'failure_threshold'=> (int) env('PROVIDER_FAILURE_THRESHOLD', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | ChangeNOW provider
    |--------------------------------------------------------------------------
    */
    'changenow' => [
        'enabled'           => env('CHANGENOW_ENABLED', false),
        'api_key'           => env('CHANGENOW_API_KEY', ''),         // never log
        'webhook_secret'    => env('CHANGENOW_WEBHOOK_SECRET', ''),  // for webhook verification
        'webhook_header'    => env('CHANGENOW_WEBHOOK_HEADER', 'X-Signature'),
        'webhook_algo'      => env('CHANGENOW_WEBHOOK_ALGO', 'hmac_sha256'),
        'fixed_rate'        => env('CHANGENOW_FIXED_RATE', false),
        'quote_ttl_seconds' => (int) env('CHANGENOW_QUOTE_TTL', 30),
        'timeout_ms'        => (int) env('PROVIDER_TIMEOUT_MS', 10000),
        'max_unsettled'     => env('CHANGENOW_MAX_UNSETTLED_EXPOSURE', '1000'),
        'capabilities'      => [
            'lookup_by_client_reference' => env('CHANGENOW_LOOKUP_BY_CLIENT_REF', false),
            'webhooks_enabled'           => env('CHANGENOW_WEBHOOKS_ENABLED', false),
            'fixed_rate_supported'       => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Changelly provider
    |--------------------------------------------------------------------------
    */
    'changelly' => [
        'enabled'           => env('CHANGELLY_ENABLED', false),
        'private_key'       => env('CHANGELLY_PRIVATE_KEY', ''),     // PKCS8 DER hex — never log
        'webhook_secret'    => env('CHANGELLY_WEBHOOK_SECRET', ''),  // for webhook verification
        'webhook_header'    => env('CHANGELLY_WEBHOOK_HEADER', 'X-Signature'),
        'webhook_algo'      => env('CHANGELLY_WEBHOOK_ALGO', 'hmac_sha256'),
        'quote_ttl_seconds' => (int) env('CHANGELLY_QUOTE_TTL', 30),
        'timeout_ms'        => (int) env('PROVIDER_TIMEOUT_MS', 10000),
        'max_unsettled'     => env('CHANGELLY_MAX_UNSETTLED_EXPOSURE', '1000'),
        'capabilities'      => [
            'lookup_by_client_reference' => env('CHANGELLY_LOOKUP_BY_CLIENT_REF', false),
            'webhooks_enabled'           => env('CHANGELLY_WEBHOOKS_ENABLED', false),
            'fixed_rate_supported'       => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | SimpleSwap provider
    |--------------------------------------------------------------------------
    */
    'simpleswap' => [
        'enabled'           => env('SIMPLESWAP_ENABLED', false),
        'api_key'           => env('SIMPLESWAP_API_KEY', ''),        // never log
        'webhook_secret'    => env('SIMPLESWAP_WEBHOOK_SECRET', ''), // for webhook verification
        'webhook_header'    => env('SIMPLESWAP_WEBHOOK_HEADER', 'X-Signature'),
        'webhook_algo'      => env('SIMPLESWAP_WEBHOOK_ALGO', 'hmac_sha256'),
        'quote_ttl_seconds' => (int) env('SIMPLESWAP_QUOTE_TTL', 30),
        'timeout_ms'        => (int) env('PROVIDER_TIMEOUT_MS', 10000),
        'max_unsettled'     => env('SIMPLESWAP_MAX_UNSETTLED_EXPOSURE', '1000'),
        'capabilities'      => [
            'lookup_by_client_reference' => env('SIMPLESWAP_LOOKUP_BY_CLIENT_REF', false),
            'webhooks_enabled'           => env('SIMPLESWAP_WEBHOOKS_ENABLED', false),
            'fixed_rate_supported'       => false,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | FixedFloat provider
    |--------------------------------------------------------------------------
    */
    'fixedfloat' => [
        'enabled'           => env('FIXEDFLOAT_ENABLED', false),
        'api_key'           => env('FIXEDFLOAT_API_KEY', ''),        // never log
        'api_secret'        => env('FIXEDFLOAT_API_SECRET', ''),     // never log — used for HMAC signing
        'webhook_secret'    => env('FIXEDFLOAT_WEBHOOK_SECRET', ''), // for webhook verification
        'webhook_header'    => env('FIXEDFLOAT_WEBHOOK_HEADER', 'X-Signature'),
        'webhook_algo'      => env('FIXEDFLOAT_WEBHOOK_ALGO', 'hmac_sha256'),
        'fixed_rate'        => env('FIXEDFLOAT_FIXED_RATE', false),
        'quote_ttl_seconds' => (int) env('FIXEDFLOAT_QUOTE_TTL', 30),
        'timeout_ms'        => (int) env('PROVIDER_TIMEOUT_MS', 10000),
        'max_unsettled'     => env('FIXEDFLOAT_MAX_UNSETTLED_EXPOSURE', '1000'),
        'capabilities'      => [
            'lookup_by_client_reference' => env('FIXEDFLOAT_LOOKUP_BY_CLIENT_REF', false),
            'webhooks_enabled'           => env('FIXEDFLOAT_WEBHOOKS_ENABLED', false),
            'fixed_rate_supported'       => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Circuit breaker
    |--------------------------------------------------------------------------
    | Controls the shared circuit-breaker logic in LiquidityRouter and
    | ProviderHealthService.
    */
    'circuit_breaker' => [
        'failure_threshold'              => (int) env('PROVIDER_FAILURE_THRESHOLD', 5),
        'degraded_threshold'             => (int) env('PROVIDER_DEGRADED_THRESHOLD', 2),
        'open_seconds'                   => (int) env('PROVIDER_CIRCUIT_OPEN_SECONDS', 60),
        'half_open_probe_delay_seconds'  => (int) env('PROVIDER_HALF_OPEN_PROBE_DELAY', 30),
        'health_check_interval_seconds'  => (int) env('PROVIDER_HEALTH_CHECK_INTERVAL', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP client settings (central timeout / retry config) — FE-M06
    |--------------------------------------------------------------------------
    */
    'http' => [
        'connect_timeout_seconds'        => (int) env('PROVIDER_CONNECT_TIMEOUT_SECONDS', 5),
        'response_timeout_seconds'       => (int) env('PROVIDER_RESPONSE_TIMEOUT_SECONDS', 30),
        'retry_base_ms'                  => (int) env('PROVIDER_RETRY_BASE_MS', 1000),
        'retry_cap_ms'                   => (int) env('PROVIDER_RETRY_CAP_MS', 30000),
        'retry_max_attempts'             => (int) env('PROVIDER_RETRY_MAX_ATTEMPTS', 3),
        'rate_limit_backoff_seconds'     => (int) env('PROVIDER_RATE_LIMIT_BACKOFF_SECONDS', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhook replay protection
    |--------------------------------------------------------------------------
    */
    'webhook' => [
        'timestamp_tolerance_seconds' => (int) env('WEBHOOK_TIMESTAMP_TOLERANCE_SECONDS', 300),
        'replay_window_seconds'        => (int) env('WEBHOOK_REPLAY_WINDOW_SECONDS', 86400),
    ],

    /*
    |--------------------------------------------------------------------------
    | IP allowlist for webhook delivery (not enforced until M09a)
    |--------------------------------------------------------------------------
    */
    'ip_allowlist' => [
        'enabled'   => (bool) env('PROVIDER_WEBHOOK_IP_ALLOWLIST_ENABLED', false),
        'providers' => [
            // 'changenow' => ['203.0.113.0/24'],  // placeholder — owner must supply real CIDRs
            // 'tatum'     => ['1.2.3.4'],          // placeholder
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Reconciliation settings — FE-M06
    |--------------------------------------------------------------------------
    */
    'reconcile' => [
        'max_attempts'           => (int) env('PROVIDER_RECONCILE_MAX_ATTEMPTS', 5),
        'visibility_delay_seconds' => (int) env('PROVIDER_RECONCILE_VISIBILITY_DELAY', 60),
    ],

];
