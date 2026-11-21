<?php

namespace Tests\Unit\Assets;

use App\Domain\Assets\AssetKey;
use App\Domain\Assets\AssetType;
use App\Domain\Assets\ContractAddress;
use App\Domain\Assets\Exceptions\AssetRegistryException;
use App\Domain\Assets\Exceptions\InvalidContractAddressException;
use App\Domain\Assets\Keccak256;
use App\Domain\Assets\NetworkFamily;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * FE-M01 part B pure-logic tests. Traceability: AT-M01-07 (normalisation per family,
 * D-16), AT-M01-05 (asset_key format), type validation (D-08). No database.
 */
class ContractAddressTest extends TestCase
{
    private const USDT_ETH = '0xdAC17F958D2ee523a2206206994597C13D831ec7';
    private const USDT_TRON = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
    private const USDC_SOL = 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v';

    #[Group('AT-M01-07')]
    public function test_keccak256_matches_published_vectors(): void
    {
        $this->assertSame('c5d2460186f7233c927e7db2dcc703c0e500b653ca82273b7bfad8045d85a470', Keccak256::hashHex(''));
        $this->assertSame('4e03657aea45a94fc7d47ba826c8d667c0d1e6e33a64a036ec44f58fa12d6c45', Keccak256::hashHex('abc'));
        // Multi-block input (longer than the 136-byte rate) must still be stable and distinct.
        $this->assertSame(Keccak256::hashHex(str_repeat('a', 300)), Keccak256::hashHex(str_repeat('a', 300)));
        $this->assertNotSame(Keccak256::hashHex(str_repeat('a', 300)), Keccak256::hashHex(str_repeat('a', 301)));
        // Exactly one byte short of the rate exercises the single-byte padding branch.
        $this->assertSame(64, strlen(Keccak256::hashHex(str_repeat('a', 135))));
    }

    public static function eip55Vectors(): array
    {
        return [
            ['0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed'],
            ['0xfB6916095ca1df60bB79Ce92cE3Ea74c37c5d359'],
            ['0xdbF03B407c01E7cD3CBea99509d93f8DDDC8C6FB'],
            ['0xD1220A0cf47c7B9Be7A2E6BA89F429762e7b9aDb'],
            [self::USDT_ETH],
            ['0xA0b86991c6218b36c1d19D4a2e9Eb0cE3606eB48'],
            ['0xC02aaA39b223FE8D0A0e5C4F27eAD9083C756Cc2'],
        ];
    }

    #[Group('AT-M01-07')]
    #[DataProvider('eip55Vectors')]
    public function test_evm_valid_checksum_is_stored_lower_case(string $address): void
    {
        $this->assertTrue(ContractAddress::isValidEip55($address));
        $this->assertSame(strtolower($address), ContractAddress::normalize(NetworkFamily::Evm, $address));
    }

    #[Group('AT-M01-07')]
    public function test_evm_all_lower_or_all_upper_hex_is_accepted_and_equal(): void
    {
        $lower = strtolower(self::USDT_ETH);
        $upper = '0x'.strtoupper(substr(self::USDT_ETH, 2));

        $this->assertSame($lower, ContractAddress::normalize(NetworkFamily::Evm, $lower));
        $this->assertSame($lower, ContractAddress::normalize(NetworkFamily::Evm, $upper));
        $this->assertSame($lower, ContractAddress::normalize(NetworkFamily::Evm, "  ".self::USDT_ETH."\n"));
    }

    #[Group('AT-M01-07')]
    public function test_evm_mixed_case_with_bad_checksum_is_rejected(): void
    {
        $bad = '0xDAC17F958D2ee523a2206206994597C13D831ec7'; // first letter case flipped
        $this->expectException(InvalidContractAddressException::class);
        ContractAddress::normalize(NetworkFamily::Evm, $bad);
    }

    public static function badEvm(): array
    {
        return [
            'empty' => [''],
            'no prefix' => ['dAC17F958D2ee523a2206206994597C13D831ec7'],
            'short' => ['0x1234'],
            'long' => ['0x'.str_repeat('a', 41)],
            'non hex' => ['0x'.str_repeat('g', 40)],
            'uppercase prefix' => ['0X'.str_repeat('a', 40)],
        ];
    }

    #[Group('AT-M01-07')]
    #[DataProvider('badEvm')]
    public function test_evm_rejects_malformed_input(string $address): void
    {
        $this->expectException(InvalidContractAddressException::class);
        ContractAddress::normalize(NetworkFamily::Evm, $address);
    }

    #[Group('AT-M01-07')]
    public function test_tron_case_is_preserved_and_checksum_checked(): void
    {
        $this->assertSame(self::USDT_TRON, ContractAddress::normalize(NetworkFamily::Tron, self::USDT_TRON));
        // Lower-casing a base58 address changes its value: it must not validate.
        $this->assertFalse(ContractAddress::isValid(NetworkFamily::Tron, strtolower(self::USDT_TRON)));
        // Changed last character breaks the checksum.
        $this->assertFalse(ContractAddress::isValid(NetworkFamily::Tron, substr(self::USDT_TRON, 0, -1).'u'));
        // An EVM address is not a Tron address.
        $this->assertFalse(ContractAddress::isValid(NetworkFamily::Tron, self::USDT_ETH));
    }

    #[Group('AT-M01-07')]
    public function test_solana_case_is_preserved_and_length_checked(): void
    {
        $this->assertSame(self::USDC_SOL, ContractAddress::normalize(NetworkFamily::Solana, self::USDC_SOL));
        $this->assertSame(
            'So11111111111111111111111111111111111111112',
            ContractAddress::normalize(NetworkFamily::Solana, 'So11111111111111111111111111111111111111112'),
        );
        $this->assertSame('11111111111111111111111111111111', ContractAddress::normalize(NetworkFamily::Solana, '11111111111111111111111111111111'));
        $this->assertFalse(ContractAddress::isValid(NetworkFamily::Solana, 'abc'));
        $this->assertFalse(ContractAddress::isValid(NetworkFamily::Solana, '0'.substr(self::USDC_SOL, 1))); // '0' is not base58
        $this->assertFalse(ContractAddress::isValid(NetworkFamily::Solana, self::USDT_ETH));
    }

    #[Group('AT-M01-07')]
    public function test_bitcoin_has_no_contracts(): void
    {
        $this->expectException(InvalidContractAddressException::class);
        ContractAddress::normalize(NetworkFamily::Bitcoin, 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq');
    }

    #[Group('AT-M01-05')]
    public function test_asset_key_format_and_usdt_on_two_networks_differ(): void
    {
        $this->assertSame('fiat:BDT', AssetKey::fiat('bdt'));
        $this->assertSame('ETH:native', AssetKey::onChain('eth', null));
        $eth = AssetKey::onChain('ETH', strtolower(self::USDT_ETH));
        $tron = AssetKey::onChain('TRON', self::USDT_TRON);
        $this->assertSame('ETH:0xdac17f958d2ee523a2206206994597c13d831ec7', $eth);
        $this->assertSame('TRON:'.self::USDT_TRON, $tron);
        $this->assertNotSame($eth, $tron);
    }

    #[Group('AT-M01-05')]
    public function test_asset_key_rejects_invalid_parts(): void
    {
        foreach ([fn () => AssetKey::fiat('BD'), fn () => AssetKey::onChain('', null), fn () => AssetKey::onChain('E T H', null), fn () => AssetKey::onChain('ETH', 'native')] as $call) {
            try {
                $call();
                $this->fail('Expected AssetRegistryException');
            } catch (AssetRegistryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Group('AT-M01-05')]
    public function test_asset_type_validation(): void
    {
        AssetType::Fiat->assertConsistent(null, false, null);
        AssetType::Native->assertConsistent(null, true, null);
        AssetType::Token->assertConsistent('0xabc', false, null);
        AssetType::Stablecoin->assertConsistent('0xabc', false, null);
        AssetType::Wrapped->assertConsistent('0xabc', false, 7);
        AssetType::Bridged->assertConsistent('0xabc', false, 7);

        $bad = [
            [AssetType::Fiat, '0xabc', false, null],
            [AssetType::Native, '0xabc', true, null],
            [AssetType::Native, null, false, null],
            [AssetType::Token, null, false, null],
            [AssetType::Token, '0xabc', true, null],
            [AssetType::Token, '0xabc', false, 7],
            [AssetType::Wrapped, '0xabc', false, null],
            [AssetType::Bridged, null, false, 7],
        ];
        foreach ($bad as [$type, $contract, $native, $underlying]) {
            try {
                $type->assertConsistent($contract, $native, $underlying);
                $this->fail("{$type->value} should be rejected");
            } catch (AssetRegistryException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNull(AssetType::tryFrom('crypto'));
        $this->assertSame(['fiat', 'native', 'token', 'stablecoin', 'wrapped', 'bridged'], array_map(fn ($c) => $c->value, AssetType::cases()));
    }

    #[Group('AT-M01-05')]
    public function test_network_family_fallback_is_explicit_and_never_guesses(): void
    {
        $this->assertSame(NetworkFamily::Tron, NetworkFamily::fallbackFor('trc20')['family']);
        $this->assertSame('ETH', NetworkFamily::fallbackFor('ERC20')['code']);
        $this->assertSame('SOLANA', NetworkFamily::fallbackFor('SOL')['code']);
        $this->assertNull(NetworkFamily::fallbackFor('UNKNOWN'));
    }
}
