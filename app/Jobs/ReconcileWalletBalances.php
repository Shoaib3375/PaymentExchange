<?php

namespace App\Jobs;

use App\Services\ReconciliationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Daily reconciliation job — runs all scopes via ReconciliationService.
 *
 * Replaces the original stub that only checked wallet balance drift.
 * Now covers 5 scopes:
 *   wallet_balance | ledger_invariant | order_ledger |
 *   provider_exposure | webhook_events
 *
 * Scheduled daily at 00:00 (routes/console.php).
 * Can also be dispatched manually: ReconcileWalletBalances::dispatch()
 * or for a specific date: new ReconcileWalletBalances(Carbon::yesterday())
 *
 * Results are persisted in reconciliation_runs / reconciliation_items.
 * Critical breaks log at Log::critical() level — wire to your alerting stack.
 */
class ReconcileWalletBalances implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 300; // 5 minutes

    public function __construct(
        private readonly ?Carbon $date = null,
    ) {}

    public function handle(ReconciliationService $reconciliation): void
    {
        $date = $this->date ?? Carbon::yesterday();

        Log::info("ReconcileWalletBalances: starting full reconciliation for {$date->toDateString()}");

        try {
            $result = $reconciliation->runAll($date);

            $totalBreaks = $result['total_breaks'];
            $runCount    = count($result['runs']);

            Log::info("ReconcileWalletBalances: completed {$runCount} scope(s), {$totalBreaks} break(s) found.");

            if ($totalBreaks > 0) {
                Log::critical(
                    "ReconcileWalletBalances: {$totalBreaks} reconciliation break(s) require attention. " .
                    "Check reconciliation_runs and reconciliation_items tables."
                );
            }
        } catch (\Throwable $e) {
            Log::error("ReconcileWalletBalances: unhandled exception — {$e->getMessage()}");
            throw $e;
        }
    }
}
