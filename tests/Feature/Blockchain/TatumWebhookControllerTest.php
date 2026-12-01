<?php

namespace Tests\Feature\Blockchain;

use App\Contracts\Blockchain\NormalizedTransaction;
use App\Jobs\ProcessWebhookEvent;
use App\Models\BlockchainDeposit;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Services\Blockchain\BlockchainScannerManager;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * M18.14 — Feature tests for TatumWebhookController.
 *
 * The BlockchainScannerManager is mocked so no real Tatum API calls are made.
 * FE-M06: state changes now go through ProcessWebhookEvent (not RecordBlockchainDeposit directly).
 */
class TatumWebhookControllerTest extends TestCase
{
    private const WEBHOOK_URL = '/api/v1/webhooks/tatum/trc20';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->allowAllJurisdictions();
        // Disable timestamp middleware for these tests (they don't supply timestamps)
        config(['fintech.webhooks.replay_protection_enabled' => false]);
        // Ensure a tatum provider row exists (required for webhook_events FK)
        LiquidityProvider::firstOrCreate(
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

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function makeAwaitingOrder(string $depositAddress = 'TDepositAddr123'): Order
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $user    = $this->makeUser();
        $network = $this->makeTrc20Network();

        $quote = \App\Models\Quote::create([
            'uuid'             => \Illuminate\Support\Str::uuid(),
            'user_id'          => $user->id,
            'sell_currency_id' => $usdt->id,
            'buy_currency_id'  => $usdc->id,
            'sell_network_id'  => $network->id,
            'buy_network_id'   => $network->id,
            'sell_amount'      => '100.000000',
            'buy_amount'       => '99.500000',
            'fee_amount'       => '0.500000',
            'fee_percent'      => '0.5000',
            'rate'             => '0.99500000',
            'provider_quote_id'=> 'TEST-QUOTE-' . uniqid(),
            'status'           => 'accepted',
            'expires_at'       => now()->addMinutes(30),
        ]);

        return Order::create([
            'uuid'               => \Illuminate\Support\Str::uuid(),
            'user_id'            => $user->id,
            'quote_id'           => $quote->id,
            'sell_currency_id'   => $usdt->id,
            'buy_currency_id'    => $usdc->id,
            'sell_amount'        => '100.000000',
            'buy_amount'         => '99.500000',
            'fee_amount'         => '0.500000',
            'rate'               => '0.99500000',
            'deposit_address'    => $depositAddress,
            'destination_address'=> 'TDestination123',
            'risk_status'        => 'cleared',
            'status'             => 'awaiting_deposit',
            'idempotency_key'    => \Illuminate\Support\Str::uuid(),
        ]);
    }

    private function normalizedTx(array $overrides = []): NormalizedTransaction
    {
        return new NormalizedTransaction(...array_merge([
            'network'             => 'TRON',
            'txHash'              => '0xabc123',
            'transferIndex'       => 0,
            'fromAddress'         => 'TSender111',
            'toAddress'           => 'TDepositAddr123',
            'amount'              => '1000.000000',
            'assetSymbol'         => 'USDT',
            'tokenContractOrMint' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            'tokenDecimals'       => 6,
            'transactionType'     => 'token',
            'isSuccessful'        => true,
            'blockNumberOrSlot'   => 65000000,
            'blockHash'           => 'blockhash123',
            'confirmations'       => 5,
            'timestamp'           => 1730000000,
            'rawData'             => [],
        ], $overrides));
    }

    private function mockManager(?NormalizedTransaction $tx = null): void
    {
        $mock = $this->createMock(BlockchainScannerManager::class);
        $mock->method('normalizeWebhook')->willReturn($tx);
        $this->app->instance(BlockchainScannerManager::class, $mock);
    }

    // ── Signature validation ──────────────────────────────────────────────────

    public function test_valid_request_without_secret_returns_200(): void
    {
        // No TATUM_WEBHOOK_SECRET set in test env → validation skipped (dev mode)
        config(['tatum.webhook_secret' => '']);

        $this->mockManager(null); // no matching transfer

        $response = $this->postJson(self::WEBHOOK_URL, ['test' => true]);

        $response->assertStatus(200);
    }

    public function test_invalid_hmac_signature_returns_401(): void
    {
        config(['tatum.webhook_secret' => 'my-secret']);

        $response = $this->postJson(
            self::WEBHOOK_URL,
            ['test' => true],
            ['x-payload-hash' => 'invalidsignature']
        );

        $response->assertStatus(401);
        Queue::assertNothingPushed();
    }

    public function test_valid_hmac_signature_passes(): void
    {
        $secret  = 'my-webhook-secret';
        $body    = json_encode(['test' => true]);
        $sig     = hash_hmac('sha512', $body, $secret);

        config(['tatum.webhook_secret' => $secret]);
        $this->mockManager(null); // no matching transfer

        $response = $this->call(
            'POST',
            self::WEBHOOK_URL,
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X-PAYLOAD-HASH' => $sig],
            $body
        );

        $response->assertStatus(200);
    }

    // ── Network validation ────────────────────────────────────────────────────

    public function test_unsupported_network_returns_200_no_job(): void
    {
        config(['tatum.webhook_secret' => '']);
        $this->mockManager(null);

        $response = $this->postJson('/api/v1/webhooks/tatum/xrp', ['test' => true]);

        $response->assertStatus(200);
        Queue::assertNothingPushed();
    }

    // ── Payload normalization failures ────────────────────────────────────────

    public function test_non_relevant_transfer_returns_200_no_job(): void
    {
        config(['tatum.webhook_secret' => '']);
        $this->mockManager(null); // manager returns null = not relevant

        $response = $this->postJson(self::WEBHOOK_URL, ['type' => 'OUTGOING_NATIVE_TX']);

        $response->assertStatus(200);
        $response->assertJson(['message' => 'OK — not a relevant transfer.']);
        Queue::assertNothingPushed();
    }

    // ── Order lookup ──────────────────────────────────────────────────────────

    public function test_no_matching_order_returns_200_no_job(): void
    {
        config(['tatum.webhook_secret' => '']);

        $tx = $this->normalizedTx(['toAddress' => 'TAddressWithNoOrder999']);
        $this->mockManager($tx);

        $response = $this->postJson(self::WEBHOOK_URL, ['type' => 'INCOMING_FUNGIBLE_TX']);

        $response->assertStatus(200);
        $response->assertJson(['message' => 'OK — no matching order.']);
        Queue::assertNothingPushed();
    }

    public function test_matching_awaiting_order_dispatches_record_job(): void
    {
        config(['tatum.webhook_secret' => '']);

        $order = $this->makeAwaitingOrder('TDepositAddr123');
        $tx    = $this->normalizedTx(['toAddress' => 'TDepositAddr123']);
        $this->mockManager($tx);

        $response = $this->postJson(self::WEBHOOK_URL, ['type' => 'INCOMING_FUNGIBLE_TX']);

        $response->assertStatus(200);
        $response->assertJson(['message' => 'OK']);
        // FE-M06: controller now dispatches ProcessWebhookEvent (not RecordBlockchainDeposit directly).
        Queue::assertPushed(ProcessWebhookEvent::class);
    }

    public function test_deposit_detected_order_also_dispatches_job(): void
    {
        config(['tatum.webhook_secret' => '']);

        $order = $this->makeAwaitingOrder('TDepositAddr456');
        $order->update(['status' => 'deposit_detected', 'deposit_txid' => 'TX_PREV']);

        $tx = $this->normalizedTx(['toAddress' => 'TDepositAddr456']);
        $this->mockManager($tx);

        $response = $this->postJson('/api/v1/webhooks/tatum/trc20', ['type' => 'INCOMING_FUNGIBLE_TX']);

        $response->assertStatus(200);
        // FE-M06: ProcessWebhookEvent is dispatched for deposit_detected orders.
        Queue::assertPushed(ProcessWebhookEvent::class);
    }

    // ── isSuccessful guard ────────────────────────────────────────────────────

    public function test_failed_transaction_is_ignored(): void
    {
        config(['tatum.webhook_secret' => '']);

        $this->makeAwaitingOrder('TDepositAddr123');
        $tx = $this->normalizedTx(['isSuccessful' => false, 'toAddress' => 'TDepositAddr123']);
        $this->mockManager($tx);

        $response = $this->postJson(self::WEBHOOK_URL, ['type' => 'INCOMING_FUNGIBLE_TX']);

        $response->assertStatus(200);
        Queue::assertNothingPushed();
    }

    // ── Deduplication ─────────────────────────────────────────────────────────

    public function test_terminal_order_is_not_found_in_deposit_lookup(): void
    {
        config(['tatum.webhook_secret' => '']);

        $order = $this->makeAwaitingOrder('TDepositAddr789');
        $order->update(['status' => 'completed']);

        BlockchainDeposit::create([
            'order_id'               => $order->id,
            'tx_hash'                => '0xabc123',
            'network_identifier'     => 'TRON',
            'currency_code'          => 'USDT',
            'deposit_address'        => 'TDepositAddr789',
            'received_amount'        => '1000.000000',
            'expected_amount'        => '1000.000000',
            'amount_difference'      => '0.000000',
            'confirmations'          => 20,
            'required_confirmations' => 12,
            'status'                 => 'confirmed',
            'detected_at'            => now(),
        ]);

        $tx = $this->normalizedTx([
            'txHash'    => '0xabc123',
            'toAddress' => 'TDepositAddr789',
        ]);
        $this->mockManager($tx);

        $response = $this->postJson(self::WEBHOOK_URL, ['type' => 'INCOMING_FUNGIBLE_TX']);

        $response->assertStatus(200);
        // Terminal order not found in awaiting_deposit/deposit_detected lookup — correct behavior
        $response->assertJson(['message' => 'OK — no matching order.']);
        Queue::assertNothingPushed();
    }

    // ── Supported networks on route ───────────────────────────────────────────

    /**
     * @dataProvider supportedNetworksProvider
     */
    #[DataProvider('supportedNetworksProvider')]
    public function test_all_supported_networks_return_200(string $network): void
    {
        config(['tatum.webhook_secret' => '']);
        $this->mockManager(null);

        $response = $this->postJson("/api/v1/webhooks/tatum/{$network}", ['test' => 1]);
        $response->assertStatus(200);
    }

    public static function supportedNetworksProvider(): array
    {
        return [
            ['btc'], ['eth'], ['trc20'], ['trx'], ['tron'],
            ['bsc'], ['bep20'], ['matic'], ['polygon'], ['sol'], ['solana'],
        ];
    }
}
