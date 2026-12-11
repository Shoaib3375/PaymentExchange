<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech;

use App\Exceptions\Fintech\InsufficientFundsException;
use App\Models\WalletHold;
use App\Services\Fintech\HoldService;
use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Property-based hold invariant test (FE-M04).
 *
 * Runs 50 random sequences of reserve/partialSettle/fullSettle/release
 * operations against a single wallet and after each operation asserts:
 *
 *   INV-HOLD-1: available >= 0
 *   INV-HOLD-2: reserved == SUM(amount − settled_amount) for active holds
 *
 * Uses random amounts within the wallet balance. Ensures some rejection
 * cases (InsufficientFundsException) are included.
 */
class PropertyBasedHoldTest extends TestCase
{
    private HoldService $service;
    private WalletBalanceReader $reader;
    private int $walletId;
    private int $assetId;
    private int $userId;

    private const SCALE          = 18;
    private const INITIAL_BALANCE = '500.00000000';
    private const ITERATIONS     = 50;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'fintech.wallet.holds_enabled' => true,
            'fintech.ledger.enabled'       => false,
            'fintech.audit.enabled'        => false,
        ]);

        $this->reader  = new WalletBalanceReader();
        $this->service = new HoldService($this->reader, null, null);

        $this->userId = DB::table('users')->insertGetId([
            'name'       => 'Property Test ' . uniqid(),
            'username'   => 'testuser_' . uniqid(),
            'email'      => 'prop_' . uniqid() . '@example.com',
            'password'   => bcrypt('pass'),
            'country'    => 'US',
            'status'     => 'active',
            'kyc_status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assetId = DB::table('currencies')->insertGetId([
            'code'                      => 'PB' . rand(100, 999),
            'name'                      => 'Property Based Test ' . uniqid(),
            'symbol'                    => 'P',
            'type'                      => 'fiat',
            'status'                    => 'active',
            'conversion_rate'           => '1.00000000',
            'rate_to_base'              => '1.00000000',
            'min_sell'                  => '1.00000000',
            'max_sell'                  => '999999.00000000',
            'min_buy'                   => '1.00000000',
            'max_buy'                   => '999999.00000000',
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
            'balance'         => self::INITIAL_BALANCE,
            'frozen_balance'  => '0.00000000',
            'pending_balance' => '0.00000000',
            'status'          => 'active',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Property test: INV-HOLD-1 and INV-HOLD-2 hold after every operation
    // ──────────────────────────────────��──────────────────────────────────────

    public function test_hold_invariants_hold_after_random_operations(): void
    {
        $activeHolds  = [];
        $refCounter   = 60000;
        $rejections   = 0;

        mt_srand(42); // deterministic seed for reproducibility

        for ($i = 0; $i < self::ITERATIONS; $i++) {
            $operation = mt_rand(0, 3);

            switch ($operation) {
                case 0: // reserve
                    $amount = $this->randomAmount('1', '5000');
                    try {
                        $hold = $this->service->reserve(
                            walletId:      $this->walletId,
                            userId:        $this->userId,
                            assetId:       $this->assetId,
                            amount:        $amount,
                            purpose:       WalletHold::PURPOSE_WITHDRAWAL,
                            referenceType: 'withdraw_request',
                            referenceId:   (string) $refCounter++,
                            expiresAt:     now()->addDays(7),
                            actorId:       $this->userId,
                        );
                        $activeHolds[$hold->id] = $hold;
                    } catch (InsufficientFundsException) {
                        $rejections++;
                        // expected — insufficient funds, invariants still hold
                    }
                    break;

                case 1: // partialSettle
                    if (empty($activeHolds)) {
                        break;
                    }
                    $holdId     = array_rand($activeHolds);
                    $hold       = $activeHolds[$holdId];
                    $freshHold  = WalletHold::find($holdId);
                    if (! $freshHold || $freshHold->isTerminal()) {
                        unset($activeHolds[$holdId]);
                        break;
                    }
                    $remaining = bcsub(
                        bcadd((string) $freshHold->amount, '0', self::SCALE),
                        bcadd((string) $freshHold->settled_amount, '0', self::SCALE),
                        self::SCALE
                    );
                    if (bccomp($remaining, '0', self::SCALE) <= 0) {
                        unset($activeHolds[$holdId]);
                        break;
                    }
                    $settleAmount = $this->randomAmount('1', $remaining);
                    try {
                        $updated = $this->service->partialSettle(
                            $holdId,
                            $settleAmount,
                            $this->userId,
                            (string) Str::uuid(),
                        );
                        if ($updated->isTerminal()) {
                            unset($activeHolds[$holdId]);
                        } else {
                            $activeHolds[$holdId] = $updated;
                        }
                    } catch (\Throwable) {
                        unset($activeHolds[$holdId]);
                    }
                    break;

                case 2: // fullSettle
                    if (empty($activeHolds)) {
                        break;
                    }
                    $holdId    = array_rand($activeHolds);
                    $freshHold = WalletHold::find($holdId);
                    if (! $freshHold || $freshHold->isTerminal()) {
                        unset($activeHolds[$holdId]);
                        break;
                    }
                    try {
                        $this->service->fullSettle(
                            $holdId,
                            $this->userId,
                            (string) Str::uuid(),
                        );
                        unset($activeHolds[$holdId]);
                    } catch (\Throwable) {
                        unset($activeHolds[$holdId]);
                    }
                    break;

                case 3: // release
                    if (empty($activeHolds)) {
                        break;
                    }
                    $holdId    = array_rand($activeHolds);
                    $freshHold = WalletHold::find($holdId);
                    if (! $freshHold || $freshHold->isTerminal()) {
                        unset($activeHolds[$holdId]);
                        break;
                    }
                    try {
                        $this->service->release(
                            $holdId,
                            'property test release',
                            $this->userId,
                            (string) Str::uuid(),
                        );
                        unset($activeHolds[$holdId]);
                    } catch (\Throwable) {
                        unset($activeHolds[$holdId]);
                    }
                    break;
            }

            // ── Assert invariants after every operation ───────────────────────
            $balance = $this->reader->getBalance($this->walletId, $this->assetId);

            // INV-HOLD-1: available >= 0
            $this->assertGreaterThanOrEqual(0, bccomp($balance['available'], '0', self::SCALE),
                "INV-HOLD-1 violated after iteration {$i}: available={$balance['available']}");

            // INV-HOLD-2: reserved matches independent sum
            $independentReserved = $this->computeIndependentReserved();
            $this->assertEquals(0, bccomp($balance['reserved'], $independentReserved, self::SCALE),
                "INV-HOLD-2 violated after iteration {$i}: "
                . "reader_reserved={$balance['reserved']}, "
                . "independent_reserved={$independentReserved}");
        }

        // Ensure at least some rejections happened (testing the rejection path)
        $this->assertGreaterThan(0, $rejections,
            'At least one InsufficientFundsException should have been thrown across 50 iterations');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function randomAmount(string $min, string $max): string
    {
        // Generate a random integer between min and max (as integers for simplicity)
        $minInt = (int) $min;
        $maxInt = max($minInt + 1, (int) $max);
        $value  = mt_rand($minInt, $maxInt);
        return bcadd((string) $value, '0', self::SCALE);
    }

    private function computeIndependentReserved(): string
    {
        $holds = \App\Services\Fintech\HoldStore::wallet()
            ->select(['amount', 'settled_amount'])
            ->where('wallet_id', $this->walletId)
            ->where('asset_id', $this->assetId)
            ->whereIn('state', WalletHold::ACTIVE_STATES)
            ->get();

        $reserved = '0';
        foreach ($holds as $hold) {
            $remaining = bcsub(
                bcadd((string) $hold->amount, '0', self::SCALE),
                bcadd((string) $hold->settled_amount, '0', self::SCALE),
                self::SCALE,
            );
            if (bccomp($remaining, '0', self::SCALE) > 0) {
                $reserved = bcadd($reserved, $remaining, self::SCALE);
            }
        }
        return $reserved;
    }
}
