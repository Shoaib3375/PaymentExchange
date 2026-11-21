<?php

namespace App\Domain\Money;

use App\Domain\Money\Exceptions\MoneyException;

/**
 * Canonical asset identity for the money domain (FE-M01, INV-ASSET-1/2/3, D-08, D-15).
 *
 * $key is the canonical `asset_key` (for example `fiat:BDT`, `ETH:native`,
 * `TRON:<contract>`). $decimals is the registry precision (`asset_networks.decimals`
 * for tokens). Two AssetIds are the same asset only if both key and decimals match;
 * differing keys are never fungible, even when the display symbol is equal.
 *
 * This class does not read the database and does not derive keys. Key derivation
 * and the registry columns belong to FE-M01 part B.
 */
final class AssetId
{
    public const MAX_DECIMALS = 36;

    private function __construct(
        public readonly string $key,
        public readonly int $decimals,
    ) {
    }

    public static function of(string $key, int $decimals): self
    {
        if ($key === '' || strlen($key) > 120 || preg_match('/\A[\x21-\x7E]+\z/', $key) !== 1) {
            throw new MoneyException('Asset key must be 1-120 printable ASCII characters without spaces.');
        }
        if ($decimals < 0 || $decimals > self::MAX_DECIMALS) {
            throw new MoneyException('Asset decimals must be between 0 and '.self::MAX_DECIMALS.'.');
        }

        return new self($key, $decimals);
    }

    public function equals(self $other): bool
    {
        return $this->key === $other->key && $this->decimals === $other->decimals;
    }

    /** @return array{key: string, decimals: int} */
    public function toArray(): array
    {
        return ['key' => $this->key, 'decimals' => $this->decimals];
    }
}
