<?php

namespace App\Domain\Assets;

use App\Domain\Assets\Exceptions\AssetRegistryException;
use App\Domain\Money\AssetId;
use App\Models\AssetNetwork;
use App\Models\Currency;
use App\Models\Network;

/**
 * Read-only resolver for the canonical asset registry (FE-M01 part B).
 *
 * Resolves an asset by (network, contract) using only the normalised registry columns.
 * Rows that have not been backfilled (`contract_address_normalized` NULL, not native)
 * are not resolvable on purpose: the legacy raw `contract_address` is unverified
 * (INV-ASSET-3). The legacy pooled bucket (`currencies.legacy_pooled`) is never
 * resolved as an asset (INV-ASSET-2).
 *
 * No writes, no provider calls, no use by existing code paths.
 */
final class AssetRegistry
{
    /** Find a network by canonical code first, then by legacy identifier (case-insensitive). */
    public function findNetwork(string $codeOrIdentifier): ?Network
    {
        $value = strtoupper(trim($codeOrIdentifier));
        if ($value === '') {
            return null;
        }

        return Network::query()->whereRaw('upper(code) = ?', [$value])->first()
            ?? Network::query()->whereRaw('upper(identifier) = ?', [$value])->first();
    }

    /** @return array{code: string, family: NetworkFamily} */
    public function networkMeta(Network $network): array
    {
        $fallback = NetworkFamily::fallbackFor((string) ($network->code ?: $network->identifier));
        $family = $network->family !== null ? NetworkFamily::tryFrom($network->family) : $fallback['family'] ?? null;
        $code = $network->code ?: ($fallback['code'] ?? null);

        if ($family === null || $code === null) {
            throw new AssetRegistryException("Network {$network->identifier} has no known code or family.");
        }

        return ['code' => strtoupper($code), 'family' => $family];
    }

    /**
     * Derive the normalised contract and asset_key for a network deployment.
     * A null/empty contract means the native asset.
     *
     * @return array{asset_key: string, contract: ?string}
     */
    public function derive(Network $network, ?string $contract): array
    {
        $meta = $this->networkMeta($network);
        $contract = $contract === null ? null : trim($contract);
        if ($contract === null || $contract === '') {
            return ['asset_key' => AssetKey::onChain($meta['code'], null), 'contract' => null];
        }

        $normalized = ContractAddress::normalize($meta['family'], $contract);

        return ['asset_key' => AssetKey::onChain($meta['code'], $normalized), 'contract' => $normalized];
    }

    /**
     * @throws AssetRegistryException        unknown network family or inconsistent registry row
     * @throws Exceptions\InvalidContractAddressException invalid contract for the network family
     */
    public function resolve(string $networkCodeOrIdentifier, ?string $contract): ?ResolvedAsset
    {
        $network = $this->findNetwork($networkCodeOrIdentifier);
        if ($network === null) {
            return null;
        }

        $derived = $this->derive($network, $contract);

        $query = AssetNetwork::query()
            ->where('network_id', $network->id)
            ->whereHas('currency', fn ($q) => $q->where('legacy_pooled', false));

        $derived['contract'] === null
            ? $query->where('is_native', true)
            : $query->where('contract_address_normalized', $derived['contract']);

        $assetNetwork = $query->with('currency')->first();
        if ($assetNetwork === null) {
            return null;
        }

        return $this->hydrate($assetNetwork, $network, $derived['asset_key']);
    }

    public function resolveByKey(string $assetKey): ?ResolvedAsset
    {
        $currency = Currency::query()->where('asset_key', $assetKey)->where('legacy_pooled', false)->first();
        if ($currency === null) {
            return null;
        }

        $assetNetwork = AssetNetwork::query()
            ->where('currency_id', $currency->id)
            ->where(fn ($q) => $q->where('is_native', true)->orWhereNotNull('contract_address_normalized'))
            ->with(['currency', 'network'])
            ->first();
        if ($assetNetwork === null) {
            return null;
        }

        return $this->hydrate($assetNetwork, $assetNetwork->network, $assetKey);
    }

    /** AssetId for a fiat currency; decimals are the currency's configured places. */
    public function fiatAssetId(string $isoCode): ?AssetId
    {
        $currency = Currency::query()->where('code', strtoupper(trim($isoCode)))->first();
        if ($currency === null || $currency->decimal_places === null) {
            return null;
        }

        return AssetId::of(AssetKey::fiat($isoCode), (int) $currency->decimal_places);
    }

    private function hydrate(AssetNetwork $assetNetwork, Network $network, string $derivedKey): ResolvedAsset
    {
        $currency = $assetNetwork->currency;

        if ($currency->asset_key !== null && $currency->asset_key !== $derivedKey) {
            throw new AssetRegistryException(
                "Registry inconsistency: currency {$currency->code} has asset_key {$currency->asset_key} but its network deployment derives {$derivedKey}."
            );
        }

        $type = $currency->asset_type !== null ? AssetType::tryFrom($currency->asset_type) : null;
        if ($currency->asset_type !== null && $type === null) {
            throw new AssetRegistryException("Unknown asset type {$currency->asset_type} on currency {$currency->code}.");
        }
        $type?->assertConsistent(
            $assetNetwork->contract_address_normalized,
            (bool) $assetNetwork->is_native,
            $currency->underlying_currency_id !== null ? (int) $currency->underlying_currency_id : null,
        );

        return new ResolvedAsset($currency, $network, $assetNetwork, $derivedKey, $type);
    }
}
