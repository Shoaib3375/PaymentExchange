<?php

namespace App\Jobs;

use App\Services\QuoteService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Bulk-expire all quotes whose TTL has passed.
 *
 * Runs every minute via the scheduler so the maximum possible staleness
 * of a quote's database status is ~60 seconds (the application enforces
 * the hard TTL in QuoteService::acceptQuote() regardless).
 *
 * Note: the application ALWAYS checks expires_at in real time before
 * accepting a quote — this job only cleans up the status column so the
 * database reflects reality for queries and reporting.
 */
class ExpireQuotes implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct() {}

    public function handle(QuoteService $quoteService): void
    {
        $count = $quoteService->expireStaleQuotes();

        if ($count > 0) {
            Log::info("ExpireQuotes: marked {$count} stale quote(s) as expired.");
        }
    }
}
