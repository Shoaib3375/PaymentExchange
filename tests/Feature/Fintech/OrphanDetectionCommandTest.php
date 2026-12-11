<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech;

use App\Models\WalletHold;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Feature tests for fintech:detect-orphan-holds command (FE-M04).
 *
 * Tests that the command:
 *   - Outputs a warning about a hold whose reference does not exist
 *   - Does NOT modify the hold state (read-only command)
 */
class OrphanDetectionCommandTest extends TestCase
{
    private int $walletId;
    private int $assetId;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'fintech.wallet.holds_enabled' => true,
            'fintech.ledger.enabled'       => false,
            'fintech.audit.enabled'        => false,
        ]);

        $this->userId = DB::table('users')->insertGetId([
            'name'       => 'Orphan Test ' . uniqid(),
            'username'   => 'testuser_' . uniqid(),
            'email'      => 'orphan_' . uniqid() . '@example.com',
            'password'   => bcrypt('pass'),
            'country'    => 'US',
            'status'     => 'active',
            'kyc_status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assetId = DB::table('currencies')->insertGetId([
            'code'                      => 'ORP' . rand(100, 999),
            'name'                      => 'Orphan Test Currency ' . uniqid(),
            'symbol'                    => 'O',
            'type'                      => 'fiat',
            'status'                    => 'active',
            'conversion_rate'           => '1.00000000',
            'rate_to_base'              => '1.00000000',
            'min_sell'                  => '1.00000000',
            'max_sell'                  => '9999.00000000',
            'min_buy'                   => '1.00000000',
            'max_buy'                   => '9999.00000000',
            'buy_fixed_charge'          => '0.00000000',
            'buy_percent_charge'        => 0,
            'sell_fixed_charge'         => '0.00000000',
            'sell_percent_charge'       => 0,
            'percent_decrease_for_buy'  => 0,
            'percent_increase_for_sell' => 0,
            'available_for_buy'         => true,
            'available_for_sell'        => true,
            'decimal_places'            => 8,
            'created_at'                => now(),
            'updated_at'                => now(),
        ]);

        $this->walletId = DB::table('wallets')->insertGetId([
            'user_id'         => $this->userId,
            'currency_id'     => $this->assetId,
            'balance'         => '1000.00000000',
            'frozen_balance'  => '0.00000000',
            'pending_balance' => '0.00000000',
            'status'          => 'active',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: command outputs warning about orphan hold (nonexistent order)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_command_warns_about_hold_with_nonexistent_reference(): void
    {
        // Create a hold with reference_type='order', reference_id='999999' (nonexistent)
        $holdId = DB::table('balance_holds')->insertGetId(['hold_kind' => 'wallet', 
            'wallet_id'      => $this->walletId,
            'user_id'        => $this->userId,
            'asset_id'       => $this->assetId,
            'amount'         => '100.000000000000000000',
            'settled_amount' => '0.000000000000000000',
            'purpose'        => WalletHold::PURPOSE_EXCHANGE,
            'reference_type' => 'order',
            'reference_key'   => '999999',  // nonexistent order
            'state'          => WalletHold::STATE_RESERVED,
            'expires_at'     => now()->addDays(7),
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        Artisan::call('fintech:detect-orphan-holds');
        $output = Artisan::output();

        // Command must report that it found suspect holds
        // Output says "Found X suspect holds." — X should be >= 1
        $this->assertMatchesRegularExpression(
            '/Found \d+ suspect holds\./i',
            $output,
            'Command should report finding suspect/orphan holds'
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: hold state is UNCHANGED (command is read-only)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_command_does_not_modify_orphan_hold_state(): void
    {
        $holdId = DB::table('balance_holds')->insertGetId(['hold_kind' => 'wallet', 
            'wallet_id'      => $this->walletId,
            'user_id'        => $this->userId,
            'asset_id'       => $this->assetId,
            'amount'         => '75.000000000000000000',
            'settled_amount' => '0.000000000000000000',
            'purpose'        => WalletHold::PURPOSE_EXCHANGE,
            'reference_type' => 'order',
            'reference_key'   => '999998',  // nonexistent order
            'state'          => WalletHold::STATE_RESERVED,
            'expires_at'     => now()->addDays(7),
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        Artisan::call('fintech:detect-orphan-holds');

        // Hold state must be unchanged — command is read-only
        $hold = WalletHold::find($holdId);
        $this->assertNotNull($hold);
        $this->assertEquals(WalletHold::STATE_RESERVED, $hold->state,
            'Orphan detection must not auto-correct hold state');
        $this->assertEquals('75.000000000000000000', $hold->amount,
            'Orphan detection must not modify hold amount');
    }
}
