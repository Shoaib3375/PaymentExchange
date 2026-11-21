<?php

namespace App\Domain\Ledger;

use App\Domain\Assets\AssetRegistry;
use App\Domain\Ledger\Exceptions\InvalidAccountException;
use App\Domain\Money\AssetId;
use App\Models\Currency;

/**
 * Canonical asset identity of a currency row (asset key plus registry decimals, INV-ASSET-1/3).
 * Fiat decimals come from currencies.decimal_places; every other asset from the registry
 * deployment (asset_networks.decimals).
 */
class LedgerAssetResolver
{
    /** @var array<int,AssetId> */
    private array $cache = [];

    public function __construct(private readonly AssetRegistry $registry = new AssetRegistry())
    {
    }

    /** @throws InvalidAccountException */
    public function assetIdFor(Currency $currency): AssetId
    {
        if (isset($this->cache[$currency->id])) {
            return $this->cache[$currency->id];
        }
        $key = $currency->asset_key;
        if ($key === null || $key === '') {
            throw new InvalidAccountException("Currency {$currency->id} has no canonical asset key.");
        }
        if (str_starts_with($key, 'fiat:')) {
            if ($currency->decimal_places === null) {
                throw new InvalidAccountException("Fiat currency {$currency->id} has no decimal places.");
            }

            return $this->cache[$currency->id] = AssetId::of($key, (int) $currency->decimal_places);
        }
        $resolved = $this->registry->resolveByKey($key);
        if ($resolved === null || (int) $resolved->currency->id !== (int) $currency->id) {
            throw new InvalidAccountException("Asset {$key} is not resolvable through the asset registry.");
        }

        return $this->cache[$currency->id] = $resolved->assetId();
    }
}