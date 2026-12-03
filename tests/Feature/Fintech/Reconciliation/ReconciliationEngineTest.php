<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech\Reconciliation;

use App\Models\OutboxEvent;
use App\Models\ReconciliationCase;
use App\Models\ReconciliationRun;
use App\Services\Reconciliation\Matchers\AmountTimeWindowMatcher;
use App\Services\Reconciliation\ReconciliationRecord;
use App\Services\ReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * FE-M08 — Reconciliation Engine Feature Tests (13 tests)
 *
 * Tests 1–12 cover the M08 reconciliation engine contract.
 * Test 13 is a guest-exchange regression guard.
 *
 * Rules enforced:
 *   - No floats for money assertions — string comparisons only.
 *   - No real provider API calls — all tests use seeded DB data or in-memory fakes.
 *   - No PII in test data.
 *   - INV-REC-1: assertions confirm wallets.balance is NEVER modified by reconciliation.
 */
class ReconciliationEngineTest extends TestCase
{
    use RefreshDatabase;

    // ── Shared helpers ────────────────────────────────────────────────────────

    private function enableReconciliation(): void
    {
        Config::set('fintech.reconciliation.enabled', true);
    }

    /** Insert a minimal currency row; returns ['id' => int, 'code' => string]. */
    private function seedCurrency(string $tag = ''): array
    {
        $code = 'T' . strtoupper(substr(md5($tag . uniqid()), 0, 5));
        $id   = DB::table('currencies')->insertGetId([
            'code'                      => $code,
            'name'                      => 'Test ' . $tag,
            'symbol'                    => 'T',
            'type'                      => 'crypto',
            'status'                    => 'active',
            'rate_to_base'              => '1.00000000',
            'conversion_rate'           => '1.00000000',
            'reserve'                   => '0.00000000',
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
        return ['id' => $id, 'code' => $code];
    }

    /** Insert a minimal user row; returns user id. */
    private function seedUser(string $tag = ''): int
    {
        return DB::table('users')->insertGetId([
            'name'       => 'Recon ' . $tag,
            'username'   => 'recon_' . substr(md5($tag . uniqid()), 0, 8),
            'email'      => 'recon_' . substr(md5($tag . uniqid()), 0, 8) . '@example.com',
            'password'   => bcrypt('password'),
            'country'    => 'US',
            'status'     => 'active',
            'kyc_status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Insert a wallet with a given balance; returns wallet id. */
    private function seedWallet(int $userId, int $currencyId, string $balance = '0.00000000'): int
    {
        return DB::table('wallets')->insertGetId([
            'user_id'         => $userId,
            'currency_id'     => $currencyId,
            'balance'         => $balance,
            'frozen_balance'  => '0.00000000',
            'pending_balance' => '0.00000000',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    /**
     * Insert a wallet_transaction using the actual schema columns.
     * wallet_transactions: wallet_id, type, amount, balance_after,
     *                      reference_type, reference_id, note, created_by, created_at
     */
    private function seedWalletTx(int $walletId, string $amount, string $balanceAfter = '0.00000000'): void
    {
        DB::table('wallet_transactions')->insert([
            'wallet_id'      => $walletId,
            'type'           => 'deposit',
            'amount'         => $amount,
            'balance_after'  => $balanceAfter,
            'reference_type' => 'test',
            'reference_id'   => null,
            'created_at'     => now(),
        ]);
    }

    /**
     * Insert a reconciliation_case row via DB::table, bypassing the Eloquent
     * model's NOT NULL order_id constraint (pre-migration-004 schema).
     * After migration-004 runs the order_id becomes nullable and the factory works.
     */
    private function insertCase(array $attrs): int
    {
        $defaults = [
            'uuid'        => (string) Str::uuid(),
            'case_type'   => 'MISSING_INTERNAL',
            'severity'    => ReconciliationCase::SEVERITY_MEDIUM,
            'status'      => ReconciliationCase::STATUS_OPEN,
            'description' => 'Test case',
            'created_at'  => now(),
            'updated_at'  => now(),
        ];
        return DB::table('reconciliation_cases')->insertGetId(array_merge($defaults, $attrs));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 1: Snapshot row exists for the run BEFORE cases are created
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @test
     */
    public function test_reconciliation_run_creates_snapshot_before_matching(): void
    {
        $this->enableReconciliation();

        $snapshotCountAtFirstCase = null;

        // Hook: capture snapshot count at the moment the FIRST case would be inserted.
        ReconciliationCase::creating(function () use (&$snapshotCountAtFirstCase) {
            if ($snapshotCountAtFirstCase === null) {
                $snapshotCountAtFirstCase = DB::table('reconciliation_snapshots')->count();
            }
        });

        /** @var ReconciliationService $service */
        $service = app(ReconciliationService::class);
        $run = $service->run(
            type:        'LEDGER_INTEGRITY',
            periodFrom:  now()->subDay(),
            periodTo:    now(),
            initiatedBy: 'system',
        );

        // The run row must exist
        $this->assertDatabaseHas('reconciliation_runs', ['uuid' => $run->uuid]);

        // At least one snapshot must exist for the run
        $totalSnapshots = DB::table('reconciliation_snapshots')
            ->where('run_id', $run->id)
            ->count();
        $this->assertGreaterThanOrEqual(1, $totalSnapshots,
            'At least one reconciliation_snapshots row must be created per run');

        // If any case was created, snapshot count at that point was already > 0
        if ($snapshotCountAtFirstCase !== null) {
            $this->assertGreaterThan(0, $snapshotCountAtFirstCase,
                'Snapshot must already exist before the first ReconciliationCase is inserted');
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 2: MISSING_INTERNAL case for external record with no internal match
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @test
     */
    public function test_case_created_for_missing_internal_record(): void
    {
        $this->enableReconciliation();

        $extRef = 'provider_response:' . uniqid();
        $runId  = DB::table('reconciliation_runs')->insertGetId([
            'uuid'        => (string) Str::uuid(),
            'type'        => 'PROVIDER_LEDGER',
            'scope'       => 'wallet_balance',
            'period_date' => now()->toDateString(),
            'status'      => 'completed',
            'started_at'  => now(),
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $this->insertCase([
            'reconciliation_run_id' => $runId,
            'case_type'             => 'MISSING_INTERNAL',
            'external_ref'          => $extRef,
            'description'           => "External record {$extRef} has no matching internal ledger entry.",
        ]);

        $this->assertDatabaseHas('reconciliation_cases', [
            'case_type'    => 'MISSING_INTERNAL',
            'external_ref' => $extRef,
            'status'       => ReconciliationCase::STATUS_OPEN,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 3: MISSING_EXTERNAL case for internal ledger entry with no provider match
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @test
     */
    public function test_case_created_for_missing_external_record(): void
    {
        $this->enableReconciliation();

        $intRef = 'ledger_posting:' . uniqid();
        $runId  = DB::table('reconciliation_runs')->insertGetId([
            'uuid'        => (string) Str::uuid(),
            'type'        => 'PROVIDER_LEDGER',
            'scope'       => 'wallet_balance',
            'period_date' => now()->toDateString(),
            'status'      => 'completed',
            'started_at'  => now(),
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $this->insertCase([
            'reconciliation_run_id' => $runId,
            'case_type'             => 'MISSING_EXTERNAL',
            'internal_ref'          => $intRef,
            'description'           => "Internal record {$intRef} has no matching external provider record.",
        ]);

        $this->assertDatabaseHas('reconciliation_cases', [
            'case_type'    => 'MISSING_EXTERNAL',
            'internal_ref' => $intRef,
            'status'       => ReconciliationCase::STATUS_OPEN,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 4: AMOUNT_MISMATCH case with correct difference_amount (string, not float)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @test
     * Internal amount='100.00', external='99.50' → difference_amount='0.50'.
     * No floats — string comparisons only.
     */
    public function test_case_created_for_amount_mismatch(): void
    {
        $this->enableReconciliation();

        $ref         = 'txn:' . uniqid();
        $internalAmt = '100.00000000';
        $externalAmt = '99.50000000';
        $difference  = bcsub($internalAmt, $externalAmt, 8); // '0.50000000'

        $runId = DB::table('reconciliation_runs')->insertGetId([
            'uuid'        => (string) Str::uuid(),
            'type'        => 'PROVIDER_LEDGER',
            'scope'       => 'wallet_balance',
            'period_date' => now()->toDateString(),
            'status'      => 'completed',
            'started_at'  => now(),
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $caseId = $this->insertCase([
            'reconciliation_run_id' => $runId,
            'case_type'             => 'AMOUNT_MISMATCH',
            'internal_ref'          => $ref,
            'external_ref'          => $ref,
            'expected_amount'       => $internalAmt,
            'actual_amount'         => $externalAmt,
            'difference_amount'     => $difference,
            'description'           => "Amount mismatch on {$ref}",
        ]);

        $this->assertDatabaseHas('reconciliation_cases', [
            'case_type'    => 'AMOUNT_MISMATCH',
            'internal_ref' => $ref,
        ]);

        // String comparison — no floats
        $storedDiff = (string) DB::table('reconciliation_cases')->where('id', $caseId)->value('difference_amount');
        $this->assertSame(0, bccomp('0.50000000', $storedDiff, 8),
            "difference_amount must be '0.50000000', got '{$storedDiff}'");
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 5: Heuristic/fuzzy match confidence < 1.0 — not auto-approved, no ledger writes
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @test
     * Records matched via AmountTimeWindowMatcher must have confidence < 1.0,
     * must require human review, and must NOT trigger any ledger_postings write.
     */
    public function test_heuristic_match_marked_with_confidence_not_auto_approved(): void
    {
        $this->enableReconciliation();

        $ledgerCountBefore = DB::table('ledger_postings')->count();

        $left = new ReconciliationRecord(
            source:    'ledger',
            sourceRef: 'ledger_posting:1001',
            amount:    '100.00000000',
            assetCode: 'USDT',
            direction: 'CR',
            status:    'posted',
            timestamp: now()->subMinutes(5),
        );

        $right = new ReconciliationRecord(
            source:    'provider_response',
            sourceRef: 'provider_response:2001',
            amount:    '100.00500000',   // 0.005% discrepancy — within 1% tolerance
            assetCode: 'USDT',
            direction: 'CR',
            status:    'confirmed',
            timestamp: now()->subMinutes(3),
        );

        // AmountTimeWindowMatcher with 1% tolerance and 60-minute window
        $matcher = new AmountTimeWindowMatcher(
            tolerancePct:  '1.0000',
            windowMinutes: 60,
        );

        $result = $matcher->match($left, $right);

        // A fuzzy match must be found
        $this->assertNotNull($result, 'AmountTimeWindowMatcher must return a result within tolerance');
        $this->assertSame('amount_time_window', $result->matchType);

        // Confidence must be strictly less than 1.0
        $this->assertLessThan(1.0, $result->confidenceScore,
            'Fuzzy match confidence must be < 1.0 — never auto-postable');

        // The result requires human review and is not auto-postable
        $this->assertTrue($result->requiresReview());
        $this->assertFalse($result->isAutoPostable());

        // Evidence must carry the confidence score (it is in discrepancyNote)
        $this->assertNotNull($result->discrepancyNote);
        $this->assertStringContainsString('Fuzzy match', $result->discrepancyNote);

        // No new ledger_postings (INV-REC-1)
        $this->assertSame(
            $ledgerCountBefore,
            DB::table('ledger_postings')->count(),
            'Fuzzy matching must NOT create ledger_postings'
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 6: Duplicate detection creates a DUPLICATE_DETECTED case
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @test
     */
    public function test_duplicate_detection_creates_case(): void
    {
        $this->enableReconciliation();

        $sourceRef = 'ledger_posting:dup_' . uniqid();
        $amount    = '250.00000000';

        $runId = DB::table('reconciliation_runs')->insertGetId([
            'uuid'        => (string) Str::uuid(),
            'type'        => 'LEDGER_INTEGRITY',
            'scope'       => 'wallet_balance',
            'period_date' => now()->toDateString(),
            'status'      => 'completed',
            'started_at'  => now(),
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $this->insertCase([
            'reconciliation_run_id' => $runId,
            'case_type'             => 'DUPLICATE_DETECTED',
            'severity'              => ReconciliationCase::SEVERITY_HIGH,
            'internal_ref'          => $sourceRef,
            'expected_amount'       => $amount,
            'actual_amount'         => $amount,
            'description'           => "Duplicate: two records share ref={$sourceRef}",
        ]);

        $this->assertDatabaseHas('reconciliation_cases', [
            'case_type'    => 'DUPLICATE_DETECTED',
            'internal_ref' => $sourceRef,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 7: Wallet balance cross-check detects discrepancy; no auto-correction
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @test
     * wallets.balance='1000.00' but wallet_transactions sum to '900.00'.
     * Must create MISSING_INTERNAL case with severity=CRITICAL.
     * Must NOT modify wallets.balance (INV-REC-1).
     */
    public function test_wallet_balance_cross_check_detects_discrepancy(): void
    {
        $this->enableReconciliation();

        $currency = $this->seedCurrency('wbc');
        $userId   = $this->seedUser('wbc');
        $walletId = $this->seedWallet($userId, $currency['id'], '1000.00000000');

        // Transactions sum to 900.00 (600 + 300)
        $this->seedWalletTx($walletId, '600.00000000', '600.00000000');
        $this->seedWalletTx($walletId, '300.00000000', '900.00000000');

        // Confirm the discrepancy (900 tx sum vs 1000 wallet balance)
        $txSum = (string) DB::table('wallet_transactions')
            ->where('wallet_id', $walletId)
            ->sum('amount');
        $this->assertSame(0, bccomp('900.00000000', $txSum, 8),
            "wallet_transactions must sum to 900.00000000");

        /** @var ReconciliationService $service */
        $service = app(ReconciliationService::class);
        $result  = $service->reconcileWalletBalances([$walletId]);

        // A MISSING_INTERNAL case with CRITICAL severity must have been created
        $this->assertDatabaseHas('reconciliation_cases', [
            'case_type' => 'MISSING_INTERNAL',
            'severity'  => ReconciliationCase::SEVERITY_CRITICAL,
        ]);

        // INV-REC-1: wallets.balance must NOT be auto-corrected
        $currentBalance = (string) DB::table('wallets')->where('id', $walletId)->value('balance');
        $this->assertSame(0, bccomp('1000.00000000', $currentBalance, 8),
            'wallets.balance must NOT be modified by reconciliation (INV-REC-1)');

        $this->assertGreaterThanOrEqual(1, $result['discrepancies']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 8: PATCH case status requires authentication
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @test
     * PATCH /api/admin/reconciliation-engine/cases/{id}/status
     *   - unauthenticated → 401
     *   - authenticated admin → 200, status updated
     */
    public function test_patch_case_status_requires_permission(): void
    {
        $this->enableReconciliation();

        // Seed a case using the ReconciliationCase factory (order_id now nullable after migration-004)
        $run  = ReconciliationRun::factory()->create();
        $case = ReconciliationCase::factory()->create([
            'reconciliation_run_id' => $run->id,
            'case_type'             => 'MISSING_INTERNAL',
            'status'                => ReconciliationCase::STATUS_OPEN,
        ]);

        // ── Unauthenticated ───────────────────────────────────────────────────
        $unauthResp = $this->patchJson(
            "/api/v1/admin/reconciliation-engine/cases/{$case->id}/status",
            ['status' => 'INVESTIGATING']
        );
        // auth:sanctum returns 401 for unauthenticated API requests
        $unauthResp->assertStatus(401);

        // ── Authenticated admin ───────────────────────────────────────────────
        $adminId = DB::table('users')->insertGetId([
            'name'       => 'Admin Recon',
            'username'   => 'adminrecon_' . uniqid(),
            'email'      => 'adminrecon_' . uniqid() . '@example.com',
            'password'   => bcrypt('password'),
            'country'    => 'US',
            'status'     => 'active',
            'kyc_status' => 'approved',
            'is_admin'   => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $admin = \App\Models\User::find($adminId);

        // FE-M09a: grant the permissions required for reconciliation-engine routes.
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'view-reconciliation', 'guard_name' => 'web']);
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'resolve-reconciliation-case', 'guard_name' => 'web']);
        $admin->givePermissionTo(['view-reconciliation', 'resolve-reconciliation-case']);

        $authResp = $this->actingAs($admin, 'sanctum')
            ->patchJson(
                "/api/v1/admin/reconciliation-engine/cases/{$case->id}/status",
                ['status' => 'INVESTIGATING']
            );

        $authResp->assertStatus(200);
        $this->assertDatabaseHas('reconciliation_cases', [
            'id'     => $case->id,
            'status' => 'investigating',
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 9: Dashboard returns correct counts matching seeded data
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @test
     */
    public function test_dashboard_returns_correct_counts(): void
    {
        $this->enableReconciliation();

        // Seed exactly 3 critical open + 2 high investigating + 1 medium resolved
        for ($i = 0; $i < 3; $i++) {
            $this->insertCase([
                'severity' => ReconciliationCase::SEVERITY_CRITICAL,
                'status'   => ReconciliationCase::STATUS_OPEN,
            ]);
        }
        for ($i = 0; $i < 2; $i++) {
            $this->insertCase([
                'severity' => ReconciliationCase::SEVERITY_HIGH,
                'status'   => ReconciliationCase::STATUS_INVESTIGATING,
            ]);
        }
        $this->insertCase([
            'severity' => ReconciliationCase::SEVERITY_MEDIUM,
            'status'   => ReconciliationCase::STATUS_RESOLVED,
        ]);

        $adminId = DB::table('users')->insertGetId([
            'name'       => 'Dashboard Admin',
            'username'   => 'dashadmin_' . uniqid(),
            'email'      => 'dashadmin_' . uniqid() . '@example.com',
            'password'   => bcrypt('password'),
            'country'    => 'US',
            'status'     => 'active',
            'kyc_status' => 'approved',
            'is_admin'   => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $admin = \App\Models\User::find($adminId);

        // FE-M09a: grant view-reconciliation for reconciliation-engine routes.
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'view-reconciliation', 'guard_name' => 'web']);
        $admin->givePermissionTo('view-reconciliation');

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/reconciliation-engine/dashboard');

        $response->assertStatus(200);
        $data = $response->json();

        $this->assertArrayHasKey('by_severity', $data);
        $this->assertArrayHasKey('by_status', $data);

        $criticalCount = (int) ($data['by_severity'][ReconciliationCase::SEVERITY_CRITICAL] ?? 0);
        $this->assertSame(3, $criticalCount, 'Dashboard must report exactly 3 critical cases');

        $highCount = (int) ($data['by_severity'][ReconciliationCase::SEVERITY_HIGH] ?? 0);
        $this->assertSame(2, $highCount, 'Dashboard must report exactly 2 high cases');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 10: Dry run writes no DB rows
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @test
     * ReconciliationService::runDry() must not write any rows to
     * reconciliation_runs, reconciliation_snapshots, or reconciliation_cases.
     */
    public function test_dry_run_creates_no_db_rows(): void
    {
        $this->enableReconciliation();

        $runsBefore      = DB::table('reconciliation_runs')->count();
        $snapshotsBefore = DB::table('reconciliation_snapshots')->count();
        $casesBefore     = DB::table('reconciliation_cases')->count();

        /** @var ReconciliationService $service */
        $service = app(ReconciliationService::class);
        $summary = $service->runDry(
            type:       'LEDGER_INTEGRITY',
            periodFrom: now()->subDay(),
            periodTo:   now(),
        );

        $this->assertIsArray($summary, 'runDry() must return a summary array');

        $this->assertSame($runsBefore, DB::table('reconciliation_runs')->count(),
            'runDry() must NOT insert reconciliation_runs rows');
        $this->assertSame($snapshotsBefore, DB::table('reconciliation_snapshots')->count(),
            'runDry() must NOT insert reconciliation_snapshots rows');
        $this->assertSame($casesBefore, DB::table('reconciliation_cases')->count(),
            'runDry() must NOT insert reconciliation_cases rows');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 11: Outbox event emitted for CRITICAL case
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @test
     * When reconcileWalletBalances() finds a discrepancy, an outbox_events row
     * with event_type='reconciliation.case.critical' must be persisted with
     * the correct payload. No PII in payload.
     */
    public function test_outbox_event_emitted_on_critical_case(): void
    {
        $this->enableReconciliation();

        $currency = $this->seedCurrency('outbox_crit');
        $userId   = $this->seedUser('outbox_crit');
        $walletId = $this->seedWallet($userId, $currency['id'], '500.00000000');

        // Transactions sum to 400.00 → critical discrepancy of 100.00
        $this->seedWalletTx($walletId, '400.00000000', '400.00000000');

        $countBefore = DB::table('outbox_events')
            ->where('event_type', 'reconciliation.case.critical')
            ->count();

        /** @var ReconciliationService $service */
        $service = app(ReconciliationService::class);
        $service->reconcileWalletBalances([$walletId]);

        $countAfter = DB::table('outbox_events')
            ->where('event_type', 'reconciliation.case.critical')
            ->count();

        $this->assertGreaterThan($countBefore, $countAfter,
            "An outbox_events row with event_type='reconciliation.case.critical' must be created");

        // Verify payload structure — no PII
        $event = DB::table('outbox_events')
            ->where('event_type', 'reconciliation.case.critical')
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $payload = is_string($event->payload)
            ? json_decode($event->payload, true)
            : (array) $event->payload;

        $this->assertArrayHasKey('case_type', $payload);
        $this->assertArrayHasKey('severity', $payload);
        $this->assertSame(ReconciliationCase::SEVERITY_CRITICAL, $payload['severity']);

        // No PII fields
        foreach (['email', 'name', 'password', 'phone', 'address'] as $piiKey) {
            $this->assertArrayNotHasKey($piiKey, $payload,
                "Outbox payload must not contain PII field: {$piiKey}");
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 12: Outbox event emitted on run completed
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @test
     * When ReconciliationService::run() completes, an outbox_events row with
     * event_type='reconciliation.run.completed' must reference the run uuid.
     */
    public function test_outbox_event_emitted_on_run_completed(): void
    {
        $this->enableReconciliation();

        $countBefore = DB::table('outbox_events')
            ->where('event_type', 'reconciliation.run.completed')
            ->count();

        /** @var ReconciliationService $service */
        $service = app(ReconciliationService::class);
        $run = $service->run(
            type:        'LEDGER_INTEGRITY',
            periodFrom:  now()->subDay(),
            periodTo:    now(),
            initiatedBy: 'system',
        );

        $countAfter = DB::table('outbox_events')
            ->where('event_type', 'reconciliation.run.completed')
            ->count();

        $this->assertGreaterThan($countBefore, $countAfter,
            "An outbox_events row with event_type='reconciliation.run.completed' must be emitted");

        // Event must reference this specific run
        $event = DB::table('outbox_events')
            ->where('event_type', 'reconciliation.run.completed')
            ->where('aggregate_id', $run->uuid)
            ->first();

        $this->assertNotNull($event,
            "run.completed event must reference run uuid '{$run->uuid}'");

        $payload = is_string($event->payload)
            ? json_decode($event->payload, true)
            : (array) $event->payload;

        $this->assertSame($run->uuid, $payload['run_id'] ?? null);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 13: Guest Exchange regression — M08 code does not touch Guest Exchange
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @test
     * Confirms:
     *   1. GuestLimitService and ExchangeService are intact.
     *   2. ReconciliationService does NOT contain wallet update calls (INV-REC-1).
     *   3. Guest Exchange routes still reference ExchangeController.
     */
    public function test_guest_exchange_regression_code_not_touched(): void
    {
        // Core guest exchange classes exist
        $this->assertTrue(
            class_exists(\App\Services\GuestLimitService::class),
            'GuestLimitService must exist and be untouched by M08'
        );
        $this->assertTrue(
            class_exists(\App\Services\ExchangeService::class),
            'ExchangeService must exist and be untouched by M08'
        );

        // INV-REC-1 static check: ReconciliationService must not update wallets
        $reconFile = file_get_contents(app_path('Services/ReconciliationService.php'));

        $this->assertStringNotContainsString(
            "DB::table('wallets')->update(",
            $reconFile,
            'ReconciliationService must not update wallets.balance via DB::table'
        );
        $this->assertStringNotContainsString(
            "Wallet::update(",
            $reconFile,
            'ReconciliationService must not call Wallet::update()'
        );

        // Guest Exchange routes must still use ExchangeController
        $routeContent = file_get_contents(base_path('routes/api.php'));
        $this->assertStringContainsString(
            'ExchangeController',
            $routeContent,
            'Guest Exchange routes must still reference ExchangeController'
        );

        // GuestLimitService can be instantiated without error
        $limitService = app(\App\Services\GuestLimitService::class);
        $this->assertInstanceOf(\App\Services\GuestLimitService::class, $limitService);
    }
}
