<?php

namespace App\Console\Commands;

use App\Jobs\SyncFixedFloatCurrencies;
use App\Services\CacheService;
use Illuminate\Console\Command;

/**
 * Artisan command: php artisan fixedfloat:sync-currencies
 *
 * Fetches the FixedFloat currency catalogue and creates any missing currencies
 * in the local DB. Runs synchronously so output is visible immediately.
 *
 * Prerequisites:
 *   - FIXEDFLOAT_ENABLED=true in .env
 *   - FIXEDFLOAT_API_KEY=<your-api-key> in .env
 *   - FIXEDFLOAT_API_SECRET=<your-api-secret> in .env
 *   - A 'fixedfloat' row in liquidity_providers (seeded by LiquidityProviderSeeder)
 */
class SyncFixedFloatCurrenciesCommand extends Command
{
    protected $signature   = 'fixedfloat:sync-currencies';
    protected $description = 'Fetch FixedFloat currency catalogue and create any missing currencies in the local DB';

    public function handle(): int
    {
        $this->info('Syncing FixedFloat currencies…');

        if (! config('providers.fixedfloat.enabled', false)) {
            $this->warn('FIXEDFLOAT_ENABLED is false — set it to true in .env and try again.');
            return self::FAILURE;
        }

        if (empty(config('providers.fixedfloat.api_key', ''))) {
            $this->warn('FIXEDFLOAT_API_KEY is not set in .env — configure it and try again.');
            return self::FAILURE;
        }

        if (empty(config('providers.fixedfloat.api_secret', ''))) {
            $this->warn('FIXEDFLOAT_API_SECRET is not set in .env — configure it and try again.');
            return self::FAILURE;
        }

        $before = \App\Models\Currency::count();

        (new SyncFixedFloatCurrencies())->handle();

        $after = \App\Models\Currency::count();
        $added = $after - $before;

        $this->info("Done. Currencies before: {$before} → after: {$after} (+{$added} new)");

        if ($added > 0) {
            CacheService::flushCurrencies();
            $this->info('Currency cache flushed.');
        }

        return self::SUCCESS;
    }
}
