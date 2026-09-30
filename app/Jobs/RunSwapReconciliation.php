<?php

namespace App\Jobs;

use App\Services\SwapReconciliationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * RunSwapReconciliation — M12 scheduled reconciliation job.
 *
 * Runs all four swap-specific reconciliation scopes:
 *   1. payout_missing
 *   2. provider_status_mismatch
 *   3. deposit_mismatch
 *   4. settlement_pending_too_long
 *
 * Scheduled every 5 minutes via routes/console.php.
 * Uses withoutOverlapping(4) to prevent concurrent runs.
 *
 * tries=1 — no retry on failure. The next schedule tick will re-run.
 * timeout=300 — 5 minute max runtime (matches schedule interval).
 */
class RunSwapReconciliation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 300;

    public function handle(SwapReconciliationService $service): void
    {
        Log::info('RunSwapReconciliation: starting swap reconciliation run.');

        $result = $service->runAll();

        Log::info(sprintf(
            'RunSwapReconciliation: completed. total_breaks=%d runs=%d',
            $result['total_breaks'],
            count($result['runs']),
        ));
    }
}
