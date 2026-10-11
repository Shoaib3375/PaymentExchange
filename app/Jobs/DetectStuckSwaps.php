<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\OperatorAlert;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Detects orders stuck in active states past configured time thresholds.
 *
 * Runs every 5 minutes via scheduler. Fires OperatorAlert::critical() for
 * each stuck order so the operator is notified via Slack + Sentry.
 *
 * Thresholds (configurable in .env):
 *   SWAP_ALERT_AWAITING_DEPOSIT_MINUTES   default 180  (3h)
 *   SWAP_ALERT_CONFIRMING_MINUTES         default 60   (1h)
 *   SWAP_ALERT_EXECUTING_MINUTES          default 45
 *   SWAP_ALERT_PAYOUT_PENDING_MINUTES     default 30
 *   SWAP_ALERT_SETTLEMENT_PENDING_MINUTES default 60   (1h)
 *   SWAP_ALERT_RECONCILIATION_MINUTES     default 120  (2h)
 *
 * Deduplication: each order+status combination is only alerted once per
 * ALERT_DEDUP_TTL_SECONDS (default 5 minutes) to prevent repeated Slack pings.
 */
class DetectStuckSwaps implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @var array<string, int> status => threshold in minutes */
    private function thresholds(): array
    {
        return [
            'awaiting_deposit'           => (int) env('SWAP_ALERT_AWAITING_DEPOSIT_MINUTES',   180),
            'deposit_detected'           => (int) env('SWAP_ALERT_CONFIRMING_MINUTES',          60),
            'deposit_confirmed'          => (int) env('SWAP_ALERT_CONFIRMING_MINUTES',          60),
            'provider_execution_pending' => (int) env('SWAP_ALERT_EXECUTING_MINUTES',           45),
            'provider_executed'          => (int) env('SWAP_ALERT_EXECUTING_MINUTES',           45),
            'settlement_pending'         => (int) env('SWAP_ALERT_SETTLEMENT_PENDING_MINUTES',  60),
            'payout_pending'             => (int) env('SWAP_ALERT_PAYOUT_PENDING_MINUTES',      30),
            'reconciliation_required'    => (int) env('SWAP_ALERT_RECONCILIATION_MINUTES',     120),
            'provider_hold'              => (int) env('SWAP_ALERT_RECONCILIATION_MINUTES',     120),
        ];
    }

    public function handle(OperatorAlert $alert): void
    {
        $found = 0;

        foreach ($this->thresholds() as $status => $minutes) {
            $cutoff = Carbon::now()->subMinutes($minutes);

            $stuck = Order::where('status', $status)
                ->where('updated_at', '<', $cutoff)
                ->select(['id', 'uuid', 'status', 'sell_amount', 'sell_currency_id',
                           'buy_currency_id', 'updated_at', 'created_at', 'user_id'])
                ->limit(20)   // cap per run — avoid huge payloads
                ->get();

            foreach ($stuck as $order) {
                $found++;
                // diffInMinutes with absolute=true always returns a positive value
                $minutesStuck = (int) $order->updated_at->diffInMinutes(Carbon::now(), true);

                $alert->critical('swap.stuck', [
                    'order_id'       => $order->uuid,
                    'status'         => $status,
                    'minutes_stuck'  => $minutesStuck,
                    'threshold_min'  => $minutes,
                    'user_id'        => $order->user_id,
                    // Deduplicate per order+status — only alert once per TTL window
                    // TTL is set to 4× the job interval (20 min) to avoid the
                    // race condition where the cache expires exactly when the job fires.
                    'fingerprint'    => "swap_stuck:{$order->uuid}:{$status}",
                    'dedup_ttl'      => 1200,  // 20 minutes
                ]);
            }
        }

        if ($found === 0) {
            Log::info('DetectStuckSwaps: no stuck orders found.');
        } else {
            Log::warning("DetectStuckSwaps: {$found} stuck order(s) alerted.");
        }
    }
}
