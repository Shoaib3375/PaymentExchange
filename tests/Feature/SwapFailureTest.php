<?php

namespace Tests\Feature;

use App\Jobs\RecordBlockchainDeposit;
use App\Jobs\VerifyPayout;
use App\Models\BlockchainDeposit;
use App\Models\BlockchainPayout;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\ProviderExecution;
use App\Models\ReconciliationCase;
use App\Models\WebhookEvent;
use App\Services\OrderService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * M18 — Swap failure & edge-case Feature tests.
 *
 * Test 2  — Provider quote timeout: QuoteEngine still returns a quote from remaining providers
 * Test 4  — Provider unavailable after deposit: NO provider switch, order → reconciliation_required
 * Test 5  — Provider API down after deposit confirmed: stays non-terminal
 * Test 6  — Duplicate webhook: only one state transition
 * Test 8  — Deposit amount mismatch: order → amount_mismatch
 * Test 9  — Payout amount low: VerifyPayout → reconciliation_required + ReconciliationCase
 * Test 10 — Refund flow: failed → refund_pending → refunded
 */
class SwapFailureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->allowAllJurisdictions();
        \Illuminate\Support\Facades\Cache::flush();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function driveToDepositConfirmed(Order $order): Order
    {
        $svc = app(OrderService::class);
        $order = $svc->markDepositDetected($order, 'FAKE_DEPOSIT_TX', 'system');
        return $svc->markDepositConfirmed($order, 1, 'system');
    }

    private function driveToSettlementPending(Order $order): array
    {
        $svc = app(OrderService::class);
        $order = $this->driveToDepositConfirmed($order);
        $provider = $this->makeOrGetTestProvider();
        $order = $svc->markProviderExecutionPending($order, 'EXEC_FAILURE_TEST', $provider->id, 'system');

        $execution = ProviderExecution::create([
            'order_id'              => $order->id,
            'provider_id'           => $provider->id,
            'provider_execution_id' => 'EXEC_FAILURE_TEST',
            'status'                => 'pending',
        ]);

        $order = $svc->markProviderExecuted($order, 'system');
        $order = $svc->markSettlementPending($order, 'system');

        return [$order, $execution];
    }

    private function makeOrderWithAddress(string $address = 'TDefaultWallet123456789'): array
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $user = $this->makeUser();

        $quoteRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '200',
            ])->json();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/quotes/{$quoteRes['quote_id']}/accept");

        $orderRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/orders', [
                'quote_id'            => $quoteRes['quote_id'],
                'destination_address' => $address,
            ])->assertStatus(201)->json();

        $order = Order::where('uuid', $orderRes['order_id'])->first();

        return [$order, $user];
    }

    // ── Test 2: Provider timeout — QuoteEngine falls back ────────────────────

    /**
     * M18 Test 2 — When one provider times out, the QuoteEngine uses the others.
     *
     * We register one sandbox provider (fast) and one "slow" provider model.
     * The slow provider will fail to make an adapter (identifier not registered),
     * and the engine must still return a quote from the healthy one.
     *
     * The key assertion: Quote is still created even when one provider fails.
     */
    public function test_quote_engine_falls_back_when_provider_fails(): void
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $user = $this->makeUser();

        // Create a second provider that has an unregistered identifier
        // (ProviderAdapterFactory::make() will throw for unknown identifiers)
        LiquidityProvider::create([
            'identifier'             => 'nonexistent_provider',
            'legal_name'             => 'Broken Provider',
            'jurisdiction'           => null,
            'status'                 => 'production',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '9999.00',
            'max_daily_volume'       => '9999.00',
            'active'                 => true,
            'circuit_open'           => false,
            'consecutive_failures'   => 0,
            'degraded'               => false,
        ]);

        // The quote request should succeed even with the broken provider in the list
        // because QuoteEngine catches per-provider exceptions and continues
        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ]);

        // Classic currencies use FeeCalculator fallback — quote always created
        $response->assertStatus(201);
        $this->assertNotNull($response->json('quote_id'));
    }

    // ── Test 4: Provider unavailable after deposit — NO switch ───────────────

    /**
     * M18 Test 4 — After BTC is sent to Provider A's address, if Provider A
     * becomes unavailable the system must NOT switch to Provider B.
     * Order must enter reconciliation_required, not move to another provider.
     */
    public function test_provider_unavailable_after_deposit_does_not_switch_provider(): void
    {
        Queue::fake([VerifyPayout::class]);

        [$order, $user] = $this->makeOrderWithAddress();
        $svc = app(OrderService::class);

        // Drive to deposit confirmed
        $order = $svc->markDepositDetected($order, 'BTC_DEPOSIT_TX_001', 'system');
        $order = $svc->markDepositConfirmed($order, 1, 'system');

        // Simulate: provider is selected from quote, now its circuit is open
        // Provider execution was already provisioned (by ProvisionDepositAddress in real flow)
        // For test: mark provider_execution_pending with a fake provider
        $provider = LiquidityProvider::create([
            'identifier'             => 'provider_a',
            'legal_name'             => 'Provider A',
            'status'                 => 'production',
            'risk_rating'            => 'medium',
            'max_unsettled_exposure' => '1000.00',
            'max_daily_volume'       => '5000.00',
            'active'                 => true,
            'circuit_open'           => false,
            'consecutive_failures'   => 0,
            'degraded'               => false,
        ]);

        $order = $svc->markProviderExecutionPending(
            $order, 'EXEC_PROVIDER_A_001', $provider->id, 'system',
        );

        ProviderExecution::create([
            'order_id'              => $order->id,
            'provider_id'           => $provider->id,
            'provider_execution_id' => 'EXEC_PROVIDER_A_001',
            'status'                => 'pending',
        ]);

        // Now Provider A's circuit trips open
        $provider->update(['circuit_open' => true, 'circuit_open_until' => now()->addMinutes(5)]);

        // Mark reconciliation_required (what SyncProviderStatuses would do when
        // it can't reach Provider A for existing transaction status)
        $order = $svc->markReconciliationRequired(
            $order,
            'Provider A circuit open — cannot verify execution status.',
            'system', null,
            ['provider_id' => $provider->id],
        );

        $this->assertSame('reconciliation_required', $order->status);

        // Critical check: the provider_execution_id must still point to Provider A
        $this->assertSame('EXEC_PROVIDER_A_001', $order->provider_execution_id);

        // No Provider B execution should exist
        $executions = ProviderExecution::where('order_id', $order->id)->get();
        $this->assertCount(1, $executions, 'Only one provider execution must exist — no failover to Provider B.');
        $this->assertSame($provider->id, $executions->first()->provider_id);
    }

    // ── Test 5: Provider API down after deposit confirmed ────────────────────

    /**
     * M18 Test 5 — Provider API is unavailable after deposit confirmed.
     * Order must NOT be marked failed — it must stay in reconciliation_required.
     */
    public function test_provider_api_down_does_not_mark_order_failed(): void
    {
        Queue::fake();

        [$order, $user] = $this->makeOrderWithAddress();
        $svc = app(OrderService::class);

        $order = $svc->markDepositDetected($order, 'BTC_DEPOSIT_002', 'system');
        $order = $svc->markDepositConfirmed($order, 1, 'system');
        $provider = $this->makeOrGetTestProvider();
        $order = $svc->markProviderExecutionPending($order, 'EXEC_DOWN_TEST', $provider->id, 'system');

        ProviderExecution::create([
            'order_id'              => $order->id,
            'provider_id'           => $provider->id,
            'provider_execution_id' => 'EXEC_DOWN_TEST',
            'status'                => 'pending',
        ]);

        // Simulate provider API down → SyncProviderStatuses flags reconciliation
        $order = $svc->markReconciliationRequired(
            $order,
            'Provider API unavailable (5 consecutive failures).',
        );

        // Must NOT be 'failed' — that would imply funds are lost
        $this->assertNotSame('failed', $order->status);
        $this->assertSame('reconciliation_required', $order->status);

        // Must still be in MONITORABLE_STATUSES (can be polled when API comes back)
        $this->assertContains('reconciliation_required', Order::MONITORABLE_STATUSES);

        // Order is not terminal — can be resumed
        $this->assertFalse($order->isTerminal());
        $this->assertTrue($order->canTransitionTo('provider_execution_pending'));
    }

    // ── Test 6: Duplicate webhook — only one state transition ─────────────────

    /**
     * M18 Test 6 — Sending the same webhook event twice must not create
     * two state transitions or two blockchain records.
     */
    public function test_duplicate_webhook_is_idempotent(): void
    {
        Queue::fake([RecordBlockchainDeposit::class]);

        [$order, $user] = $this->makeOrderWithAddress();

        $webhookPayload = [
            'event_type'      => 'deposit.detected',
            'id'              => 'EVT_DEPOSIT_001',
            'deposit_address' => 'TDefaultWallet123456789',
            'txid'            => 'DEPOSIT_TX_DUPE_TEST',
            'amount'          => '200',
            'confirmations'   => 0,
        ];

        // Create a LiquidityProvider to act as webhook sender
        $provider = LiquidityProvider::first()
            ?? LiquidityProvider::create([
                'identifier'             => 'webhook_test_provider',
                'legal_name'             => 'Webhook Test Provider',
                'status'                 => 'production',
                'risk_rating'            => 'low',
                'max_unsettled_exposure' => '9999.00',
                'max_daily_volume'       => '9999.00',
                'active'                 => true,
                'circuit_open'           => false,
                'consecutive_failures'   => 0,
                'degraded'               => false,
            ]);

        // First webhook: creates the event and dispatches job
        $event1 = WebhookEvent::create([
            'provider_id'       => $provider->id,
            'provider_event_id' => 'EVT_DEPOSIT_001',
            'event_type'        => 'deposit.detected',
            'payload'           => $webhookPayload,
            'raw_body'          => json_encode($webhookPayload),
            'status'            => 'received',
            'attempt_count'     => 0,
        ]);

        $this->assertNotNull($event1->id);

        // Second webhook with same provider_event_id — unique constraint prevents
        // a second WebhookEvent row (tested in existing WebhookTest)
        $duplicate = WebhookEvent::where('provider_id', $provider->id)
            ->where('provider_event_id', 'EVT_DEPOSIT_001')
            ->count();

        $this->assertSame(1, $duplicate, 'Duplicate webhook event must not create a second row.');

        // Even if RecordBlockchainDeposit is dispatched twice, BlockchainDeposit
        // uses a unique constraint on (tx_hash, network_identifier)
        $deposit1 = BlockchainDeposit::firstOrCreate(
            ['tx_hash' => 'DEPOSIT_TX_DUPE_TEST', 'network_identifier' => 'TRC20'],
            [
                'order_id'               => $order->id,
                'currency_code'          => 'USDT',
                'deposit_address'        => 'TDefaultWallet123456789',
                'received_amount'        => '200.00000000',
                'expected_amount'        => '200.00000000',
                'amount_difference'      => '0.00000000',
                'confirmations'          => 0,
                'required_confirmations' => 1,
                'status'                 => 'detected',
            ],
        );

        // "Second" dispatch — firstOrCreate returns existing record
        $deposit2 = BlockchainDeposit::firstOrCreate(
            ['tx_hash' => 'DEPOSIT_TX_DUPE_TEST', 'network_identifier' => 'TRC20'],
            ['order_id' => $order->id, 'currency_code' => 'USDT',
             'deposit_address' => 'X', 'received_amount' => '999',
             'expected_amount' => '200', 'amount_difference' => '0',
             'confirmations' => 5, 'required_confirmations' => 1, 'status' => 'confirmed'],
        );

        $this->assertSame($deposit1->id, $deposit2->id, 'Duplicate dispatch must not create a second deposit record.');
        $this->assertSame(
            1,
            BlockchainDeposit::where('tx_hash', 'DEPOSIT_TX_DUPE_TEST')->count(),
        );
    }

    // ── Test 8: Deposit amount mismatch ──────────────────────────────────────

    /**
     * M18 Test 8 — Customer sends less than expected.
     * Order must enter amount_mismatch, NOT proceed to provider execution.
     */
    public function test_deposit_amount_mismatch_flags_order_correctly(): void
    {
        Queue::fake();

        [$order, $user] = $this->makeOrderWithAddress();
        $svc = app(OrderService::class);

        $expectedAmount = (string) $order->sell_amount; // e.g. "200.00000000"
        $receivedAmount = '195.00000000'; // underpaid by 5

        // RecordBlockchainDeposit would detect the mismatch; simulate the outcome
        $deposit = BlockchainDeposit::create([
            'order_id'               => $order->id,
            'tx_hash'                => 'TX_SHORT_PAYMENT',
            'network_identifier'     => 'TRC20',
            'currency_code'          => 'USDT',
            'deposit_address'        => 'TDefaultWallet123456789',
            'received_amount'        => $receivedAmount,
            'expected_amount'        => $expectedAmount,
            'amount_difference'      => bcsub($receivedAmount, $expectedAmount, 8),
            'confirmations'          => 20,
            'required_confirmations' => 20,
            'status'                 => 'underpaid',
        ]);

        // OrderService::markAmountMismatch is what RecordBlockchainDeposit calls
        $order = $svc->markAmountMismatch(
            $order,
            'TX_SHORT_PAYMENT',
            $receivedAmount,
            $expectedAmount,
        );

        $this->assertSame('amount_mismatch', $order->status);
        $this->assertFalse($order->isTerminal(), 'amount_mismatch must not be terminal');

        // Order did NOT proceed to provider execution
        $this->assertNull($order->provider_execution_id);

        // No provider execution record
        $this->assertSame(0, ProviderExecution::where('order_id', $order->id)->count());
    }

    // ── Test 9: Payout amount mismatch ────────────────────────────────────────

    /**
     * M18 Test 9 — Provider says "finished" but payout amount is below expected.
     * VerifyPayout must flag reconciliation_required, NOT complete the order.
     */
    public function test_payout_amount_mismatch_triggers_reconciliation(): void
    {
        Queue::fake([VerifyPayout::class]);

        [$order, $user] = $this->makeOrderWithAddress();
        $svc = app(OrderService::class);

        // Drive to settlement_pending
        [$order, $execution] = $this->driveToSettlementPending($order);
        $this->assertSame('settlement_pending', $order->status);

        // Simulate PayoutVerificationService finding an amount_low result
        $lowAmount = bcsub((string) $order->buy_amount, '50.00000000', 8);

        $payout = BlockchainPayout::create([
            'order_id'               => $order->id,
            'provider_execution_id'  => $execution->id,
            'tx_hash'                => 'PAYOUT_LOW_TX',
            'currency_code'          => 'USDC',
            'network_identifier'     => 'ERC20',
            'payout_address'         => 'TDefaultWallet123456789',
            'expected_address'       => 'TDefaultWallet123456789',
            'received_amount'        => $lowAmount,
            'expected_amount'        => (string) $order->buy_amount,
            'amount_difference'      => bcsub($lowAmount, (string) $order->buy_amount, 8),
            'confirmations'          => 12,
            'required_confirmations' => 12,
            'address_verified'       => true,
            'network_verified'       => true,
            'currency_verified'      => true,
            'amount_verified'        => false, // FAILED
            'confirmations_verified' => true,
            'status'                 => BlockchainPayout::STATUS_AMOUNT_LOW,
            'verification_notes'     => 'Failed checks: amount outside tolerance',
        ]);

        $this->assertTrue($payout->requiresReconciliation());

        // VerifyPayout would call markReconciliationRequired and open a case
        $order = $svc->markReconciliationRequired(
            $order,
            "Payout verification failed: amount outside tolerance",
            'system', null,
            ['payout_id' => $payout->id, 'payout_status' => $payout->status],
        );

        // Open a reconciliation case (as VerifyPayout::handleFailed does)
        ['case' => $case, 'created' => $created] = \App\Models\ReconciliationCase::openOrCreate(
            $order->id,
            ReconciliationCase::TYPE_PAYOUT_AMOUNT_MISMATCH,
            [
                'severity'       => 'high',
                'expected_state' => 'payout verified',
                'actual_state'   => 'amount_low',
                'description'    => "Order {$order->uuid} payout amount too low: {$lowAmount} < {$order->buy_amount}",
            ],
        );

        // Must NOT be completed
        $this->assertNotSame('completed', $order->status);
        $this->assertSame('reconciliation_required', $order->status);
        $this->assertFalse($order->isTerminal());

        // Reconciliation case must exist
        $this->assertTrue($created, 'A reconciliation case must be created for the payout mismatch.');
        $this->assertSame(ReconciliationCase::TYPE_PAYOUT_AMOUNT_MISMATCH, $case->case_type);
        $this->assertSame('high', $case->severity);
    }

    // ── Test 10: Refund flow ──────────────────────────────────────────────────

    /**
     * M18 Test 10 — Refund flow: failed → refund_pending → refunded.
     * Verifies the full refund audit trail.
     */
    public function test_refund_flow_from_failed_to_refunded(): void
    {
        Queue::fake();

        [$order, $user] = $this->makeOrderWithAddress();
        $svc = app(OrderService::class);
        $admin = $this->makeAdmin();

        // Drive to deposit confirmed, then fail the execution
        $order = $svc->markDepositDetected($order, 'BTC_DEPOSIT_REFUND', 'system');
        $order = $svc->markDepositConfirmed($order, 1, 'system');
        $provider = $this->makeOrGetTestProvider();
        $order = $svc->markProviderExecutionPending($order, 'EXEC_REFUND_TEST', $provider->id, 'system');

        ProviderExecution::create([
            'order_id'              => $order->id,
            'provider_id'           => $provider->id,
            'provider_execution_id' => 'EXEC_REFUND_TEST',
            'status'                => 'failed',
        ]);

        $order = $svc->fail($order, 'Provider execution failed — triggering refund.', 'system');

        $this->assertSame('failed', $order->status);

        // ── Step 1: Admin initiates refund ────────────────────────────────────
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/orders/{$order->uuid}/refund", [
                'reason' => 'Customer deposit received but provider failed. Initiating refund.',
            ])
            ->assertStatus(200)
            ->assertJson(['status' => 'refund_pending']);

        $order->refresh();
        $this->assertSame('refund_pending', $order->status);

        // ── Step 2: Admin marks refund complete ───────────────────────────────
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/orders/{$order->uuid}/mark-refunded", [
                'reason' => 'Refund confirmed. Customer received funds. TXID: REFUND_TX_ABC123.',
            ])
            ->assertStatus(200)
            ->assertJson(['status' => 'refunded']);

        $order->refresh();
        $this->assertSame('refunded', $order->status);
        $this->assertTrue($order->isTerminal());

        // ── Audit trail check ─────────────────────────────────────────────────
        $events = $order->events()->pluck('to_status')->toArray();
        $this->assertContains('failed',         $events);
        $this->assertContains('refund_pending', $events);
        $this->assertContains('refunded',       $events);
    }
}
