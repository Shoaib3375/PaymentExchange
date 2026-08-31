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
                'status'                 => 'production', // treated as production for dev flow
                'risk_rating'            => 'low',
                'contract_reference'     => 'DEV-SANDBOX',
                'max_unsettled_exposure' => '9999999.00',
                'max_daily_volume'       => '9999999.00',
                'active'                 => false, // enable via PROVIDER_SANDBOX_ENABLED=true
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
    }
}
