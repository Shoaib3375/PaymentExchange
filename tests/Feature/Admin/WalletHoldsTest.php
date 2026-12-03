<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Currency;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletHold;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FE-M10: Wallet holds and transactions sub-route tests.
 *
 * AT-M10: holds endpoint returns active holds; transactions endpoint returns
 * paginated transactions.
 */
class WalletHoldsTest extends TestCase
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

    private function makeWalletWithCurrency(): array
    {
        $user     = User::factory()->create();
        $currency = Currency::factory()->create(['code' => 'WH_USD', 'status' => 'active']);
        $wallet   = Wallet::create([
            'user_id'     => $user->id,
            'currency_id' => $currency->id,
            'balance'     => '500.00000000',
            'status'      => 'active',
        ]);

        return [$wallet, $user, $currency];
    }

    public function test_wallet_holds_requires_authentication(): void
    {
        [$wallet] = $this->makeWalletWithCurrency();

        $this->getJson("/api/v1/admin/wallets/{$wallet->id}/holds")
            ->assertUnauthorized();
    }

    public function test_wallet_holds_returns_paginated_holds(): void
    {
        $admin = $this->adminUser();
        [$wallet, $user, $currency] = $this->makeWalletWithCurrency();

        // Create an active hold
        WalletHold::create([
            'wallet_id'      => $wallet->id,
            'user_id'        => $user->id,
            'asset_id'       => $currency->id,
            'amount'         => '100.00000000',
            'settled_amount' => '0.00000000',
            'purpose'        => 'WITHDRAWAL',
            'reference_type' => 'withdraw_requests',
            'reference_id'   => '1',
            'state'          => WalletHold::STATE_RESERVED,
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/wallets/{$wallet->id}/holds");

        $response->assertOk()
            ->assertJsonStructure(['data', 'current_page', 'total', 'per_page']);

        $holds = $response->json('data');
        $this->assertCount(1, $holds);
        $this->assertEquals(WalletHold::STATE_RESERVED, $holds[0]['state']);
    }

    public function test_wallet_holds_returns_active_holds(): void
    {
        $admin = $this->adminUser();
        [$wallet, $user, $currency] = $this->makeWalletWithCurrency();

        // Active hold
        WalletHold::create([
            'wallet_id'      => $wallet->id,
            'user_id'        => $user->id,
            'asset_id'       => $currency->id,
            'amount'         => '50.00000000',
            'settled_amount' => '0.00000000',
            'purpose'        => 'EXCHANGE',
            'reference_type' => 'orders',
            'reference_id'   => '10',
            'state'          => WalletHold::STATE_RESERVED,
        ]);

        // Terminal hold — should still be returned (all holds shown, not just active)
        WalletHold::create([
            'wallet_id'      => $wallet->id,
            'user_id'        => $user->id,
            'asset_id'       => $currency->id,
            'amount'         => '25.00000000',
            'settled_amount' => '25.00000000',
            'purpose'        => 'FEE',
            'reference_type' => 'orders',
            'reference_id'   => '11',
            'state'          => WalletHold::STATE_SETTLED,
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/wallets/{$wallet->id}/holds");

        $response->assertOk();
        $holds = $response->json('data');
        // Both holds are returned (no default filter)
        $this->assertCount(2, $holds);

        // amount fields must be strings
        foreach ($holds as $hold) {
            $this->assertIsString($hold['amount'], "hold amount must be a string");
            $this->assertIsString($hold['settled_amount'], "settled_amount must be a string");
        }
    }

    public function test_wallet_holds_can_filter_by_state(): void
    {
        $admin = $this->adminUser();
        [$wallet, $user, $currency] = $this->makeWalletWithCurrency();

        WalletHold::create([
            'wallet_id'      => $wallet->id,
            'user_id'        => $user->id,
            'asset_id'       => $currency->id,
            'amount'         => '50.00000000',
            'settled_amount' => '0.00000000',
            'purpose'        => 'WITHDRAWAL',
            'reference_type' => 'orders',
            'reference_id'   => '20',
            'state'          => WalletHold::STATE_RESERVED,
        ]);

        WalletHold::create([
            'wallet_id'      => $wallet->id,
            'user_id'        => $user->id,
            'asset_id'       => $currency->id,
            'amount'         => '25.00000000',
            'settled_amount' => '25.00000000',
            'purpose'        => 'FEE',
            'reference_type' => 'orders',
            'reference_id'   => '21',
            'state'          => WalletHold::STATE_SETTLED,
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/wallets/{$wallet->id}/holds?state=RESERVED");

        $response->assertOk();
        $holds = $response->json('data');
        $this->assertCount(1, $holds);
        $this->assertEquals(WalletHold::STATE_RESERVED, $holds[0]['state']);
    }

    public function test_wallet_transactions_requires_authentication(): void
    {
        [$wallet] = $this->makeWalletWithCurrency();

        $this->getJson("/api/v1/admin/wallets/{$wallet->id}/transactions")
            ->assertUnauthorized();
    }

    public function test_wallet_transactions_returns_paginated_list(): void
    {
        $admin = $this->adminUser();
        [$wallet] = $this->makeWalletWithCurrency();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/wallets/{$wallet->id}/transactions");

        $response->assertOk()
            ->assertJsonStructure(['data', 'current_page', 'total', 'per_page']);
    }
}
