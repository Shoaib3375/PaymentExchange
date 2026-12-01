<?php

namespace App\Jobs;

use App\Models\Currency;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Fetches all enabled floating-rate currencies from SimpleSwap v3 and
 * creates any that are missing from our local `currencies` table.
 *
 * Rules:
 *   - Never overwrites existing currency records.
 *   - Only inserts currencies where isAvailableFloat = true (we use
 *     floating rate; fixed-only pairs cannot be quoted).
 *   - Skips disabled currencies (enabled = false).
 *   - Stores the SimpleSwap image URL in `image_path` for avatar display.
 *   - Source is set to 'live' so the QuoteExchangeWizard picks them up.
 *   - Run on demand via `php artisan simpleswap:sync-currencies`.
 */
class SyncSimpleSwapCurrencies implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 90;

    /** SimpleSwap network → our normalised network tag */
    private const NETWORK_MAP = [
        'eth'       => 'ERC20',
        'trx'       => 'TRC20',
        'bsc'       => 'BEP20',
        'sol'       => 'SOL',
        'matic'     => 'MATIC',
        'arbitrum'  => 'ARB',
        'optimism'  => 'OP',
        'avaxc'     => 'AVAX',
        'base'      => 'BASE',
        'ton'       => 'TON',
        'btc'       => null,   // native — no suffix
        'ltc'       => null,
        'xrp'       => null,
        'doge'      => null,
        'bch'       => null,
        'ada'       => null,
        'dot'       => null,
        'atom'      => null,
        'algo'      => null,
        'near'      => null,
        'apt'       => null,
        'ftm'       => null,
    ];

    public function handle(): void
    {
        $apiKey = config('providers.simpleswap.api_key', '');

        if (empty($apiKey)) {
            Log::warning('SyncSimpleSwapCurrencies: SIMPLESWAP_API_KEY not configured — skipping.');
            return;
        }

        try {
            $response = Http::withHeaders([
                'x-api-key' => $apiKey,
                'Accept'    => 'application/json',
            ])
            ->timeout(30)
            ->get('https://api.simpleswap.io/v3/currencies', [
                'api_key' => $apiKey,
            ]);
        } catch (\Exception $e) {
            Log::warning("SyncSimpleSwapCurrencies: HTTP request failed — {$e->getMessage()}");
            return;
        }

        if (! $response->successful()) {
            Log::warning("SyncSimpleSwapCurrencies: API returned HTTP {$response->status()}");
            return;
        }

        $currencies = $response->json('result');

        if (! is_array($currencies)) {
            Log::warning('SyncSimpleSwapCurrencies: unexpected response format.');
            return;
        }

        $created = 0;
        $skipped = 0;

        foreach ($currencies as $c) {
            // Skip disabled or fixed-rate-only currencies
            if (empty($c['enabled']) || empty($c['isAvailableFloat'])) {
                $skipped++;
                continue;
            }

            $ticker  = strtoupper(trim($c['ticker']  ?? ''));
            $network = strtolower(trim($c['network'] ?? ''));
            $name    = trim($c['name'] ?? $ticker);

            if (empty($ticker)) {
                continue;
            }

            // Build internal code e.g. USDT-TRC20, ETH, BTC
            $networkTag   = $this->resolveNetworkTag($ticker, $network);
            $internalCode = $networkTag ? "{$ticker}-{$networkTag}" : $ticker;
            $internalCode = substr($internalCode, 0, 30);

            // Skip if already present — never overwrite
            if (Currency::where('code', $internalCode)->exists()) {
                $skipped++;
                continue;
            }

            $type      = $this->resolveType($ticker, $c);
            $decimals  = (int) ($c['precision'] ?? ($type === 'stablecoin' ? 6 : 8));
            $imageUrl  = $c['image'] ?? null;
            $imagePath = $imageUrl ? $this->downloadImage($imageUrl, strtolower($c['ticker']), $network) : null;

            // Seed conversion_rate from a sibling if available (e.g. ETH from ETH-ERC20)
            // so FeeCalculator doesn't use the default 1.0 for live currencies
            $initialRate = $this->seedRateFromSibling($ticker);

            try {
            Currency::create([
                'code'                      => $internalCode,
                'name'                      => substr($name, 0, 191),
                'symbol'                    => substr($c['ticker'] ?? $ticker[0] ?? '?', 0, 10),
                'type'                      => $type,
                'source'                    => 'live',
                'status'                    => 'active',
                'image_path'               => $imagePath,
                'rate_to_base'              => $initialRate,
                'conversion_rate'           => $initialRate,
                'reserve'                   => '0.00000000',
                'min_buy'                   => '10.00000000',
                'max_buy'                   => '5000.00000000',
                'min_sell'                  => '10.00000000',
                'max_sell'                  => '5000.00000000',
                'buy_fixed_charge'          => '0.00000000',
                'buy_percent_charge'        => 0.5,
                'sell_fixed_charge'         => '0.00000000',
                'sell_percent_charge'       => 0.5,
                'percent_decrease_for_buy'  => 0.0,
                'percent_increase_for_sell' => 0.0,
                'available_for_buy'         => true,
                'available_for_sell'        => true,
                'auto_rate_update'          => false,
                'decimal_places'            => $decimals,
                'instruction'               => 'Sourced from SimpleSwap' . ($network ? " ({$network})" : ''),
            ]);

                $created++;
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                // Already inserted by a concurrent run or previous partial sync — skip silently
                $skipped++;
            }
        }

        Log::info("SyncSimpleSwapCurrencies: created={$created} skipped={$skipped} total=" . count($currencies));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Seed an initial conversion_rate from an existing sibling currency.
     * e.g. when creating plain "ETH" (SimpleSwap), inherit rate from "ETH-ERC20" (ChangeNOW).
     * Returns '1.00000000' if no sibling found.
     */
    private function seedRateFromSibling(string $ticker): string
    {
        $tickerUpper = strtoupper($ticker);

        $sibling = Currency::where('source', 'live')
            ->where('code', 'like', $tickerUpper . '-%')
            ->where('conversion_rate', '>', '1.00')
            ->orderByDesc('conversion_rate')
            ->first();

        return $sibling
            ? number_format((float) $sibling->conversion_rate, 8, '.', '')
            : '1.00000000';
    }

    /**
     * Download a SimpleSwap icon and save it to local storage.
     * Returns the relative path (e.g. "currencies/ss_usdt_trx.svg") on success,
     * or null if the download fails.
     */
    private function downloadImage(string $url, string $ticker, string $network): ?string
    {
        try {
            $ext      = pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'svg';
            $filename = 'ss_' . preg_replace('/[^a-z0-9]/', '_', strtolower($ticker))
                      . ($network ? '_' . preg_replace('/[^a-z0-9]/', '_', $network) : '')
                      . '.' . $ext;
            $localPath = 'currencies/' . $filename;

            // Skip if already downloaded
            if (\Illuminate\Support\Facades\Storage::disk('public')->exists($localPath)) {
                return $localPath;
            }

            $contents = Http::timeout(8)->get($url)->body();

            if (empty($contents)) {
                return null;
            }

            \Illuminate\Support\Facades\Storage::disk('public')->put($localPath, $contents);

            return $localPath;
        } catch (\Throwable $e) {
            Log::debug("SyncSimpleSwapCurrencies: failed to download image {$url} — {$e->getMessage()}");
            return null;
        }
    }

    /**
     * Map a SimpleSwap network string to our short internal network tag.
     * Returns null for base-layer / native assets that need no suffix.
     */
    private function resolveNetworkTag(string $ticker, string $network): ?string
    {
        if (empty($network)) {
            return null;
        }

        // If network is the same as ticker (e.g. BTC on btc), no suffix
        if (strtolower($ticker) === $network) {
            return null;
        }

        // Known mapping
        if (array_key_exists($network, self::NETWORK_MAP)) {
            return self::NETWORK_MAP[$network];  // null means no suffix
        }

        // Unknown network: use uppercased network string
        return strtoupper($network);
    }

    /**
     * Classify a currency as stablecoin, fiat, or crypto.
     */
    private function resolveType(string $ticker, array $c): string
    {
        $t = strtolower($ticker);

        if (! empty($c['isFiat'])) {
            return 'fiat';
        }

        $stablecoins = ['usdt', 'usdc', 'busd', 'dai', 'tusd', 'usdp', 'gusd', 'frax', 'lusd', 'usdd', 'fdusd', 'pyusd', 'eurc', 'usdx'];
        if (in_array($t, $stablecoins, true)) {
            return 'stablecoin';
        }

        return 'crypto';
    }
}
