<?php

namespace Database\Seeders;

use App\Models\LiquidityProvider;
use App\Models\ProviderReview;
use App\Models\User;
use Illuminate\Database\Seeder;

class MarketProviderProfileSeeder extends Seeder
{
    public function run(): void
    {
        $providers = [
            [
                'identifier'           => 'changehero',
                'legal_name'           => 'ChangeHero',
                'jurisdiction'         => 'Costa Rica / EU',
                'status'               => 'production',
                'risk_rating'          => 'low',
                'active'               => true,
                'logo_url'             => 'https://assets.coingecko.com/markets/images/643/small/changehero.png',
                'website_url'          => 'https://changehero.io',
                'founded_year'         => 2018,
                'headquarters'         => 'San Jose / Tallinn',
                'avg_speed_minutes'    => 30,
                'on_time_rate'         => 99.40,
                'kyc_policy_summary'   => 'Automated AML screening on deposit addresses. Zero registration and no KYC required for standard volume. Selective KYC only if transaction is flagged with risk score > 60% by on-chain analysis.',
                'no_kyc_limit_usd'     => 1500.00,
                'restricted_countries' => ['USA', 'CUB', 'IRN', 'PRK', 'SYR'],
                'supported_rate_types' => ['Fixed rate', 'Floating rate'],
            ],
            [
                'identifier'           => 'shapebtc',
                'legal_name'           => 'ShapeBTC',
                'jurisdiction'         => 'Estonia (EU)',
                'status'               => 'production',
                'risk_rating'          => 'low',
                'active'               => true,
                'logo_url'             => 'https://assets.coingecko.com/markets/images/395/small/shapebtc.png',
                'website_url'          => 'https://shapebtc.com',
                'founded_year'         => 2019,
                'headquarters'         => 'Tallinn, Estonia',
                'avg_speed_minutes'    => 17,
                'on_time_rate'         => 99.10,
                'kyc_policy_summary'   => 'Risk-based automated check. Fast verification on high-volume transactions ($10,000+). No registration needed for standard retail exchanges.',
                'no_kyc_limit_usd'     => 2500.00,
                'restricted_countries' => ['USA', 'PRK', 'IRN'],
                'supported_rate_types' => ['Fixed rate', 'Floating rate'],
            ],
            [
                'identifier'           => 'xgram',
                'legal_name'           => 'Xgram',
                'jurisdiction'         => 'United Kingdom',
                'status'               => 'production',
                'risk_rating'          => 'low',
                'active'               => true,
                'logo_url'             => 'https://assets.coingecko.com/markets/images/500/small/xgram.png',
                'website_url'          => 'https://xgram.io',
                'founded_year'         => 2020,
                'headquarters'         => 'London, UK',
                'avg_speed_minutes'    => 15,
                'on_time_rate'         => 99.60,
                'kyc_policy_summary'   => 'Automated AML risk analysis. Zero verification for retail crypto-to-crypto swaps below $3,000. Real-time blacklist filter applied to incoming addresses.',
                'no_kyc_limit_usd'     => 3000.00,
                'restricted_countries' => ['USA', 'IRN', 'PRK', 'SYR'],
                'supported_rate_types' => ['Fixed rate', 'Floating rate'],
            ],
            [
                'identifier'           => 'coincraddle',
                'legal_name'           => 'CoinCraddle',
                'jurisdiction'         => 'Lithuania',
                'status'               => 'production',
                'risk_rating'          => 'low',
                'active'               => true,
                'logo_url'             => 'https://assets.coingecko.com/markets/images/512/small/coincraddle.png',
                'website_url'          => 'https://coincraddle.com',
                'founded_year'         => 2021,
                'headquarters'         => 'Vilnius, Lithuania',
                'avg_speed_minutes'    => 18,
                'on_time_rate'         => 98.90,
                'kyc_policy_summary'   => 'EU standard 5AMLD compliant. Instant automated verification if flagged. High liquidity for major crypto pairs.',
                'no_kyc_limit_usd'     => 1000.00,
                'restricted_countries' => ['USA', 'IRN', 'PRK', 'RUS'],
                'supported_rate_types' => ['Fixed rate', 'Floating rate'],
            ],
            [
                'identifier'           => 'baltex',
                'legal_name'           => 'Baltex',
                'jurisdiction'         => 'Seychelles',
                'status'               => 'production',
                'risk_rating'          => 'medium',
                'active'               => true,
                'logo_url'             => 'https://assets.coingecko.com/markets/images/520/small/baltex.png',
                'website_url'          => 'https://baltex.io',
                'founded_year'         => 2022,
                'headquarters'         => 'Victoria, Seychelles',
                'avg_speed_minutes'    => 30,
                'on_time_rate'         => 98.50,
                'kyc_policy_summary'   => 'Anonymous instant swap protocol. No account or email needed. Automatic refund mechanism if exchange fails.',
                'no_kyc_limit_usd'     => 5000.00,
                'restricted_countries' => ['USA', 'PRK'],
                'supported_rate_types' => ['Fixed rate', 'Floating rate'],
            ],
            [
                'identifier'           => 'dualcoin',
                'legal_name'           => 'Dualcoin',
                'jurisdiction'         => 'Panama',
                'status'               => 'production',
                'risk_rating'          => 'medium',
                'active'               => true,
                'logo_url'             => 'https://assets.coingecko.com/markets/images/530/small/dualcoin.png',
                'website_url'          => 'https://dualcoin.com',
                'founded_year'         => 2021,
                'headquarters'         => 'Panama City',
                'avg_speed_minutes'    => 21,
                'on_time_rate'         => 98.70,
                'kyc_policy_summary'   => 'Automated on-chain screening. Fast settlement times for BTC, ETH and stablecoin conversions.',
                'no_kyc_limit_usd'     => 2000.00,
                'restricted_countries' => ['USA', 'IRN'],
                'supported_rate_types' => ['Fixed rate', 'Floating rate'],
            ],
            [
                'identifier'           => 'changenow',
                'legal_name'           => 'ChangeNOW',
                'jurisdiction'         => 'Seychelles / International',
                'status'               => 'production',
                'risk_rating'          => 'low',
                'active'               => true,
                'logo_url'             => 'https://changenow.io/images/logo-round.svg',
                'website_url'          => 'https://changenow.io',
                'founded_year'         => 2017,
                'headquarters'         => 'Victoria, Seychelles',
                'avg_speed_minutes'    => 12,
                'on_time_rate'         => 99.70,
                'kyc_policy_summary'   => 'Automated risk-scoring algorithm. Non-custodial, no user registration needed for normal trades. Instant on-chain confirmation.',
                'no_kyc_limit_usd'     => 2000.00,
                'restricted_countries' => ['USA', 'CUB', 'IRN', 'PRK', 'SDN', 'SYR'],
                'supported_rate_types' => ['Fixed rate', 'Floating rate'],
            ],
            [
                'identifier'           => 'simpleswap',
                'legal_name'           => 'SimpleSwap',
                'jurisdiction'         => 'Marshall Islands',
                'status'               => 'production',
                'risk_rating'          => 'low',
                'active'               => true,
                'logo_url'             => 'https://simpleswap.io/static/images/logo.svg',
                'website_url'          => 'https://simpleswap.io',
                'founded_year'         => 2018,
                'headquarters'         => 'Majuro, Marshall Islands',
                'avg_speed_minutes'    => 15,
                'on_time_rate'         => 99.20,
                'kyc_policy_summary'   => 'Instant non-custodial crypto swap. No sign-up required. Automated fraud and AML screening.',
                'no_kyc_limit_usd'     => 2000.00,
                'restricted_countries' => ['USA', 'IRN', 'PRK'],
                'supported_rate_types' => ['Fixed rate', 'Floating rate'],
            ],
            [
                'identifier'           => 'fixedfloat',
                'legal_name'           => 'FixedFloat',
                'jurisdiction'         => 'Cyprus / International',
                'status'               => 'production',
                'risk_rating'          => 'low',
                'active'               => true,
                'logo_url'             => 'https://fixedfloat.com/assets/images/logo.svg',
                'website_url'          => 'https://fixedfloat.com',
                'founded_year'         => 2018,
                'headquarters'         => 'Limassol, Cyprus',
                'avg_speed_minutes'    => 10,
                'on_time_rate'         => 99.80,
                'kyc_policy_summary'   => 'Fully automated lightning-fast crypto exchange. Instant execution with transparent fixed 1.0% or float 0.5% spread. No personal information required.',
                'no_kyc_limit_usd'     => 3000.00,
                'restricted_countries' => ['USA', 'PRK', 'IRN'],
                'supported_rate_types' => ['Fixed rate', 'Floating rate'],
            ],
            [
                'identifier'           => 'changelly',
                'legal_name'           => 'Changelly',
                'jurisdiction'         => 'Czech Republic (EU)',
                'status'               => 'production',
                'risk_rating'          => 'medium',
                'active'               => true,
                'logo_url'             => 'https://changelly.com/logo.svg',
                'website_url'          => 'https://changelly.com',
                'founded_year'         => 2015,
                'headquarters'         => 'Prague, Czech Republic',
                'avg_speed_minutes'    => 20,
                'on_time_rate'         => 98.80,
                'kyc_policy_summary'   => 'Automated AML risk-assessment. Standard transactions settle without verification. Suspicious transactions undergo automated ID verification.',
                'no_kyc_limit_usd'     => 1500.00,
                'restricted_countries' => ['USA', 'CUB', 'IRN', 'PRK', 'SYR'],
                'supported_rate_types' => ['Fixed rate', 'Floating rate'],
            ],
        ];

        foreach ($providers as $data) {
            LiquidityProvider::updateOrCreate(
                ['identifier' => $data['identifier']],
                $data
            );
        }

        // Add verified platform reviews
        $user = User::first();
        if (!$user) {
            $user = User::create([
                'name'              => 'PaymentExchange Verified Trader',
                'email'             => 'trader@paymentexchange.io',
                'password'          => bcrypt('password123'),
                'email_verified_at' => now(),
            ]);
        }

        $sampleReviews = [
            'changehero' => [
                [
                    'rating'               => 5,
                    'speed_rating'         => 5,
                    'rate_accuracy_rating' => 5,
                    'reliability_rating'   => 5,
                    'title'                => 'Best rate across all exchangers',
                    'review_text'          => 'Swapped 0.1 BTC to ETH and ChangeHero gave the highest output. Deposited and confirmed within 25 minutes. No KYC prompt at all.',
                    'swap_pair'            => 'BTC -> ETH',
                    'swap_amount_usd'      => 8360.00,
                    'is_verified_swap'     => true,
                    'helpful_votes'        => 19,
                ],
                [
                    'rating'               => 5,
                    'speed_rating'         => 4,
                    'rate_accuracy_rating' => 5,
                    'reliability_rating'   => 5,
                    'title'                => 'Smooth execution and zero slippage',
                    'review_text'          => 'Fixed rate option is great. Output amount matched the quote down to the 6th decimal place.',
                    'swap_pair'            => 'USDT -> BTC',
                    'swap_amount_usd'      => 1200.00,
                    'is_verified_swap'     => true,
                    'helpful_votes'        => 7,
                ],
            ],
            'xgram' => [
                [
                    'rating'               => 5,
                    'speed_rating'         => 5,
                    'rate_accuracy_rating' => 5,
                    'reliability_rating'   => 5,
                    'title'                => 'Blazing fast execution ~12 mins',
                    'review_text'          => 'Fastest settlement on PaymentExchange. Received ETH in under 12 minutes without any spread slippage. Rate was exactly as quoted.',
                    'swap_pair'            => 'BTC -> ETH',
                    'swap_amount_usd'      => 8345.00,
                    'is_verified_swap'     => true,
                    'helpful_votes'        => 14,
                ],
                [
                    'rating'               => 4,
                    'speed_rating'         => 5,
                    'rate_accuracy_rating' => 4,
                    'reliability_rating'   => 5,
                    'title'                => 'Dependable provider for high volume',
                    'review_text'          => 'No KYC prompt, funds were settled quickly on TRC20 network. Great provider overall.',
                    'swap_pair'            => 'USDT -> USDC',
                    'swap_amount_usd'      => 2500.00,
                    'is_verified_swap'     => true,
                    'helpful_votes'        => 8,
                ],
            ],
            'shapebtc' => [
                [
                    'rating'               => 5,
                    'speed_rating'         => 5,
                    'rate_accuracy_rating' => 5,
                    'reliability_rating'   => 5,
                    'title'                => 'Consistently top 3 rates',
                    'review_text'          => 'ShapeBTC always has solid liquidity for ETH and BNB pairs. Completed within 16 minutes.',
                    'swap_pair'            => 'ETH -> USDT',
                    'swap_amount_usd'      => 2510.00,
                    'is_verified_swap'     => true,
                    'helpful_votes'        => 11,
                ],
            ],
            'fixedfloat' => [
                [
                    'rating'               => 5,
                    'speed_rating'         => 5,
                    'rate_accuracy_rating' => 5,
                    'reliability_rating'   => 5,
                    'title'                => 'Instant lightning settlement',
                    'review_text'          => 'Completed in under 9 minutes. The automated engine is very fast.',
                    'swap_pair'            => 'BTC -> USDT',
                    'swap_amount_usd'      => 5000.00,
                    'is_verified_swap'     => true,
                    'helpful_votes'        => 23,
                ],
            ],
        ];

        foreach ($sampleReviews as $identifier => $reviews) {
            $provider = LiquidityProvider::where('identifier', $identifier)->first();
            if (!$provider) continue;

            foreach ($reviews as $rev) {
                ProviderReview::updateOrCreate(
                    [
                        'liquidity_provider_id' => $provider->id,
                        'title'                 => $rev['title'],
                    ],
                    array_merge($rev, [
                        'user_id' => $user->id,
                        'status'  => 'approved',
                    ])
                );
            }
        }
    }
}
