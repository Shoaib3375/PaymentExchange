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
    }
}
