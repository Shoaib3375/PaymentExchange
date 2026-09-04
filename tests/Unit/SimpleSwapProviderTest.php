<?php

namespace Tests\Unit;

use App\Exchange\Providers\SimpleSwapProvider;
use App\Exceptions\ProviderException;
use App\Exceptions\ProviderFatalException;
use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tests for the SimpleSwap provider adapter.
 *
 * All HTTP is faked via Http::fake() — no real network calls.
 * Validates:
 *   - x-api-key header + api_key query param on all requests
 *   - getQuote() → GET /exchanges/estimated response parsing
 *   - createExecution() → POST /exchanges body + exchange ID extraction
 *   - getDepositInstructions() → address_from + extra_id_from
 *   - getExecutionStatus() → GET /exchanges/{id} + all status mappings
 *   - getSettlementStatus() → tx_to extraction
 *   - cancelExecution() always returns false
 *   - Error handling: 4xx → fatal, 5xx/429 → recoverable, connection errors
 *   - Missing API key → fatal
 */
class SimpleSwapProviderTest extends TestCase
{
    private SimpleSwapProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'providers.simpleswap.enabled'          => true,
            'providers.simpleswap.api_key'           => 'test-simpleswap-key-xyz',
            'providers.simpleswap.quote_ttl_seconds' => 30,
            'providers.simpleswap.timeout_ms'        => 5000,
        ]);

        $this->provider = new SimpleSwapProvider();
    }

    // ── identifier ────────────────────────────────────────────────────────────

    public function test_identifier_returns_simpleswap(): void
    {
        $this->assertSame('simpleswap', $this->provider->identifier());
    }

    // ── isAvailable ───────────────────────────────────────────────────────────

    public function test_is_available_when_enabled(): void
    {
        config(['providers.simpleswap.enabled' => true]);
        $this->assertTrue($this->provider->isAvailable());
    }

    public function test_is_not_available_when_disabled(): void
    {
        config(['providers.simpleswap.enabled' => false]);
        $this->assertFalse($this->provider->isAvailable());
    }

    // ── getQuote → GET /exchanges/estimated ───────────────────────────────────

    public function test_get_quote_returns_normalised_quote(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/estimates*' => Http::sequence()
                ->push(['traceId' => 'abc123', 'result' => ['estimatedAmount' => '98.75', 'rateId' => null, 'validUntil' => null]], 200)
                ->push(['traceId' => 'abc456', 'result' => ['estimatedAmount' => '98.75', 'rateId' => null, 'validUntil' => null]], 200), // market rate (amount=100)
        ]);

        $result = $this->provider->getQuote([
            'sell_asset'   => 'USDT',
            'buy_asset'    => 'USDC',
            'sell_amount'  => '100',
            'sell_network' => 'TRC20',
            'buy_network'  => 'ERC20',
        ]);

        $this->assertArrayHasKey('provider_quote_id', $result);
        $this->assertArrayHasKey('buy_amount', $result);
        $this->assertArrayHasKey('rate', $result);
        $this->assertArrayHasKey('expires_at', $result);

        $this->assertSame('98.75', $result['buy_amount']);
        $this->assertSame('100', $result['sell_amount']);

        // Rate = market-rate-call estimatedAmount(98.75) / 100 = 0.98750000
        $this->assertSame(bcdiv('98.75', '100', 8), $result['rate']);
    }

    public function test_get_quote_also_accepts_object_response(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/estimates*' => Http::response([
                'traceId' => 'abc',
                'result'  => ['estimatedAmount' => '97.50', 'rateId' => null, 'validUntil' => null],
            ], 200),
        ]);

        $result = $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);

        $this->assertSame('97.50', $result['buy_amount']);
    }

    public function test_get_quote_sends_x_api_key_header(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/estimates*' => Http::response([
                'result' => ['estimatedAmount' => '99.0'],
            ], 200),
        ]);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);

        Http::assertSent(function ($request) {
            return $request->hasHeader('x-api-key', 'test-simpleswap-key-xyz');
        });
    }

    public function test_get_quote_sends_api_key_as_query_param(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/estimates*' => Http::response([
                'result' => ['estimatedAmount' => '99.0'],
            ], 200),
        ]);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'api_key=test-simpleswap-key-xyz');
        });
    }

    public function test_get_quote_sends_correct_currency_and_network_params(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/estimates*' => Http::response([
                'result' => ['estimatedAmount' => '99.0'],
            ], 200),
        ]);

        $this->provider->getQuote([
            'sell_asset'   => 'USDT',
            'buy_asset'    => 'USDC',
            'sell_amount'  => '100',
            'sell_network' => 'TRC20',
            'buy_network'  => 'ERC20',
        ]);

        Http::assertSent(function ($request) {
            $url = $request->url();
            return str_contains($url, 'tickerFrom=usdt')
                && str_contains($url, 'tickerTo=usdc')
                && str_contains($url, 'networkFrom=trx')
                && str_contains($url, 'networkTo=eth');
        });
    }

    public function test_get_quote_throws_provider_exception_when_amount_is_zero(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/estimates*' => Http::response([
                'result' => ['estimatedAmount' => '0'],
            ], 200),
        ]);

        $this->expectException(ProviderException::class);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    public function test_get_quote_throws_fatal_on_4xx(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/estimates*' => Http::response([
                'message' => 'Invalid currency pair',
            ], 400),
        ]);

        $this->expectException(ProviderFatalException::class);
        $this->expectExceptionMessageMatches('/Invalid currency pair/');

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    public function test_get_quote_throws_recoverable_on_5xx(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/estimates*' => Http::response([], 503),
        ]);

        $this->expectException(ProviderException::class);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    public function test_get_quote_throws_recoverable_on_429(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/estimates*' => Http::response([], 429),
        ]);

        $this->expectException(ProviderException::class);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    public function test_get_quote_throws_recoverable_on_connection_error(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/estimates*' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
            },
        ]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessageMatches('/connection error/i');

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    // ── lockQuote ─────────────────────────────────────────────────────────────

    public function test_lock_quote_returns_same_id_with_future_ttl(): void
    {
        $result = $this->provider->lockQuote('ss-synthetic-quote-id');

        $this->assertSame('ss-synthetic-quote-id', $result['provider_quote_id']);
        $this->assertInstanceOf(\DateTimeInterface::class, $result['locked_until']);
        $this->assertTrue($result['locked_until'] > now());
    }

    // ── createExecution → POST /exchanges ────────────────────────────────────

    public function test_create_execution_returns_exchange_id(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/exchanges*' => Http::response([
                'traceId' => 'abc',
                'result'  => [
                    'id'          => 'SS-EXCH-ABCDEF',
                    'addressFrom' => 'TDepositAddress789',
                    'extraIdFrom' => null,
                    'status'      => 'waiting',
                ],
            ], 200),
        ]);

        [$usdt, $usdc] = $this->makeStablecoins();
        $network = $this->makeTrc20Network();
        $this->linkAssetNetwork($usdt, $network);
        $this->linkAssetNetwork($usdc, $network);

        $user  = $this->makeUser();
        $order = $this->makeOrderWith($user, $usdt, $usdc, $network);

        $result = $this->provider->createExecution($order);

        $this->assertSame('SS-EXCH-ABCDEF', $result['provider_execution_id']);
        $this->assertSame('pending', $result['status']);
        $this->assertArrayHasKey('raw', $result);
    }

    public function test_create_execution_sends_correct_body(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/exchanges*' => Http::response([
                'result' => ['id' => 'SS-EXCH-999'],
            ], 200),
        ]);

        [$usdt, $usdc] = $this->makeStablecoins();
        $network = $this->makeTrc20Network();
        $this->linkAssetNetwork($usdt, $network);
        $this->linkAssetNetwork($usdc, $network);

        $user  = $this->makeUser();
        $order = $this->makeOrderWith($user, $usdt, $usdc, $network);

        $this->provider->createExecution($order);

        Http::assertSent(function ($request) use ($order) {
            $body = $request->data();
            return ($body['tickerFrom']  ?? '') === 'usdt'
                && ($body['tickerTo']    ?? '') === 'usdc'
                && ($body['networkFrom'] ?? '') === 'trx'
                && ($body['amount']      ?? '') === (string) $order->sell_amount
                && ($body['addressTo']   ?? '') === $order->destination_address
                && !isset($body['userRefundAddress']); // must NOT send buy-asset address as refund
        });
    }

    public function test_create_execution_throws_when_no_id_returned(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/exchanges*' => Http::response([
                'result' => ['message' => 'Internal error'],
            ], 200),
        ]);

        [$usdt, $usdc] = $this->makeStablecoins();
        $network = $this->makeTrc20Network();
        $this->linkAssetNetwork($usdt, $network);
        $this->linkAssetNetwork($usdc, $network);

        $user  = $this->makeUser();
        $order = $this->makeOrderWith($user, $usdt, $usdc, $network);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessageMatches('/exchange ID/i');

        $this->provider->createExecution($order);
    }

    // ── getDepositInstructions → GET /exchanges/{id} ─────────────────────────

    public function test_get_deposit_instructions_returns_address_from(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/exchanges/*' => Http::response([
                'traceId' => 'xyz',
                'result'  => [
                    'id'          => 'SS-EXCH-ABCDEF',
                    'addressFrom' => 'TDepositAddress789',
                    'extraIdFrom' => 'MEMO456',
                    'status'      => 'waiting',
                    'validUntil'  => null,
                ],
            ], 200),
        ]);

        [$usdt, $usdc] = $this->makeStablecoins();
        $network = $this->makeTrc20Network();
        $this->linkAssetNetwork($usdt, $network);
        $this->linkAssetNetwork($usdc, $network);

        $user  = $this->makeUser();
        $order = $this->makeOrderWith($user, $usdt, $usdc, $network);
        $order->update(['provider_execution_id' => 'SS-EXCH-ABCDEF']);

        $result = $this->provider->getDepositInstructions($order);

        $this->assertSame('TDepositAddress789', $result['address']);
        $this->assertSame('MEMO456', $result['memo']);
        $this->assertSame('USDT', $result['asset']);
        $this->assertSame('TRC20', $result['network']);
    }

    public function test_get_deposit_instructions_throws_when_no_execution_id(): void
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $network = $this->makeTrc20Network();
        $this->linkAssetNetwork($usdt, $network);
        $this->linkAssetNetwork($usdc, $network);

        $user  = $this->makeUser();
        $order = $this->makeOrderWith($user, $usdt, $usdc, $network);
        // No provider_execution_id set

        $this->expectException(ProviderFatalException::class);
        $this->expectExceptionMessageMatches('/no provider_execution_id/i');

        $this->provider->getDepositInstructions($order);
    }

    // ── getExecutionStatus → status mapping ──────────────────────────────────

    /**
     * @dataProvider simpleswapStatusMappingProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('simpleswapStatusMappingProvider')]
    public function test_get_execution_status_maps_statuses_correctly(string $ssStatus, string $expectedStatus): void
    {
        Http::fake([
            'api.simpleswap.io/v3/exchanges/*' => Http::response([
                'result' => [
                    'id'     => 'SS-EXCH-STATUS',
                    'status' => $ssStatus,
                ],
            ], 200),
        ]);

        $result = $this->provider->getExecutionStatus('SS-EXCH-STATUS');

        $this->assertSame($expectedStatus, $result['status']);
        $this->assertSame('SS-EXCH-STATUS', $result['provider_execution_id']);
    }

    public static function simpleswapStatusMappingProvider(): array
    {
        return [
            'waiting → pending'       => ['waiting',    'pending'],
            'confirming → pending'    => ['confirming', 'pending'],
            'exchanging → pending'    => ['exchanging', 'pending'],
            'sending → settlement'    => ['sending',    'settlement_pending'],
            'finished → completed'    => ['finished',   'completed'],
            'failed → failed'         => ['failed',     'failed'],
            'refunded → failed'       => ['refunded',   'failed'],
            'expired → failed'        => ['expired',    'failed'],
        ];
    }

    // ── getSettlementStatus → tx_to ───────────────────────────────────────────

    public function test_get_settlement_status_returns_tx_to_when_finished(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/exchanges/*' => Http::response([
                'result' => [
                    'id'     => 'SS-EXCH-DONE',
                    'status' => 'finished',
                    'txTo'   => 'BLOCKCHAIN-TX-OUT-ABC123',
                ],
            ], 200),
        ]);

        $result = $this->provider->getSettlementStatus('SS-EXCH-DONE');

        $this->assertSame('completed', $result['status']);
        $this->assertSame('BLOCKCHAIN-TX-OUT-ABC123', $result['settlement_txid']);
    }

    public function test_get_settlement_status_returns_null_txid_when_pending(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/exchanges/*' => Http::response([
                'result' => [
                    'id'     => 'SS-EXCH-WAIT',
                    'status' => 'exchanging',
                    'txTo'   => null,
                ],
            ], 200),
        ]);

        $result = $this->provider->getSettlementStatus('SS-EXCH-WAIT');

        $this->assertSame('pending', $result['status']);
        $this->assertNull($result['settlement_txid']);
    }

    // ── cancelExecution ───────────────────────────────────────────────────────

    public function test_cancel_execution_always_returns_false_without_http_call(): void
    {
        Http::fake(); // should not be called

        $result = $this->provider->cancelExecution('SS-EXCH-ANY');

        $this->assertFalse($result['cancelled']);
        $this->assertArrayHasKey('raw', $result);
        Http::assertNothingSent();
    }

    // ── Missing API key ───────────────────────────────────────────────────────

    public function test_throws_fatal_when_api_key_not_configured(): void
    {
        config(['providers.simpleswap.api_key' => '']);

        $this->expectException(ProviderFatalException::class);
        $this->expectExceptionMessageMatches('/API key is not configured/');

        // No Http::fake needed — exception thrown before HTTP call
        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    // ── Network resolution ────────────────────────────────────────────────────

    public function test_erc20_network_resolves_to_eth(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/estimates*' => Http::response([
                'result' => ['estimatedAmount' => '99.0'],
            ], 200),
        ]);

        $this->provider->getQuote([
            'sell_asset'   => 'USDT',
            'buy_asset'    => 'USDC',
            'sell_amount'  => '100',
            'sell_network' => 'ERC20',
            'buy_network'  => 'ERC20',
        ]);

        Http::assertSent(function ($request) {
            $url = $request->url();
            return str_contains($url, 'networkFrom=eth')
                && str_contains($url, 'networkTo=eth');
        });
    }

    public function test_bep20_network_resolves_to_bsc(): void
    {
        Http::fake([
            'api.simpleswap.io/v3/estimates*' => Http::response([
                'result' => ['estimatedAmount' => '99.0'],
            ], 200),
        ]);

        $this->provider->getQuote([
            'sell_asset'   => 'USDT',
            'buy_asset'    => 'USDC',
            'sell_amount'  => '100',
            'sell_network' => 'BEP20',
            'buy_network'  => 'BEP20',
        ]);

        Http::assertSent(function ($request) {
            $url = $request->url();
            return str_contains($url, 'networkFrom=bsc')
                && str_contains($url, 'networkTo=bsc');
        });
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function makeOrderWith(
        \App\Models\User $user,
        \App\Models\Currency $sellCurrency,
        \App\Models\Currency $buyCurrency,
        \App\Models\Network $network,
    ): Order {
        // Bypass QuoteService routing (no provider configured for test) by
        // creating quote and order directly
        $quote = \App\Models\Quote::create([
            'user_id'          => $user->id,
            'sell_currency_id' => $sellCurrency->id,
            'buy_currency_id'  => $buyCurrency->id,
            'sell_network_id'  => $network->id,
            'buy_network_id'   => $network->id,
            'sell_amount'      => '100.00000000',
            'buy_amount'       => '99.50000000',
            'fee_amount'       => '0.50000000',
            'fee_percent'      => '0.5',
            'rate'             => '0.99500000',
            'provider_fee'     => '0.00000000',
            'network_cost'     => '0.00000000',
            'pricing_version'  => 'v1',
            'status'           => 'accepted',
            'accepted_at'      => now(),
            'expires_at'       => now()->addMinutes(30),
        ]);

        return \App\Models\Order::create([
            'user_id'             => $user->id,
            'quote_id'            => $quote->id,
            'sell_currency_id'    => $sellCurrency->id,
            'buy_currency_id'     => $buyCurrency->id,
            'sell_network_id'     => $network->id,
            'buy_network_id'      => $network->id,
            'sell_amount'         => '100.00000000',
            'buy_amount'          => '99.50000000',
            'fee_amount'          => '0.50000000',
            'rate'                => '0.99500000',
            'destination_address' => 'TDestinationAddressForSimpleSwapTest',
            'status'              => 'awaiting_deposit',
        ]);
    }
}
