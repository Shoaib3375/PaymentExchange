<?php

namespace Tests\Unit;

use App\Models\Order;
use App\Models\OrderEvent;
use App\Services\FeeCalculator;
use App\Services\OrderService;
use App\Services\QuoteService;
use InvalidArgumentException;
use Tests\TestCase;

class OrderServiceTest extends TestCase
{
    private QuoteService $quoteService;
    private OrderService $orderService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->quoteService = new QuoteService(new FeeCalculator());
        $this->orderService = new OrderService($this->quoteService, new \App\Services\QuoteRevalidationService());
    }

    private function makeAcceptedQuote(\App\Models\User $user): \App\Models\Quote
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $quote = $this->quoteService->requestQuote($user, [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
        return $this->quoteService->acceptQuote($user, $quote);
    }

    // ── createFromQuote ───────────────────────────────────────────────────────

    public function test_create_order_from_accepted_quote(): void
    {
        $user = $this->makeUser();
        $quote = $this->makeAcceptedQuote($user);

        $order = $this->orderService->createFromQuote($user, $quote, [
            'destination_address' => 'TDestinationWallet123',
        ]);

        $this->assertSame('awaiting_deposit', $order->status);
        $this->assertSame($quote->id, $order->quote_id);
        $this->assertSame($user->id, $order->user_id);
        $this->assertSame((string) $quote->sell_amount, (string) $order->sell_amount);
        $this->assertSame((string) $quote->buy_amount, (string) $order->buy_amount);
        $this->assertSame('TDestinationWallet123', $order->destination_address);
        $this->assertNotEmpty($order->uuid);
    }

    public function test_create_order_records_creation_event(): void
    {
        $user = $this->makeUser();
        $quote = $this->makeAcceptedQuote($user);

        $order = $this->orderService->createFromQuote($user, $quote, [
            'destination_address' => 'TDestWallet',
        ]);

        $event = $order->events->first();
        $this->assertNotNull($event);
        $this->assertNull($event->from_status);
        $this->assertSame('awaiting_deposit', $event->to_status);
        $this->assertSame('system', $event->actor_type);
    }

    public function test_create_order_rejects_non_accepted_quote(): void
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $user  = $this->makeUser();
        $quote = $this->quoteService->requestQuote($user, [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
        // quote is still 'pending' — not accepted

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('accepted quote');

        $this->orderService->createFromQuote($user, $quote, [
            'destination_address' => 'TDest',
        ]);
    }

    public function test_create_order_prevents_duplicate_for_same_quote(): void
    {
        $user  = $this->makeUser();
        $quote = $this->makeAcceptedQuote($user);

        $this->orderService->createFromQuote($user, $quote, [
            'destination_address' => 'TDest1',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('already exists');

        $this->orderService->createFromQuote($user, $quote, [
            'destination_address' => 'TDest2',
        ]);
    }

    public function test_create_order_idempotency_key_returns_same_order(): void
    {
        $user  = $this->makeUser();
        $quote = $this->makeAcceptedQuote($user);

        $order1 = $this->orderService->createFromQuote($user, $quote, [
            'destination_address' => 'TDest',
            'idempotency_key'     => 'idem-key-001',
        ]);

        // Same user, same quote, same key — should return the same order
        $order2 = $this->orderService->createFromQuote($user, $quote, [
            'destination_address' => 'TDest',
            'idempotency_key'     => 'idem-key-001',
        ]);

        $this->assertSame($order1->id, $order2->id);
    }

    // ── State machine transitions ─────────────────────────────────────────────

    public function test_deposit_detected_transition(): void
    {
        $user  = $this->makeUser();
        $quote = $this->makeAcceptedQuote($user);
        $order = $this->orderService->createFromQuote($user, $quote, [
            'destination_address' => 'TDest',
        ]);

        $updated = $this->orderService->markDepositDetected($order, 'TXID001');

        $this->assertSame('deposit_detected', $updated->status);
        $this->assertSame('TXID001', $updated->deposit_txid);
        $this->assertNotNull($updated->deposit_detected_at);
    }

    public function test_deposit_confirmed_transition(): void
    {
        $user  = $this->makeUser();
        $quote = $this->makeAcceptedQuote($user);
        $order = $this->orderService->createFromQuote($user, $quote, ['destination_address' => 'TDest']);
        $order = $this->orderService->markDepositDetected($order, 'TXID001');
        $order = $this->orderService->markDepositConfirmed($order, 20);

        $this->assertSame('deposit_confirmed', $order->status);
        $this->assertSame(20, $order->deposit_confirmations);
    }

    public function test_invalid_transition_throws_exception(): void
    {
        $user  = $this->makeUser();
        $quote = $this->makeAcceptedQuote($user);
        $order = $this->orderService->createFromQuote($user, $quote, ['destination_address' => 'TDest']);

        // Cannot jump from awaiting_deposit to completed
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Cannot transition");

        $this->orderService->transition($order, 'completed', 'system', null);
    }

    public function test_cancel_allowed_from_awaiting_deposit(): void
    {
        $user  = $this->makeUser();
        $quote = $this->makeAcceptedQuote($user);
        $order = $this->orderService->createFromQuote($user, $quote, ['destination_address' => 'TDest']);

        $cancelled = $this->orderService->cancel($order, 'user', $user->id, 'Changed my mind');

        $this->assertSame('cancelled', $cancelled->status);
    }

    public function test_cancel_not_allowed_after_deposit_detected(): void
    {
        $user  = $this->makeUser();
        $quote = $this->makeAcceptedQuote($user);
        $order = $this->orderService->createFromQuote($user, $quote, ['destination_address' => 'TDest']);
        $order = $this->orderService->markDepositDetected($order, 'TX123');

        $this->expectException(InvalidArgumentException::class);

        $this->orderService->cancel($order, 'user', $user->id);
    }

    public function test_full_happy_path_transitions(): void
    {
        $user  = $this->makeUser();
        $quote = $this->makeAcceptedQuote($user);
        $order = $this->orderService->createFromQuote($user, $quote, ['destination_address' => 'TDest']);

        $order = $this->orderService->markDepositDetected($order, 'TX001');
        $order = $this->orderService->markDepositConfirmed($order, 20);
        // skip risk review
        $order = $this->orderService->transition($order, 'provider_execution_pending', 'system', null);
        $order = $this->orderService->markProviderExecuted($order);
        $order = $this->orderService->markSettlementPending($order);
        $order = $this->orderService->markPayoutPending($order, 'SETTLE_TX_001', 'system');
        $order = $this->orderService->markPayoutVerified($order, 'system');
        $order = $this->orderService->complete($order, 'SETTLE_TX_001');

        $this->assertSame('completed', $order->status);
        $this->assertSame('SETTLE_TX_001', $order->settlement_txid);
        $this->assertNotNull($order->completed_at);
        $this->assertTrue($order->isTerminal());

        // count: create(1) + detected(2) + confirmed(3) + exec_pending(4) + executed(5) + settlement_pending(6) + payout_pending(7) + payout_verified(8) + completed(9)
        $this->assertSame(9, $order->events()->count());
    }

    public function test_order_event_is_immutable(): void
    {
        $user  = $this->makeUser();
        $quote = $this->makeAcceptedQuote($user);
        $order = $this->orderService->createFromQuote($user, $quote, ['destination_address' => 'TDest']);
        $event = $order->events()->first();

        $this->expectException(\LogicException::class);

        $event->update(['reason' => 'tampered']);
    }

    public function test_refund_flow(): void
    {
        $user  = $this->makeUser();
        $admin = $this->makeAdmin();
        $quote = $this->makeAcceptedQuote($user);
        $order = $this->orderService->createFromQuote($user, $quote, ['destination_address' => 'TDest']);
        $order = $this->orderService->fail($order, 'Provider failed', 'system', null);
        $order = $this->orderService->initiateRefund($order, $admin->id, 'Refunding due to provider failure');
        $order = $this->orderService->markRefunded($order, $admin->id, 'Refund sent', ['txid' => 'REF_TX']);

        $this->assertSame('refunded', $order->status);
        $this->assertTrue($order->isTerminal());
    }
}
