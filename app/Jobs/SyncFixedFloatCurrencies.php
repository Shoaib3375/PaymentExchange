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
 * Fetches the FixedFloat currency catalogue via the provider adapter
 * and creates any missing currencies in the local `currencies` table.
 *
 * Architecture: delegates to FixedFloatProvider::getCurrencies() —
 * HMAC signing and HTTP are isolated inside the adapter.
 *
 * Rules:
 *   - Never overwrites existing currency records.
 *   - Inserts missing currencies with safe defaults.
 *   - Gracefully handles API failures — logs and continues.
 *   - FIXEDFLOAT_ENABLED must be true and both credentials configured.
 */
class SyncFixedFloatCurrencies implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 60;

    public function handle(): void
    {
        if (! config('providers.fixedfloat.enabled', false)) {
            Log::warning('SyncFixedFloatCurrencies: FIXEDFLOAT_ENABLED is false — skipping.');
            return;
        }

        if (empty(config('providers.fixedfloat.api_key', '')) ||
            empty(config('providers.fixedfloat.api_secret', ''))) {
            Log::warning('SyncFixedFloatCurrencies: FIXEDFLOAT_API_KEY or FIXEDFLOAT_API_SECRET not configured — skipping.');
            return;
        }

        try {
            /** @var ProviderAdapterFactory $factory */
            $factory    = app(ProviderAdapterFactory::class);
            $adapter    = $factory->make('fixedfloat');
            $currencies = $adapter->getCurrencies();
        } catch (ProviderException $e) {
            Log::warning("SyncFixedFloatCurrencies: provider error — {$e->getMessage()}");
            return;
        } catch (\Throwable $e) {
            Log::warning("SyncFixedFloatCurrencies: unexpected error — {$e->getMessage()}");
            return;
        }

        if (empty($currencies)) {
            Log::warning('SyncFixedFloatCurrencies: empty currency list returned — skipping.');
            return;
        }

        $created = 0;
        $skipped = 0;

        foreach ($currencies as $c) {
            $ticker  = strtoupper(trim($c['ticker'] ?? ''));
            $network = strtoupper(trim($c['network'] ?? $ticker));
            $name    = trim($c['name'] ?? $ticker);
            $enabled = (bool) ($c['enabled'] ?? true);

            if (empty($ticker) || ! $enabled) {
                $skipped++;
                continue;
            }

            // Build internal code: TICKER-NETWORK when network differs from ticker,
            // bare TICKER for native assets where ticker == network (BTC, ETH, etc.)
            $internalCode = ($network && strtoupper($network) !== strtoupper($ticker))
                ? "{$ticker}-{$network}"
                : $ticker;

            $internalCode = substr($internalCode, 0, 30);

            if (Currency::where('code', $internalCode)->exists()) {
                $skipped++;
                continue;
            }

            $type = $this->resolveType($ticker);

            Currency::create([
                'code'                      => $internalCode,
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
                'instruction'               => 'Sourced from FixedFloat',
            ]);

            $created++;
        }

        Log::info("SyncFixedFloatCurrencies: created={$created} skipped={$skipped} total=" . count($currencies));
    }

    private function resolveType(string $ticker): string
    {
        $stables = ['USDT', 'USDC', 'BUSD', 'DAI', 'TUSD', 'USDP', 'GUSD', 'FDUSD', 'USDD', 'FRAX', 'LUSD'];
        foreach ($stables as $s) {
            if (str_starts_with(strtoupper($ticker), $s)) {
                return 'stablecoin';
            }
        }

        $fiats = ['USD', 'EUR', 'GBP', 'JPY', 'AUD', 'CAD', 'CHF', 'CNY'];
        if (in_array(strtoupper($ticker), $fiats, true)) {
            return 'fiat';
        }

        return 'crypto';
    }
}
