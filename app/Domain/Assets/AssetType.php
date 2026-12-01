<?php

namespace App\Domain\Assets;

use App\Domain\Assets\Exceptions\AssetRegistryException;

/**
 * Canonical asset types (FE-M01, D-08). Stored in `currencies.asset_type`.
 *
 * Wrapped and bridged are data-model only: whether the platform supports them at all is
 * open decision Q23, and no such row is created by this milestone.
 */
enum AssetType: string
{
    case Fiat = 'fiat';
    case Native = 'native';
    case Token = 'token';
    case Stablecoin = 'stablecoin';
    case Wrapped = 'wrapped';
    case Bridged = 'bridged';

    public function requiresContract(): bool
    {
        return match ($this) {
            self::Token, self::Stablecoin, self::Wrapped, self::Bridged => true,
            self::Fiat, self::Native => false,
        };
    }

    public function requiresUnderlying(): bool
    {
        return $this === self::Wrapped || $this === self::Bridged;
    }

    public function isOnChain(): bool
    {
        return $this !== self::Fiat;
    }

    /**
     * Reject combinations that would make the identity ambiguous.
     *
     * @throws AssetRegistryException
     */
    public function assertConsistent(?string $normalizedContract, bool $isNative, ?int $underlyingCurrencyId): void
    {
        if ($this === self::Fiat) {
            if ($normalizedContract !== null || $isNative) {
                throw new AssetRegistryException('A fiat asset has no contract and is not native.');
            }
        } elseif ($this === self::Native) {
            if (! $isNative || $normalizedContract !== null) {
                throw new AssetRegistryException('A native asset must be flagged native and have no contract address.');
            }
        } else {
            if ($isNative || $normalizedContract === null) {
                throw new AssetRegistryException("A {$this->value} asset needs a contract address and cannot be native.");
            }
        }

        if ($this->requiresUnderlying() && $underlyingCurrencyId === null) {
            throw new AssetRegistryException("A {$this->value} asset must reference its underlying asset.");
        }
        if (! $this->requiresUnderlying() && $underlyingCurrencyId !== null) {
            throw new AssetRegistryException("A {$this->value} asset cannot have an underlying asset.");
        }
    }
}
