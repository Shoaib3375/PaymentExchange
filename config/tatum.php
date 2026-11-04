<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Tatum API Key
    |--------------------------------------------------------------------------
    | Used for all Tatum API calls — subscriptions, transaction history queries.
    | Testnet key starts with "t-". Production key has no prefix.
    |
    */
    'api_key' => env('TATUM_API_KEY', ''),

    /*
    |--------------------------------------------------------------------------
    | Webhook HMAC Secret
    |--------------------------------------------------------------------------
    | Tatum signs webhook payloads with this secret using HMAC-SHA512.
    | Set in the Tatum dashboard under Notifications → Webhook settings.
    | MUST be set in production — signature validation is skipped without it.
    |
    */
    'webhook_secret' => env('TATUM_WEBHOOK_SECRET', ''),

    /*
    |--------------------------------------------------------------------------
    | HTTP timeout for Tatum API calls (seconds)
    |--------------------------------------------------------------------------
    */
    'timeout_seconds' => (int) env('TATUM_TIMEOUT_SECONDS', 10),

    /*
    |--------------------------------------------------------------------------
    | Testnet mode
    |--------------------------------------------------------------------------
    | When true, Tatum API calls target testnet endpoints.
    | Set automatically based on whether the api_key starts with "t-".
    | Override explicitly if needed.
    |
    */
    'testnet' => env('TATUM_TESTNET', str_starts_with(env('TATUM_API_KEY', ''), 't-')),
];
