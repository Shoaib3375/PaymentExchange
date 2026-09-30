<?php

namespace App\Console\Commands;

use App\Jobs\SyncChangellyCurrencies;
use App\Services\CacheService;
use Illuminate\Console\Command;

/**
 * Artisan command: php artisan changelly:sync-currencies
 *
 * Fetches the Changelly currency catalogue and creates any missing currencies
 * in the local DB. Runs the job synchronously so output is visible immediately.
 *
 * Prerequisites:
 *   - CHANGELLY_ENABLED=true in .env
 *   - CHANGELLY_PRIVATE_KEY=<pkcs8-der-hex> in .env
 *   - A 'changelly' row in liquidity_providers (seeded by LiquidityProviderSeeder)
 */
class SyncChangellyCurrenciesCommand extends Command
{
    protected $signature   = 'changelly:sync-currencies';
    protected $description = 'Fetch Changelly currency catalogue and create any missing currencies in the local DB';

    public function handle(): int
    {
        $this->info('Syncing Changelly currencies…');

        if (! config('providers.changelly.enabled', false)) {
            $this->warn('CHANGELLY_ENABLED is false — set it to true in .env and try again.');
            return self::FAILURE;
        }

        if (empty(config('providers.changelly.private_key', ''))) {
            $this->warn('CHANGELLY_PRIVATE_KEY is not set in .env — configure it and try again.');
            return self::FAILURE;
        }

        $before = \App\Models\Currency::count();

        (new SyncChangellyCurrencies())->handle();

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
