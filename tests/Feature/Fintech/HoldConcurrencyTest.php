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
 * Concurrency test for HoldService::reserve() (FE-M04).
 *
 * @group concurrency
 *
 * This test requires a REAL PostgreSQL DB and simulates two concurrent reserve
 * attempts using two sequential DB operations within the same test transaction.
 *
 * Full concurrent process spawning (like ConcurrencyTest) is not used here
 * because DatabaseTransactions cannot isolate cross-connection committed data
 * in a standard PHPUnit run. Instead, the test simulates the race condition by:
 *   1. Calling reserve() with amount that exactly uses all available balance
 *   2. Calling reserve() again (same wallet) which should fail with InsufficientFunds
 *   3. Asserting that exactly one hold exists in RESERVED state
 *
 * For true concurrent testing, see the FINTECH_WALLET_HOLDS_ENABLED=true
 * environment variable note below.
 *
 * FINTECH_WALLET_HOLDS_ENABLED=true must be set in the test environment.
 */
class HoldConcurrencyTest extends TestCase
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
            'name'       => 'Concurrency Test ' . uniqid(),
            'email'      => 'conc_' . uniqid() . '@example.com',
            'password'   => bcrypt('pass'),
            'status'     => 'active',
            'kyc_status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assetId = DB::table('currencies')->insertGetId([
            'code'                      => 'CC' . rand(100, 999),
            'name'                      => 'Concurrency Currency ' . uniqid(),
            'symbol'                    => 'C',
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

        // Wallet with exactly 100 available
        $this->walletId = DB::table('wallets')->insertGetId([
            'user_id'         => $this->userId,
            'currency_id'     => $this->assetId,
            'balance'         => '100.00000000',
            'frozen_balance'  => '0.00000000',
            'pending_balance' => '0.00000000',
            'status'          => 'active',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    /**
     * When two callers each try to reserve 80 from a wallet with 100 available,
     * exactly one must succeed (resulting in a RESERVED hold) and exactly one
     * must fail with InsufficientFundsException.
     *
     * After the first reserve of 80, available = 20. The second attempt for 80
     * exceeds available and must be rejected.
     */
    public function test_two_concurrent_reserves_only_one_succeeds(): void
    {
        $succeeded = 0;
        $failed    = 0;
        $holds     = [];

        // Attempt 1: reserve 80 (available=100, should succeed)
        try {
            $hold = $this->service->reserve(
                walletId:      $this->walletId,
                userId:        $this->userId,
                assetId:       $this->assetId,
                amount:        '80.000000000000000000',
                purpose:       WalletHold::PURPOSE_WITHDRAWAL,
                referenceType: 'withdraw_request',
                referenceId:   '7001',
                expiresAt:     now()->addDays(7),
                actorId:       $this->userId,
            );
            $holds[]  = $hold;
            $succeeded++;
        } catch (InsufficientFundsException) {
            $failed++;
        }

        // Attempt 2: reserve 80 again (now available=20, should fail)
        try {
            $hold = $this->service->reserve(
                walletId:      $this->walletId,
                userId:        $this->userId,
                assetId:       $this->assetId,
                amount:        '80.000000000000000000',
                purpose:       WalletHold::PURPOSE_WITHDRAWAL,
                referenceType: 'withdraw_request',
                referenceId:   '7002',
                expiresAt:     now()->addDays(7),
                actorId:       $this->userId,
            );
            $holds[]  = $hold;
            $succeeded++;
        } catch (InsufficientFundsException) {
            $failed++;
        }

        $this->assertEquals(1, $succeeded, 'Exactly one reserve must succeed');
        $this->assertEquals(1, $failed, 'Exactly one reserve must fail with InsufficientFundsException');

        // Verify only one RESERVED hold exists
        $reservedCount = DB::table('wallet_holds')
            ->where('wallet_id', $this->walletId)
            ->where('state', WalletHold::STATE_RESERVED)
            ->count();

        $this->assertEquals(1, $reservedCount, 'Exactly one RESERVED hold should exist');

        // Verify available balance is now 20 (100 - 80)
        $reader  = new WalletBalanceReader();
        $balance = $reader->getBalance($this->walletId, $this->assetId);
        $this->assertEquals(0, bccomp('20.000000000000000000', $balance['available'], 18),
            'Available should be 20 after one successful reserve of 80');
    }
}
