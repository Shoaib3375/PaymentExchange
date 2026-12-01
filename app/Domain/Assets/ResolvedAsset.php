<?php

namespace App\Domain\Assets;

use App\Domain\Money\AssetId;
use App\Domain\Money\Money;
use App\Models\AssetNetwork;
use App\Models\Currency;
use App\Models\Network;

/**
 * Result of a registry lookup: one canonical asset deployed on one network.
 * Decimals always come from `asset_networks.decimals` (INV-ASSET-3, D-15).
 */
final class ResolvedAsset
{
    public function __construct(
        public readonly Currency $currency,
        public readonly Network $network,
        public readonly AssetNetwork $assetNetwork,
        public readonly string $assetKey,
        public readonly ?AssetType $assetType,
    ) {
    }

    public function decimals(): int
    {
        return (int) $this->assetNetwork->decimals;
    }

    public function assetId(): AssetId
    {
        return AssetId::of($this->assetKey, $this->decimals());
    }

    /** Decimal-string amount at registry precision (rejects over-precision). */
    public function money(string $amount): Money
    {
        return Money::of($this->assetId(), $amount);
    }

    /** Raw on-chain integer units (for example wei) as a string. */
    public function moneyFromMinorUnits(string $units): Money
    {
        return Money::ofMinorUnits($this->assetId(), $units);
    }

    public function isActive(): bool
    {
        return $this->assetNetwork->status === 'active' && $this->currency->status === 'active';
    }

    /** Per-asset override, otherwise the network default. */
    public function requiredConfirmations(): int
    {
        return (int) ($this->assetNetwork->required_confirmations ?? $this->network->required_confirmations);
    }

    /** `currencies.decimal_places` is a display hint only; a mismatch is reported, never applied. */
    public function displayDecimalsMatch(): bool
    {
        return $this->currency->decimal_places === null
            || (int) $this->currency->decimal_places === $this->decimals();
    }
}
