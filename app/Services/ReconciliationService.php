<?php

namespace App\Services;

use App\Models\LedgerPosting;
use App\Models\Order;
use App\Models\ProviderExecution;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationRun;
use App\Models\Wallet;
use App\Models\WebhookEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
/**
 * ReconciliationService
 *
 * Runs five scopes of reconciliation per 14_reconciliation.md:
 *
 *   1. wallet_balance     — wallet.balance vs SUM(wallet_transactions.amount)
 *   2. ledger_invariant   — global SUM(debit) == SUM(credit) per currency
 *   3. order_ledger       — every completed order has a matching journal entry
 *   4. provider_exposure  — unsettled orders vs stuck provider executions
 *   5. webhook_events     — failed or stuck webhook events older than threshold
 *
 * All breaks are persisted as ReconciliationItem rows and logged.
 * Critical breaks trigger a Log::critical() which your monitoring/alerting
 * stack should wire to Slack / PagerDuty / email.
 *
 * Rules (14_reconciliation.md):
 *   - No blind top-ups: findings are reported; no automatic financial action is taken.
 *   - Each run creates a ReconciliationRun row first; on error it is marked failed.
 */
class ReconciliationService
{
    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Run all reconciliation scopes for a given date and return a summary.
     * Includes both the original 5 wallet/ledger scopes and the 4 new M12
     * swap-specific scopes.
     *
     * @return array{runs: ReconciliationRun[], total_breaks: int}
     */
    public function runAll(Carbon $date): array
    {
        $scopes = [
            // Original 5
            'wallet_balance',
            'ledger_invariant',
            'order_ledger',
            'provider_exposure',
            'webhook_events',
            // M12 swap-specific
            'payout_missing',
            'provider_status_mismatch',
            'deposit_mismatch',
            'settlement_pending_too_long',
        ];

        $runs        = [];
        $totalBreaks = 0;

        foreach ($scopes as $scope) {
            $run         = $this->runScope($scope, $date);
            $runs[]      = $run;
            $totalBreaks += $run->total_breaks;
        }

        // Alerting is handled by the calling job (ReconcileWalletBalances)
        // via OperatorAlert with deduplication. Do not Log::critical() here
        // as it bypasses dedup and sends raw Slack messages on every run.
        if ($totalBreaks > 0) {
            Log::warning("ReconciliationService: {$totalBreaks} break(s) found across all scopes for {$date->toDateString()}.");
        } else {
            Log::info("ReconciliationService: all scopes clean for {$date->toDateString()}.");
        }

        return ['runs' => $runs, 'total_breaks' => $totalBreaks];
    }

    /**
     * Run a single reconciliation scope.
     * Swap-specific scopes are delegated to SwapReconciliationService.
     */
    public function runScope(string $scope, Carbon $date): ReconciliationRun
    {
        // M12 swap-specific scopes — delegate to SwapReconciliationService
        $swapScopes = ['payout_missing', 'provider_status_mismatch', 'deposit_mismatch', 'settlement_pending_too_long'];
        if (in_array($scope, $swapScopes, true)) {
            return app(SwapReconciliationService::class)->runScope($scope);
        }

        $run = ReconciliationRun::create([
            'period_date' => $date->toDateString(),
            'scope'       => $scope,
            'status'      => 'running',
            'started_at'  => now(),
        ]);

        try {
            match ($scope) {
                'wallet_balance'    => $this->reconcileWalletBalances($run),
                'ledger_invariant'  => $this->reconcileLedgerInvariant($run),
                'order_ledger'      => $this->reconcileOrderLedger($run, $date),
                'provider_exposure' => $this->reconcileProviderExposure($run),
                'webhook_events'    => $this->reconcileWebhookEvents($run),
                default             => throw new \InvalidArgumentException("Unknown scope: {$scope}"),
            };
        } catch (\Throwable $e) {
            $run->markFailed($e->getMessage());
            Log::error("ReconciliationService scope [{$scope}] failed: {$e->getMessage()}");
        }

        return $run->fresh();
    }

    // ── Scope 1: Wallet balance vs transaction sum ────────────────────────────

    private function reconcileWalletBalances(ReconciliationRun $run): void
    {
        $checked = $matched = $breaks = 0;

        Wallet::with('currency')->chunk(200, function ($wallets) use ($run, &$checked, &$matched, &$breaks) {
            foreach ($wallets as $wallet) {
                $checked++;

                $txSum   = (string) $wallet->transactions()->sum('amount');
                $balance = (string) $wallet->balance;

                if (bccomp($balance, $txSum, 8) === 0) {
                    $matched++;
                    continue;
                }

                $breaks++;
                $diff = bcsub($balance, $txSum, 8);

                ReconciliationItem::create([
                    'reconciliation_run_id' => $run->id,
                    'reference_type'        => 'wallet',
                    'reference_id'          => $wallet->id,
                    'break_type'            => 'wallet_drift',
                    'status'                => 'investigation',
                    'expected_value'        => $txSum,
                    'actual_value'          => $balance,
                    'difference'            => $diff,
                    'description'           => "Wallet {$wallet->id} (user {$wallet->user_id}, {$wallet->currency?->code}): balance={$balance} txSum={$txSum} diff={$diff}",
                ]);

                Log::critical("ReconciliationService: wallet_drift wallet_id={$wallet->id} user_id={$wallet->user_id} diff={$diff}");
            }
        });

        $run->markCompleted($checked, $matched, $breaks);
        Log::info("ReconciliationService wallet_balance: checked={$checked} matched={$matched} breaks={$breaks}");
    }

    // ── Scope 2: Global ledger invariant (debit == credit per currency) ───────

    private function reconcileLedgerInvariant(ReconciliationRun $run): void
    {
        $rows = LedgerPosting::query()
            ->selectRaw('currency_id, SUM(debit) as total_debit, SUM(credit) as total_credit')
            ->groupBy('currency_id')
            ->get();

        $checked = $matched = $breaks = 0;

        foreach ($rows as $row) {
            $checked++;
            $debit  = (string) ($row->total_debit  ?? '0');
            $credit = (string) ($row->total_credit ?? '0');

            if (bccomp($debit, $credit, 8) === 0) {
                $matched++;
                continue;
            }

            $breaks++;
            $diff = bcsub($debit, $credit, 8);

            ReconciliationItem::create([
                'reconciliation_run_id' => $run->id,
                'reference_type'        => 'currency',
                'reference_id'          => $row->currency_id,
                'break_type'            => 'amount_mismatch',
                'status'                => 'investigation',
                'expected_value'        => $credit,
                'actual_value'          => $debit,
                'difference'            => $diff,
                'description'           => "Ledger invariant BROKEN currency_id={$row->currency_id}: debit={$debit} credit={$credit} diff={$diff}",
            ]);

            Log::critical("ReconciliationService: LEDGER_INVARIANT_BROKEN currency_id={$row->currency_id} debit={$debit} credit={$credit} diff={$diff}");
        }

        $run->markCompleted($checked, $matched, $breaks);
        Log::info("ReconciliationService ledger_invariant: checked={$checked} matched={$matched} breaks={$breaks}");
    }

    // ── Scope 3: Completed orders have journal entries ────────────────────────

    private function reconcileOrderLedger(ReconciliationRun $run, Carbon $date): void
    {
        // Check orders completed in the last 7 days (rolling window) so breaks
        // from previous days aren't silently missed by single-date runs.
        $orders = Order::where('status', 'completed')
            ->whereBetween('completed_at', [$date->copy()->subDays(7)->startOfDay(), $date->copy()->endOfDay()])
            ->get();

        $checked = $matched = $breaks = 0;

        foreach ($orders as $order) {
            $checked++;

            // A completed order must have at least two journal entries
            // (sell leg + buy leg)
            $entryCount = DB::table('journal_entries')
                ->where('reference_type', 'order')
                ->where('reference_id', $order->id)
                ->count();

            if ($entryCount >= 2) {
                $matched++;
                continue;
            }

            $breaks++;

            ReconciliationItem::create([
                'reconciliation_run_id' => $run->id,
                'reference_type'        => 'order',
                'reference_id'          => $order->id,
                'break_type'            => 'ledger_posting_missing',
                'status'                => 'investigation',
                'expected_value'        => '2',
                'actual_value'          => (string) $entryCount,
                'difference'            => null,
                'description'           => "Order {$order->uuid} is completed but has only {$entryCount} journal entry(ies) (expected ≥2).",
            ]);

            Log::error("ReconciliationService: order {$order->uuid} completed with only {$entryCount} ledger entries.");
        }

        $run->markCompleted($checked, $matched, $breaks);
        Log::info("ReconciliationService order_ledger: checked={$checked} matched={$matched} breaks={$breaks}");
    }

    // ── Scope 4: Provider exposure — stuck executions ─────────────────────────

    private function reconcileProviderExposure(ReconciliationRun $run): void
    {
        // Flag executions that have been 'pending' for more than 2 hours
        $threshold = now()->subHours(2);

        $stuckExecutions = ProviderExecution::where('status', 'pending')
            ->where('created_at', '<', $threshold)
            ->with(['order', 'provider'])
            ->get();

        $checked = count($stuckExecutions);
        $breaks  = 0;
        $matched = 0;

        foreach ($stuckExecutions as $execution) {
            $breaks++;

            ReconciliationItem::create([
                'reconciliation_run_id' => $run->id,
                'reference_type'        => 'provider_execution',
                'reference_id'          => $execution->id,
                'break_type'            => 'settlement_missing',
                'status'                => 'investigation',
                'expected_value'        => 'executed',
                'actual_value'          => $execution->status,
                'difference'            => null,
                'description'           => "ProviderExecution {$execution->provider_execution_id} for order {$execution->order?->uuid} has been pending for >2h (provider: {$execution->provider?->identifier}).",
            ]);

            Log::error("ReconciliationService: stuck execution {$execution->provider_execution_id} provider={$execution->provider?->identifier}");
        }

        // Also flag orders stuck in provider_execution_pending > 2h
        $stuckOrders = Order::where('status', 'provider_execution_pending')
            ->where('updated_at', '<', $threshold)
            ->get();

        foreach ($stuckOrders as $order) {
            $breaks++;
            $checked++;

            ReconciliationItem::create([
                'reconciliation_run_id' => $run->id,
                'reference_type'        => 'order',
                'reference_id'          => $order->id,
                'break_type'            => 'settlement_missing',
                'status'                => 'investigation',
                'expected_value'        => 'provider_executed',
                'actual_value'          => $order->status,
                'difference'            => null,
                'description'           => "Order {$order->uuid} stuck in provider_execution_pending for >2h.",
            ]);

            Log::error("ReconciliationService: stuck order {$order->uuid} status=provider_execution_pending");
        }

        $run->markCompleted($checked, $matched, $breaks);
        Log::info("ReconciliationService provider_exposure: checked={$checked} breaks={$breaks}");
    }

    // ── Scope 5: Webhook events — failed or stuck ─────────────────────────────

    private function reconcileWebhookEvents(ReconciliationRun $run): void
    {
        // Failed webhooks older than 1 hour that haven't been retried enough
        $failedEvents = WebhookEvent::where('status', 'failed')
            ->where('updated_at', '<', now()->subHour())
            ->get();

        // Still 'received' (not yet processed) older than 30 minutes
        $stuckEvents = WebhookEvent::where('status', 'received')
            ->where('created_at', '<', now()->subMinutes(30))
            ->get();

        $checked = count($failedEvents) + count($stuckEvents);
        $breaks  = 0;

        foreach ($failedEvents as $event) {
            $breaks++;

            ReconciliationItem::create([
                'reconciliation_run_id' => $run->id,
                'reference_type'        => 'webhook_event',
                'reference_id'          => $event->id,
                'break_type'            => 'missing_transaction',
                'status'                => 'investigation',
                'expected_value'        => 'processed',
                'actual_value'          => 'failed',
                'difference'            => null,
                'description'           => "WebhookEvent #{$event->id} ({$event->event_type}) is in 'failed' status. Last error: {$event->last_error}",
            ]);
        }

        foreach ($stuckEvents as $event) {
            $breaks++;

            ReconciliationItem::create([
                'reconciliation_run_id' => $run->id,
                'reference_type'        => 'webhook_event',
                'reference_id'          => $event->id,
                'break_type'            => 'missing_transaction',
                'status'                => 'timing_difference',
                'expected_value'        => 'processed',
                'actual_value'          => 'received',
                'difference'            => null,
                'description'           => "WebhookEvent #{$event->id} ({$event->event_type}) has not been processed after 30 minutes.",
            ]);
        }

        if ($breaks > 0) {
            Log::warning("ReconciliationService webhook_events: {$breaks} failed/stuck event(s) found.");
        }

        $run->markCompleted($checked, $checked, 0, $breaks);
        Log::info("ReconciliationService webhook_events: checked={$checked} breaks={$breaks}");
    }
}
