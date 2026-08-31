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
    | https://changenow.io/api
    |
    | Security: API key must come from a secrets manager in production.
    | Never commit a real API key to source control.
    |
    | fixed_rate: true  → use fixed-rate flow (rateId-based, price guaranteed)
    |             false → standard flow (estimated amount, no guarantee)
    |
    | quote_ttl_seconds: validity window for the quoted rate.
    */
    'changenow' => [
        'enabled'           => env('CHANGENOW_ENABLED', false),
        'api_key'           => env('CHANGENOW_API_KEY', ''),         // never log
        'webhook_secret'    => env('CHANGENOW_WEBHOOK_SECRET', ''),  // for webhook verification
        'fixed_rate'        => env('CHANGENOW_FIXED_RATE', false),
        'quote_ttl_seconds' => (int) env('CHANGENOW_QUOTE_TTL', 30),
        'timeout_ms'        => (int) env('PROVIDER_TIMEOUT_MS', 10000),
        'max_unsettled'     => env('CHANGENOW_MAX_UNSETTLED_EXPOSURE', '1000'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Circuit breaker
    |--------------------------------------------------------------------------
    | Controls the shared circuit-breaker logic in LiquidityRouter.
    | When a provider exceeds failure_threshold consecutive errors it is
    | tripped open for circuit_open_seconds before being retried.
    */
    'circuit_breaker' => [
        'failure_threshold' => (int) env('PROVIDER_FAILURE_THRESHOLD', 5),
        'open_seconds'      => (int) env('PROVIDER_CIRCUIT_OPEN_SECONDS', 60),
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

];
