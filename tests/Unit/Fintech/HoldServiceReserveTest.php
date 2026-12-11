<?php

declare(strict_types=1);

namespace Tests\Unit\Fintech;

use App\Domain\Audit\FinancialAuditWriter;
use App\Domain\Ledger\LedgerOutboxWriter;
use App\Exceptions\Fintech\GuestExchangeHoldException;
use App\Exceptions\Fintech\HoldsDisabledException;
use App\Exceptions\Fintech\InsufficientFundsException;
use App\Models\WalletHold;
use App\Services\Fintech\HoldService;
use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Unit tests for HoldService::reserve() (FE-M04, shadow-only).
 *
 * All tests enable config('fintech.wallet.holds_enabled', true) in setUp().
 */
class HoldServiceReserveTest extends TestCase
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
            'name'       => 'Reserve Test ' . uniqid(),
            'username'   => 'reserve_' . uniqid(),
            'email'      => 'reserve_' . uniqid() . '@example.com',
            'password'   => bcrypt('pass'),
            'status'     => 'active',
            'kyc_status' => 'approved',
            'country'    => 'US',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assetId = DB::table('currencies')->insertGetId([
            'code'                      => 'RES' . rand(100, 999),
            'name'                      => 'Reserve Test Currency ' . uniqid(),
            'symbol'                    => 'R',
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
    // Test: successful reserve creates hold in RESERVED state
    // ─────────────────────────────────────────────────────────────────────────

    public function test_successful_reserve_creates_hold_in_reserved_state(): void
    {
        $hold = $this->service->reserve(
            walletId:      $this->walletId,
            userId:        $this->userId,
            assetId:       $this->assetId,
            amount:        '300.000000000000000000',
            purpose:       WalletHold::PURPOSE_WITHDRAWAL,
            referenceType: 'withdraw_request',
            referenceId:   '1001',
            expiresAt:     now()->addDays(7),
            actorId:       $this->userId,
        );

        $this->assertInstanceOf(WalletHold::class, $hold);
        $this->assertEquals(WalletHold::STATE_RESERVED, $hold->state);
        $this->assertEquals($this->walletId, $hold->wallet_id);
        $this->assertEquals($this->assetId, $hold->asset_id);
        $this->assertEquals(0, bccomp('300.000000000000000000', (string) $hold->amount, 18));
        $this->assertEquals(0, bccomp('0', (string) $hold->settled_amount, 18));

        // Verify persisted in DB
        $this->assertDatabaseHas('balance_holds', [
            'id'    => $hold->id,
            'state' => WalletHold::STATE_RESERVED,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: insufficient funds throws InsufficientFundsException, no hold created
    // ─────────────────────────────────────────────────────────────────────────

    public function test_insufficient_funds_throws_exception_and_no_hold_created(): void
    {
        $this->expectException(InsufficientFundsException::class);

        $countBefore = \App\Services\Fintech\HoldStore::wallet()->where('wallet_id', $this->walletId)->count();

        try {
            $this->service->reserve(
                walletId:      $this->walletId,
                userId:        $this->userId,
                assetId:       $this->assetId,
                amount:        '9999.000000000000000000', // exceeds balance of 1000
                purpose:       WalletHold::PURPOSE_WITHDRAWAL,
                referenceType: 'withdraw_request',
                referenceId:   '2001',
                expiresAt:     now()->addDays(7),
                actorId:       $this->userId,
            );
        } finally {
            $countAfter = \App\Services\Fintech\HoldStore::wallet()->where('wallet_id', $this->walletId)->count();
            $this->assertEquals($countBefore, $countAfter, 'No hold should be created on insufficient funds');
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: idempotent reserve — same (wallet_id, reference_type, reference_id,
    //       purpose) returns existing hold without creating a duplicate
    // ─────────────────────────────────────────────────────────────────────────

    public function test_idempotent_reserve_returns_existing_hold(): void
    {
        $params = [
            'walletId'      => $this->walletId,
            'userId'        => $this->userId,
            'assetId'       => $this->assetId,
            'amount'        => '100.000000000000000000',
            'purpose'       => WalletHold::PURPOSE_WITHDRAWAL,
            'referenceType' => 'withdraw_request',
            'referenceId'   => '3001',
            'expiresAt'     => now()->addDays(7),
            'actorId'       => $this->userId,
        ];

        $hold1 = $this->service->reserve(...$params);
        $hold2 = $this->service->reserve(...$params);

        $this->assertEquals($hold1->id, $hold2->id, 'Second call should return the same hold');

        $count = \App\Services\Fintech\HoldStore::wallet()
            ->where('wallet_id', $this->walletId)
            ->where('reference_type', 'withdraw_request')
            ->where('reference_key', '3001')
            ->where('purpose', WalletHold::PURPOSE_WITHDRAWAL)
            ->count();

        $this->assertEquals(1, $count, 'Exactly one hold should exist for this reference+purpose');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: guest_exchange reference_type throws GuestExchangeHoldException
    // ─────────────────────────────────────────────────────────────────────────

    public function test_guest_exchange_reference_type_throws_exception(): void
    {
        $this->expectException(GuestExchangeHoldException::class);

        $this->service->reserve(
            walletId:      $this->walletId,
            userId:        $this->userId,
            assetId:       $this->assetId,
            amount:        '100.000000000000000000',
            purpose:       WalletHold::PURPOSE_EXCHANGE,
            referenceType: 'guest_exchange',  // protected module
            referenceId:   '4001',
            expiresAt:     now()->addDays(1),
            actorId:       $this->userId,
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: holds_enabled=false throws HoldsDisabledException
    // ─────────────────────────────────────────────────────────────────────────

    public function test_holds_disabled_throws_exception(): void
    {
        config(['fintech.wallet.holds_enabled' => false]);

        $this->expectException(HoldsDisabledException::class);

        $this->service->reserve(
            walletId:      $this->walletId,
            userId:        $this->userId,
            assetId:       $this->assetId,
            amount:        '100.000000000000000000',
            purpose:       WalletHold::PURPOSE_WITHDRAWAL,
            referenceType: 'withdraw_request',
            referenceId:   '5001',
            expiresAt:     now()->addDays(7),
            actorId:       $this->userId,
        );
    }
}
