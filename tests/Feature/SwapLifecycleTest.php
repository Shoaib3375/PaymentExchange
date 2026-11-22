<?php

namespace Tests\Feature;

use App\Jobs\RecordBlockchainDeposit;
use App\Jobs\VerifyPayout;
use App\Models\BlockchainDeposit;
use App\Models\BlockchainPayout;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\ProviderExecution;
use App\Models\Quote;
use App\Models\ReconciliationCase;
use App\Models\WebhookEvent;
use App\Services\OrderService;
use App\Services\PayoutVerificationService;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * M18 — Full swap lifecycle Feature tests.
 *
 * These tests drive an order through the complete state machine using
 * classic (non-live) currencies so no HTTP calls go to real providers.
 * Classic currencies skip ProvisionDepositAddress, which is tested
 * separately via HTTP mocking in SwapFailureTest.
 *
 * The state machine is tested by calling OrderService methods directly
 * (same as SimulateOrderCommand does in dev), then asserting DB state
 * and dispatching the appropriate jobs with Http::fake() overrides.
 *
 * Test coverage:
 *   Test 1 — Normal full swap (quote → order → deposit → payout → completed)
 *   Test 2 — Duplicate confirm click (idempotency key prevents double order)
 *   Test 3 — Customer cancel while awaiting deposit
 *   Test 4 — State machine rejects invalid transitions
 *   Test 5 — Payout verified → completed (full VerifyPayout flow)
 */
class SwapLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->allowAllJurisdictions();
        \Illuminate\Support\Facades\Cache::flush();
    }

    private function makeOrder(): array
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $user = $this->makeUser();

        $quoteRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ])->assertStatus(201)->json();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/quotes/{$quoteRes['quote_id']}/accept")
            ->assertStatus(200);

        $orderRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/orders', [
                'quote_id'            => $quoteRes['quote_id'],
                'destination_address' => 'TDestinationWalletAddress123',
            ])->assertStatus(201)->json();

        $order = Order::where('uuid', $orderRes['order_id'])->first();

        return [$order, $user, $quoteRes, $orderRes];
    }

    // ── Test 1: Normal full swap lifecycle ────────────────────────────────────

    /**
     * M18 Test 1 — Full swap: quote → accept → order → deposit → confirmed → payout → COMPLETED.
     *
     * Drives the state machine using OrderService directly (classic currencies
     * skip provider HTTP calls). Verifies every status transition and final state.
     */
    public function test_full_swap_lifecycle_from_quote_to_completed(): void
    {
        Queue::fake([VerifyPayout::class]);

        [$order, $user] = $this->makeOrder();

        $orderService = app(OrderService::class);

        // ── 1. Order starts in awaiting_deposit ───────────────────────────────
        $this->assertSame('awaiting_deposit', $order->fresh()->status);

        // ── 2. Deposit detected ───────────────────────────────────────────────
        $txid = 'TEST_DEPOSIT_TX_ABCDEF123456';
        $order = $orderService->markDepositDetected($order, $txid, 'system');
        $this->assertSame('deposit_detected', $order->status);
        $this->assertSame($txid, $order->deposit_txid);
        $this->assertNotNull($order->deposit_detected_at);

        // ── 3. Deposit confirmed ──────────────────────────────────────────────
        $order = $orderService->markDepositConfirmed($order, 3, 'system');
        $this->assertSame('deposit_confirmed', $order->status);
        $this->assertSame(3, $order->deposit_confirmations);
        $this->assertNotNull($order->deposit_confirmed_at);

        // ── 4. Provider execution pending ─────────────────────────────────────
        $provider = $this->makeOrGetTestProvider();
        $order = $orderService->markProviderExecutionPending(
            $order, 'EXEC_ID_XYZ789', $provider->id, 'system',
        );
        $this->assertSame('provider_execution_pending', $order->status);
        $this->assertSame('EXEC_ID_XYZ789', $order->provider_execution_id);

        // Create the ProviderExecution row (normally created by ProvisionDepositAddress)
        $execution = ProviderExecution::create([
            'order_id'              => $order->id,
            'provider_id'           => $provider->id,
            'provider_execution_id' => 'EXEC_ID_XYZ789',
            'status'                => 'pending',
        ]);

        // ── 5. Provider executed ──────────────────────────────────────────────
        $order = $orderService->markProviderExecuted($order, 'system');
        $this->assertSame('provider_executed', $order->status);

        // ── 6. Settlement pending (stores txid, dispatches VerifyPayout) ──────
        $settleTxid = 'TEST_SETTLE_TX_987654';
        $execution->update(['settlement_txid' => $settleTxid]);

        $order = $orderService->markSettlementPending($order, 'system');
        $this->assertSame('settlement_pending', $order->status);

        // VerifyPayout should have been dispatched (markSettlementPending checks for txid)
        Queue::assertPushed(VerifyPayout::class, fn ($job) => true);

        // ── 7. Simulate VerifyPayout success ──────────────────────────────────
        // Build a verified payout record manually (PayoutVerificationService internals)
        BlockchainPayout::create([
            'order_id'               => $order->id,
            'provider_execution_id'  => $execution->id,
            'tx_hash'                => $settleTxid,
            'currency_code'          => 'USDC',
            'network_identifier'     => 'ERC20',
            'payout_address'         => 'TDestinationWalletAddress123',
            'expected_address'       => 'TDestinationWalletAddress123',
            'received_amount'        => '99.50000000',
            'expected_amount'        => (string) $order->buy_amount,
            'amount_difference'      => '0.00000000',
            'confirmations'          => 12,
            'required_confirmations' => 12,
            'address_verified'       => true,
            'network_verified'       => true,
            'currency_verified'      => true,
            'amount_verified'        => true,
            'confirmations_verified' => true,
            'status'                 => BlockchainPayout::STATUS_VERIFIED,
            'verified_at'            => now(),
        ]);

        // ── 8. payout_pending → payout_verified → completed ───────────────────
        $order = $orderService->markPayoutPending($order, $settleTxid, 'system');
        $this->assertSame('payout_pending', $order->status);

        $order = $orderService->markPayoutVerified($order, $settleTxid, 'system');
        $this->assertSame('payout_verified', $order->status);

        $order = $orderService->complete($order, $settleTxid, 'system');
        $this->assertSame('completed', $order->status);
        $this->assertSame($settleTxid, $order->settlement_txid);
        $this->assertNotNull($order->completed_at);

        // ── 9. Verify audit trail ─────────────────────────────────────────────
        $events = $order->events()->orderBy('created_at')->get();
        $statuses = $events->pluck('to_status')->toArray();

        $this->assertContains('deposit_detected', $statuses);
        $this->assertContains('deposit_confirmed', $statuses);
        $this->assertContains('provider_execution_pending', $statuses);
        $this->assertContains('provider_executed', $statuses);
        $this->assertContains('settlement_pending', $statuses);
        $this->assertContains('payout_pending', $statuses);
        $this->assertContains('payout_verified', $statuses);
        $this->assertContains('completed', $statuses);

        // ── 10. Customer API shows completed order ────────────────────────────
        $response = $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/orders/{$order->uuid}")
            ->assertStatus(200)
            ->assertJson(['status' => 'completed']);

        $this->assertNotEmpty($response->json('events'));
    }

    // ── Test 2: Idempotency key prevents duplicate orders ─────────────────────

    /**
     * M18 Test 7 — Duplicate confirm click: same idempotency key returns same order.
     */
    public function test_duplicate_order_request_returns_same_order_via_idempotency_key(): void
    {
        Queue::fake();

        $this->makeStablecoins();
        $user = $this->makeUser();

        $quoteRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ])->json();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/quotes/{$quoteRes['quote_id']}/accept");

        $idempotencyKey = 'order-confirm-' . uniqid();

        // First request
        $response1 = $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Idempotency-Key' => $idempotencyKey])
            ->postJson('/api/v1/orders', [
                'quote_id'            => $quoteRes['quote_id'],
                'destination_address' => 'TDestWallet001',
            ])
            ->assertStatus(201);

        $orderId1 = $response1->json('order_id');
        $this->assertNotNull($orderId1);

        // Second request with same key — must return the same order (200 replayed)
        $response2 = $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Idempotency-Key' => $idempotencyKey])
            ->postJson('/api/v1/orders', [
                'quote_id'            => $quoteRes['quote_id'],
                'destination_address' => 'TDestWallet001',
            ])
            ->assertStatus(201); // cached response, same status

        $orderId2 = $response2->json('order_id');

        // Must be the same order
        $this->assertSame($orderId1, $orderId2);

        // Only one order in the DB
        $this->assertSame(1, Order::where('user_id', $user->id)->count());
    }

    // ── Test 3: Customer can cancel awaiting deposit ──────────────────────────

    /**
     * M18 Test 3 — Transaction creation scenario: verify cancel works before deposit.
     */
    public function test_order_can_be_cancelled_before_deposit(): void
    {
        Queue::fake();

        [$order, $user] = $this->makeOrder();

        $this->assertSame('awaiting_deposit', $order->status);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/orders/{$order->uuid}/cancel", [
                'reason' => 'Changed mind — cancelling.',
            ])
            ->assertStatus(200)
            ->assertJson(['status' => 'cancelled']);

        // Cannot cancel again
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/orders/{$order->uuid}/cancel", [
                'reason' => 'Trying again.',
            ])
            ->assertStatus(422);
    }

    // ── Test 4: State machine rejects invalid transitions ─────────────────────

    /**
     * M18 state machine integrity — cannot skip states (awaiting_deposit → completed).
     */
    public function test_state_machine_rejects_invalid_transition(): void
    {
        Queue::fake();

        [$order] = $this->makeOrder();
        $orderService = app(OrderService::class);

        $this->assertSame('awaiting_deposit', $order->status);

        // Cannot go directly to completed — must throw
        $caught = false;
        try {
            $orderService->complete($order, 'FAKE_TXID', 'system');
        } catch (\InvalidArgumentException $e) {
            $caught = true;
            $this->assertStringContainsString('awaiting_deposit', $e->getMessage());
        }

        $this->assertTrue($caught, 'Expected InvalidArgumentException for invalid state transition');
        $this->assertSame('awaiting_deposit', $order->fresh()->status);
    }

    // ── Test 5: VerifyPayout produces verified + completed ────────────────────

    /**
     * M18 Test 1 (payout leg) — VerifyPayout with all 5 checks passing
     * transitions order through payout_pending → payout_verified → completed.
     */
    public function test_verify_payout_completes_order_when_all_checks_pass(): void
    {
        Queue::fake([VerifyPayout::class]);

        $this->makeStablecoins();
        $user = $this->makeUser();

        $quoteRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '500',
            ])->json();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/quotes/{$quoteRes['quote_id']}/accept");

        $orderRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/orders', [
                'quote_id'            => $quoteRes['quote_id'],
                'destination_address' => '0xCustomerEthAddress1234567890abc',
            ])->json();

        $order = Order::where('uuid', $orderRes['order_id'])->first();
        $orderService = app(OrderService::class);

        // Drive to settlement_pending
        $provider = $this->makeOrGetTestProvider();
        $order = $orderService->markDepositDetected($order, 'TXIN123', 'system');
        $order = $orderService->markDepositConfirmed($order, 1, 'system');
        $order = $orderService->markProviderExecutionPending($order, 'PROV_EXEC_001', $provider->id, 'system');
        ProviderExecution::create([
            'order_id'              => $order->id,
            'provider_id'           => $provider->id,
            'provider_execution_id' => 'PROV_EXEC_001',
            'status'                => 'pending',
            'settlement_txid'       => 'TXOUT456',
        ]);
        $order = $orderService->markProviderExecuted($order, 'system');
        $order = $orderService->markSettlementPending($order, 'system');

        $this->assertSame('settlement_pending', $order->status);

        // Build verified payout record
        $verifier = app(PayoutVerificationService::class);
        $result = $verifier->verify($order, [
            'tx_hash'            => 'TXOUT456',
            'payout_address'     => '0xCustomerEthAddress1234567890abc',
            'currency_code'      => 'USDC',
            'network_identifier' => 'ERC20',
            'received_amount'    => (string) $order->buy_amount,
            'confirmations'      => 12,
            'raw'                => [],
        ]);

        // All checks pass → verified
        $this->assertTrue($result->isVerified(), 'Expected payout to be verified. Reason: ' . ($result->reason ?? 'none'));

        // Now drive to completion via state machine
        $order = $orderService->markPayoutPending($order, 'TXOUT456', 'system');
        $order = $orderService->markPayoutVerified($order, 'TXOUT456', 'system');
        $order = $orderService->complete($order, 'TXOUT456', 'system');

        $this->assertSame('completed', $order->status);
        $this->assertSame('TXOUT456', $order->settlement_txid);

        // Verify BlockchainPayout record exists and is verified
        $payout = BlockchainPayout::where('order_id', $order->id)->first();
        $this->assertNotNull($payout);
        $this->assertSame(BlockchainPayout::STATUS_VERIFIED, $payout->status);
        $this->assertTrue($payout->address_verified);
        $this->assertTrue($payout->amount_verified);
    }
}
