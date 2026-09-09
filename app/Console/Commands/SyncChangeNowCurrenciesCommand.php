<?php

namespace App\Console\Commands;

use App\Jobs\SyncChangeNowCurrencies;
use App\Services\CacheService;
use Illuminate\Console\Command;

class SyncChangeNowCurrenciesCommand extends Command
{
    protected $signature   = 'changenow:sync-currencies';
    protected $description = 'Fetch ChangeNOW currency catalogue and create any missing currencies in the local DB';

    public function handle(): int
    {
        $this->info('Syncing ChangeNOW currencies…');

        // Run synchronously (not via queue) so we can see output immediately
        $before = \App\Models\Currency::count();
        (new SyncChangeNowCurrencies())->handle();
        $after = \App\Models\Currency::count();

        $added = $after - $before;
        $this->info("Done. Currencies before: {$before} → after: {$after} (+{$added} new)");

        // Flush cache so new currencies appear immediately
        if ($added > 0) {
            CacheService::flushCurrencies();
            $this->info('Currency cache flushed.');
        }

        return self::SUCCESS;
    }
}
