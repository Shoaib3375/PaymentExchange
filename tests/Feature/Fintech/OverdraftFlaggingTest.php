<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech;

use App\Models\WalletHold;
use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Feature tests for overdraft / negative balance detection (FE-M04).
 *
 * Tests:
 *   - A wallet with reserved > total sets negative=true in the balance result
 *   - A warning is logged when negative=true
 *   - No auto-correction is attempted (balance unchanged)
 *
 * Setup deliberately bypasses HoldService to inject an overdraft condition.
 */
class OverdraftFlaggingTest extends TestCase
{
    private WalletBalanceReader $reader;
    private int $walletId;
    private int $assetId;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'fintech.wallet.holds_enabled' => true,
            'fintech.ledger.enabled'       => false,
        ]);

        $this->reader = new WalletBalanceReader();

        $this->userId = DB::table('users')->insertGetId([
            'name'       => 'Overdraft Test ' . uniqid(),
            'username'   => 'testuser_' . uniqid(),
            'email'      => 'overdraft_' . uniqid() . '@example.com',
            'password'   => bcrypt('pass'),
            'country'    => 'US',
            'status'     => 'active',
            'kyc_status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assetId = DB::table('currencies')->insertGetId([
            'code'                      => 'OD' . rand(100, 999),
            'name'                      => 'Overdraft Test ' . uniqid(),
            'symbol'                    => 'D',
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
            'balance'         => '50.00000000',  // only 50 available
            'frozen_balance'  => '0.00000000',
            'pending_balance' => '0.00000000',
            'status'          => 'active',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        // Directly inject a hold for 500 (bypassing HoldService — simulating overdraft)
        DB::table('balance_holds')->insert(['hold_kind' => 'wallet', 
            'wallet_id'      => $this->walletId,
            'user_id'        => $this->userId,
            'asset_id'       => $this->assetId,
            'amount'         => '500.000000000000000000',
            'settled_amount' => '0.000000000000000000',
            'purpose'        => WalletHold::PURPOSE_WITHDRAWAL,
            'reference_type' => 'withdraw_request',
            'reference_key'   => '50001',
            'state'          => WalletHold::STATE_RESERVED,
            'expires_at'     => now()->addDays(7),
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: negative=true when reserved > total
    // ─────────────────────────────────────────────────────────────────────────

    public function test_negative_flag_set_when_reserved_exceeds_total(): void
    {
        Log::shouldReceive('warning')->once();

        $balance = $this->reader->getBalance($this->walletId, $this->assetId);

        $this->assertTrue($balance['negative'],
            'negative flag should be true when reserved > total');

        $this->assertLessThan(0, bccomp($balance['available'], '0', 18),
            'available should be negative');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: warning is logged when negative balance detected
    // ─────────────────────────────────────────────────────────────────────────

    public function test_warning_logged_on_negative_balance(): void
    {
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context) {
                return str_contains($message, 'available balance is negative')
                    && isset($context['wallet_id'])
                    && $context['wallet_id'] === $this->walletId;
            });

        $this->reader->getBalance($this->walletId, $this->assetId);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: no auto-correction (wallet balance unchanged after getBalance call)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_no_auto_correction_on_negative_balance(): void
    {
        Log::shouldReceive('warning')->once();

        $this->reader->getBalance($this->walletId, $this->assetId);

        // The wallet balance must remain unchanged
        $walletBalance = DB::table('wallets')->where('id', $this->walletId)->value('balance');
        $this->assertEquals('50.00000000', $walletBalance,
            'getBalance must not modify wallet.balance (no auto-correction)');

        // The hold must remain unchanged
        $holdCount = \App\Services\Fintech\HoldStore::wallet()
            ->where('wallet_id', $this->walletId)
            ->where('state', WalletHold::STATE_RESERVED)
            ->count();
        $this->assertEquals(1, $holdCount,
            'getBalance must not modify holds (no auto-correction)');
    }
}
