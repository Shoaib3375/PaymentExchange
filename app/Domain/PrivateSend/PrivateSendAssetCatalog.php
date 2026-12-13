<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

/**
 * Read-only view of config('private_send.assets'). An asset is usable only when it is listed AND enabled.
 *
 * @phpstan-type AssetRow array{code: string, network: string, ticker: string, provider_network: string, display_name: string, enabled: bool, min_receive: string, max_receive: string, memo: string, address_regex: string}
 */
final class PrivateSendAssetCatalog
{
    /** @return list<array<string, mixed>> */
    public function enabled(): array
    {
        return array_values(array_filter(
            (array) config('private_send.assets', []),
            fn ($row) => is_array($row) && ($row['enabled'] ?? false) === true
        ));
    }

    /** @return array<string, mixed>|null */
    public function find(string $code, string $network): ?array
    {
        $code = strtoupper(trim($code));
        $network = strtoupper(trim($network));
        foreach ($this->enabled() as $row) {
            if (strtoupper((string) $row['code']) === $code && strtoupper((string) $row['network']) === $network) {
                return $row;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $asset */
    public function addressLooksValid(array $asset, string $address): bool
    {
        $regex = (string) ($asset['address_regex'] ?? '');

        return $regex !== '' && preg_match($regex, $address) === 1;
    }
}
