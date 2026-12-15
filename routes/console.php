<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Jobs\SyncExchangeRates;
use App\Jobs\ExpireGuestAccount;
use App\Jobs\ExpireQuotes;
use App\Jobs\ReconcileWalletBalances;
use App\Jobs\SyncChangeNowCurrencies;
use App\Jobs\SyncExchangePairs;
use App\Jobs\SyncProviderStatuses;
use App\Jobs\RunSwapReconciliation;
use App\Jobs\DetectStuckSwaps;
use App\Jobs\Blockchain\ScanPendingBlockchainDeposits;
use App\Jobs\Blockchain\ReconcileBlockchainDeposits;
use Illuminate\Support\Facades\Http;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new SyncExchangeRates)->everyFiveMinutes()->withoutOverlapping(5);

// Prune exchange_rate_history — keep only last 48 hours to prevent table bloat
Schedule::call(function () {
    \Illuminate\Support\Facades\DB::table('exchange_rate_history')
        ->where('recorded_at', '<', now()->subHours(48))
        ->delete();
})->daily()->name('prune-exchange-rate-history')->withoutOverlapping();
Schedule::job(new ExpireGuestAccount)->hourly();
Schedule::job(new ExpireQuotes)->everyMinute();
Schedule::job(new ReconcileWalletBalances)->dailyAt('00:00')->withoutOverlapping(300);

// Sync ChangeNOW currency catalogue every 6 hours
Schedule::job(new SyncChangeNowCurrencies)->everySixHours();

// FixedFloat currency catalogue sync is intentionally not scheduled: FixedFloat is used for
// quotes/swaps on existing currencies only, and its catalogue adds duplicate network variants.
// Run it by hand if ever needed: php artisan fixedfloat:sync-currencies

// Probe provider pair availability daily at 03:00 (low-traffic window)
// withoutOverlapping(70) — job can run up to 70 min; prevents double-dispatch on container restart
Schedule::job(new SyncExchangePairs)->dailyAt('03:00')->withoutOverlapping(70);

// M10 — Poll active orders against provider APIs every minute.
// Handles provider_hold, reconciliation_required, and payout-pending detection.
Schedule::job(new SyncProviderStatuses)->everyMinute()->withoutOverlapping(5)->then(function () {
    // Ping healthchecks.io dead-man's switch — if this stops firing, we get alerted
    $url = env('HEALTHCHECKS_SYNC_PROVIDER_URL');
    if ($url) {
        rescue(fn() => Http::timeout(5)->get($url), report: false);
    }
});

// M12 — Run swap reconciliation every 5 minutes.
// Detects payout missing, status mismatch, deposit mismatch, stale settlement.
Schedule::job(new RunSwapReconciliation)->everyFiveMinutes()->withoutOverlapping(4);

// Observability — detect swaps stuck past state-specific time thresholds
Schedule::job(new DetectStuckSwaps)->everyFiveMinutes()->withoutOverlapping(2);

// ── Blockchain deposit scanner (Tatum) ────────────────────────────────────────
// M_BLOCKCHAIN: Subscribe new deposit addresses + bootstrap poll every 2 minutes.
// Catches deposits that arrive before or instead of Tatum webhooks.
Schedule::job(new ScanPendingBlockchainDeposits)
    ->everyTwoMinutes()
    ->withoutOverlapping(3)
    ->then(function () {
        $url = env('HEALTHCHECKS_SCAN_DEPOSITS_URL');
        if ($url) {
            rescue(fn() => Http::timeout(5)->get($url), report: false);
        }
    });

// M_BLOCKCHAIN: Deep reconciliation every 10 minutes.
// Recovers missed webhooks, checks stuck orders, guards against chain reorgs.
Schedule::job(new ReconcileBlockchainDeposits)
    ->everyTenMinutes()
    ->withoutOverlapping(9);

// M15 — Publish pending outbox events to RabbitMQ every minute.
// withoutOverlapping(1) prevents concurrent runs if publish takes > 1 minute.
Schedule::command('app:publish-outbox-events')
    ->everyMinute()
    ->withoutOverlapping(1)
    ->runInBackground();

// FE-M07 — fintech:replay-outbox is intentionally NOT scheduled.
// It requires explicit operator invocation only (dry-run by default; --confirm to replay).

// FE-M07 §5 — Outbox health check every 5 minutes (read-only; exits 1 on threshold breach).
// withoutOverlapping(4) prevents pile-up if DB is slow.
Schedule::command('fintech:outbox-status')
    ->everyFiveMinutes()
    ->withoutOverlapping(4)
    ->runInBackground();

// FE-M07 §6 — Detect (and auto-reset) PUBLISHING rows stuck past staleness threshold.
// Runs every 5 minutes; resets stuck rows to PENDING so the relay picks them up.
// withoutOverlapping(4) prevents pile-up under slow DB conditions.
Schedule::command('fintech:detect-stuck-outbox')
    ->everyFiveMinutes()
    ->withoutOverlapping(4)
    ->runInBackground();

// FE-M04 — Expire wallet holds whose expires_at has passed.
// Shadow-only: the command itself guards on fintech.wallet.holds_enabled.
// --allow-skip (Phase 2B-2, fix 4): the command exits 3 SKIPPED while holds are off; the scheduler
// runs it on purpose with holds off, so the skip keeps exit 0 here (OD-B2-9).
// withoutOverlapping(10) prevents overlap if the hold set is large.
Schedule::command('fintech:expire-holds --allow-skip')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->runInBackground();

// FE-M05 — Recover stale RUNNING workflows every 10 minutes.
// Shadow-only: the command is a no-op when there are no stale rows.
// withoutOverlapping(9) prevents a second recovery run before the first finishes.
Schedule::command('fintech:recover-workflows')
    ->everyTenMinutes()
    ->withoutOverlapping(9)
    ->runInBackground();

// FE-M08 — Daily full reconciliation run (shadow-only; command guards on feature flag).
// Runs at 01:00 to avoid overlap with the midnight wallet balance job.
Schedule::command('fintech:reconcile WALLET_BALANCE')
    ->dailyAt('01:00')
    ->withoutOverlapping(55)
    ->runInBackground();

// FE-M08 — Reconciliation status check every 5 minutes (read-only; always exits 0).
Schedule::command('fintech:reconciliation-status')
    ->everyFiveMinutes()
    ->withoutOverlapping(4)
    ->runInBackground();

// FE-M09b — Expire stale approval requests every 5 minutes.
// Shadow-only: the service is a no-op when there are no stale PENDING rows.
Schedule::command('fintech:expire-approval-requests')
    ->everyFiveMinutes()
    ->withoutOverlapping(4)
    ->runInBackground();


// Guest manual review SLA: lists at-risk/breached cases and emits one guest_review.sla_breached outbox event
// per case and SLA type. Does nothing while GUEST_MANUAL_REVIEW_ENABLED is false. Never acts on a case.
Schedule::command('fintech:guest-manual-review-sla --emit-breaches')
    ->everyFiveMinutes()
    ->withoutOverlapping(4)
    ->runInBackground();
