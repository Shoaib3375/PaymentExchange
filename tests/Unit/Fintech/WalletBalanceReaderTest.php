<?php

declare(strict_types=1);

namespace Tests\Unit\Fintech;

use App\Models\WalletHold;
use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Unit tests for WalletBalanceReader (FE-M04, shadow-only).
 *
 * These tests use the real PostgreSQL test DB via DatabaseTransactions.
 * All tests enable config('fintech.wallet.holds_enabled', true) in setUp().
 */
class WalletBalanceReaderTest extends TestCase
{
    private WalletBalanceReader $reader;
    private int $walletId;
    private int $assetId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'fintech.wallet.holds_enabled' => true,
            'fintech.ledger.enabled'       => false, // use wallets.balance as source of truth
        ]);

        $this->reader = new WalletBalanceReader();

        // Create a minimal wallet row for testing
        $userId = DB::table('users')->insertGetId([
            'name'       => 'Hold Test User ' . uniqid(),
            'username'   => 'holdtest_' . uniqid(),
            'email'      => 'holdtest_' . uniqid() . '@example.com',
            'password'   => bcrypt('password'),
            'status'     => 'active',
            'kyc_status' => 'approved',
            'country'    => 'US',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $currencyId = DB::table('currencies')->insertGetId([
            'code'                      => 'TST' . rand(100, 999),
            'name'                      => 'Test Asset ' . uniqid(),
            'symbol'                    => 'T',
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
            'user_id'         => $userId,
            'currency_id'     => $currencyId,
            'balance'         => '1000.00000000',
            'frozen_balance'  => '0.00000000',
            'pending_balance' => '0.00000000',
            'status'          => 'active',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        $this->assetId = $currencyId;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: available = total - reserved (formula correctness)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_available_equals_total_minus_reserved(): void
    {
        // Insert a RESERVED hold for 300 on a wallet with balance 1000
        DB::table('balance_holds')->insert(['hold_kind' => 'wallet', 
            'wallet_id'      => $this->walletId,
            'user_id'        => DB::table('wallets')->where('id', $this->walletId)->value('user_id'),
            'asset_id'       => $this->assetId,
            'amount'         => '300.000000000000000000',
            'settled_amount' => '0.000000000000000000',
            'purpose'        => 'WITHDRAWAL',
            'reference_type' => 'withdraw_request',
            'reference_key'   => '1',
            'state'          => WalletHold::STATE_RESERVED,
            'expires_at'     => now()->addDays(7),
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $balance = $this->reader->getBalance($this->walletId, $this->assetId);

        $this->assertEquals('1000.000000000000000000', $balance['total']);
        $this->assertEquals('300.000000000000000000', $balance['reserved']);
        $this->assertEquals('700.000000000000000000', $balance['available']);
        $this->assertFalse($balance['negative']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: reserved sum includes PENDING, RESERVED, PARTIALLY_SETTLED holds
    //       but NOT SETTLED / RELEASED / EXPIRED
    // ─────────────────────────────────────────────────────────────────────────

    public function test_reserved_includes_active_states_excludes_terminal_states(): void
    {
        $userId = DB::table('wallets')->where('id', $this->walletId)->value('user_id');

        $states = [
            // Active states that SHOULD be included in reserved
            WalletHold::STATE_PENDING           => '100.000000000000000000',
            WalletHold::STATE_RESERVED          => '150.000000000000000000',
            WalletHold::STATE_PARTIALLY_SETTLED => '50.000000000000000000',
            // Terminal states that MUST NOT be included in reserved
            WalletHold::STATE_SETTLED           => '200.000000000000000000',
            WalletHold::STATE_RELEASED          => '75.000000000000000000',
            WalletHold::STATE_EXPIRED           => '25.000000000000000000',
        ];

        $refCounter = 100;
        foreach ($states as $state => $amount) {
            DB::table('balance_holds')->insert(['hold_kind' => 'wallet', 
                'wallet_id'      => $this->walletId,
                'user_id'        => $userId,
                'asset_id'       => $this->assetId,
                'amount'         => $amount,
                // Phase 2B-1: a SETTLED hold is fully settled (DB CHECK bh_wallet_settled_coherent).
                'settled_amount' => $state === WalletHold::STATE_SETTLED
                                    ? $amount
                                    : ($state === WalletHold::STATE_PARTIALLY_SETTLED ? '50.000000000000000000' : '0.000000000000000000'),
                'purpose'        => 'WITHDRAWAL',
                'reference_type' => 'withdraw_request',
                'reference_key'   => (string) $refCounter++,
                'state'          => $state,
                'expires_at'     => now()->addDays(7),
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
        }

        $balance = $this->reader->getBalance($this->walletId, $this->assetId);

        // PENDING(100) + RESERVED(150) + PARTIALLY_SETTLED(50 - 50 settled = 0) = 250
        // Wait - for PARTIALLY_SETTLED: amount=50, settled=50, remaining=0
        // Actually: PENDING remaining = 100, RESERVED remaining = 150, PARTIALLY_SETTLED remaining = 0
        // Total active reserved = 250
        $expectedReserved = bcadd(
            bcadd('100.000000000000000000', '150.000000000000000000', 18),
            '0.000000000000000000', // PARTIALLY_SETTLED: 50 - 50 = 0 remaining
            18
        );

        $this->assertEquals($expectedReserved, $balance['reserved'],
            'Reserved should only sum PENDING, RESERVED, PARTIALLY_SETTLED holds by their remaining amount');
        $this->assertFalse($balance['negative']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: negative balance returns negative=true and logs warning
    // ─────────────────────────────────────────────────────────────────────────

    public function test_negative_available_sets_negative_flag_and_logs_warning(): void
    {
        // Set wallet balance to 100, reserve 500 (bypassing HoldService for setup)
        DB::table('wallets')->where('id', $this->walletId)->update(['balance' => '100.00000000']);

        $userId = DB::table('wallets')->where('id', $this->walletId)->value('user_id');

        DB::table('balance_holds')->insert(['hold_kind' => 'wallet', 
            'wallet_id'      => $this->walletId,
            'user_id'        => $userId,
            'asset_id'       => $this->assetId,
            'amount'         => '500.000000000000000000',
            'settled_amount' => '0.000000000000000000',
            'purpose'        => 'WITHDRAWAL',
            'reference_type' => 'withdraw_request',
            'reference_key'   => '9999',
            'state'          => WalletHold::STATE_RESERVED,
            'expires_at'     => now()->addDays(7),
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context) {
                return str_contains($message, 'available balance is negative');
            });

        $balance = $this->reader->getBalance($this->walletId, $this->assetId);

        $this->assertTrue($balance['negative'], 'negative flag should be true when available < 0');
        $this->assertLessThan(0, bccomp($balance['available'], '0', 18));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: zero available does not trigger negative flag
    // ─────────────────────────────────────────────────────────────────────────

    public function test_zero_available_does_not_trigger_negative_flag(): void
    {
        // Set wallet balance to exactly 300, reserve exactly 300
        DB::table('wallets')->where('id', $this->walletId)->update(['balance' => '300.00000000']);

        $userId = DB::table('wallets')->where('id', $this->walletId)->value('user_id');

        DB::table('balance_holds')->insert(['hold_kind' => 'wallet', 
            'wallet_id'      => $this->walletId,
            'user_id'        => $userId,
            'asset_id'       => $this->assetId,
            'amount'         => '300.000000000000000000',
            'settled_amount' => '0.000000000000000000',
            'purpose'        => 'WITHDRAWAL',
            'reference_type' => 'withdraw_request',
            'reference_key'   => '8888',
            'state'          => WalletHold::STATE_RESERVED,
            'expires_at'     => now()->addDays(7),
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        // No Log::warning should be emitted for exactly zero available
        Log::shouldReceive('warning')->never();

        $balance = $this->reader->getBalance($this->walletId, $this->assetId);

        $this->assertEquals(0, bccomp($balance['available'], '0', 18),
            'Available should be exactly 0');
        $this->assertFalse($balance['negative'],
            'negative flag must be false when available == 0');
    }
}
