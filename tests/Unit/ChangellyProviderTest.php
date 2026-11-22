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
        // No 'config' key — the openssl.cnf path is platform-specific and not
        // needed in Linux environments (Docker). Omitting it lets OpenSSL use
        // its compiled-in defaults, which works on all platforms.
        $config = [
            'digest_alg'       => 'sha256',
            'private_key_bits' => 1024,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];

        $res = openssl_pkey_new($config);
        if (! $res) {
            // Fallback: a pre-generated valid 1024-bit PKCS#8 DER hex key (even-length).
            return '30820277020100300d06092a864886f70d0101010500048202613082025d02010002818100aaeecbad7c766e678a2edc24986c3ebdba3f8e86882f37c24f7cd9258cb7da855879c9d2b1bc5e174801879c98e0cf7e12b076cfe1453cbdab4065324c2ffd2eb6f4d1fbc8fddebfebbc2bd7899a242b7802d7dbdb9d22e8b23d06c0a5d76705cede4861846d0b50eaca31af28d4f7fd5df43381b667e1868bf0362c5d72c83902030100010281802de61d6f2262b2d6beb6428ad91b07e5ee632ea455614879b6da717cb1c294bd05bafe44c3512f7ad4ed043b3a99f35d892b355c30c364c21180232c5464f678ea6f5bc2c7a9aee89bb57ecc2d4c20399d90eadfdab4fe1adcb8a95e571a4eb7021babaaf72eb2ac38b705d94fcb7f82fe08aae795bbc5797a944def6d1af739024100d5040e650042822ffd40de0c6a72e58341423f25d1ce4cebef472e6752c3dfa89d8cf6f700740bd7f627011a6cb56709132b8c325c1aee7076faf79a8028673b024100cd6cd1a3b5d7ceb1d13d8eff93c22dab79b82e906cf2df2ee870cbc40192ef5b5192c112071379ccdf4b1593a26bdc813b2a47b3e49fb47c8595b87a7c935f1b02403a6bd05ed701669f2ebff9a642139ceab09d30a078b831d48b5d6456a6165e62ea42dd00c5390e7e7e5e18295d232b4d0bdae7aa70245abcb185071f7282a23d024100a475de5066a0e3c5d072ac2d492a484de420e48693f2cd634c8c215646bc500c97fe19bc4915fa895eab4a16ec0dd6774fdac594ec103ffb0127a08dcf765cc9024100bb62dd555badc6fc1e3e99ef0dc92348503fac62693be2ec354f559ecf5774ec93b135ffe857f63f9168042d835e9c3e26e93295cf223adee5b3cc2a954fbdab';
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
            'hold → provider_hold'   => ['hold',       'provider_hold'],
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
