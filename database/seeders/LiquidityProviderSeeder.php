<?php

namespace Database\Seeders;

use App\Models\LiquidityProvider;
use App\Models\ProviderAccount;
use Illuminate\Database\Seeder;

/**
 * Seeds the sandbox liquidity provider for development use.
 *
 * Production providers must be added manually after full onboarding
 * (legal entity verification, contracts, credentials, settlement test).
 * See update/08_liquidity_provider.md for the onboarding checklist.
 */
class LiquidityProviderSeeder extends Seeder
{
    public function run(): void
    {
        $sandbox = LiquidityProvider::updateOrCreate(
            ['identifier' => 'sandbox'],
            [
                'legal_name'             => 'Sandbox Provider (Development Only)',
                'jurisdiction'           => null,
                'status'                 => 'production',
                'risk_rating'            => 'low',
                'contract_reference'     => 'DEV-SANDBOX',
                'max_unsettled_exposure' => '9999999.00',
                'max_daily_volume'       => '9999999.00',
                'active'                 => false,
                'notes'                  => 'Development sandbox. Never enable in production.',
            ]
        );

        ProviderAccount::updateOrCreate(
            ['provider_id' => $sandbox->id, 'environment' => 'sandbox'],
            [
                'credentials_ref' => 'sandbox-no-credentials',
                'status'          => 'active',
                'notes'           => 'No real credentials required for sandbox.',
            ]
        );

        // ── ChangeNOW ────────────────────────────────────────────────────────
        // Status: 'candidate' until legal + contract review is complete.
        // Set to 'approved' then 'production' after onboarding.
        $changenow = LiquidityProvider::updateOrCreate(
            ['identifier' => 'changenow'],
            [
                'legal_name'             => 'ChangeNOW',
                'jurisdiction'           => 'International',
                'status'                 => 'candidate',   // not approved for production yet
                'risk_rating'            => 'medium',
                'contract_reference'     => null,          // set after contract review
                'max_unsettled_exposure' => '1000.00',
                'max_daily_volume'       => '5000.00',
                'active'                 => false,         // enable after onboarding
                'notes'                  => 'Instant exchange aggregator. See https://changenow.io/api. ' .
                                            'Complete legal onboarding before setting status=production.',
            ]
        );

        ProviderAccount::updateOrCreate(
            ['provider_id' => $changenow->id, 'environment' => 'sandbox'],
            [
                'credentials_ref' => 'changenow-sandbox-api-key',
                'status'          => 'active',
                'notes'           => 'Set CHANGENOW_API_KEY in .env. Use sandbox/test key first.',
            ]
        );

        // ── Changelly ────────────────────────────────────────────────────────
        $changelly = LiquidityProvider::updateOrCreate(
            ['identifier' => 'changelly'],
            [
                'legal_name'             => 'Changelly',
                'jurisdiction'           => 'International',
                'status'                 => 'candidate',   // set to approved after RSA key onboarding
                'risk_rating'            => 'medium',
                'contract_reference'     => null,
                'max_unsettled_exposure' => '1000.00',
                'max_daily_volume'       => '5000.00',
                'active'                 => false,
                'notes'                  => 'RSA-SHA256 auth. See https://docs.changelly.com/. ' .
                                            'Generate RSA keypair, register public key on dashboard, ' .
                                            'set CHANGELLY_PRIVATE_KEY (PKCS8 DER hex) in .env.',
            ]
        );

        ProviderAccount::updateOrCreate(
            ['provider_id' => $changelly->id, 'environment' => 'sandbox'],
            [
                'credentials_ref' => 'CHANGELLY_PRIVATE_KEY',
                'status'          => 'active',
                'notes'           => 'Private key hex stored in .env CHANGELLY_PRIVATE_KEY.',
            ]
        );

        // ── SimpleSwap ───────────────────────────────────────────────────────
        $simpleswap = LiquidityProvider::updateOrCreate(
            ['identifier' => 'simpleswap'],
            [
                'legal_name'             => 'SimpleSwap',
                'jurisdiction'           => 'International',
                'status'                 => 'candidate',
                'risk_rating'            => 'medium',
                'contract_reference'     => null,
                'max_unsettled_exposure' => '1000.00',
                'max_daily_volume'       => '5000.00',
                'active'                 => false,
                'notes'                  => 'API key auth. See https://simpleswap.io/affiliate-program. ' .
                                            'Set SIMPLESWAP_API_KEY in .env.',
            ]
        );

        ProviderAccount::updateOrCreate(
            ['provider_id' => $simpleswap->id, 'environment' => 'sandbox'],
            [
                'credentials_ref' => 'SIMPLESWAP_API_KEY',
                'status'          => 'active',
                'notes'           => 'API key stored in .env SIMPLESWAP_API_KEY.',
            ]
        );

        // ── FixedFloat ───────────────────────────────────────────────────────
        $fixedfloat = LiquidityProvider::updateOrCreate(
            ['identifier' => 'fixedfloat'],
            [
                'legal_name'             => 'FixedFloat',
                'jurisdiction'           => 'International',
                'status'                 => 'candidate',
                'risk_rating'            => 'medium',
                'contract_reference'     => null,
                'max_unsettled_exposure' => '1000.00',
                'max_daily_volume'       => '5000.00',
                'active'                 => false,
                'notes'                  => 'HMAC-SHA256 auth (X-API-KEY + X-API-SIGN). ' .
                                            'See https://ff.io/api. ' .
                                            'Generate API key + secret at https://ff.io → Account → API management. ' .
                                            'Set FIXEDFLOAT_API_KEY and FIXEDFLOAT_API_SECRET in .env.',
            ]
        );

        ProviderAccount::updateOrCreate(
            ['provider_id' => $fixedfloat->id, 'environment' => 'sandbox'],
            [
                'credentials_ref' => 'FIXEDFLOAT_API_KEY',
                'status'          => 'active',
                'notes'           => 'API key + secret stored in .env. No separate sandbox environment — use small amounts for testing.',
            ]
        );
    }
}
