<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech;

use App\Models\WalletHold;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Feature tests for fintech:expire-holds command (FE-M04).
 *
 * Tests that the command:
 *   - Expires holds whose expires_at < now() with state RESERVED or PENDING
 *   - Writes an outbox event hold.expired
 *   - Is idempotent (re-running does not change already-expired holds)
 */
class HoldExpiryCommandTest extends TestCase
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
            'name'       => 'Expiry Test ' . uniqid(),
            'username'   => 'testuser_' . uniqid(),
            'email'      => 'expiry_' . uniqid() . '@example.com',
            'password'   => bcrypt('pass'),
            'country'    => 'US',
            'status'     => 'active',
            'kyc_status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assetId = DB::table('currencies')->insertGetId([
            'code'                      => 'EXP' . rand(100, 999),
            'name'                      => 'Expiry Test Currency ' . uniqid(),
            'symbol'                    => 'E',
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
    // Test: expired hold gets transitioned to EXPIRED state
    // ─────────────────────────────────────────────────────────────────────────

    public function test_command_expires_overdue_reserved_hold(): void
    {
        // Create a hold with expires_at 5 minutes in the past
        $holdId = DB::table('balance_holds')->insertGetId(['hold_kind' => 'wallet', 
            'wallet_id'      => $this->walletId,
            'user_id'        => $this->userId,
            'asset_id'       => $this->assetId,
            'amount'         => '200.000000000000000000',
            'settled_amount' => '0.000000000000000000',
            'purpose'        => WalletHold::PURPOSE_WITHDRAWAL,
            'reference_type' => 'withdraw_request',
            'reference_key'   => '10001',
            'state'          => WalletHold::STATE_RESERVED,
            'expires_at'     => now()->subMinutes(5),
            'created_at'     => now()->subMinutes(10),
            'updated_at'     => now()->subMinutes(10),
        ]);

        $exitCode = Artisan::call('fintech:expire-holds');

        $this->assertEquals(0, $exitCode, 'Command should exit 0');

        $hold = WalletHold::find($holdId);
        $this->assertNotNull($hold);
        $this->assertEquals(WalletHold::STATE_EXPIRED, $hold->state,
            'Hold state should be EXPIRED after command runs');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: outbox event hold.expired was written
    // ─────────────────────────────────────────────────────────────────────────

    public function test_command_writes_outbox_event_on_expiry(): void
    {
        $holdId = DB::table('balance_holds')->insertGetId(['hold_kind' => 'wallet', 
            'wallet_id'      => $this->walletId,
            'user_id'        => $this->userId,
            'asset_id'       => $this->assetId,
            'amount'         => '100.000000000000000000',
            'settled_amount' => '0.000000000000000000',
            'purpose'        => WalletHold::PURPOSE_WITHDRAWAL,
            'reference_type' => 'withdraw_request',
            'reference_key'   => '10002',
            'state'          => WalletHold::STATE_RESERVED,
            'expires_at'     => now()->subMinutes(3),
            'created_at'     => now()->subMinutes(8),
            'updated_at'     => now()->subMinutes(8),
        ]);

        $outboxCountBefore = DB::table('outbox_events')
            ->where('event_type', 'hold.expired')
            ->count();

        Artisan::call('fintech:expire-holds');

        $outboxCountAfter = DB::table('outbox_events')
            ->where('event_type', 'hold.expired')
            ->count();

        $this->assertGreaterThan($outboxCountBefore, $outboxCountAfter,
            'An outbox event hold.expired should be written when a hold is expired');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: re-running command is idempotent (count stays the same)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_command_is_idempotent_on_second_run(): void
    {
        $holdId = DB::table('balance_holds')->insertGetId(['hold_kind' => 'wallet', 
            'wallet_id'      => $this->walletId,
            'user_id'        => $this->userId,
            'asset_id'       => $this->assetId,
            'amount'         => '50.000000000000000000',
            'settled_amount' => '0.000000000000000000',
            'purpose'        => WalletHold::PURPOSE_WITHDRAWAL,
            'reference_type' => 'withdraw_request',
            'reference_key'   => '10003',
            'state'          => WalletHold::STATE_RESERVED,
            'expires_at'     => now()->subMinutes(2),
            'created_at'     => now()->subMinutes(7),
            'updated_at'     => now()->subMinutes(7),
        ]);

        // Run twice
        Artisan::call('fintech:expire-holds');
        Artisan::call('fintech:expire-holds');

        // The hold should be EXPIRED (not changed back or errored)
        $hold = WalletHold::find($holdId);
        $this->assertEquals(WalletHold::STATE_EXPIRED, $hold->state,
            'Hold should remain EXPIRED on second run (idempotent)');

        // Exactly one EXPIRED hold exists for this holdId
        $count = \App\Services\Fintech\HoldStore::wallet()
            ->where('id', $holdId)
            ->where('state', WalletHold::STATE_EXPIRED)
            ->count();

        $this->assertEquals(1, $count, 'Exactly one EXPIRED hold should exist');
    }
}
