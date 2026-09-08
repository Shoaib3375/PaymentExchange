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
 * Fetches all active currencies from ChangeNOW and creates any that are
 * missing from our local `currencies` table.
 *
 * Purpose: before a customer can request a quote (e.g. EUR → USDT),
 * both currency codes must exist in the DB. This job ensures ChangeNOW's
 * full catalogue is reflected locally.
 *
 * Rules:
 *   - Never overwrites existing currency records (rates/config stay as-is).
 *   - Only inserts missing currencies with safe defaults.
 *   - Runs on application boot (AppServiceProvider) and scheduled every 6 h.
 *   - Uses the configured CHANGENOW_API_KEY.
 *   - Gracefully handles API failures — logs and continues.
 */
class SyncChangeNowCurrencies implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 60;

    public function handle(): void
    {
        $apiKey = config('providers.changenow.api_key', '');

        if (empty($apiKey)) {
            Log::warning('SyncChangeNowCurrencies: CHANGENOW_API_KEY not configured — skipping.');
            return;
        }

        try {
            $response = Http::withHeaders(['x-changenow-api-key' => $apiKey])
                ->timeout(20)
                ->get('https://api.changenow.io/v2/exchange/currencies', [
                    'active' => 'true',
                    'flow'   => 'standard',
                ]);
        } catch (\Exception $e) {
            Log::warning("SyncChangeNowCurrencies: HTTP request failed — {$e->getMessage()}");
            return;
        }

        if (! $response->successful()) {
            Log::warning("SyncChangeNowCurrencies: API returned {$response->status()}");
            return;
        }

        $currencies = $response->json();
        if (! is_array($currencies)) {
            Log::warning('SyncChangeNowCurrencies: unexpected response format.');
            return;
        }

        $created = 0;
        $skipped = 0;

        foreach ($currencies as $c) {
            $ticker  = strtoupper(trim($c['ticker']  ?? ''));
            $network = strtoupper(trim($c['network'] ?? ''));
            $name    = trim($c['name'] ?? $ticker);

            if (empty($ticker)) {
                continue;
            }

            // Build a unique internal code:
            // - If the currency has a non-empty network, append it: USDT-TRC20, USDT-ERC20, etc.
            // - Pure assets (BTC, ETH with no extra network tag) keep their ticker.
            $networkTag   = $this->normalizeNetworkTag($ticker, $network);
            $internalCode = $networkTag ? "{$ticker}-{$networkTag}" : $ticker;

            // Skip if already present
            if (Currency::where('code', $internalCode)->exists()) {
                $skipped++;
                continue;
            }

            // Determine type
            $type = $this->resolveType($c);

            // ChangeNOW uses USD as the reference; stablecoins pegged to USD have rate 1.0
            $conversionRate = ($type === 'stablecoin') ? '1.00000000' : '1.00000000'; // actual rate synced by ExchangeRateService

            // The v2 exchange/currencies API does not return image URLs.
            // Images are downloaded retroactively via: php artisan changenow:backfill-images
            // which fetches them from changenow.io/data/currencies/all (no API key needed).
            $imagePath = null;

            Currency::create([
                'code'                      => substr($internalCode, 0, 30),
                'name'                      => substr($name, 0, 191),
                'symbol'                    => substr($c['symbol'] ?? $ticker[0] ?? '?', 0, 10),
                'type'                      => $type,
                'source'                    => 'live',   // ← ChangeNOW-sourced
                'status'                    => 'active',
                'image_path'               => $imagePath,
                'rate_to_base'              => $conversionRate,
                'conversion_rate'           => $conversionRate,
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
                'auto_rate_update'          => false, // admin enables per-currency; syncing all 1000+ is too slow
                'decimal_places'            => ($type === 'stablecoin') ? 6 : 8,
                'instruction'               => "Sourced from ChangeNOW" . ($network ? " ({$network})" : ''),
            ]);

            $created++;
        }

        Log::info("SyncChangeNowCurrencies: created={$created} skipped={$skipped} total=" . count($currencies));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Normalise a ChangeNOW network string into a short tag to append to the code.
     * Returns null for native/base-layer assets (e.g. plain ETH, BTC).
     */
    private function normalizeNetworkTag(string $ticker, string $network): ?string
    {
        if (empty($network)) {
            return null;
        }

        $map = [
            'ETH'      => 'ERC20',
            'BSC'      => 'BEP20',
            'TRX'      => 'TRC20',
            'SOL'      => 'SOL',
            'MATIC'    => 'MATIC',
            'ARBITRUM' => 'ARB',
            'OP'       => 'OP',
            'AVAXC'    => 'AVAX',
            'BASE'     => 'BASE',
            'ZKSYNC'   => 'ZKSYNC',
            'TON'      => 'TON',
            'ALGO'     => 'ALGO',
        ];

        $tag = $map[$network] ?? strtoupper($network);

        // Don't append the tag if it's the same as the ticker (e.g. ETH on ETH)
        if (strtoupper($ticker) === $tag) {
            return null;
        }

        return $tag;
    }

    /**
     * Determine the currency type based on ChangeNOW metadata.
     */
    private function resolveType(array $c): string
    {
        $ticker = strtolower($c['ticker'] ?? '');
        $name   = strtolower($c['name']   ?? '');

        // Known stablecoins
        $stablecoins = ['usdt', 'usdc', 'busd', 'dai', 'tusd', 'usdp', 'gusd', 'frax', 'lusd', 'usdd', 'fdusd'];
        if (in_array($ticker, $stablecoins, true)) {
            return 'stablecoin';
        }

        // Known fiat indicators
        $fiats = ['usd', 'eur', 'gbp', 'jpy', 'aud', 'cad', 'chf', 'cny', 'hkd', 'sgd', 'nzd', 'sek', 'nok', 'dkk', 'bdt', 'inr', 'brl', 'mxn', 'krw', 'idr', 'try'];
        if (in_array($ticker, $fiats, true) || str_contains($name, 'fiat')) {
            return 'fiat';
        }

        return 'crypto';
    }
}
