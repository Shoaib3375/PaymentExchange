<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    // DatabaseTransactions wraps every test in a DB transaction and rolls it
    // back when the test finishes — no data is ever committed or wiped.
    // This replaces RefreshDatabase which ran migrate:fresh and destroyed data.
    use DatabaseTransactions;

    /**
     * Tests use the dedicated paymentexchange_test PostgreSQL database.
     * DatabaseTransactions never modifies schema or persists data — every
     * write is rolled back automatically after each test.
     *
     * Run tests inside Docker:
     *   docker exec payment-exchange-app php artisan test --testsuite=Feature
     *   docker exec payment-exchange-app php artisan test --testsuite=Unit
     */
    protected $connectionsToTransact = ['pgsql'];

    protected function setUp(): void
    {
        // ── Hard guard: refuse to run against the production database ─────────
        // Pre-boot: config() is unavailable before parent::setUp(), so check the env value.
        $dbEnv = getenv('DB_DATABASE') ?: '';

        if ($dbEnv === 'paymentexchange') {
            fwrite(STDERR, "\n\n⛔  REFUSED: Tests are pointed at the production database '{$dbEnv}'.\n");
            fwrite(STDERR, "    Tests MUST run against 'paymentexchange_test'.\n");
            fwrite(STDERR, "    Ensure APP_ENV=testing and DB_DATABASE=paymentexchange_test in .env.testing\n\n");
            exit(1);
        }

        parent::setUp();

        // Phase 2B-3 (design D-A6): the existing suites turn hold/governance flags on without audit. Keep
        // their characterization by not enforcing the AUDIT_REQUIRED gate by default in tests; every
        // phase2b3 test that exercises the gate sets fintech.audit.required_for_activation=true itself.
        // Production default stays true (config/fintech.php).
        config(['fintech.audit.required_for_activation' => false]);
        \App\Support\Fintech\AuditActivationGate::resetLogState();

        // Post-boot: also verify the resolved config value.
        if (config('database.connections.pgsql.database') === 'paymentexchange') {
            throw new \RuntimeException("REFUSED: tests resolved to the production database 'paymentexchange'.");
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    protected function makeUser(array $overrides = []): \App\Models\User
    {
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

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
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $admin = \App\Models\User::factory()->create(array_merge([
            'status'   => 'active',
            'is_admin' => true,
        ], $overrides));

        $admin->assignRole('admin');

        // FE-M09a: seed and assign the granular view-* and common permissions that
        // admin users need in tests (additive — keeps the existing 'admin' role intact).
        $viewPermissions = [
            'view-ledger', 'view-wallet', 'view-audit-log', 'view-reconciliation',
            'view-webhooks', 'view-provider-logs', 'view-maker-checker',
            'view-permission-history',
        ];
        $writePermissions = [
            'post-ledger-entry', 'reverse-ledger-entry', 'freeze-wallet',
            'adjust-wallet-balance', 'approve-withdrawal', 'reject-withdrawal',
            'resolve-reconciliation-case', 'replay-webhooks',
            'approve-maker-checker', 'emergency-override',
            'manage-roles', 'manage-permissions',
            'manage-fee-config', 'manage-rate-config', 'manage-asset-config',
            'manage-withdrawal-limits', 'manage-provider-config',
        ];
        foreach (array_merge($viewPermissions, $writePermissions) as $perm) {
            \Spatie\Permission\Models\Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $admin->givePermissionTo(array_merge($viewPermissions, $writePermissions));

        return $admin;
    }

    protected function makeOrGetTestProvider(): \App\Models\LiquidityProvider
    {
        return \App\Models\LiquidityProvider::firstOrCreate(
            ['identifier' => 'test_provider_fixture'],
            [
                'legal_name'             => 'Test Provider Fixture',
                'status'                 => 'production',
                'risk_rating'            => 'low',
                'max_unsettled_exposure' => '9999.00',
                'max_daily_volume'       => '9999.00',
                'active'                 => true,
                'circuit_open'           => false,
                'consecutive_failures'   => 0,
                'degraded'               => false,
            ]
        );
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
