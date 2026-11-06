<?php

namespace Tests\Unit\Blockchain;

use App\Contracts\Blockchain\NormalizedTransaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * M18.14 — Unit tests for NormalizedTransaction DTO.
 */
class NormalizedTransactionTest extends TestCase
{
    // ── Factory helper ────────────────────────────────────────────────────────

    private function make(array $overrides = []): NormalizedTransaction
    {
        return new NormalizedTransaction(...array_merge([
            'network'            => 'TRON',
            'txHash'             => 'abc123def456',
            'transferIndex'      => 0,
            'fromAddress'        => 'TSender111',
            'toAddress'          => 'TReceiver222',
            'amount'             => '1000.000000',
            'assetSymbol'        => 'USDT',
            'tokenContractOrMint'=> 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            'tokenDecimals'      => 6,
            'transactionType'    => 'token',
            'isSuccessful'       => true,
            'blockNumberOrSlot'  => 65000000,
            'blockHash'          => 'blockhash123',
            'confirmations'      => 20,
            'timestamp'          => 1730000000,
            'rawData'            => ['raw' => 'data'],
        ], $overrides));
    }

    // ── Field existence ───────────────────────────────────────────────────────

    public function test_all_spec_fields_exist(): void
    {
        $tx = $this->make();

        $this->assertSame('TRON', $tx->network);
        $this->assertSame('abc123def456', $tx->txHash);
        $this->assertSame(0, $tx->transferIndex);
        $this->assertSame('TSender111', $tx->fromAddress);
        $this->assertSame('TReceiver222', $tx->toAddress);
        $this->assertSame('1000.000000', $tx->amount);
        $this->assertSame('USDT', $tx->assetSymbol);
        $this->assertSame('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', $tx->tokenContractOrMint);
        $this->assertSame(6, $tx->tokenDecimals);
        $this->assertSame('token', $tx->transactionType);
        $this->assertTrue($tx->isSuccessful);
        $this->assertSame(65000000, $tx->blockNumberOrSlot);
        $this->assertSame('blockhash123', $tx->blockHash);
        $this->assertSame(20, $tx->confirmations);
        $this->assertSame(1730000000, $tx->timestamp);
        $this->assertSame(['raw' => 'data'], $tx->rawData);
    }

    // ── Deduplication key ─────────────────────────────────────────────────────

    public function test_deduplication_key_format(): void
    {
        $tx = $this->make(['network' => 'ETH', 'txHash' => '0xabc', 'transferIndex' => 2]);
        $this->assertSame('ETH:0xabc:2', $tx->deduplicationKey());
    }

    public function test_deduplication_key_uppercases_network(): void
    {
        // Even if constructed with lowercase, key is uppercase
        $tx = $this->make(['network' => 'solana', 'txHash' => 'sig123', 'transferIndex' => 0]);
        $this->assertStringStartsWith('SOLANA:', $tx->deduplicationKey());
    }

    public function test_deduplication_key_is_unique_for_different_transfer_indexes(): void
    {
        $tx0 = $this->make(['transferIndex' => 0]);
        $tx1 = $this->make(['transferIndex' => 1]);
        $this->assertNotSame($tx0->deduplicationKey(), $tx1->deduplicationKey());
    }

    // ── Transaction types ─────────────────────────────────────────────────────

    public function test_native_transaction_type(): void
    {
        $tx = $this->make([
            'transactionType'     => 'native',
            'assetSymbol'         => 'ETH',
            'tokenContractOrMint' => null,
            'tokenDecimals'       => null,
        ]);
        $this->assertSame('native', $tx->transactionType);
        $this->assertNull($tx->tokenContractOrMint);
        $this->assertNull($tx->tokenDecimals);
    }

    public function test_token_transaction_type(): void
    {
        $tx = $this->make(['transactionType' => 'token']);
        $this->assertSame('token', $tx->transactionType);
        $this->assertNotNull($tx->tokenContractOrMint);
    }

    // ── isSuccessful ─────────────────────────────────────────────────────────

    public function test_is_successful_defaults_true(): void
    {
        $tx = $this->make(['isSuccessful' => true]);
        $this->assertTrue($tx->isSuccessful);
    }

    public function test_is_successful_can_be_false(): void
    {
        $tx = $this->make(['isSuccessful' => false]);
        $this->assertFalse($tx->isSuccessful);
    }

    // ── Nullable fields ───────────────────────────────────────────────────────

    public function test_nullable_fields_accept_null(): void
    {
        $tx = $this->make([
            'tokenContractOrMint' => null,
            'tokenDecimals'       => null,
            'blockHash'           => null,
            'timestamp'           => null,
        ]);
        $this->assertNull($tx->tokenContractOrMint);
        $this->assertNull($tx->tokenDecimals);
        $this->assertNull($tx->blockHash);
        $this->assertNull($tx->timestamp);
    }

    // ── All six canonical networks are valid ──────────────────────────────────

    /**
     * @dataProvider canonicalNetworksProvider
     */
    #[DataProvider('canonicalNetworksProvider')]
    public function test_canonical_networks(string $network): void
    {
        $tx = $this->make(['network' => $network]);
        $this->assertSame($network, $tx->network);
        $this->assertStringStartsWith($network . ':', $tx->deduplicationKey());
    }

    public static function canonicalNetworksProvider(): array
    {
        return [
            ['BTC'],
            ['ETH'],
            ['TRON'],
            ['BSC'],
            ['POLYGON'],
            ['SOLANA'],
        ];
    }

    // ── Backward-compat aliases ───────────────────────────────────────────────

    public function test_backward_compat_networkIdentifier_alias(): void
    {
        $tx = $this->make(['network' => 'BSC']);
        $this->assertSame('BSC', $tx->networkIdentifier);
    }

    public function test_backward_compat_currencyCode_alias(): void
    {
        $tx = $this->make(['assetSymbol' => 'USDC']);
        $this->assertSame('USDC', $tx->currencyCode);
    }

    public function test_backward_compat_contractAddress_alias(): void
    {
        $tx = $this->make(['tokenContractOrMint' => '0xABC']);
        $this->assertSame('0xABC', $tx->contractAddress);
    }

    public function test_backward_compat_blockHeight_alias(): void
    {
        $tx = $this->make(['blockNumberOrSlot' => 12345]);
        $this->assertSame(12345, $tx->blockHeight);
    }

    public function test_undefined_property_throws(): void
    {
        $this->expectException(\BadMethodCallException::class);
        $tx = $this->make();
        $_ = $tx->nonExistentProperty;
    }

    // ── Immutability ─────────────────────────────────────────────────────────

    public function test_properties_are_readonly(): void
    {
        $tx = $this->make();
        $this->expectException(\Error::class);
        $tx->network = 'MODIFIED';
    }
}
