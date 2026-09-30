<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Services\OrderService;
use App\Services\QuoteRevalidationService;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Minimal isolated tests — diagnose the order creation crash.
 */
class SwapMinimalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->allowAllJurisdictions();
        \Illuminate\Support\Facades\Cache::flush();
    }

    // Test A: quote only (no order)
    public function test_a_quote_creation_works(): void
    {
        Queue::fake();
        $this->makeStablecoins();
        $user = $this->makeUser();

        $res = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ])->assertStatus(201)->json();

        $this->assertArrayHasKey('quote_id', $res);
        echo PHP_EOL . 'Test A passed' . PHP_EOL;
    }

    // Test B: order via OrderService directly (bypasses HTTP)
    public function test_b_order_service_direct(): void
    {
        Queue::fake();
        $this->makeStablecoins();
        $user = $this->makeUser();

        $quote = \App\Models\Quote::factory()->create([
            'user_id'          => $user->id,
            'sell_currency_id' => \App\Models\Currency::where('code', 'USDT')->first()->id,
            'buy_currency_id'  => \App\Models\Currency::where('code', 'USDC')->first()->id,
            'sell_amount'      => '100',
            'buy_amount'       => '100',
            'fee_amount'       => '0',
            'fee_percent'      => '0',
            'rate'             => '1',
            'provider_fee'     => '0',
            'network_cost'     => '0',
            'pricing_version'  => 'v1',
            'status'           => 'accepted',
            'expires_at'       => now()->addMinutes(5),
            'accepted_at'      => now(),
        ]);

        $svc = app(OrderService::class);
        $order = $svc->createFromQuote($user, $quote, [
            'destination_address' => 'TTestAddress123',
        ]);

        $this->assertSame('awaiting_deposit', $order->status);
        echo PHP_EOL . 'Test B passed' . PHP_EOL;
    }

    // Test C: full HTTP order creation
    public function test_c_http_order_creation(): void
    {
        Queue::fake();
        $this->makeStablecoins();
        $user = $this->makeUser();

        $q = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ])->json();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/quotes/{$q['quote_id']}/accept");

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/orders', [
                'quote_id'            => $q['quote_id'],
                'destination_address' => 'TTestAddress123',
            ])
            ->assertStatus(201)
            ->assertJson(['status' => 'awaiting_deposit']);

        echo PHP_EOL . 'Test C passed' . PHP_EOL;
    }
}
