<?php

namespace App\Jobs;

use App\Exchange\ProviderAdapterFactory;
use App\Exceptions\ProviderException;
use App\Models\Currency;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Fetches all supported currencies from Changelly via the provider adapter
 * and creates any that are missing from our local `currencies` table.
 *
 * Architecture: delegates to ChangellyProvider::getCurrencies() rather than
 * calling the HTTP API directly, keeping Changelly-specific auth/signing
 * isolated in the adapter.
 *
 * Rules:
 *   - Never overwrites existing currency records (rates/config stay as-is).
 *   - Only inserts missing currencies with safe defaults.
 *   - Gracefully handles API failures — logs and continues.
 *   - CHANGELLY_ENABLED must be true and credentials configured before running.
 */
class SyncChangellyCurrencies implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 60;

    public function handle(): void
    {
        if (! config('providers.changelly.enabled', false)) {
            Log::warning('SyncChangellyCurrencies: CHANGELLY_ENABLED is false — skipping.');
            return;
        }

        $privateKey = config('providers.changelly.private_key', '');
        if (empty($privateKey)) {
            Log::warning('SyncChangellyCurrencies: CHANGELLY_PRIVATE_KEY not configured — skipping.');
            return;
        }

        try {
            /** @var ProviderAdapterFactory $factory */
            $factory  = app(ProviderAdapterFactory::class);
            $adapter  = $factory->make('changelly');
            $currencies = $adapter->getCurrencies();
        } catch (ProviderException $e) {
            Log::warning("SyncChangellyCurrencies: provider error — {$e->getMessage()}");
            return;
        } catch (\Throwable $e) {
            Log::warning("SyncChangellyCurrencies: unexpected error — {$e->getMessage()}");
            return;
        }

        if (empty($currencies)) {
            Log::warning('SyncChangellyCurrencies: empty currency list returned — skipping.');
            return;
        }

        $created = 0;
        $skipped = 0;

        foreach ($currencies as $c) {
            $ticker  = strtoupper(trim($c['ticker'] ?? ''));
            $name    = trim($c['name']   ?? $ticker);
            $enabled = (bool) ($c['enabled'] ?? true);

            if (empty($ticker) || ! $enabled) {
                $skipped++;
                continue;
            }

            // Build an internal code.
            // Changelly encodes both asset and network in the ticker
            // (e.g. usdttrx, usdterc20, btc). We normalise these to uppercase.
            $internalCode = $this->normalizeCode($ticker);

            // Skip if already present
            if (Currency::where('code', $internalCode)->exists()) {
                $skipped++;
                continue;
            }

            $type = $this->resolveType($ticker, $name);

            Currency::create([
                'code'                      => substr($internalCode, 0, 30),
                'name'                      => substr($name, 0, 191),
                'symbol'                    => $ticker[0] ?? '?',
                'type'                      => $type,
                'source'                    => 'live',
                'status'                    => 'active',
                'image_path'               => null,
                'rate_to_base'              => '1.00000000',
                'conversion_rate'           => '1.00000000',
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
                'decimal_places'            => ($type === 'stablecoin') ? 6 : 8,
                'instruction'               => 'Sourced from Changelly',
            ]);

            $created++;
        }

        Log::info("SyncChangellyCurrencies: created={$created} skipped={$skipped} total=" . count($currencies));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Convert a Changelly ticker to an internal currency code.
     *
     * Changelly encodes asset + network in one lowercase string.
     * We uppercase and keep it as-is since it's already unique per network.
     *
     * Examples:
     *   usdttrx  → USDTTRX
     *   usdterc20 → USDTERC20
     *   btc      → BTC
     *   eth      → ETH
     */
    private function normalizeCode(string $ticker): string
    {
        return strtoupper($ticker);
    }

    /**
     * Determine the currency type from the Changelly ticker and name.
     */
    private function resolveType(string $ticker, string $name): string
    {
        $ticker = strtolower($ticker);
        $name   = strtolower($name);

        $stablecoins = ['usdt', 'usdc', 'busd', 'dai', 'tusd', 'usdp', 'gusd', 'frax', 'lusd', 'usdd', 'fdusd'];
        foreach ($stablecoins as $stable) {
            if (str_starts_with($ticker, $stable)) {
                return 'stablecoin';
            }
        }

        $fiats = ['usd', 'eur', 'gbp', 'jpy', 'aud', 'cad', 'chf', 'cny'];
        if (in_array($ticker, $fiats, true) || str_contains($name, 'fiat')) {
            return 'fiat';
        }

        return 'crypto';
    }
}
