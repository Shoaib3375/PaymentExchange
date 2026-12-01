<?php

namespace App\Domain\Assets;

/**
 * Keccak-256 (the original Keccak padding 0x01 used by Ethereum, not NIST SHA3-256,
 * which PHP's hash('sha3-256') implements). Needed only for EIP-55 checksum validation
 * of EVM contract addresses. No library in vendor provides it.
 * Verified against published test vectors in tests/Unit/Assets/ContractAddressTest.
 */
final class Keccak256
{
    private const RATE = 136;

    private const ROUND_CONSTANTS = [
        '0000000000000001', '0000000000008082', '800000000000808a', '8000000080008000',
        '000000000000808b', '0000000080000001', '8000000080008081', '8000000000008009',
        '000000000000008a', '0000000000000088', '0000000080008009', '000000008000000a',
        '000000008000808b', '800000000000008b', '8000000000008089', '8000000000008003',
        '8000000000008002', '8000000000000080', '000000000000800a', '800000008000000a',
        '8000000080008081', '8000000000008080', '0000000080000001', '8000000080008008',
    ];

    /** Rotation offsets indexed by x + 5y. */
    private const ROTATIONS = [
        0, 1, 62, 28, 27,
        36, 44, 6, 55, 20,
        3, 10, 43, 25, 39,
        41, 45, 15, 21, 8,
        18, 2, 61, 56, 14,
    ];

    /** Returns the 32-byte digest as lower-case hex. */
    public static function hashHex(string $data): string
    {
        return bin2hex(self::hash($data));
    }

    /** Returns the raw 32-byte digest. */
    public static function hash(string $data): string
    {
        $padLen = self::RATE - (strlen($data) % self::RATE);
        $data .= $padLen === 1 ? "\x81" : "\x01".str_repeat("\x00", $padLen - 2)."\x80";

        $state = array_fill(0, 25, 0);
        foreach (str_split($data, self::RATE) as $block) {
            $lanes = array_values(unpack('P17', $block));
            for ($i = 0; $i < 17; $i++) {
                $state[$i] ^= $lanes[$i];
            }
            $state = self::permute($state);
        }

        return pack('P4', $state[0], $state[1], $state[2], $state[3]);
    }

    private static function rotl(int $x, int $n): int
    {
        if ($n === 0) {
            return $x;
        }

        return ($x << $n) | (($x >> (64 - $n)) & ((1 << $n) - 1));
    }

    /** @param int[] $a */
    private static function permute(array $a): array
    {
        for ($round = 0; $round < 24; $round++) {
            $c = [];
            for ($x = 0; $x < 5; $x++) {
                $c[$x] = $a[$x] ^ $a[$x + 5] ^ $a[$x + 10] ^ $a[$x + 15] ^ $a[$x + 20];
            }
            for ($x = 0; $x < 5; $x++) {
                $d = $c[($x + 4) % 5] ^ self::rotl($c[($x + 1) % 5], 1);
                for ($y = 0; $y < 25; $y += 5) {
                    $a[$x + $y] ^= $d;
                }
            }

            $b = [];
            for ($x = 0; $x < 5; $x++) {
                for ($y = 0; $y < 5; $y++) {
                    $b[$y + 5 * ((2 * $x + 3 * $y) % 5)] = self::rotl($a[$x + 5 * $y], self::ROTATIONS[$x + 5 * $y]);
                }
            }

            for ($y = 0; $y < 25; $y += 5) {
                for ($x = 0; $x < 5; $x++) {
                    $a[$x + $y] = $b[$x + $y] ^ (~$b[(($x + 1) % 5) + $y] & $b[(($x + 2) % 5) + $y]);
                }
            }

            $a[0] ^= unpack('J', hex2bin(self::ROUND_CONSTANTS[$round]))[1];
        }

        return $a;
    }
}
