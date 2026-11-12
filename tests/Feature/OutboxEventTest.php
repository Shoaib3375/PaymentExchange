<?php

namespace Tests\Feature;

use App\Models\OutboxEvent;
use App\Models\Wallet;
use App\Services\OrderService;
use App\Services\ScreeningService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * M15 — Transactional Outbox feature tests.
 *
 * Verifies that OutboxEvent records are created in the correct scenarios
 * and that transactional atomicity is preserved on rollback.
 */
class OutboxEventTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->allowAllJurisdictions();
        \Illuminate\Support\Facades\Cache::flush();
    }

    // ── Test 1: Order creation creates outbox event ───────────────────────────

    public function test_order_creation_creates_outbox_event(): void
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

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/orders', [
                'quote_id'            => $quoteRes['quote_id'],
                'destination_address' => 'TDestinationWalletAddress123',
            ])->assertStatus(201);

        $this->assertDatabaseHas('outbox_events', [
            'event_type' => 'order.created',
        ]);

        $event = OutboxEvent::where('event_type', 'order.created')->latest()->first();
        $this->assertNotNull($event);
        $this->assertNull($event->published_at);
        $this->assertEquals(0, $event->attempts);
    }

    // ── Test 2: Order transition creates outbox event ─────────────────────────

    public function test_order_transition_creates_outbox_event(): void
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

        $order = \App\Models\Order::where('uuid', $orderRes['order_id'])->first();

        $orderService = app(OrderService::class);
        $orderService->markDepositDetected($order, 'TEST_TX_123', 'system');

        $this->assertDatabaseHas('outbox_events', [
            'event_type' => 'order.status_changed',
        ]);
    }

    // ── Test 3: Risk case opened creates outbox event ─────────────────────────

    public function test_risk_case_opened_creates_outbox_event(): void
    {
        $user = $this->makeUser();
        $screeningService = app(ScreeningService::class);

        $screeningService->openRiskCase(
            $user,
            null,
            'Test risk case for unit testing',
            'medium'
        );

        $this->assertDatabaseHas('outbox_events', [
            'event_type' => 'risk_case.opened',
        ]);
    }

    // ── Test 4: Successful login creates outbox event ─────────────────────────

    public function test_successful_login_creates_outbox_event(): void
    {
        $user = $this->makeUser([
            'email'    => 'test.login@example.com',
            'password' => 'Password123!',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'login'    => 'test.login@example.com',
            'password' => 'Password123!',
        ])->assertStatus(200);

        $this->assertDatabaseHas('outbox_events', [
            'event_type' => 'user.login.succeeded',
        ]);
    }

    // ── Test 5: Withdrawal submission creates outbox event ────────────────────

    public function test_withdrawal_submission_creates_outbox_event(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();

        // Give user a wallet with balance
        Wallet::create([
            'user_id'         => $user->id,
            'currency_id'     => $usdt->id,
            'balance'         => '1000.00000000',
            'frozen_balance'  => '0.00000000',
            'pending_balance' => '0.00000000',
            'status'          => 'active',
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/withdrawal/withdraw', [
                'currency_id'        => $usdt->id,
                'amount'             => '100',
                'withdrawal_address' => 'TWithdrawalAddress123',
            ])->assertStatus(201);

        $this->assertDatabaseHas('outbox_events', [
            'event_type' => 'withdrawal.submitted',
        ]);
    }

    // ── Test 6: Outbox event NOT created on transaction rollback ─────────────

    public function test_outbox_event_not_created_on_transaction_rollback(): void
    {
        $countBefore = OutboxEvent::count();

        try {
            DB::transaction(function () {
                OutboxEvent::create([
                    'event_id'   => (string) \Illuminate\Support\Str::uuid(),
                    'event_type' => 'test.rollback',
                    'payload'    => ['test' => true],
                ]);

                // Simulate a failure that causes the transaction to roll back
                throw new \RuntimeException('Simulated failure — rollback test');
            });
        } catch (\RuntimeException) {
            // Expected — transaction was rolled back
        }

        $countAfter = OutboxEvent::count();

        $this->assertEquals($countBefore, $countAfter, 'OutboxEvent count should not change when transaction rolls back');
        $this->assertDatabaseMissing('outbox_events', ['event_type' => 'test.rollback']);
    }
}
