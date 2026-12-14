<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b1;

use App\Domain\Audit\FinancialAuditWriter;
use App\Domain\Ledger\OutboxTableWriter;
use App\Models\WalletHold;
use App\Services\Fintech\HoldService;
use App\Services\Fintech\WalletBalanceReader;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Shared fixtures for the Phase 2B-1 storage tests. Flags are enabled explicitly, never by default. */
abstract class HoldStorageTestCase extends TestCase
{
    protected HoldService $service;

    protected int $walletId;

    protected int $assetId;

    protected int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'fintech.wallet.holds_enabled' => true,
            'fintech.ledger.enabled' => false,
            'fintech.audit.enabled' => true,
        ]);

        $this->service = new HoldService(new WalletBalanceReader, app(FinancialAuditWriter::class), app(OutboxTableWriter::class));

        $this->userId = DB::table('users')->insertGetId([
            'name' => 'P2B1 '.uniqid(), 'username' => 'p2b1_'.uniqid(), 'email' => 'p2b1_'.uniqid().'@example.com',
            'password' => bcrypt('pass'), 'status' => 'active', 'kyc_status' => 'approved', 'country' => 'US',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assetId = DB::table('currencies')->insertGetId([
            'code' => 'PB'.rand(100, 999), 'name' => 'P2B1 Currency '.uniqid(), 'symbol' => 'P', 'type' => 'fiat', 'status' => 'active',
            'conversion_rate' => '1.00000000', 'rate_to_base' => '1.00000000', 'min_sell' => '1.00000000', 'max_sell' => '9999.00000000',
            'min_buy' => '1.00000000', 'max_buy' => '9999.00000000', 'buy_fixed_charge' => '0.00000000', 'buy_percent_charge' => 0,
            'sell_fixed_charge' => '0.00000000', 'sell_percent_charge' => 0, 'percent_decrease_for_buy' => 0, 'percent_increase_for_sell' => 0,
            'available_for_buy' => true, 'available_for_sell' => true, 'decimal_places' => 8, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->walletId = DB::table('wallets')->insertGetId([
            'user_id' => $this->userId, 'currency_id' => $this->assetId, 'balance' => '1000.00000000', 'frozen_balance' => '0.00000000',
            'pending_balance' => '0.00000000', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function reserve(string $amount, string $ref = '9001', ?Carbon $expires = null): WalletHold
    {
        return $this->service->reserve(
            walletId: $this->walletId, userId: $this->userId, assetId: $this->assetId, amount: $amount,
            purpose: 'WITHDRAWAL', referenceType: 'withdraw_request', referenceId: $ref,
            expiresAt: $expires ?? now()->addDay(), actorId: $this->userId,
        );
    }
}
