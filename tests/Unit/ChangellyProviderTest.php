<?php

namespace Tests\Unit;

use App\Exchange\Providers\ChangellyProvider;
use App\Exceptions\ProviderException;
use App\Exceptions\ProviderFatalException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tests for the Changelly provider adapter.
 *
 * All HTTP is faked via Http::fake() — no real network calls.
 * Validates:
 *   - JSON-RPC 2.0 request construction + signing headers (X-Api-Key, X-Api-Signature)
 *   - getQuote() response parsing (getExchangeAmount)
 *   - getExecutionStatus() + all Changelly status mappings
 *   - getSettlementStatus() + payoutHash extraction
 *   - cancelExecution() always returns false
 *   - Error handling: 4xx → fatal, 5xx → recoverable, JSON-RPC errors, connection errors
 *   - Missing private key → fatal
 */
class ChangellyProviderTest extends TestCase
{
    private ChangellyProvider $provider;

    /**
     * Generate a real RSA-1024 PKCS#8 private key in DER hex for testing.
     * 1024-bit is fine for unit tests — avoids slow key generation.
     */
    private static function generateTestKeyHex(): string
    {
        $config = [
            'digest_alg'       => 'sha256',
            'private_key_bits' => 1024,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'config'           => 'C:\php8\extras\ssl\openssl.cnf',
        ];

        $res = openssl_pkey_new($config);
        if (! $res) {
            // Fallback: use a pre-generated valid 1024-bit PKCS#8 DER hex key
            return '30820276020100300d06092a864886f70d0101010500048202603082025c02010002818100d839052a0012c0413693d58e6ac266ac81461eb88b49577bc8da4062394e1d57b7f5aa336da13b4413bc08ed008f4032a0ca0f59d03ff06438f5193a184ea277d48444abd262d60c7734244aa3e5e79d897c15a5772e764ce7f1e3995d05e1c55dea6eafa5f27a11b9db1e65a385c3a94997d8d613687ee5da4eeafb80dd74eb0203010001028180527db68da68780d7a065d844c4503471bdc42db644558fcdc6fc15322420bc2b1a20dc75506f01b8603b0dc0b5c4f13e1f7fd749719ce32ea95840ee9c156bffcda082794ab87fb572d80c3803f70053dcc10505d7efa01c5efea9ccff67663d7f68c57f0c9a4640ccc439477142bfc84b6266990cd403e0f1fd78a3831a02d1024100fbef663a8f98b7f6d18b01076314dc19c52aaa05a83a64633ad81f66e383b477bb8e44f695aed623863085bac6fd7cdf65fa8039e03e78a5632ae5f013879139024100dbb61cf8fe8a3e60d083de3398a264e68cb904c1b83a903d219e15899581ea16372069150ed1369c402071b3bba219276b289a958cefe1a60bab9856fb4d0b43024037923f027bda3bf9fd8ea3d3754f8c9d42987e9870db307992e94943f0bb847b44abc51a7f39e9923c6f47904384769ef067a9111b1dac8f0ea8cfbf7d0f5241024100acb23b99b7b1801067358f9d6cb710aa6b282ec5fa02064816b984624da2fd1593252593c8bec7b70f6cb112be444e933e567f1357e161b33b6f18621e4b53b302404ce862fe819d0aeff4bb67bb622a8ee1c96a5a4a84f488e5c87715098d68652e715149aecc532a03e340670628ed7a97f0c385a0cb58fcb684f191823d2277d';
        }

        $pem = '';
        openssl_pkey_export($res, $pem, null, $config);
        $b64 = preg_replace('/-----[^-]+-----|\s/', '', $pem);
        return bin2hex(base64_decode($b64));
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'providers.changelly.enabled'           => true,
            'providers.changelly.private_key'        => self::generateTestKeyHex(),
            'providers.changelly.quote_ttl_seconds'  => 30,
            'providers.changelly.timeout_ms'         => 5000,
        ]);

        $this->provider = new ChangellyProvider();
    }

    // ── identifier ────────────────────────────────────────────────────────────

    public function test_identifier_returns_changelly(): void
    {
        $this->assertSame('changelly', $this->provider->identifier());
    }

    // ── isAvailable ───────────────────────────────────────────────────────────

    public function test_is_available_when_enabled(): void
    {
        config(['providers.changelly.enabled' => true]);
        $this->assertTrue($this->provider->isAvailable());
    }

    public function test_is_not_available_when_disabled(): void
    {
        config(['providers.changelly.enabled' => false]);
        $this->assertFalse($this->provider->isAvailable());
    }

    // ── getQuote (getExchangeAmount JSON-RPC) ─────────────────────────────────

    public function test_get_quote_returns_normalised_quote(): void
    {
        Http::fake([
            'api.changelly.com/v2' => Http::response([
                'jsonrpc' => '2.0',
                'id'      => 'paymentexchange',
                'result'  => [
                    ['from' => 'usdttrx', 'to' => 'usdcerc20', 'amountTo' => '98.5', 'rate' => '0.985', 'fee' => '0.5', 'networkFee' => '0.1'],
                ],
            ], 200),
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

        $this->assertSame('98.5', $result['buy_amount']);
        $this->assertSame('100', $result['sell_amount']);
        $this->assertSame('0.5', $result['provider_fee']);
        $this->assertSame('0.1', $result['network_cost']);
    }

    public function test_get_quote_sends_x_api_key_and_x_api_signature_headers(): void
    {
        Http::fake([
            'api.changelly.com/v2' => Http::response([
                'jsonrpc' => '2.0',
                'id'      => 'paymentexchange',
                'result'  => [['amountTo' => '99.0']],
            ], 200),
        ]);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);

        Http::assertSent(function ($request) {
            return $request->hasHeader('X-Api-Key')
                && $request->hasHeader('X-Api-Signature');
        });
    }

    public function test_get_quote_sends_correct_rpc_method(): void
    {
        Http::fake([
            'api.changelly.com/v2' => Http::response([
                'jsonrpc' => '2.0',
                'id'      => 'paymentexchange',
                'result'  => [['amountTo' => '99.0']],
            ], 200),
        ]);

        $this->provider->getQuote([
            'sell_asset'  => 'BTC',
            'buy_asset'   => 'ETH',
            'sell_amount' => '1',
        ]);

        Http::assertSent(function ($request) {
            $body = json_decode($request->body(), true);
            return ($body['method'] ?? '') === 'getExchangeAmount'
                && ($body['jsonrpc'] ?? '') === '2.0';
        });
    }

    public function test_get_quote_uses_ticker_map_for_usdt_trc20(): void
    {
        Http::fake([
            'api.changelly.com/v2' => Http::response([
                'jsonrpc' => '2.0',
                'id'      => 'paymentexchange',
                'result'  => [['amountTo' => '99.0']],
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
            $body = json_decode($request->body(), true);
            return ($body['params']['from'] ?? '') === 'usdttrx'
                && ($body['params']['to']   ?? '') === 'usdcerc20';
        });
    }

    public function test_get_quote_throws_provider_exception_when_amount_missing(): void
    {
        Http::fake([
            'api.changelly.com/v2' => Http::response([
                'jsonrpc' => '2.0',
                'id'      => 'paymentexchange',
                'result'  => [[]],  // amountTo absent
            ], 200),
        ]);

        $this->expectException(ProviderException::class);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    // ── JSON-RPC error handling ───────────────────────────────────────────────

    public function test_get_quote_throws_fatal_on_rpc_invalid_params_error(): void
    {
        Http::fake([
            'api.changelly.com/v2' => Http::response([
                'jsonrpc' => '2.0',
                'id'      => 'paymentexchange',
                'error'   => ['code' => -32602, 'message' => 'Invalid params: unsupported pair'],
            ], 200),
        ]);

        $this->expectException(ProviderFatalException::class);
        $this->expectExceptionMessageMatches('/Invalid params/');

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    public function test_get_quote_throws_recoverable_on_rpc_internal_error(): void
    {
        Http::fake([
            'api.changelly.com/v2' => Http::response([
                'jsonrpc' => '2.0',
                'id'      => 'paymentexchange',
                'error'   => ['code' => -32603, 'message' => 'Internal error / rate limit'],
            ], 200),
        ]);

        $this->expectException(ProviderException::class);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    public function test_get_quote_throws_recoverable_on_5xx(): void
    {
        Http::fake([
            'api.changelly.com/v2' => Http::response([], 503),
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
            'api.changelly.com/v2' => Http::response([
                'error' => ['message' => 'Forbidden'],
            ], 403),
        ]);

        $this->expectException(ProviderFatalException::class);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }

    public function test_get_quote_throws_recoverable_on_connection_error(): void
    {
        Http::fake([
            'api.changelly.com/v2' => function () {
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
        $result = $this->provider->lockQuote('some-synthetic-quote-id');

        $this->assertSame('some-synthetic-quote-id', $result['provider_quote_id']);
        $this->assertInstanceOf(\DateTimeInterface::class, $result['locked_until']);
        $this->assertTrue($result['locked_until'] > now());
    }

    // ── getExecutionStatus + status mapping ───────────────────────────────────

    /**
     * @dataProvider changellyStatusMappingProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('changellyStatusMappingProvider')]
    public function test_get_execution_status_maps_statuses_correctly(string $changellyStatus, string $expectedStatus): void
    {
        Http::fake([
            'api.changelly.com/v2' => Http::response([
                'jsonrpc' => '2.0',
                'id'      => 'paymentexchange',
                'result'  => $changellyStatus,
            ], 200),
        ]);

        $result = $this->provider->getExecutionStatus('CL-TX-TEST123');

        $this->assertSame($expectedStatus, $result['status']);
        $this->assertSame('CL-TX-TEST123', $result['provider_execution_id']);
    }

    public static function changellyStatusMappingProvider(): array
    {
        return [
            'new → pending'          => ['new',        'pending'],
            'waiting → pending'      => ['waiting',    'pending'],
            'confirming → pending'   => ['confirming', 'pending'],
            'exchanging → pending'   => ['exchanging', 'pending'],
            'hold → pending'         => ['hold',       'pending'],
            'sending → settlement'   => ['sending',    'settlement_pending'],
            'finished → completed'   => ['finished',   'completed'],
            'failed → failed'        => ['failed',     'failed'],
            'refunded → failed'      => ['refunded',   'failed'],
            'overdue → failed'       => ['overdue',    'failed'],
            'expired → failed'       => ['expired',    'failed'],
        ];
    }

    // ── getSettlementStatus ───────────────────────────────────────────────────

    public function test_get_settlement_status_returns_txid_when_finished(): void
    {
        Http::fake([
            'api.changelly.com/v2' => Http::response([
                'jsonrpc' => '2.0',
                'id'      => 'paymentexchange',
                'result'  => [
                    ['id' => 'CL-TX-DONE', 'status' => 'finished', 'payoutHash' => 'TXHASH123ABC'],
                ],
            ], 200),
        ]);

        $result = $this->provider->getSettlementStatus('CL-TX-DONE');

        $this->assertSame('completed', $result['status']);
        $this->assertSame('TXHASH123ABC', $result['settlement_txid']);
    }

    public function test_get_settlement_status_returns_null_txid_when_pending(): void
    {
        Http::fake([
            'api.changelly.com/v2' => Http::response([
                'jsonrpc' => '2.0',
                'id'      => 'paymentexchange',
                'result'  => [
                    ['id' => 'CL-TX-WAIT', 'status' => 'exchanging', 'payoutHash' => null],
                ],
            ], 200),
        ]);

        $result = $this->provider->getSettlementStatus('CL-TX-WAIT');

        $this->assertSame('pending', $result['status']);
        $this->assertNull($result['settlement_txid']);
    }

    public function test_get_settlement_status_returns_pending_when_transaction_not_found(): void
    {
        Http::fake([
            'api.changelly.com/v2' => Http::response([
                'jsonrpc' => '2.0',
                'id'      => 'paymentexchange',
                'result'  => [],
            ], 200),
        ]);

        $result = $this->provider->getSettlementStatus('CL-TX-MISSING');

        $this->assertSame('pending', $result['status']);
        $this->assertNull($result['settlement_txid']);
    }

    // ── cancelExecution ───────────────────────────────────────────────────────

    public function test_cancel_execution_always_returns_false_without_http_call(): void
    {
        Http::fake(); // should not be called

        $result = $this->provider->cancelExecution('CL-TX-ANY');

        $this->assertFalse($result['cancelled']);
        $this->assertArrayHasKey('raw', $result);
        Http::assertNothingSent();
    }

    // ── Missing private key ───────────────────────────────────────────────────

    public function test_throws_fatal_when_private_key_not_configured(): void
    {
        config(['providers.changelly.private_key' => '']);

        $this->expectException(ProviderFatalException::class);

        $this->provider->getQuote([
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ]);
    }
}
