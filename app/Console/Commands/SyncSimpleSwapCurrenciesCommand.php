<?php

namespace App\Console\Commands;

use App\Jobs\SyncSimpleSwapCurrencies;
use Illuminate\Console\Command;

class SyncSimpleSwapCurrenciesCommand extends Command
{
    protected $signature   = 'simpleswap:sync-currencies';
    protected $description = 'Fetch SimpleSwap currency catalogue and create any missing currencies in the local DB';

    public function handle(): int
    {
        $this->info('Syncing SimpleSwap currencies…');

        $before = \App\Models\Currency::count();
        (new SyncSimpleSwapCurrencies())->handle();
        $after = \App\Models\Currency::count();

        $added = $after - $before;
        $this->info("Done. Currencies before: {$before} → after: {$after} (+" . $added . ' new)');

        return self::SUCCESS;
    }
}
