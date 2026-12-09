<?php

namespace Tests\Feature\Webhooks;

use App\Contracts\Blockchain\NormalizedTransaction;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\WebhookEvent;
use App\Services\Blockchain\BlockchainScannerManager;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M06 Section C — WebhookDedupTest
 *
 * Asserts that:
 *   - Sending the same event_id twice returns 200 on both calls.
 *   - Only one webhook_events record is created.
 *   - The second call's record has processing_status = 'DUPLICATE'.
 *
 */
#[Group('m06')]
#[Group('webhooks')]
class WebhookDedupTest extends TestCase
{
    private const WEBHOOK_URL = '/api/v1/webhooks/tatum/trc20';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        // Disable signature verification for dedup tests
        config(['tatum.webhook_secret' => '']);
        // Disable timestamp protection so we don't need to supply headers
        config(['fintech.webhooks.replay_protection_enabled' => false]);
        $this->allowAllJurisdictions();
    }

    public function test_same_event_id_twice_returns_200_both_times(): void
    {
        $tatumProvider = $this->makeOrGetTatumProvider();
        $order         = $this->makeAwaitingOrder();
        $tx            = $this->normalizedTx($order->deposit_address);

        $this->mockManager($tx);

        // First delivery
        $r1 = $this->postJson(self::WEBHOOK_URL, ['type' => 'INCOMING_FUNGIBLE_TX']);
        $r1->assertStatus(200);

        // Second identical delivery (same txHash, same network)
        $r2 = $this->postJson(self::WEBHOOK_URL, ['type' => 'INCOMING_FUNGIBLE_TX']);
        $r2->assertStatus(200);
    }

    public function test_only_one_webhook_events_record_created(): void
    {
        $tatumProvider = $this->makeOrGetTatumProvider();
        $order         = $this->makeAwaitingOrder();
        $tx            = $this->normalizedTx($order->deposit_address);

        $this->mockManager($tx);

        $this->postJson(self::WEBHOOK_URL, ['type' => 'INCOMING_FUNGIBLE_TX']);
        $this->postJson(self::WEBHOOK_URL, ['type' => 'INCOMING_FUNGIBLE_TX']);

        $providerEventId = $tx->txHash . ':TRON';
        $count = WebhookEvent::where('provider_event_id', $providerEventId)->count();

        $this->assertSame(1, $count, 'Only one webhook_events row should exist for a duplicate delivery');
    }

    public function test_second_delivery_marks_processing_status_duplicate(): void
    {
        $tatumProvider = $this->makeOrGetTatumProvider();
        $order         = $this->makeAwaitingOrder();
        $tx            = $this->normalizedTx($order->deposit_address);

        $this->mockManager($tx);

        // First delivery — creates the row
        $this->postJson(self::WEBHOOK_URL, ['type' => 'INCOMING_FUNGIBLE_TX']);

        // Second delivery — should mark the existing row as DUPLICATE
        $r2 = $this->postJson(self::WEBHOOK_URL, ['type' => 'INCOMING_FUNGIBLE_TX']);
        $r2->assertStatus(200);
        $r2->assertJson(['status' => 'duplicate']);

        $providerEventId = $tx->txHash . ':TRON';
        $event = WebhookEvent::where('provider_event_id', $providerEventId)->first();

        $this->assertNotNull($event);
        $this->assertSame('DUPLICATE', $event->processing_status);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function makeOrGetTatumProvider(): LiquidityProvider
    {
        return LiquidityProvider::firstOrCreate(
            ['identifier' => 'tatum'],
            [
                'legal_name'             => 'Tatum Blockchain',
                'status'                 => 'production',
                'risk_rating'            => 'low',
                'max_unsettled_exposure' => '0',
                'max_daily_volume'       => '0',
                'active'                 => true,
                'circuit_open'           => false,
                'consecutive_failures'   => 0,
                'degraded'               => false,
            ]
        );
    }

    private function makeAwaitingOrder(string $depositAddress = 'TDedupAddr999'): Order
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $user          = $this->makeUser();
        $network       = $this->makeTrc20Network();

        $quote = \App\Models\Quote::create([
            'uuid'              => \Illuminate\Support\Str::uuid(),
            'user_id'           => $user->id,
            'sell_currency_id'  => $usdt->id,
            'buy_currency_id'   => $usdc->id,
            'sell_network_id'   => $network->id,
            'buy_network_id'    => $network->id,
            'sell_amount'       => '100.000000',
            'buy_amount'        => '99.500000',
            'fee_amount'        => '0.500000',
            'fee_percent'       => '0.5000',
            'rate'              => '0.99500000',
            'provider_quote_id' => 'TEST-QUOTE-' . uniqid(),
            'status'            => 'accepted',
            'expires_at'        => now()->addMinutes(30),
        ]);

        return Order::create([
            'uuid'                => \Illuminate\Support\Str::uuid(),
            'user_id'             => $user->id,
            'quote_id'            => $quote->id,
            'sell_currency_id'    => $usdt->id,
            'buy_currency_id'     => $usdc->id,
            'sell_amount'         => '100.000000',
            'buy_amount'          => '99.500000',
            'fee_amount'          => '0.500000',
            'rate'                => '0.99500000',
            'deposit_address'     => $depositAddress,
            'destination_address' => 'TDestination999',
            'risk_status'         => 'cleared',
            'status'              => 'awaiting_deposit',
            'idempotency_key'     => \Illuminate\Support\Str::uuid(),
        ]);
    }

    private function normalizedTx(string $toAddress): NormalizedTransaction
    {
        return new NormalizedTransaction(
            network:             'TRON',
            txHash:              'DEDUP_TX_' . uniqid(),
            transferIndex:       0,
            fromAddress:         'TSender999',
            toAddress:           $toAddress,
            amount:              '100.000000',
            assetSymbol:         'USDT',
            tokenContractOrMint: 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            tokenDecimals:       6,
            transactionType:     'token',
            isSuccessful:        true,
            blockNumberOrSlot:   65000001,
            blockHash:           'blockhash999',
            confirmations:       5,
            timestamp:           time(),
            rawData:             [],
        );
    }

    private function mockManager(?NormalizedTransaction $tx): void
    {
        $mock = $this->createMock(BlockchainScannerManager::class);
        $mock->method('normalizeWebhook')->willReturn($tx);
        $this->app->instance(BlockchainScannerManager::class, $mock);
    }
}
