<?php

namespace App\Domain\Assets;

use App\Domain\Assets\Exceptions\InvalidContractAddressException;
use Brick\Math\BigInteger;

/**
 * Contract-address normalisation per network family (D-16, AT-M01-07).
 *
 * - EVM: `0x` + 40 hex. All-lower or all-upper hex is accepted and stored lower-case.
 *   Mixed case must be a valid EIP-55 checksum, otherwise it is rejected.
 * - Tron: base58check, 34 chars, 0x41 prefix. Case-sensitive, stored as given.
 * - Solana: base58 that decodes to exactly 32 bytes. Case-sensitive, stored as given.
 * - Bitcoin: native only, no contract addresses.
 *
 * Pure functions, no database access. Input is trimmed of surrounding whitespace only.
 */
final class ContractAddress
{
    private const BASE58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    /** @throws InvalidContractAddressException */
    public static function normalize(NetworkFamily $family, string $address): string
    {
        $address = trim($address);
        if ($address === '') {
            throw new InvalidContractAddressException('Contract address is empty.');
        }

        return match ($family) {
            NetworkFamily::Evm => self::normalizeEvm($address),
            NetworkFamily::Tron => self::normalizeTron($address),
            NetworkFamily::Solana => self::normalizeSolana($address),
            NetworkFamily::Bitcoin => throw new InvalidContractAddressException('Bitcoin has no contract addresses (native only).'),
        };
    }

    public static function isValid(NetworkFamily $family, string $address): bool
    {
        try {
            self::normalize($family, $address);

            return true;
        } catch (InvalidContractAddressException) {
            return false;
        }
    }

    public static function isValidEip55(string $address): bool
    {
        if (preg_match('/\A0x[0-9a-fA-F]{40}\z/', $address) !== 1) {
            return false;
        }

        $hex = substr($address, 2);
        $hash = Keccak256::hashHex(strtolower($hex));
        for ($i = 0; $i < 40; $i++) {
            $char = $hex[$i];
            if (ctype_alpha($char)) {
                $shouldBeUpper = hexdec($hash[$i]) >= 8;
                if ($shouldBeUpper !== ctype_upper($char)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function normalizeEvm(string $address): string
    {
        if (preg_match('/\A0x[0-9a-fA-F]{40}\z/', $address) !== 1) {
            throw new InvalidContractAddressException('EVM address must be 0x followed by 40 hex characters.');
        }

        $hex = substr($address, 2);
        $mixed = $hex !== strtolower($hex) && $hex !== strtoupper($hex);
        if ($mixed && ! self::isValidEip55($address)) {
            throw new InvalidContractAddressException('Mixed-case EVM address fails the EIP-55 checksum.');
        }

        return '0x'.strtolower($hex);
    }

    private static function normalizeTron(string $address): string
    {
        $raw = self::base58Decode($address);
        if ($raw === null || strlen($raw) !== 25 || $raw[0] !== "\x41" || strlen($address) !== 34) {
            throw new InvalidContractAddressException('Tron address must be a 34-character base58check address with prefix 0x41.');
        }
        $checksum = substr(hash('sha256', hash('sha256', substr($raw, 0, 21), true), true), 0, 4);
        if (! hash_equals($checksum, substr($raw, 21))) {
            throw new InvalidContractAddressException('Tron address checksum is invalid.');
        }

        return $address;
    }

    private static function normalizeSolana(string $address): string
    {
        $raw = self::base58Decode($address);
        if ($raw === null || strlen($raw) !== 32) {
            throw new InvalidContractAddressException('Solana address must be base58 and decode to 32 bytes.');
        }

        return $address;
    }

    /** Returns raw bytes, or null when the string has a non-base58 character. */
    private static function base58Decode(string $value): ?string
    {
        if ($value === '' || strlen($value) > 64) {
            return null;
        }

        $number = BigInteger::zero();
        $base = BigInteger::of(58);
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $pos = strpos(self::BASE58, $value[$i]);
            if ($pos === false) {
                return null;
            }
            $number = $number->multipliedBy($base)->plus($pos);
        }

        $bytes = $number->isZero() ? '' : self::toBytes($number);
        $leadingZeros = strlen($value) - strlen(ltrim($value, '1'));

        return str_repeat("\x00", $leadingZeros).$bytes;
    }

    private static function toBytes(BigInteger $number): string
    {
        $hex = $number->toBase(16);
        if (strlen($hex) % 2 === 1) {
            $hex = '0'.$hex;
        }

        return (string) hex2bin($hex);
    }
}
