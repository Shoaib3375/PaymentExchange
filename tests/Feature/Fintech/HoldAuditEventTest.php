<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech;

use App\Domain\Audit\FinancialAuditWriter;
use App\Domain\Ledger\OutboxTableWriter;
use App\Models\WalletHold;
use App\Services\Fintech\HoldService;
use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Feature tests for HoldService audit entry writing (FE-M04).
 *
 * Tests:
 *   - reserve() writes an audit entry with action=hold.reserved, entity_type=wallet_hold
 *   - fullSettle() writes an audit entry with action=hold.settled
 *   - release() writes an audit entry with action=hold.released
 */
class HoldAuditEventTest extends TestCase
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
            'fintech.audit.enabled'        => true,  // Enable audit for these tests
        ]);

        $this->service = new HoldService(
            new WalletBalanceReader(),
            app(FinancialAuditWriter::class),
            app(OutboxTableWriter::class),
        );

        $this->userId = DB::table('users')->insertGetId([
            'name'       => 'Audit Event Test ' . uniqid(),
            'username'   => 'testuser_' . uniqid(),
            'email'      => 'audit_ev_' . uniqid() . '@example.com',
            'password'   => bcrypt('pass'),
            'country'    => 'US',
            'status'     => 'active',
            'kyc_status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assetId = DB::table('currencies')->insertGetId([
            'code'                      => 'AE' . rand(100, 999),
            'name'                      => 'Audit Event Currency ' . uniqid(),
            'symbol'                    => 'U',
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
            'balance'         => '2000.00000000',
            'frozen_balance'  => '0.00000000',
            'pending_balance' => '0.00000000',
            'status'          => 'active',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: reserve() writes audit entry action=hold.reserved
    // ─────────────────────────────────────────────────────────────────────────

    public function test_reserve_writes_audit_entry_with_hold_reserved_action(): void
    {
        $hold = $this->service->reserve(
            walletId:      $this->walletId,
            userId:        $this->userId,
            assetId:       $this->assetId,
            amount:        '300.000000000000000000',
            purpose:       WalletHold::PURPOSE_WITHDRAWAL,
            referenceType: 'withdraw_request',
            referenceId:   '40001',
            expiresAt:     now()->addDays(7),
            actorId:       $this->userId,
        );

        $auditEntry = DB::table('financial_audit_entries')
            ->where('entity_type', 'wallet_hold')
            ->where('entity_id', (string) $hold->id)
            ->where('action', 'hold.reserved')
            ->first();

        $this->assertNotNull($auditEntry,
            'An audit entry with action=hold.reserved must be written on reserve()');
        $this->assertEquals('wallet_hold', $auditEntry->entity_type);
        $this->assertEquals((string) $hold->id, $auditEntry->entity_id);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: fullSettle() writes audit entry action=hold.settled
    // ─────────────────────────────────────────────────────────────────────────

    public function test_full_settle_writes_audit_entry_with_hold_settled_action(): void
    {
        $hold = $this->service->reserve(
            walletId:      $this->walletId,
            userId:        $this->userId,
            assetId:       $this->assetId,
            amount:        '200.000000000000000000',
            purpose:       WalletHold::PURPOSE_WITHDRAWAL,
            referenceType: 'withdraw_request',
            referenceId:   '40002',
            expiresAt:     now()->addDays(7),
            actorId:       $this->userId,
        );

        $correlationId = (string) Str::uuid();
        $this->service->fullSettle($hold->id, $this->userId, $correlationId);

        $auditEntry = DB::table('financial_audit_entries')
            ->where('entity_type', 'wallet_hold')
            ->where('entity_id', (string) $hold->id)
            ->where('action', 'hold.settled')
            ->first();

        $this->assertNotNull($auditEntry,
            'An audit entry with action=hold.settled must be written on fullSettle()');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test: release() writes audit entry action=hold.released
    // ─────────────────────────────────────────────────────────────────────────

    public function test_release_writes_audit_entry_with_hold_released_action(): void
    {
        $hold = $this->service->reserve(
            walletId:      $this->walletId,
            userId:        $this->userId,
            assetId:       $this->assetId,
            amount:        '150.000000000000000000',
            purpose:       WalletHold::PURPOSE_WITHDRAWAL,
            referenceType: 'withdraw_request',
            referenceId:   '40003',
            expiresAt:     now()->addDays(7),
            actorId:       $this->userId,
        );

        $correlationId = (string) Str::uuid();
        $this->service->release($hold->id, 'test release', $this->userId, $correlationId);

        $auditEntry = DB::table('financial_audit_entries')
            ->where('entity_type', 'wallet_hold')
            ->where('entity_id', (string) $hold->id)
            ->where('action', 'hold.released')
            ->first();

        $this->assertNotNull($auditEntry,
            'An audit entry with action=hold.released must be written on release()');
    }
}
