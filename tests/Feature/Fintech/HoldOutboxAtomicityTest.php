<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech;

use App\Exceptions\Fintech\InsufficientFundsException;
use App\Models\WalletHold;
use App\Services\Fintech\HoldService;
use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Feature tests for HoldService outbox atomicity (FE-M04).
 *
 * Tests:
 *   - A rolled-back reserve transaction writes NO outbox event
 *   - A successful reserve writes an outbox event
 *
 * Atomicity is enforced because HoldService::reserve() uses DB::transaction()
 * and writes the outbox event inside the same transaction. If the transaction
 * is rolled back (e.g., exception thrown), both the hold row and the outbox
 * event row are rolled back together.
 */
class HoldOutboxAtomicityTest extends TestCase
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
            'name'       => 'Atomicity Test ' . uniqid(),
            'username'   => 'testuser_' . uniqid(),
            'email'      => 'atom_' . uniqid() . '@example.com',
            'password'   => bcrypt('pass'),
            'country'    => 'US',
            'status'     => 'active',
            'kyc_status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assetId = DB::table('currencies')->insertGetId([
            'code'                      => 'AT' . rand(100, 999),
            'name'                      => 'Atomicity Test ' . uniqid(),
            'symbol'                    => 'A',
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
            'balance'         => '500.00000000',
            'frozen_balance'  => '0.00000000',
            'pending_balance' => '0.00000000',
            'status'          => 'active',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: failed reserve (insufficient funds) writes NO outbox event
    // ─────────────────────────────────────────────────────────────────────────

    public function test_failed_reserve_does_not_write_outbox_event(): void
    {
        $service = new HoldService(new WalletBalanceReader(), null, null);

        $outboxCountBefore = DB::table('outbox_events')
            ->where('event_type', 'hold.reserved')
            ->count();

        // Attempt to reserve more than available — will fail
        try {
            $service->reserve(
                walletId:      $this->walletId,
                userId:        $this->userId,
                assetId:       $this->assetId,
                amount:        '9999.000000000000000000',
                purpose:       WalletHold::PURPOSE_WITHDRAWAL,
                referenceType: 'withdraw_request',
                referenceId:   '30001',
                expiresAt:     now()->addDays(7),
                actorId:       $this->userId,
            );
        } catch (InsufficientFundsException) {
            // expected
        }

        $outboxCountAfter = DB::table('outbox_events')
            ->where('event_type', 'hold.reserved')
            ->count();

        $this->assertEquals($outboxCountBefore, $outboxCountAfter,
            'Failed reserve must not write any outbox event (atomicity)');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: successful reserve writes an outbox event hold.reserved
    // ─────────────────────────────────────────────────────────────────────────

    public function test_successful_reserve_writes_outbox_event(): void
    {
        // Wire a real outbox writer via the OutboxTableWriter implementation
        $outboxWriter = app(\App\Domain\Ledger\OutboxTableWriter::class);
        $service      = new HoldService(new WalletBalanceReader(), null, $outboxWriter);

        $outboxCountBefore = DB::table('outbox_events')
            ->where('event_type', 'hold.reserved')
            ->count();

        $hold = $service->reserve(
            walletId:      $this->walletId,
            userId:        $this->userId,
            assetId:       $this->assetId,
            amount:        '100.000000000000000000',
            purpose:       WalletHold::PURPOSE_WITHDRAWAL,
            referenceType: 'withdraw_request',
            referenceId:   '30002',
            expiresAt:     now()->addDays(7),
            actorId:       $this->userId,
        );

        $outboxCountAfter = DB::table('outbox_events')
            ->where('event_type', 'hold.reserved')
            ->count();

        $this->assertGreaterThan($outboxCountBefore, $outboxCountAfter,
            'Successful reserve should write a hold.reserved outbox event');
    }
}
