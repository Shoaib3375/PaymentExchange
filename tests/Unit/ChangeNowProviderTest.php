<?php

namespace Tests\Unit;

use App\Exchange\Providers\ChangeNowProvider;
use App\Exceptions\ProviderException;
use App\Exceptions\ProviderFatalException;
use App\Models\Order;
use App\Models\Quote;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tests for the ChangeNOW provider adapter.
 *
 * All HTTP calls are intercepted with Http::fake() — no real network calls.
 * This validates:
 *   - Correct request construction (URL, headers, body)
 *   - Correct response parsing
 *   - Error handling (4xx fatal, 5xx recoverable, connection errors)
 *   - Ticker resolution for USDT/USDC on TRC-20/ERC-20
 *   - Status mapping from ChangeNOW vocabulary to our vocabulary
 */
class ChangeNowProviderTest extends TestCase
{
    private ChangeNowProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        // Enable the provider with a test API key
        config([
            'providers.changenow.enabled'    => true,
            'providers.changenow.api_key'    => 'test-api-key-12345',
            'providers.changenow.fixed_rate' => false,
            'providers.changenow.timeout_ms' => 5000,
        ]);

        $this->provider = new ChangeNowProvider();
    }

    // ── identifier ───────────────────────────────────────────────────────────

    public function test_identifier_returns_changenow(): void
    {
        $this->assertSame('changenow', $this->provider->identifier());
    }

    // ── isAvailable ───────────────────────────────────────────────────────────

    public function test_is_available_when_enabled(): void
    {
        config(['providers.changenow.enabled' => true]);
        $this->assertTrue($this->provider->isAvailable());
    }

    public function test_is_not_available_when_disabled(): void
    {
        config(['providers.changenow.enabled' => false]);
        $this->assertFalse($this->provider->isAvailable());
    }

    // ── getQuote ──────────────────────────────────────────────────────────────

    public function test_get_quote_returns_normalized_quote(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange/estimated-amount*' => Http::sequence()
                ->push(['fromCurrency' => 'usdttrc20', 'toCurrency' => 'usdcerc20', 'fromAmount' => 100, 'toAmount' => 99.5, 'rateId' => 'RATE-ABC123'], 200)
                ->push(['toAmount' => 99.5], 200), // market rate call (fromAmount=100)
        ]);

        $result = $this->provider->getQuote([
            'sell_asset'   => 'USDT',
            'buy_asset'    => 'USDC',
            'sell_amount'  => '100',
            'sell_network' => 'TRC20',
            'buy_network'  => 'ERC20',
        ]);

        $this->assertArrayHasKey('provider_quote_id', $result);
        $this->assertArrayHasKey('sell_amount', $result);
        $this->assertArrayHasKey('buy_amount', $result);
        $this->assertArrayHasKey('rate', $result);
        $this->assertArrayHasKey('expires_at', $result);
        $this->assertArrayHasKey('raw', $result);

        $this->assertSame('100', $result['sell_amount']);
        $this->assertSame('99.5', $result['buy_amount']);
        $this->assertSame('RATE-ABC123', $result['provider_quote_id']);

        // Rate = market-rate-call toAmount(99.5) / 100 = 0.99500000
        $this->assertSame(bcdiv('99.5', '100', 8), $result['rate']);
    }

    public function test_get_quote_sends_api_key_header(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange/estimated-amount*' => Http::response([
                'toAmount' => 99.0,
                'rateId'   => 'RATE-XYZ',
            ], 200),
        ]);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);

        Http::assertSent(function ($request) {
            return $request->hasHeader('x-changenow-api-key', 'test-api-key-12345');
        });    }

    public function test_get_quote_uses_correct_tickers_for_trc20(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange/estimated-amount*' => Http::response([
                'toAmount' => 99.0,
            ], 200),
        ]);

        $this->provider->getQuote([
            'sell_asset'   => 'USDT',
            'buy_asset'    => 'USDC',
            'sell_amount'  => '100',
            'sell_network' => 'TRC20',
            'buy_network'  => 'TRC20',
        ]);

        Http::assertSent(function ($request) {
            $url = $request->url();
            return str_contains($url, 'fromCurrency=usdt')
                && str_contains($url, 'toCurrency=usdc')
                && str_contains($url, 'fromNetwork=trx')
                && str_contains($url, 'toNetwork=trx');
        });
    }

    public function test_get_quote_uses_correct_tickers_for_erc20(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange/estimated-amount*' => Http::response([
                'toAmount' => 98.5,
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
            return str_contains($request->url(), 'fromCurrency=usdt')
                && str_contains($request->url(), 'toCurrency=usdc')
                && str_contains($request->url(), 'fromNetwork=eth')
                && str_contains($request->url(), 'toNetwork=eth');
        });
    }

    public function test_get_quote_throws_fatal_for_unknown_ticker(): void
    {
        // ChangeNOW returns 400 for unsupported pairs/currencies
        Http::fake([
            'api.changenow.io/v2/exchange/estimated-amount*' => Http::response([
                'error'   => 'not_valid_params',
                'message' => 'Currency xyz is not supported',
            ], 400),
        ]);

        $this->expectException(ProviderFatalException::class);

        $this->provider->getQuote([
            'sell_asset'  => 'XYZ',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    public function test_get_quote_throws_fatal_on_4xx_response(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange/estimated-amount*' => Http::response([
                'error'   => 'Invalid pair',
                'message' => 'This pair is not supported',
            ], 400),
        ]);

        $this->expectException(ProviderFatalException::class);
        $this->expectExceptionMessage('This pair is not supported');

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    public function test_get_quote_throws_recoverable_on_5xx_response(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange/estimated-amount*' => Http::response([
                'message' => 'Service temporarily unavailable',
            ], 503),
        ]);

        $this->expectException(ProviderException::class);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    public function test_get_quote_throws_recoverable_on_rate_limit(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange/estimated-amount*' => Http::response([], 429),
        ]);

        $this->expectException(ProviderException::class);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    // ── lockQuote ─────────────────────────────────────────────────────────────

    public function test_lock_quote_returns_same_id_with_refreshed_ttl(): void
    {
        $result = $this->provider->lockQuote('RATE-ORIG-123');

        $this->assertSame('RATE-ORIG-123', $result['provider_quote_id']);
        $this->assertInstanceOf(\DateTimeInterface::class, $result['locked_until']);
        $this->assertTrue($result['locked_until'] > now());
    }

    // ── createExecution ───────────────────────────────────────────────────────

    public function test_create_execution_posts_to_exchange_endpoint(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange' => Http::response([
                'id'           => 'CN-TX-ABCDEF123',
                'payinAddress' => 'TDepositAddress123',
                'payinExtraId' => null,
                'status'       => 'new',
            ], 200),
        ]);

        [$usdt, $usdc] = $this->makeStablecoins();
        $network = $this->makeTrc20Network();
        $this->linkAssetNetwork($usdt, $network);
        $this->linkAssetNetwork($usdc, $network);

        $user  = $this->makeUser();
        $order = $this->makeOrderWithNetwork($user, $usdt, $usdc, $network);

        $result = $this->provider->createExecution($order);

        $this->assertSame('CN-TX-ABCDEF123', $result['provider_execution_id']);
        $this->assertSame('pending', $result['status']);
        $this->assertArrayHasKey('raw', $result);
    }

    public function test_create_execution_sends_correct_body(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange' => Http::response([
                'id' => 'CN-TX-999',
            ], 200),
        ]);

        [$usdt, $usdc] = $this->makeStablecoins();
        $network = $this->makeTrc20Network();
        $this->linkAssetNetwork($usdt, $network);
        $this->linkAssetNetwork($usdc, $network);

        $user  = $this->makeUser();
        $order = $this->makeOrderWithNetwork($user, $usdt, $usdc, $network);

        $this->provider->createExecution($order);

        Http::assertSent(function ($request) use ($order) {
            $body = $request->data();
            return $body['fromCurrency'] === 'usdt'
                && $body['toCurrency']   === 'usdc'
                && $body['fromAmount']   === (string) $order->sell_amount
                && $body['fromNetwork']  === 'trx'
                && $body['address']      === $order->destination_address;
        });
    }

    public function test_create_execution_throws_when_no_id_returned(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange' => Http::response([
                'someOtherField' => 'value',
            ], 200),
        ]);

        [$usdt, $usdc] = $this->makeStablecoins();
        $network = $this->makeTrc20Network();
        $this->linkAssetNetwork($usdt, $network);
        $this->linkAssetNetwork($usdc, $network);

        $user  = $this->makeUser();
        $order = $this->makeOrderWithNetwork($user, $usdt, $usdc, $network);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('transaction ID');

        $this->provider->createExecution($order);
    }

    // ── getDepositInstructions ────────────────────────────────────────────────

    public function test_get_deposit_instructions_returns_payin_address(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange/by-id*' => Http::response([
                'id'           => 'CN-TX-123',
                'payinAddress' => 'TProviderDepositAddress456',
                'payinExtraId' => 'MEMO123',
                'status'       => 'waiting',
            ], 200),
        ]);

        [$usdt, $usdc] = $this->makeStablecoins();
        $network = $this->makeTrc20Network();
        $this->linkAssetNetwork($usdt, $network);
        $this->linkAssetNetwork($usdc, $network);

        $user  = $this->makeUser();
        $order = $this->makeOrderWithNetwork($user, $usdt, $usdc, $network);
        $order->update(['provider_execution_id' => 'CN-TX-123']);

        $result = $this->provider->getDepositInstructions($order);

        $this->assertSame('TProviderDepositAddress456', $result['address']);
        $this->assertSame('MEMO123', $result['memo']);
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
        $order = $this->makeOrderWithNetwork($user, $usdt, $usdc, $network);
        // No provider_execution_id set

        $this->expectException(ProviderFatalException::class);
        $this->expectExceptionMessage('no provider_execution_id');

        $this->provider->getDepositInstructions($order);
    }

    // ── getExecutionStatus ────────────────────────────────────────────────────

    /**
     * @dataProvider changenowStatusMappingProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('changenowStatusMappingProvider')]
    public function test_get_execution_status_maps_changenow_statuses(string $cnStatus, string $expectedOurStatus): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange/by-id*' => Http::response([
                'id'     => 'CN-TX-STATUS',
                'status' => $cnStatus,
            ], 200),
        ]);

        $result = $this->provider->getExecutionStatus('CN-TX-STATUS');

        $this->assertSame($expectedOurStatus, $result['status']);
        $this->assertSame('CN-TX-STATUS', $result['provider_execution_id']);
    }

    public static function changenowStatusMappingProvider(): array
    {
        return [
            'new → pending'                  => ['new',        'pending'],
            'waiting → pending'              => ['waiting',    'pending'],
            'confirming → pending'           => ['confirming', 'pending'],
            'exchanging → pending'           => ['exchanging', 'pending'],
            'verifying → pending'            => ['verifying',  'pending'],
            'sending → settlement_pending'   => ['sending',    'settlement_pending'],
            'finished → completed'           => ['finished',   'completed'],
            'failed → failed'                => ['failed',     'failed'],
            'refunded → failed'              => ['refunded',   'failed'],
            'expired → failed'               => ['expired',    'failed'],
        ];
    }

    // ── getSettlementStatus ───────────────────────────────────────────────────

    public function test_get_settlement_status_returns_txid_when_finished(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange/by-id*' => Http::response([
                'id'         => 'CN-TX-DONE',
                'status'     => 'finished',
                'payoutHash' => 'BLOCKCHAIN-TXID-ABC123DEF456',
            ], 200),
        ]);

        $result = $this->provider->getSettlementStatus('CN-TX-DONE');

        $this->assertSame('completed', $result['status']);
        $this->assertSame('BLOCKCHAIN-TXID-ABC123DEF456', $result['settlement_txid']);
    }

    public function test_get_settlement_status_returns_null_txid_when_pending(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange/by-id*' => Http::response([
                'id'         => 'CN-TX-WAIT',
                'status'     => 'exchanging',
                'payoutHash' => null,
            ], 200),
        ]);

        $result = $this->provider->getSettlementStatus('CN-TX-WAIT');

        $this->assertSame('pending', $result['status']);
        $this->assertNull($result['settlement_txid']);
    }

    // ── cancelExecution ───────────────────────────────────────────────────────

    public function test_cancel_execution_returns_false_with_note(): void
    {
        $result = $this->provider->cancelExecution('CN-TX-ANY');

        $this->assertFalse($result['cancelled']);
        $this->assertArrayHasKey('raw', $result);
        $this->assertStringContainsString('not support', $result['raw']['note']);
    }

    // ── Missing API key ───────────────────────────────────────────────────────

    public function test_throws_fatal_when_api_key_not_configured(): void
    {
        config(['providers.changenow.api_key' => '']);

        Http::fake(); // Should never be called

        $this->expectException(ProviderFatalException::class);
        $this->expectExceptionMessage('API key is not configured');

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    // ── Fixed rate flow ───────────────────────────────────────────────────────

    public function test_fixed_rate_flow_uses_fixed_rate_param(): void
    {
        config(['providers.changenow.fixed_rate' => true]);

        Http::fake([
            'api.changenow.io/v2/exchange/estimated-amount*' => Http::response([
                'toAmount' => 99.0,
                'rateId'   => 'RATE-FIXED-001',
            ], 200),
        ]);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'flow=fixed-rate');
        });
    }

    // ── Connection error ─────────────────────────────────────────────────────

    public function test_connection_error_throws_recoverable_exception(): void
    {
        Http::fake([
            'api.changenow.io/v2/exchange/estimated-amount*' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
            },
        ]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('connection error');

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function makeOrderWithNetwork(
        \App\Models\User $user,
        \App\Models\Currency $sellCurrency,
        \App\Models\Currency $buyCurrency,
        \App\Models\Network $network,
    ): Order {
        $quoteService = new \App\Services\QuoteService(new \App\Services\FeeCalculator());
        $quote = $quoteService->requestQuote($user, [
            'sell_asset'   => $sellCurrency->code,
            'buy_asset'    => $buyCurrency->code,
            'sell_amount'  => '100',
            'sell_network' => $network->identifier,  // pass sell network
            'buy_network'  => $network->identifier,  // pass buy network
        ]);
        $quote = $quoteService->acceptQuote($user, $quote);

        $orderService = new \App\Services\OrderService($quoteService, new \App\Services\QuoteRevalidationService());
        return $orderService->createFromQuote($user, $quote, [
            'destination_address' => 'TDestinationAddress123',
        ]);
    }
}
