<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Models\Currency;
use Illuminate\Support\Facades\Cache;

/**
 * Read-only lookup of display images for Private Send assets. One query on `currencies` for all assets, cached.
 * The currency code is TICKER-TAG (see SyncChangeNowCurrencies::normalizeNetworkTag); the tag is dropped when it equals
 * the ticker. Each asset tries its network-specific code first, then the base ticker.
 */
final class PrivateSendAssetImages
{
    private const CACHE_SECONDS = 600;

    /** Private Send network name => currencies.code suffix. */
    private const NETWORK_TAGS = [
        'ETH' => 'ERC20',
        'BSC' => 'BEP20',
        'TRX' => 'TRC20',
        'SOL' => 'SOL',
        'MATIC' => 'MATIC',
        'ARBITRUM' => 'ARB',
        'OP' => 'OP',
        'AVAXC' => 'AVAX',
        'BASE' => 'BASE',
        'ZKSYNC' => 'ZKSYNC',
        'TON' => 'TON',
        'ALGO' => 'ALGO',
    ];

    /**
     * @param  list<array<string, mixed>>  $rows  asset catalog rows (code, network)
     * @return array<string, string|null> "ASSET|NETWORK" => image URL or null
     */
    public function forAssets(array $rows): array
    {
        $candidates = [];
        $all = [];
        foreach ($rows as $row) {
            $key = $this->key((string) $row['code'], (string) $row['network']);
            $candidates[$key] = $this->candidates((string) $row['code'], (string) $row['network']);
            $all = array_merge($all, $candidates[$key]);
        }
        $all = array_values(array_unique($all));
        if ($all === []) {
            return [];
        }
        sort($all);

        $paths = Cache::remember(
            'private_send:asset_images:'.sha1(implode(',', $all)),
            self::CACHE_SECONDS,
            fn (): array => Currency::query()
                ->where('status', 'active')
                ->whereIn('code', $all)
                ->pluck('image_path', 'code')
                ->all()
        );

        $out = [];
        foreach ($candidates as $key => $codes) {
            $out[$key] = null;
            foreach ($codes as $code) {
                $path = trim((string) ($paths[$code] ?? ''));
                if ($path !== '') {
                    $out[$key] = $this->url($path);
                    break;
                }
            }
        }

        return $out;
    }

    public function key(string $code, string $network): string
    {
        return strtoupper($code).'|'.strtoupper($network);
    }

    /** @return list<string> */
    private function candidates(string $code, string $network): array
    {
        $code = strtoupper(trim($code));
        $tag = self::NETWORK_TAGS[strtoupper(trim($network))] ?? strtoupper(trim($network));

        return $tag === $code ? [$code] : [$code.'-'.$tag, $code];
    }

    /** Same rule as the frontend getCurrencyImage(): full URLs as-is, else /storage/currencies/<file>. */
    private function url(string $path): string
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }
        $path = str_starts_with($path, 'currencies/') ? $path : 'currencies/'.basename(str_replace('\\', '/', $path));

        return '/storage/'.$path;
    }
}
