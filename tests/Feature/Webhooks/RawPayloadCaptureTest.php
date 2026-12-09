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
 * FE-M06 Section C — RawPayloadCaptureTest
 *
 * Asserts that after a webhook call, a webhook_events row exists with:
 *   - raw_body matching the sent request body verbatim
 *   - processing_status = 'RECEIVED' (set before dispatch)
 *   - ip_address recorded
 *
 */
#[Group('m06')]
#[Group('webhooks')]
class RawPayloadCaptureTest extends TestCase
{
    private const WEBHOOK_URL = '/api/v1/webhooks/tatum/trc20';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['tatum.webhook_secret' => '']);
        config(['fintech.webhooks.replay_protection_enabled' => false]);
        $this->allowAllJurisdictions();
    }

    public function test_webhook_events_row_persisted_with_raw_body_before_dispatch(): void
    {
        $this->makeOrGetTatumProvider();
        $order = $this->makeAwaitingOrder('TCapture001');
        $tx    = $this->normalizedTx($order->deposit_address, 'CAPTURE_TX_001');

        $this->mockManager($tx);

        $rawBody = json_encode(['type' => 'INCOMING_FUNGIBLE_TX', 'capture_test' => true]);

        $this->call(
            'POST',
            self::WEBHOOK_URL,
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $rawBody
        );

        $providerEventId = 'CAPTURE_TX_001:TRON';
        $event = WebhookEvent::where('provider_event_id', $providerEventId)->first();

        $this->assertNotNull($event, 'webhook_events row should be created after a webhook call');
        $this->assertSame($rawBody, $event->raw_body, 'raw_body must match the sent request body verbatim');
    }

    public function test_processing_status_is_received_before_dispatch(): void
    {
        $this->makeOrGetTatumProvider();
        $order = $this->makeAwaitingOrder('TCapture002');
        $tx    = $this->normalizedTx($order->deposit_address, 'CAPTURE_TX_002');

        $this->mockManager($tx);

        $this->postJson(self::WEBHOOK_URL, ['type' => 'INCOMING_FUNGIBLE_TX']);

        $providerEventId = 'CAPTURE_TX_002:TRON';
        $event = WebhookEvent::where('provider_event_id', $providerEventId)->first();

        $this->assertNotNull($event);
        // The row is persisted BEFORE ProcessWebhookEvent is dispatched,
        // so processing_status must be 'RECEIVED' at this point.
        $this->assertSame('RECEIVED', $event->processing_status);
    }

    public function test_ip_address_is_recorded(): void
    {
        $this->makeOrGetTatumProvider();
        $order = $this->makeAwaitingOrder('TCapture003');
        $tx    = $this->normalizedTx($order->deposit_address, 'CAPTURE_TX_003');

        $this->mockManager($tx);

        $this->postJson(self::WEBHOOK_URL, ['type' => 'INCOMING_FUNGIBLE_TX']);

        $providerEventId = 'CAPTURE_TX_003:TRON';
        $event = WebhookEvent::where('provider_event_id', $providerEventId)->first();

        $this->assertNotNull($event);
        // ip_address should be recorded (may be 127.0.0.1 in test environment)
        $this->assertNotNull($event->ip_address, 'ip_address should be recorded');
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

    private function makeAwaitingOrder(string $depositAddress): Order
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
            'destination_address' => 'TDestination001',
            'risk_status'         => 'cleared',
            'status'              => 'awaiting_deposit',
            'idempotency_key'     => \Illuminate\Support\Str::uuid(),
        ]);
    }

    private function normalizedTx(string $toAddress, string $txHash): NormalizedTransaction
    {
        return new NormalizedTransaction(
            network:             'TRON',
            txHash:              $txHash,
            transferIndex:       0,
            fromAddress:         'TSender001',
            toAddress:           $toAddress,
            amount:              '100.000000',
            assetSymbol:         'USDT',
            tokenContractOrMint: 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            tokenDecimals:       6,
            transactionType:     'token',
            isSuccessful:        true,
            blockNumberOrSlot:   65000002,
            blockHash:           'blockhash001',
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
