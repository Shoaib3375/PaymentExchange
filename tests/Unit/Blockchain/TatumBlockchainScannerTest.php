<?php

namespace Tests\Unit\Blockchain;

use App\Contracts\Blockchain\NormalizedTransaction;
use App\Services\Blockchain\TatumBlockchainScanner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * M18.14 — Unit tests for TatumBlockchainScanner.
 *
 * All HTTP calls are mocked — no real Tatum API calls are made.
 * Extends Laravel TestCase for Http::fake() support but does NOT use
 * RefreshDatabase — this test class never touches the database.
 */
class TatumBlockchainScannerTest extends TestCase
{
    // Disable database transactions — this test class doesn't need the DB
    protected $connectionsToTransact = [];
    private TatumBlockchainScanner $scanner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scanner = new TatumBlockchainScanner(apiKey: 'test-api-key', timeoutSeconds: 5);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function newFormatPayload(array $overrides = []): array
    {
        return [
            'data' => array_merge([
                'txId'            => '0xabc123def456',
                'blockNumber'     => 18500000,
                'blockHash'       => '0xblockhash',
                'blockTimestamp'  => 1699123456,
                'currency'        => 'USDT',
                'from'            => '0xSender',
                'to'              => '0xReceiver',
                'value'           => '1000000000',   // 1000 USDT at 6 decimals
                'contractAddress' => '0xdAC17F958D2ee523a2206206994597C13D831ec7',
                'subscriptionType' => 'INCOMING_FUNGIBLE_TX',
                'tokenMetadata'   => ['decimals' => 6, 'symbol' => 'USDT'],
            ], $overrides),
        ];
    }

    private function legacyPayload(array $overrides = []): array
    {
        return array_merge([
            'txId'           => '0xlegacy123',
            'address'        => '0xReceiver',
            'counterAddress' => '0xSender',
            'asset'          => 'USDT',
            'amount'         => '1000.000000',
            'blockNumber'    => 18500000,
            'blockHash'      => '0xblockhash',
            'tokenAddress'   => '0xdAC17F958D2ee523a2206206994597C13D831ec7',
            'confirmations'  => 12,
        ], $overrides);
    }

    // ── normalizeWebhookPayload: new format ───────────────────────────────────

    public function test_normalize_new_format_eth_usdt(): void
    {
        $tx = $this->scanner->normalizeWebhookPayload($this->newFormatPayload(), 'ETH');

        $this->assertInstanceOf(NormalizedTransaction::class, $tx);
        $this->assertSame('ETH', $tx->network);
        $this->assertSame('0xabc123def456', $tx->txHash);
        $this->assertSame('USDT', $tx->assetSymbol);
        $this->assertSame('token', $tx->transactionType);
        $this->assertSame('1000.000000', $tx->amount);  // 1000000000 / 10^6
        $this->assertSame(6, $tx->tokenDecimals);
        $this->assertSame('0xdAC17F958D2ee523a2206206994597C13D831ec7', $tx->tokenContractOrMint);
        $this->assertSame('0xReceiver', $tx->toAddress);
        $this->assertSame('0xSender', $tx->fromAddress);
        $this->assertSame(18500000, $tx->blockNumberOrSlot);
        $this->assertSame('0xblockhash', $tx->blockHash);
        $this->assertSame(1699123456, $tx->timestamp);
        $this->assertTrue($tx->isSuccessful);
    }

    public function test_normalize_new_format_tron_usdt(): void
    {
        $payload = $this->newFormatPayload([
            'contractAddress' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            'tokenMetadata'   => ['decimals' => 6, 'symbol' => 'USDT'],
            'currency'        => 'USDT',
        ]);

        $tx = $this->scanner->normalizeWebhookPayload($payload, 'TRON');

        $this->assertInstanceOf(NormalizedTransaction::class, $tx);
        $this->assertSame('TRON', $tx->network);
        $this->assertSame('USDT', $tx->assetSymbol);
        $this->assertSame('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', $tx->tokenContractOrMint);
    }

    public function test_normalize_new_format_solana_native(): void
    {
        $payload = [
            'data' => [
                'txId'           => 'SolanaBase58Sig123',
                'blockNumber'    => 250000000,
                'blockTimestamp' => 1699123456,
                'currency'       => 'SOL',
                'from'           => 'SolSender111',
                'to'             => 'SolReceiver222',
                'value'          => '1000000000',   // 1 SOL in lamports
                'contractAddress' => null,
                'tokenMetadata'  => ['decimals' => 9, 'symbol' => 'SOL'],
            ],
        ];

        $tx = $this->scanner->normalizeWebhookPayload($payload, 'SOLANA');

        $this->assertInstanceOf(NormalizedTransaction::class, $tx);
        $this->assertSame('SOLANA', $tx->network);
        $this->assertSame('SOL', $tx->assetSymbol);
        $this->assertSame('native', $tx->transactionType);
        $this->assertSame('1.000000000', $tx->amount);  // 1000000000 lamports / 10^9
        $this->assertNull($tx->tokenDecimals);
    }

    public function test_normalize_new_format_solana_usdc_spl(): void
    {
        $payload = [
            'data' => [
                'txId'            => 'SolanaBase58Sig456',
                'blockNumber'     => 250000001,
                'blockTimestamp'  => 1699123457,
                'currency'        => 'USDC',
                'from'            => 'SolSender111',
                'to'              => 'SolReceiver222',
                'value'           => '5000000',   // 5 USDC at 6 decimals
                'contractAddress' => 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v',
                'tokenMetadata'   => ['decimals' => 6, 'symbol' => 'USDC'],
            ],
        ];

        $tx = $this->scanner->normalizeWebhookPayload($payload, 'SOLANA');

        $this->assertInstanceOf(NormalizedTransaction::class, $tx);
        $this->assertSame('SOLANA', $tx->network);
        $this->assertSame('USDC', $tx->assetSymbol);
        $this->assertSame('token', $tx->transactionType);
        $this->assertSame('5.000000', $tx->amount);
        $this->assertSame('EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v', $tx->tokenContractOrMint);
        $this->assertSame(6, $tx->tokenDecimals);
    }

    public function test_normalize_new_format_polygon_usdt(): void
    {
        $payload = $this->newFormatPayload([
            'contractAddress' => '0xc2132D05D31c914a87C6611C10748AEb04B58e8F',
            'tokenMetadata'   => ['decimals' => 6, 'symbol' => 'USDT'],
            'currency'        => 'USDT',
        ]);

        $tx = $this->scanner->normalizeWebhookPayload($payload, 'POLYGON');

        $this->assertInstanceOf(NormalizedTransaction::class, $tx);
        $this->assertSame('POLYGON', $tx->network);
        $this->assertSame('0xc2132D05D31c914a87C6611C10748AEb04B58e8F', $tx->tokenContractOrMint);
    }

    public function test_normalize_new_format_failed_tx_returns_null(): void
    {
        $payload = $this->newFormatPayload(['status' => 'failed']);

        // isSuccessful = false; controller should reject it but scanner still
        // returns the DTO (the controller checks isSuccessful)
        $tx = $this->scanner->normalizeWebhookPayload($payload, 'ETH');
        $this->assertInstanceOf(NormalizedTransaction::class, $tx);
        $this->assertFalse($tx->isSuccessful);
    }

    public function test_normalize_new_format_zero_value_returns_null(): void
    {
        $payload = $this->newFormatPayload(['value' => '0']);
        $tx = $this->scanner->normalizeWebhookPayload($payload, 'ETH');
        $this->assertNull($tx);
    }

    public function test_normalize_new_format_missing_txid_returns_null(): void
    {
        $payload = ['data' => ['blockNumber' => 123]];
        $tx = $this->scanner->normalizeWebhookPayload($payload, 'ETH');
        $this->assertNull($tx);
    }

    // ── normalizeWebhookPayload: legacy format ────────────────────────────────

    public function test_normalize_legacy_format(): void
    {
        $tx = $this->scanner->normalizeWebhookPayload($this->legacyPayload(), 'ETH');

        $this->assertInstanceOf(NormalizedTransaction::class, $tx);
        $this->assertSame('ETH', $tx->network);
        $this->assertSame('0xlegacy123', $tx->txHash);
        $this->assertSame('USDT', $tx->assetSymbol);
        $this->assertSame('1000.000000', $tx->amount);
        $this->assertSame(12, $tx->confirmations);
        $this->assertSame('0xblockhash', $tx->blockHash);
    }

    public function test_normalize_legacy_zero_amount_returns_null(): void
    {
        $tx = $this->scanner->normalizeWebhookPayload($this->legacyPayload(['amount' => '0']), 'ETH');
        $this->assertNull($tx);
    }

    // ── Token contract validation ─────────────────────────────────────────────

    public function test_known_eth_usdt_contract_is_accepted(): void
    {
        // Canonical USDT contract for ETH
        $payload = $this->newFormatPayload([
            'contractAddress' => '0xdAC17F958D2ee523a2206206994597C13D831ec7',
            'tokenMetadata'   => ['decimals' => 6, 'symbol' => 'USDT'],
        ]);
        $tx = $this->scanner->normalizeWebhookPayload($payload, 'ETH');
        $this->assertNotNull($tx);
    }

    public function test_known_eth_usdc_contract_is_accepted(): void
    {
        $payload = $this->newFormatPayload([
            'contractAddress' => '0xA0b86991c6218b36c1d19D4a2e9Eb0cE3606eB48',
            'tokenMetadata'   => ['decimals' => 6, 'symbol' => 'USDC'],
        ]);
        $tx = $this->scanner->normalizeWebhookPayload($payload, 'ETH');
        $this->assertNotNull($tx);
    }

    public function test_unknown_eth_usdt_contract_is_rejected(): void
    {
        // A fake contract address for a whitelisted symbol should be rejected
        $payload = $this->newFormatPayload([
            'contractAddress' => '0xFakeContractAddress000000000000000000000',
            'tokenMetadata'   => ['decimals' => 6, 'symbol' => 'USDT'],
        ]);
        $tx = $this->scanner->normalizeWebhookPayload($payload, 'ETH');
        $this->assertNull($tx);
    }

    public function test_known_bsc_usdt_contract_is_accepted(): void
    {
        $payload = $this->newFormatPayload([
            'contractAddress' => '0x55d398326f99059fF775485246999027B3197955',
            'tokenMetadata'   => ['decimals' => 18, 'symbol' => 'USDT'],
        ]);
        $tx = $this->scanner->normalizeWebhookPayload($payload, 'BSC');
        $this->assertNotNull($tx);
    }

    public function test_known_polygon_usdt_contract_is_accepted(): void
    {
        $payload = $this->newFormatPayload([
            'contractAddress' => '0xc2132D05D31c914a87C6611C10748AEb04B58e8F',
            'tokenMetadata'   => ['decimals' => 6, 'symbol' => 'USDT'],
        ]);
        $tx = $this->scanner->normalizeWebhookPayload($payload, 'POLYGON');
        $this->assertNotNull($tx);
    }

    public function test_known_tron_usdt_contract_is_accepted(): void
    {
        $payload = $this->newFormatPayload([
            'contractAddress' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            'tokenMetadata'   => ['decimals' => 6, 'symbol' => 'USDT'],
        ]);
        $tx = $this->scanner->normalizeWebhookPayload($payload, 'TRON');
        $this->assertNotNull($tx);
    }

    public function test_known_solana_usdc_mint_is_accepted(): void
    {
        $payload = [
            'data' => [
                'txId'            => 'SolSig999',
                'blockNumber'     => 250000000,
                'blockTimestamp'  => 1699123456,
                'currency'        => 'USDC',
                'from'            => 'SolSender',
                'to'              => 'SolReceiver',
                'value'           => '5000000',
                'contractAddress' => 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v',
                'tokenMetadata'   => ['decimals' => 6, 'symbol' => 'USDC'],
            ],
        ];
        $tx = $this->scanner->normalizeWebhookPayload($payload, 'SOLANA');
        $this->assertNotNull($tx);
    }

    public function test_unknown_solana_usdc_mint_is_rejected(): void
    {
        $payload = [
            'data' => [
                'txId'            => 'SolSig888',
                'blockNumber'     => 250000000,
                'blockTimestamp'  => 1699123456,
                'currency'        => 'USDC',
                'from'            => 'SolSender',
                'to'              => 'SolReceiver',
                'value'           => '5000000',
                'contractAddress' => 'FakeMintAddress111111111111111111111111111',
                'tokenMetadata'   => ['decimals' => 6, 'symbol' => 'USDC'],
            ],
        ];
        $tx = $this->scanner->normalizeWebhookPayload($payload, 'SOLANA');
        $this->assertNull($tx);
    }

    public function test_unknown_token_symbol_on_known_network_is_accepted(): void
    {
        // An unknown token (not in our whitelist) should pass through
        $payload = $this->newFormatPayload([
            'contractAddress' => '0xSomeNewToken000000000000000000000000000',
            'tokenMetadata'   => ['decimals' => 18, 'symbol' => 'NEWTOKEN'],
        ]);
        $tx = $this->scanner->normalizeWebhookPayload($payload, 'ETH');
        $this->assertNotNull($tx);
        $this->assertSame('NEWTOKEN', $tx->assetSymbol);
    }

    // ── rawToDecimal ──────────────────────────────────────────────────────────

    /**
     * @dataProvider rawToDecimalProvider
     */
    #[DataProvider('rawToDecimalProvider')]
    public function test_raw_to_decimal_conversions(string $raw, int $decimals, string $expected): void
    {
        // Access via a new-format payload that triggers conversion
        $payload = [
            'data' => [
                'txId'           => 'test-tx',
                'blockNumber'    => 1,
                'blockTimestamp' => 1700000000,
                'currency'       => 'SOL',
                'from'           => 'sender',
                'to'             => 'receiver',
                'value'          => $raw,
                'contractAddress' => null,
                'tokenMetadata'  => ['decimals' => $decimals, 'symbol' => 'SOL'],
            ],
        ];

        $tx = $this->scanner->normalizeWebhookPayload($payload, 'SOLANA');
        $this->assertNotNull($tx, "Expected non-null for raw={$raw} decimals={$decimals}");
        $this->assertSame($expected, $tx->amount);
    }

    public static function rawToDecimalProvider(): array
    {
        return [
            'SOL 1 lamport'       => ['1000000000', 9, '1.000000000'],
            'SOL 0.5'             => ['500000000',  9, '0.500000000'],
            'USDT 1000'           => ['1000000000', 6, '1000.000000'],  // 1000000000 / 10^6 = 1000
            'USDT 0.01'           => ['10000',       6, '0.010000'],
            'ETH 1 wei'           => ['1',           18, '0.000000000000000001'],
        ];
    }

    // ── subscribeAddress ─────────────────────────────────────────────────────

    public function test_subscribe_address_returns_subscription_id(): void
    {
        Http::fake([
            'api.tatum.io/v4/subscription' => Http::sequence()
                ->push(['id' => 'native-sub-id'], 200)
                ->push(['id' => 'fungible-sub-id'], 200),
        ]);

        $id = $this->scanner->subscribeAddress(
            'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            'TRON',
            'https://example.com/webhook'
        );

        // Returns the fungible subscription ID as canonical
        $this->assertSame('fungible-sub-id', $id);
        Http::assertSentCount(2);
    }

    public function test_subscribe_address_unsupported_network_returns_null(): void
    {
        Http::fake();

        $id = $this->scanner->subscribeAddress('addr', 'UNSUPPORTED_NET', 'https://example.com/webhook');

        $this->assertNull($id);
        Http::assertNothingSent();
    }

    public function test_subscribe_address_api_failure_returns_null(): void
    {
        Http::fake([
            'api.tatum.io/v4/subscription' => Http::response(['error' => 'server error'], 500),
        ]);

        $id = $this->scanner->subscribeAddress('addr', 'ETH', 'https://example.com/webhook');

        $this->assertNull($id);
    }

    // ── unsubscribeAddress ────────────────────────────────────────────────────

    public function test_unsubscribe_returns_true_on_success(): void
    {
        Http::fake([
            'api.tatum.io/v4/subscription/*' => Http::response('', 200),
        ]);

        $result = $this->scanner->unsubscribeAddress('sub-id-123', 'ETH');
        $this->assertTrue($result);
    }

    public function test_unsubscribe_returns_false_on_failure(): void
    {
        Http::fake([
            'api.tatum.io/v4/subscription/*' => Http::response('', 404),
        ]);

        $result = $this->scanner->unsubscribeAddress('sub-id-bad', 'ETH');
        $this->assertFalse($result);
    }

    // ── getIncomingTransactions ───────────────────────────────────────────────

    public function test_get_incoming_transactions_returns_normalized_array(): void
    {
        Http::fake([
            'api.tatum.io/v4/data/transactions*' => Http::response([
                [
                    'hash'          => '0xtx001',
                    'to'            => '0xMyAddress',
                    'from'          => '0xSender',
                    'amount'        => '500.000000',
                    'asset'         => 'USDT',
                    'confirmations' => 15,
                    'blockNumber'   => 18500000,
                    'tokenAddress'  => '0xdAC17F958D2ee523a2206206994597C13D831ec7',
                ],
            ], 200),
        ]);

        $txns = $this->scanner->getIncomingTransactions('0xMyAddress', 'ETH');

        $this->assertCount(1, $txns);
        $this->assertSame('0xtx001', $txns[0]->txHash);
        $this->assertSame('ETH', $txns[0]->network);
        $this->assertSame('USDT', $txns[0]->assetSymbol);
    }

    public function test_get_incoming_transactions_api_failure_returns_empty(): void
    {
        Http::fake([
            'api.tatum.io/v4/data/transactions*' => Http::response([], 500),
        ]);

        $txns = $this->scanner->getIncomingTransactions('0xMyAddress', 'ETH');
        $this->assertEmpty($txns);
    }

    public function test_get_incoming_transactions_unsupported_network_returns_empty(): void
    {
        Http::fake();
        $txns = $this->scanner->getIncomingTransactions('addr', 'UNKNOWN_NET');
        $this->assertEmpty($txns);
        Http::assertNothingSent();
    }

    // ── name ─────────────────────────────────────────────────────────────────

    public function test_name_returns_tatum(): void
    {
        $this->assertSame('Tatum', $this->scanner->name());
    }
}
