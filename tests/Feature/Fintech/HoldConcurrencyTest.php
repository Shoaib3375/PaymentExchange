<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech;

use App\Exceptions\Fintech\InsufficientFundsException;
use App\Models\WalletHold;
use App\Services\Fintech\HoldService;
use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Concurrency tests for HoldService::reserve() (FE-M04).
 *
 *
 * This file contains two complementary tests:
 *
 * 1. test_two_concurrent_reserves_only_one_succeeds  (sequential simulation)
 *    Verifies that two sequential reserve attempts correctly detect
 *    insufficient funds after the first hold consumes the balance.
 *    This proves the balance-check logic, but NOT the SELECT FOR UPDATE
 *    lock serialization under real concurrent sessions.
 *
 * 2. test_wallet_lock_blocks_concurrent_reserve  (true two-connection test)
 *    Opens a second raw PDO connection that holds the wallet-row lock in an
 *    open transaction, then verifies that reserve() on the main connection
 *    blocks waiting for that lock (confirmed by a timeout-induced failure).
 *    This directly proves that reserve() acquires SELECT FOR UPDATE on the
 *    wallet row and that any concurrent session must wait behind it.
 *
 *    The test uses a statement_timeout (PostgreSQL) on the main connection to
 *    make the blocked query fail fast rather than hang the test suite. A
 *    QueryException from the timeout is the expected outcome — it confirms the
 *    lock is working.
 *
 * FINTECH_WALLET_HOLDS_ENABLED=true must be set in the test environment.
 */
#[Group('concurrency')]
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
            'username'   => 'testuser_' . uniqid(),
            'email'      => 'conc_' . uniqid() . '@example.com',
            'password'   => bcrypt('pass'),
            'country'    => 'US',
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
     * Sequential simulation: two attempts in one session, each with a unique
     * reference_id so the idempotency guard does not short-circuit the second.
     *
     * After the first reserve of 80, available = 20. The second attempt for 80
     * exceeds available and must be rejected.
     *
     * This test verifies the balance-check logic, but NOT the SELECT FOR UPDATE
     * lock serialization under genuinely concurrent DB sessions.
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
        $reservedCount = \App\Services\Fintech\HoldStore::wallet()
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

    /**
     * True two-connection lock serialization test (F-01 fix).
     *
     * This test proves that reserve() acquires SELECT FOR UPDATE on the wallet
     * row, so any concurrent session attempting to reserve must wait behind it.
     *
     * Mechanism:
     *   1. A second raw PDO connection (pdo2) opens an explicit transaction and
     *      issues SELECT … FOR UPDATE on the wallet row. It does NOT commit, so
     *      the lock is held for the duration of this test.
     *
     *   2. The main connection (via HoldService::reserve()) tries to acquire the
     *      same lock. With the wallet row locked by pdo2, the reserve() call must
     *      block waiting for the lock.
     *
     *   3. We set a statement_timeout of 500 ms on the main connection so the
     *      blocked query fails fast (QueryException / cancellation) rather than
     *      hanging the test suite indefinitely.
     *
     *   4. The test asserts that the reserve() call did NOT silently complete,
     *      which would mean it skipped the wallet lock. Any exception (timeout or
     *      otherwise) while pdo2 holds the lock confirms the lock is in place.
     *
     * Note on DatabaseTransactions: this test does NOT use the
     * DatabaseTransactions trait for clean-up — pdo2 is a separate connection
     * that the trait cannot roll back. Instead, clean-up is done manually in a
     * finally block. The test data inserted in setUp() is committed and therefore
     * visible to pdo2 (pdo2 uses READ COMMITTED isolation, the default).
     *
     */
    #[Group('lock_serialization')]
    public function test_wallet_lock_blocks_concurrent_reserve(): void
    {
        // Commit the setUp() test fixtures so pdo2 can see the wallet row.
        // (In a standard TestCase the outer DB::transaction wraps setUp data;
        // we need it committed for the cross-connection lock to work.)
        // This test cannot use DatabaseTransactions — handled via manual teardown.
        DB::commit();

        $pdo2 = null;

        try {
            // ── Open a second connection and lock the wallet row ──────────────
            $config = config('database.connections.' . config('database.default'));

            // The connection config may use a read/write structure where 'host'
            // is nested under 'write' (array) rather than at the top level.
            $host = $config['host']
                ?? (is_array($config['write']['host'] ?? null) ? $config['write']['host'][0] : ($config['write']['host'] ?? null))
                ?? 'db';
            $port = $config['port'] ?? 5432;

            $dsn = sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                $host,
                $port,
                $config['database'],
            );

            $pdo2 = new \PDO($dsn, $config['username'], $config['password'], [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);

            // pdo2: begin transaction and acquire wallet row lock
            $pdo2->beginTransaction();
            $lockStmt = $pdo2->prepare(
                'SELECT id FROM wallets WHERE id = :id FOR UPDATE'
            );
            $lockStmt->execute([':id' => $this->walletId]);
            $lockedRow = $lockStmt->fetch(\PDO::FETCH_ASSOC);

            $this->assertNotEmpty($lockedRow, 'pdo2 must be able to lock the wallet row');

            // ── Main connection: set statement_timeout so the blocked lock
            //   attempt fails fast instead of hanging the test suite ───────────
            DB::statement('SET statement_timeout = 500'); // 500 ms (session-level, survives transaction boundaries)

            // ── Attempt reserve() — must block on the wallet lock held by pdo2 ─
            $lockWasBlocked = false;
            try {
                $this->service->reserve(
                    walletId:      $this->walletId,
                    userId:        $this->userId,
                    assetId:       $this->assetId,
                    amount:        '10.000000000000000000',
                    purpose:       WalletHold::PURPOSE_WITHDRAWAL,
                    referenceType: 'withdraw_request',
                    referenceId:   '8001',
                    expiresAt:     now()->addDays(1),
                    actorId:       $this->userId,
                );

                // If we reach here, reserve() completed without blocking —
                // meaning it did NOT acquire the wallet lock (the lock is missing).
                $this->fail(
                    'reserve() completed without blocking on the wallet lock. '
                    . 'SELECT FOR UPDATE is not being issued on the wallet row.'
                );
            } catch (\Illuminate\Database\QueryException $e) {
                // A QueryException here is the EXPECTED outcome: the main
                // connection's SELECT FOR UPDATE was blocked by pdo2's lock and
                // the statement_timeout fired, cancelling the query.
                // This confirms that reserve() does issue SELECT FOR UPDATE.
                $lockWasBlocked = true;
                $this->assertStringContainsStringIgnoringCase(
                    'statement timeout',
                    $e->getMessage(),
                    'Expected a statement_timeout cancellation, got a different QueryException: ' . $e->getMessage(),
                );
            }

            $this->assertTrue($lockWasBlocked, 'reserve() must have been blocked waiting for the wallet row lock');

            // ── Release pdo2's lock ───────────────────────────────────────────
            $pdo2->rollBack();
            $pdo2 = null;

        } finally {
            // Clean up: release pdo2 lock if still held, then remove test rows.
            if ($pdo2 !== null) {
                try {
                    $pdo2->rollBack();
                } catch (\Throwable) {
                    // ignore
                }
            }

            // Remove test data inserted in setUp() (committed above)
            \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->where('wallet_id', $this->walletId)->delete());
            DB::table('wallets')->where('id', $this->walletId)->delete();
            DB::table('currencies')->where('id', $this->assetId)->delete();
            DB::table('users')->where('id', $this->userId)->delete();
        }
    }
}
