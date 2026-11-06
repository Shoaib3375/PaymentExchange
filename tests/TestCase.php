<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /**
     * Tests use the dedicated paymentexchange_test PostgreSQL database.
     * RefreshDatabase wraps each test in a transaction and rolls back —
     * the production paymentexchange database is NEVER touched.
     *
     * Run tests inside Docker:
     *   docker exec payment-exchange-app php artisan test --testsuite=Feature
     *   docker exec payment-exchange-app php artisan test --testsuite=Unit
     */
    protected $connectionsToTransact = ['pgsql'];

    protected function setUp(): void
    {
        // Hard guard — abort before Laravel boots if we are somehow pointed
        // at the production database. This is a last-resort safety net.
        $db = getenv('DB_DATABASE') ?: '';
        if ($db === 'paymentexchange' && getenv('APP_ENV') !== 'testing') {
            // Die loudly — do not proceed.
            fwrite(STDERR, "\n\n⛔  REFUSED: DB_DATABASE=paymentexchange with APP_ENV!=testing.\n");
            fwrite(STDERR, "    Tests must run against paymentexchange_test.\n\n");
            exit(1);
        }

        parent::setUp();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    protected function makeUser(array $overrides = []): \App\Models\User
    {
        if (!\Spatie\Permission\Models\Role::where('name', 'customer')->exists()) {
            \Spatie\Permission\Models\Role::create(['name' => 'customer']);
        }

        $user = \App\Models\User::factory()->create(array_merge([
            'status'     => 'active',
            'kyc_status' => 'approved',
            'country'    => 'US',
            'is_admin'   => false,
        ], $overrides));

        $user->assignRole('customer');
        return $user;
    }

    protected function makeAdmin(array $overrides = []): \App\Models\User
    {
        if (!\Spatie\Permission\Models\Role::where('name', 'admin')->exists()) {
            \Spatie\Permission\Models\Role::create(['name' => 'admin']);
        }

        $admin = \App\Models\User::factory()->create(array_merge([
            'status'   => 'active',
            'is_admin' => true,
        ], $overrides));

        $admin->assignRole('admin');
        return $admin;
    }

    protected function makeStablecoins(): array
    {
        $usdt = \App\Models\Currency::factory()->create([
            'code'            => 'USDT',
            'name'            => 'Tether USD',
            'symbol'          => '₮',
            'type'            => 'stablecoin',
            'status'          => 'active',
            'conversion_rate' => '1.00000000',
            'rate_to_base'    => '1.00000000',
            'min_sell'        => '10.00000000',
            'max_sell'        => '5000.00000000',
            'min_buy'         => '10.00000000',
            'max_buy'         => '5000.00000000',
            'buy_fixed_charge'    => '0.00000000',
            'buy_percent_charge'  => 0.0,
            'sell_fixed_charge'   => '0.00000000',
            'sell_percent_charge' => 0.0,
            'percent_decrease_for_buy'  => 0.0,
            'percent_increase_for_sell' => 0.0,
            'available_for_buy'  => true,
            'available_for_sell' => true,
            'decimal_places'     => 6,
        ]);

        $usdc = \App\Models\Currency::factory()->create([
            'code'            => 'USDC',
            'name'            => 'USD Coin',
            'symbol'          => '$',
            'type'            => 'stablecoin',
            'status'          => 'active',
            'conversion_rate' => '1.00000000',
            'rate_to_base'    => '1.00000000',
            'min_sell'        => '10.00000000',
            'max_sell'        => '5000.00000000',
            'min_buy'         => '10.00000000',
            'max_buy'         => '5000.00000000',
            'buy_fixed_charge'    => '0.00000000',
            'buy_percent_charge'  => 0.0,
            'sell_fixed_charge'   => '0.00000000',
            'sell_percent_charge' => 0.0,
            'percent_decrease_for_buy'  => 0.0,
            'percent_increase_for_sell' => 0.0,
            'available_for_buy'  => true,
            'available_for_sell' => true,
            'decimal_places'     => 6,
        ]);

        return [$usdt, $usdc];
    }

    protected function makeTrc20Network(): \App\Models\Network
    {
        return \App\Models\Network::factory()->create([
            'name'                   => 'TRON (TRC-20)',
            'identifier'             => 'TRC20',
            'required_confirmations' => 20,
            'deposit_enabled'        => true,
            'withdrawal_enabled'     => true,
            'active'                 => true,
        ]);
    }

    protected function linkAssetNetwork(
        \App\Models\Currency $currency,
        \App\Models\Network  $network,
        array $overrides = [],
    ): \App\Models\AssetNetwork {
        return \App\Models\AssetNetwork::create(array_merge([
            'currency_id'        => $currency->id,
            'network_id'         => $network->id,
            'contract_address'   => null,
            'decimals'           => 6,
            'min_deposit'        => '10.00000000',
            'max_deposit'        => '5000.00000000',
            'min_withdrawal'     => '10.00000000',
            'max_withdrawal'     => '5000.00000000',
            'withdrawal_fee'     => '1.00000000',
            'deposit_enabled'    => true,
            'withdrawal_enabled' => true,
        ], $overrides));
    }

    protected function allowAllJurisdictions(): void
    {
        \App\Models\JurisdictionRule::firstOrCreate(
            [
                'country_code'  => '*',
                'customer_type' => '*',
                'product'       => '*',
                'asset_code'    => '*',
            ],
            [
                'allowed'                => true,
                'kyc_level_required'     => 1,
                'daily_limit'            => null,
                'monthly_limit'          => null,
                'per_transaction_limit'  => null,
                'manual_review_required' => false,
                'active'                 => true,
            ]
        );
    }
}
