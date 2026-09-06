<?php

namespace App\Console\Commands;

use App\Jobs\SyncExchangePairs;
use App\Models\ExchangePair;
use Illuminate\Console\Command;

class SyncExchangePairsCommand extends Command
{
    protected $signature   = 'pairs:sync {--featured : After sync, auto-feature the top 12 most popular available pairs}';
    protected $description = 'Probe all currency combos against providers and save supported exchange pairs';

    public function handle(): int
    {
        $this->info('Syncing exchange pairs…');
        $before = ExchangePair::where('is_available', true)->count();

        (new SyncExchangePairs())->handle(app(\App\Exchange\ProviderAdapterFactory::class));

        $after = ExchangePair::where('is_available', true)->count();
        $this->info("Done. Available pairs: {$before} → {$after}");

        if ($this->option('featured')) {
            // Auto-feature top 12 by popularity + availability
            ExchangePair::where('is_featured', true)->update(['is_featured' => false]);

            ExchangePair::available()
                ->orderByDesc('popularity_score')
                ->limit(12)
                ->update(['is_featured' => true]);

            $this->info('Auto-featured top 12 available pairs.');
        }

        return self::SUCCESS;
    }
}
