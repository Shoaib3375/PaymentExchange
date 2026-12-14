<?php

declare(strict_types=1);

namespace Tests\Unit\Fintech;

use App\Exceptions\Fintech\InvalidHoldTransitionException;
use App\Models\WalletHold;
use App\Services\Fintech\HoldService;
use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Unit tests for HoldService state machine transitions (FE-M04).
 *
 * Tests valid and invalid transitions per the M04 state machine:
 *
 *   RESERVED          → SETTLED    (fullSettle)
 *   RESERVED          → RELEASED   (release)
 *   RESERVED          → EXPIRED    (expire)
 *   PENDING           → RELEASED   (release)
 *   PARTIALLY_SETTLED → SETTLED    (fullSettle / partialSettle to completion)
 *   PARTIALLY_SETTLED → RELEASED   (release)
 *   SETTLED           → RELEASED   (INVALID — throws)
 *   EXPIRED           → RESERVED   (INVALID — throws)
 *
 * All tests enable config('fintech.wallet.holds_enabled', true) in setUp().
 */
class HoldServiceTransitionsTest extends TestCase
{
    private HoldService $service;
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

        $this->service = new HoldService(
            new WalletBalanceReader(),
            null,
            null,
        );

        $this->userId = DB::table('users')->insertGetId([
            'name'       => 'Transition Test ' . uniqid(),
            'username'   => 'trans_' . uniqid(),
            'email'      => 'trans_' . uniqid() . '@example.com',
            'password'   => bcrypt('pass'),
            'status'     => 'active',
            'kyc_status' => 'approved',
            'country'    => 'US',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assetId = DB::table('currencies')->insertGetId([
            'code'                      => 'TR' . rand(100, 999),
            'name'                      => 'Transition Test Currency ' . uniqid(),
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
            'user_id'         => $this->userId,
            'currency_id'     => $this->assetId,
            'balance'         => '5000.00000000',
            'frozen_balance'  => '0.00000000',
            'pending_balance' => '0.00000000',
            'status'          => 'active',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helper: insert a hold with a given state directly (bypassing HoldService)
    // ─────────────────────────────────────────────────────────────────────────

    private function insertHold(string $state, string $amount = '100.000000000000000000', string $settledAmount = '0.000000000000000000'): WalletHold
    {
        $id = DB::table('balance_holds')->insertGetId(['hold_kind' => 'wallet', 
            'wallet_id'      => $this->walletId,
            'user_id'        => $this->userId,
            'asset_id'       => $this->assetId,
            'amount'         => $amount,
            'settled_amount' => $settledAmount,
            'purpose'        => WalletHold::PURPOSE_WITHDRAWAL,
            'reference_type' => 'withdraw_request',
            'reference_key'   => (string) rand(10000, 99999),
            'state'          => $state,
            'expires_at'     => now()->addDays(7),
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        return WalletHold::findOrFail($id);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Valid transitions
    // ─────────────────────────────────────────────────────────────────────────

    public function test_reserved_to_settled_via_full_settle(): void
    {
        $hold = $this->insertHold(WalletHold::STATE_RESERVED, '100.000000000000000000');

        $result = $this->service->fullSettle($hold->id, $this->userId, (string) Str::uuid());

        $this->assertEquals(WalletHold::STATE_SETTLED, $result->state);
        $this->assertEquals(0, bccomp($result->amount, $result->settled_amount, 18));
    }

    public function test_reserved_to_released(): void
    {
        $hold = $this->insertHold(WalletHold::STATE_RESERVED);

        $result = $this->service->release($hold->id, 'test release', $this->userId, (string) Str::uuid());

        $this->assertEquals(WalletHold::STATE_RELEASED, $result->state);
        $this->assertNotNull($result->released_at);
    }

    public function test_reserved_to_expired_via_expire(): void
    {
        $hold = $this->insertHold(WalletHold::STATE_RESERVED);

        $result = $this->service->expire($hold, (string) Str::uuid());

        $this->assertEquals(WalletHold::STATE_EXPIRED, $result->state);
    }

    public function test_pending_to_released(): void
    {
        $hold = $this->insertHold(WalletHold::STATE_PENDING);

        $result = $this->service->release($hold->id, 'cancel pending', $this->userId, (string) Str::uuid());

        $this->assertEquals(WalletHold::STATE_RELEASED, $result->state);
    }

    public function test_partially_settled_to_settled_via_full_settle(): void
    {
        // Insert PARTIALLY_SETTLED hold (60 of 100 already settled)
        $hold = $this->insertHold(WalletHold::STATE_PARTIALLY_SETTLED, '100.000000000000000000', '60.000000000000000000');

        $result = $this->service->fullSettle($hold->id, $this->userId, (string) Str::uuid());

        $this->assertEquals(WalletHold::STATE_SETTLED, $result->state);
    }

    public function test_partially_settled_to_released(): void
    {
        $hold = $this->insertHold(WalletHold::STATE_PARTIALLY_SETTLED, '100.000000000000000000', '40.000000000000000000');

        $result = $this->service->release($hold->id, 'partial release', $this->userId, (string) Str::uuid());

        $this->assertEquals(WalletHold::STATE_RELEASED, $result->state);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Invalid transitions
    // ─────────────────────────────────────────────────────────────────────────

    public function test_settled_to_released_throws_invalid_transition(): void
    {
        $hold = $this->insertHold(WalletHold::STATE_SETTLED, '100.000000000000000000', '100.000000000000000000');

        $this->expectException(InvalidHoldTransitionException::class);

        $this->service->release($hold->id, 'illegal release', $this->userId, (string) Str::uuid());
    }

    public function test_expired_cannot_be_expired_again(): void
    {
        $hold = $this->insertHold(WalletHold::STATE_EXPIRED);

        $this->expectException(InvalidHoldTransitionException::class);

        // expire() only allows PENDING or RESERVED source states
        $this->service->expire($hold, (string) Str::uuid());
    }

    public function test_released_cannot_be_full_settled(): void
    {
        $hold = $this->insertHold(WalletHold::STATE_RELEASED, '100.000000000000000000', '0.000000000000000000');

        $this->expectException(InvalidHoldTransitionException::class);

        $this->service->fullSettle($hold->id, $this->userId, (string) Str::uuid());
    }
}
