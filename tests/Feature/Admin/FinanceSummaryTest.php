<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Currency;
use App\Models\User;
use App\Models\Wallet;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FE-M10: Finance summary endpoint tests.
 *
 * AT-M10: finance/summary returns per-asset arrays with decimal string amounts.
 */
class FinanceSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function adminUser(): User
    {
        return $this->makeAdmin();
    }

    public function test_finance_summary_requires_authentication(): void
    {
        $response = $this->getJson('/api/v1/admin/finance/summary');

        $response->assertUnauthorized();
    }

    public function test_finance_summary_returns_all_required_keys(): void
    {
        $admin = $this->adminUser();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/finance/summary');

        $response->assertOk()
            ->assertJsonStructure([
                'customer_liabilities_by_asset',
                'custody_assets_by_asset',
                'available_funds_by_asset',
                'reserved_funds_by_asset',
                'fee_revenue_by_asset',
                'outstanding_settlement_balances',
            ]);
    }

    public function test_customer_liabilities_is_per_asset_array(): void
    {
        $admin = $this->adminUser();

        // Create two wallets with different currencies
        $usd = Currency::factory()->create(['code' => 'USD_TEST', 'status' => 'active']);
        $btc = Currency::factory()->create(['code' => 'BTC_TEST', 'status' => 'active']);

        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'currency_id' => $usd->id, 'balance' => '100.00000000', 'status' => 'active']);
        Wallet::create(['user_id' => $user->id, 'currency_id' => $btc->id, 'balance' => '0.50000000', 'status' => 'active']);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/finance/summary');

        $response->assertOk();

        $liabilities = $response->json('customer_liabilities_by_asset');

        // Must be an array
        $this->assertIsArray($liabilities);

        // Each entry must have asset_code and total keys
        foreach ($liabilities as $entry) {
            $this->assertArrayHasKey('asset_code', $entry);
            $this->assertArrayHasKey('total', $entry);

            // total must be a string — never a float
            $this->assertIsString($entry['total'], "total for {$entry['asset_code']} must be a string");
        }
    }

    public function test_all_amounts_are_strings_not_floats(): void
    {
        $admin = $this->adminUser();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/finance/summary');

        $response->assertOk();

        $keys = [
            'customer_liabilities_by_asset',
            'custody_assets_by_asset',
            'available_funds_by_asset',
            'reserved_funds_by_asset',
            'fee_revenue_by_asset',
            'outstanding_settlement_balances',
        ];

        foreach ($keys as $key) {
            $items = $response->json($key);
            $this->assertIsArray($items);

            foreach ($items as $item) {
                $this->assertArrayHasKey('total', $item, "Missing 'total' in {$key}");
                // JSON decodes numbers as int/float; strings come back as strings
                $this->assertIsString($item['total'], "'{$key}' total must be a string, not float/int");
            }
        }
    }

    public function test_finance_summary_keeps_precision_and_subtracts_active_hold_once(): void
    {
        $admin = $this->adminUser();

        $ccy  = Currency::factory()->create(['code' => 'PREC_T', 'status' => 'active']);
        $user = User::factory()->create();
        $wallet = Wallet::create(['user_id' => $user->id, 'currency_id' => $ccy->id, 'balance' => '12345678901.12345678', 'status' => 'active']);

        \App\Models\WalletHold::create([
            'wallet_id'      => $wallet->id,
            'user_id'        => $user->id,
            'asset_id'       => $ccy->id,
            'amount'         => '0.12345678',
            'settled_amount' => '0',
            'purpose'        => 'WITHDRAWAL',
            'reference_type' => 'withdraw_requests',
            'reference_id'   => '1',
            'state'          => \App\Models\WalletHold::STATE_RESERVED,
        ]);

        $json = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/finance/summary')->assertOk();

        $pick = fn (string $key) => collect($json->json($key))->firstWhere('asset_code', 'PREC_T')['total'];

        $this->assertSame('12345678901.12345678', $pick('customer_liabilities_by_asset'));
        $this->assertSame('0.12345678', $pick('reserved_funds_by_asset'));
        $this->assertSame('12345678901.00000000', $pick('available_funds_by_asset'));
    }

    public function test_no_cross_asset_summation_in_customer_liabilities(): void
    {
        $admin = $this->adminUser();

        $usd = Currency::factory()->create(['code' => 'USD_T2', 'status' => 'active']);
        $btc = Currency::factory()->create(['code' => 'BTC_T2', 'status' => 'active']);

        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'currency_id' => $usd->id, 'balance' => '200.00000000', 'status' => 'active']);
        Wallet::create(['user_id' => $user->id, 'currency_id' => $btc->id, 'balance' => '1.00000000', 'status' => 'active']);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/finance/summary');

        $response->assertOk();

        $liabilities = $response->json('customer_liabilities_by_asset');

        // Extract codes
        $codes = array_column($liabilities, 'asset_code');

        // Both assets should appear separately, never combined
        $this->assertContains('USD_T2', $codes, 'USD_T2 should appear as a separate entry');
        $this->assertContains('BTC_T2', $codes, 'BTC_T2 should appear as a separate entry');

        // No single entry should contain both assets' amounts combined
        foreach ($liabilities as $entry) {
            if ($entry['asset_code'] === 'USD_T2') {
                // Should be 200, not 201 (200+1)
                $this->assertStringStartsWith('200', $entry['total'], 'USD_T2 must not include BTC_T2 amount');
            }
        }
    }

    public function test_reserved_funds_exclude_settled_portion_of_partially_settled_hold(): void
    {
        $admin = $this->adminUser();
        $ccy  = Currency::factory()->create(['code' => 'PSET_T', 'status' => 'active']);
        $user = User::factory()->create();
        $wallet = Wallet::create(['user_id' => $user->id, 'currency_id' => $ccy->id, 'balance' => '10.00000000', 'status' => 'active']);
        \App\Models\WalletHold::create([
            'wallet_id'      => $wallet->id,
            'user_id'        => $user->id,
            'asset_id'       => $ccy->id,
            'amount'         => '4.00000000',
            'settled_amount' => '1.50000000',
            'purpose'        => 'WITHDRAWAL',
            'reference_type' => 'withdraw_requests',
            'reference_id'   => '2',
            'state'          => \App\Models\WalletHold::STATE_PARTIALLY_SETTLED,
        ]);

        $json = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/finance/summary')->assertOk();
        $pick = fn (string $key) => collect($json->json($key))->firstWhere('asset_code', 'PSET_T')['total'];

        $this->assertSame('2.50000000', $pick('reserved_funds_by_asset'));
        $this->assertSame('7.50000000', $pick('available_funds_by_asset'));
    }
}