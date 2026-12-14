<?php

/*
|--------------------------------------------------------------------------
| AGIO Private Send (ChangeNOW Private Transfers)
|--------------------------------------------------------------------------
| Only this file reads env(). Everything else reads config('private_send.*'),
| which keeps `php artisan config:cache` correct. Every default is the safe one:
| the feature is OFF, the provider is a mock, and no real transfer can be created.
|
| Values marked ASSUMED are placeholders pending owner or provider confirmation.
*/

return [

    // Master switch. When false the service provider is never registered: no routes, no schedule, no collector.
    'enabled' => (bool) env('AGIO_PRIVATE_SEND_ENABLED', false),

    // mock | sandbox | live. Any other value is treated as mock (see PrivateSendFlags).
    'mode' => env('AGIO_PRIVATE_SEND_MODE', 'mock'),

    // Kill switch for new quotes and creates. Polling of existing transfers continues.
    'create_enabled' => (bool) env('AGIO_PRIVATE_SEND_CREATE_ENABLED', true),

    // Second lock. A real POST to ChangeNOW needs mode=live AND this flag AND an allow-listed user.
    'live_create_enabled' => (bool) env('AGIO_PRIVATE_SEND_LIVE_CREATE_ENABLED', false),

    // Comma separated user ids allowed to create live transfers. Empty means nobody. Guests are never allowed live.
    'live_create_allow_user_ids' => array_values(array_filter(
        array_map('intval', explode(',', (string) env('AGIO_PRIVATE_SEND_LIVE_USER_ALLOWLIST', ''))),
        fn (int $id): bool => $id > 0
    )),

    'guests_enabled' => (bool) env('AGIO_PRIVATE_SEND_GUESTS_ENABLED', false),

    // Domain events to the shared outbox. Off: the investigation queue receives every event type.
    'outbox_enabled' => (bool) env('AGIO_PRIVATE_SEND_OUTBOX_ENABLED', false),

    // Human attestation that counsel signed off. Required for production registration.
    'compliance_attested' => (bool) env('AGIO_PRIVATE_SEND_COMPLIANCE_ATTESTED', false),

    // Dedicated base64 32-byte keys. Never commit values. Local and testing may fall back to APP_KEY.
    'data_key' => env('AGIO_PRIVATE_SEND_DATA_KEY'),
    'hash_key' => env('AGIO_PRIVATE_SEND_HASH_KEY'),

    'provider' => [
        'name' => 'changenow',
        'base_url' => env('AGIO_PRIVATE_SEND_PROVIDER_BASE_URL', 'https://api.changenow.io'),
        // The key itself is read at call time from config('providers.changenow.api_key'). Never logged.
        'estimate_path' => '/v2/private-transfer/estimated-amount',
        'create_path' => '/v2/private-transfer',
        // ASSUMED for private transfer ids (contract addendum a). Header auth only. The v1 path-key URL is not supported.
        'status_path' => env('AGIO_PRIVATE_SEND_STATUS_PATH', '/v2/exchange/by-id'),
        'status_id_param' => env('AGIO_PRIVATE_SEND_STATUS_ID_PARAM', 'id'),
        // OPEN question for ChangeNOW (Q12): forward the end-user IP in x-forwarded-for on create. Default OFF.
        'forward_end_user_ip' => (bool) env('AGIO_PRIVATE_SEND_FORWARD_END_USER_IP', false),
        // Address validation by the provider discloses the address before the user commits. Default OFF.
        'validate_with_provider' => false,
        'connect_timeout_s' => 3,
        'timeout_ms' => ['estimate' => 8000, 'create' => 15000, 'status' => 10000, 'validate' => 5000],
        'estimate_retries' => 2,
        'max_calls_per_second' => 5,
    ],

    'quote' => [
        'provider_validity_seconds' => 120,
        'safety_margin_seconds' => 20,
        'fee_warn_percent' => '5',
        'fee_block_percent' => '15',
    ],

    'transfer' => [
        'deposit_window_hours' => 24,
        'abandon_after_days' => 30,
        'failed_grace_days' => 7,
        'create_intent_stale_seconds' => 60,
    ],

    'polling' => [
        'batch_size' => 50,
        'lease_seconds' => 60,
        'jitter_percent' => 20,
        'error_backoff_max_seconds' => 1800,
        'stuck_thresholds_seconds' => [ // PLACEHOLDER pending owner
            'no_sync' => 600,
            'deposit_detected' => 3600,
            'processing' => 21600,
            'payout_pending' => 7200,
            'provider_review' => 259200,
            'create_unknown' => 900,
        ],
    ],

    // Allow-list. ASSUMED: tickers come from the contract; limits are observed or placeholder values.
    // memo: none | optional | required. XMR and other privacy coins stay disabled pending compliance.
    'assets' => [
        ['code' => 'BTC', 'network' => 'BTC', 'ticker' => 'btc', 'provider_network' => 'btc', 'display_name' => 'Bitcoin', 'enabled' => true, 'min_receive' => '0.0001', 'max_receive' => '10', 'memo' => 'none', 'address_regex' => '/^(bc1[a-z0-9]{25,87}|[13][a-km-zA-HJ-NP-Z1-9]{25,34})$/'],
        ['code' => 'ETH', 'network' => 'ETH', 'ticker' => 'eth', 'provider_network' => 'eth', 'display_name' => 'Ethereum', 'enabled' => true, 'min_receive' => '0.01', 'max_receive' => '100', 'memo' => 'none', 'address_regex' => '/^0x[0-9a-fA-F]{40}$/'],
        ['code' => 'USDT', 'network' => 'ETH', 'ticker' => 'usdt', 'provider_network' => 'eth', 'display_name' => 'Tether (Ethereum)', 'enabled' => true, 'min_receive' => '10', 'max_receive' => '100000', 'memo' => 'none', 'address_regex' => '/^0x[0-9a-fA-F]{40}$/'],
        ['code' => 'USDT', 'network' => 'TRX', 'ticker' => 'usdt', 'provider_network' => 'trx', 'display_name' => 'Tether (Tron)', 'enabled' => true, 'min_receive' => '5', 'max_receive' => '100000', 'memo' => 'none', 'address_regex' => '/^T[1-9A-HJ-NP-Za-km-z]{33}$/'],
        ['code' => 'USDC', 'network' => 'SOL', 'ticker' => 'usdc', 'provider_network' => 'sol', 'display_name' => 'USD Coin (Solana)', 'enabled' => true, 'min_receive' => '10', 'max_receive' => '100000', 'memo' => 'none', 'address_regex' => '/^[1-9A-HJ-NP-Za-km-z]{32,44}$/'],
        ['code' => 'SOL', 'network' => 'SOL', 'ticker' => 'sol', 'provider_network' => 'sol', 'display_name' => 'Solana', 'enabled' => true, 'min_receive' => '0.1', 'max_receive' => '1000', 'memo' => 'none', 'address_regex' => '/^[1-9A-HJ-NP-Za-km-z]{32,44}$/'],
        ['code' => 'TON', 'network' => 'TON', 'ticker' => 'ton', 'provider_network' => 'ton', 'display_name' => 'Toncoin', 'enabled' => true, 'min_receive' => '1', 'max_receive' => '10000', 'memo' => 'optional', 'address_regex' => '/^(EQ|UQ)[A-Za-z0-9_-]{46}$/'],
        ['code' => 'XLM', 'network' => 'XLM', 'ticker' => 'xlm', 'provider_network' => 'xlm', 'display_name' => 'Stellar', 'enabled' => true, 'min_receive' => '10', 'max_receive' => '100000', 'memo' => 'optional', 'address_regex' => '/^G[A-Z2-7]{55}$/'],
        ['code' => 'XRP', 'network' => 'XRP', 'ticker' => 'xrp', 'provider_network' => 'xrp', 'display_name' => 'XRP', 'enabled' => true, 'min_receive' => '10', 'max_receive' => '100000', 'memo' => 'optional', 'address_regex' => '/^r[1-9A-HJ-NP-Za-km-z]{24,34}$/'],
        ['code' => 'XMR', 'network' => 'XMR', 'ticker' => 'xmr', 'provider_network' => 'xmr', 'display_name' => 'Monero', 'enabled' => false, 'min_receive' => '0.1', 'max_receive' => '100', 'memo' => 'none', 'address_regex' => '/^[48][0-9AB][1-9A-HJ-NP-Za-km-z]{93}$/'],
    ],

    'compliance' => [
        // A screening call slower than this counts as unavailable and pauses (fail closed).
        'timeout_ms' => 10000,
    ],

    // null: no purge until counsel decides retention.
    'retention' => ['sensitive_days' => null],
];
