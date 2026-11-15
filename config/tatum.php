<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Tatum API Key
    |--------------------------------------------------------------------------
    | Testnet keys start with "t-". Production keys have no prefix.
    */
    'api_key' => env('TATUM_API_KEY', ''),

    /*
    |--------------------------------------------------------------------------
    | Webhook HMAC Secret
    |--------------------------------------------------------------------------
    | Tatum signs webhook payloads with this secret (HMAC-SHA512).
    | Set in the Tatum dashboard → Notifications → Webhook settings.
    | MUST be set in production — signature validation is skipped without it.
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
    */
    'testnet' => env('TATUM_TESTNET', str_starts_with(env('TATUM_API_KEY', ''), 't-')),

    /*
    |--------------------------------------------------------------------------
    | Network & Token Registry
    |--------------------------------------------------------------------------
    | Canonical network identifier → chain config + token contracts/mints.
    |
    | Canonical identifiers (must match NormalizedTransaction::$network):
    |   BTC, ETH, TRON, BSC, POLYGON, SOLANA
    |
    | 'chain'            — Tatum API chain code for this network
    | 'native_asset'     — symbol of the native asset
    | 'native_decimals'  — decimal places of the native asset
    | 'tatum_sub_types'  — Tatum v4 subscription types to register
    | 'tokens'           — whitelisted tokens; key = symbol
    |   'contract'       — EVM contract address (0x...) or Tron base58 address
    |   'mint'           — Solana SPL mint address (base58)
    |   'decimals'       — token decimal places
    |
    | Never validate a token by symbol alone — always check contract/mint.
    */
    'networks' => [

        'BTC' => [
            'chain'           => 'BTC',
            'native_asset'    => 'BTC',
            'native_decimals' => 8,
            'tatum_sub_types' => ['INCOMING_NATIVE_TX'],
            'tokens'          => [], // Bitcoin has no token standard
        ],

        'ETH' => [
            'chain'           => 'ETH',
            'native_asset'    => 'ETH',
            'native_decimals' => 18,
            'tatum_sub_types' => ['INCOMING_NATIVE_TX', 'INCOMING_FUNGIBLE_TX'],
            'tokens'          => [
                'USDT' => ['contract' => '0xdAC17F958D2ee523a2206206994597C13D831ec7', 'decimals' => 6],
                'USDC' => ['contract' => '0xA0b86991c6218b36c1d19D4a2e9Eb0cE3606eB48', 'decimals' => 6],
            ],
        ],

        'TRON' => [
            'chain'           => 'TRON',
            'native_asset'    => 'TRX',
            'native_decimals' => 6,
            'tatum_sub_types' => ['INCOMING_NATIVE_TX', 'INCOMING_FUNGIBLE_TX'],
            'tokens'          => [
                'USDT' => ['contract' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 'decimals' => 6],
                'USDC' => ['contract' => 'TEkxiTehnzSmSe2XqrBj4w32RUN966rdz8',  'decimals' => 6],
            ],
        ],

        'BSC' => [
            'chain'           => 'BSC',
            'native_asset'    => 'BNB',
            'native_decimals' => 18,
            'tatum_sub_types' => ['INCOMING_NATIVE_TX', 'INCOMING_FUNGIBLE_TX'],
            'tokens'          => [
                'USDT' => ['contract' => '0x55d398326f99059fF775485246999027B3197955', 'decimals' => 18],
                'USDC' => ['contract' => '0x8AC76a51cc950d9822D68b83fE1Ad97B32Cd580d', 'decimals' => 18],
                'BUSD' => ['contract' => '0xe9e7CEA3DedcA5984780Bafc599bD69ADd087D56', 'decimals' => 18],
            ],
        ],

        'POLYGON' => [
            'chain'           => 'POLYGON',
            'native_asset'    => 'POL',  // formerly MATIC — migrated to POL
            'native_decimals' => 18,
            'tatum_sub_types' => ['INCOMING_NATIVE_TX', 'INCOMING_FUNGIBLE_TX'],
            'tokens'          => [
                'USDT' => ['contract' => '0xc2132D05D31c914a87C6611C10748AEb04B58e8F', 'decimals' => 6],
                'USDC' => ['contract' => '0x3c499c542cEF5E3811e1192ce70d8cC03d5c3359', 'decimals' => 6],
            ],
        ],

        'SOLANA' => [
            'chain'           => 'SOL',  // Tatum chain code for Solana
            'native_asset'    => 'SOL',
            'native_decimals' => 9,      // lamports
            'tatum_sub_types' => ['INCOMING_NATIVE_TX', 'INCOMING_FUNGIBLE_TX'],
            'tokens'          => [
                // SPL token mint addresses (not EVM contracts)
                'USDT' => ['mint' => 'Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB', 'decimals' => 6],
                'USDC' => ['mint' => 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v', 'decimals' => 6],
            ],
        ],

    ],

];
