<?php

namespace App\Domain\Assets;

use App\Domain\Assets\Exceptions\AssetRegistryException;

/**
 * Canonical `asset_key` derivation (INV-ASSET-1, roadmap FE-M01).
 *
 *   fiat:<ISO code>                  fiat:BDT
 *   <NETWORK_CODE>:native            ETH:native
 *   <NETWORK_CODE>:<normalized contract>   TRON:TR7NHq...
 *
 * USDT on two networks therefore has two different keys and is never one asset.
 */
final class AssetKey
{
    public static function fiat(string $isoCode): string
    {
        $isoCode = strtoupper(trim($isoCode));
        if (preg_match('/\A[A-Z]{3}\z/', $isoCode) !== 1) {
            throw new AssetRegistryException('Fiat asset code must be a 3-letter ISO code.');
        }

        return 'fiat:'.$isoCode;
    }

    /** @param string|null $normalizedContract already normalised; null means the native asset */
    public static function onChain(string $networkCode, ?string $normalizedContract): string
    {
        $networkCode = strtoupper(trim($networkCode));
        if (preg_match('/\A[A-Z0-9_]{2,20}\z/', $networkCode) !== 1) {
            throw new AssetRegistryException('Network code must be 2-20 characters of A-Z, 0-9 or underscore.');
        }
        if ($normalizedContract !== null && ($normalizedContract === '' || $normalizedContract === 'native')) {
            throw new AssetRegistryException('Contract part of an asset key cannot be empty or the native sentinel.');
        }

        return $networkCode.':'.($normalizedContract ?? 'native');
    }
}
