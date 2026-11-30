<?php

/**
 * Provider capability map — FE-M06.
 *
 * Lists each provider's supported operations as a boolean map.
 * Read by ProviderCapabilityRegistry.
 *
 * All capabilities default to false (most restrictive). Environment variables
 * allow per-environment overrides once a provider's API documentation confirms
 * support. This avoids hardcoding unverified capability claims while still
 * allowing the owner to unlock them through deployment config.
 *
 * Note: These values mirror config/providers.php[provider][capabilities] but
 * are exposed here as a standalone reference for ProviderCapabilityRegistry
 * when it queries config('provider_capabilities.*').
 */
return [

    'changenow' => [
        'createQuote'                => true,
        'getQuote'                   => true,
        'createTransaction'          => true,
        'getTransaction'             => true,
        'verifyTransaction'          => true,
        'getSettlementStatus'        => true,
        'requestCancellation'        => false, // ChangeNOW has no cancel API
        'lookup_by_client_reference' => env('CHANGENOW_LOOKUP_BY_CLIENT_REF', false),
        'webhooks_enabled'           => env('CHANGENOW_WEBHOOKS_ENABLED', false),
        'fixed_rate_supported'       => true,
    ],

    'changelly' => [
        'createQuote'                => true,
        'getQuote'                   => true,
        'createTransaction'          => true,
        'getTransaction'             => true,
        'verifyTransaction'          => true,
        'getSettlementStatus'        => true,
        'requestCancellation'        => false, // Changelly has no cancel API
        'lookup_by_client_reference' => env('CHANGELLY_LOOKUP_BY_CLIENT_REF', false),
        'webhooks_enabled'           => env('CHANGELLY_WEBHOOKS_ENABLED', false),
        'fixed_rate_supported'       => true,
    ],

    'simpleswap' => [
        'createQuote'                => true,
        'getQuote'                   => true,
        'createTransaction'          => true,
        'getTransaction'             => true,
        'verifyTransaction'          => true,
        'getSettlementStatus'        => true,
        'requestCancellation'        => false, // SimpleSwap has no cancel API
        'lookup_by_client_reference' => env('SIMPLESWAP_LOOKUP_BY_CLIENT_REF', false),
        'webhooks_enabled'           => env('SIMPLESWAP_WEBHOOKS_ENABLED', false),
        'fixed_rate_supported'       => false, // SimpleSwap is floating rate only
    ],

    'fixedfloat' => [
        'createQuote'                => true,
        'getQuote'                   => true,
        'createTransaction'          => true,
        'getTransaction'             => true,
        'verifyTransaction'          => true,
        'getSettlementStatus'        => true,
        'requestCancellation'        => false, // FixedFloat has no general cancel API
        'lookup_by_client_reference' => env('FIXEDFLOAT_LOOKUP_BY_CLIENT_REF', false),
        'webhooks_enabled'           => env('FIXEDFLOAT_WEBHOOKS_ENABLED', false),
        'fixed_rate_supported'       => true,
    ],

    'sandbox' => [
        'createQuote'                => true,
        'getQuote'                   => true,
        'createTransaction'          => true,
        'getTransaction'             => true,
        'verifyTransaction'          => true,
        'getSettlementStatus'        => true,
        'requestCancellation'        => true,  // Sandbox always succeeds
        'lookup_by_client_reference' => true,  // Sandbox always supports lookup
        'webhooks_enabled'           => false, // Sandbox does not send webhooks
        'fixed_rate_supported'       => true,
    ],

];
