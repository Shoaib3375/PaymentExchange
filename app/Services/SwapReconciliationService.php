<?php

namespace App\Services;

use App\Models\BlockchainDeposit;
use App\Models\BlockchainPayout;
use App\Models\Order;
use App\Models\ProviderExecution;
use App\Models\ReconciliationCase;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationRun;
use Illuminate\Support\Facades\Log;

/**
 * SwapReconciliationService — M12 swap-specific reconciliation scopes.
 *
 * Runs four scopes that compare internal DB ↔ provider ↔ blockchain
 * specifically for swap/exchange orders:
 *
 *   1. payout_missing            — orders in settlement_pending/payout_pending
 *                                  with no blockchain_payout record or a failed one
 *   2. provider_status_mismatch  — orders where our internal status disagrees
 *                                  with the last-known provider execution status
 *   3. deposit_mismatch          — orders with blockchain_deposits in underpaid/
 *                                  overpaid/mismatch status
 *   4. settlement_pending_too_long — orders stuck in settlement_pending or
 *                                    payout_pending beyond the configured threshold
 *
 * Design rules (M12 spec):
 *   - IDEMPOTENT: ReconciliationCase::openOrCreate() prevents duplicate cases.
 *     Running this service twice for the same order/scope never creates two open cases.
 *   - NEVER automatically switch provider, issue refunds, or mark orders complete.
 *   - Never automatically mark COMPLETED — only VerifyPayout can do that.
 *   - All findings are stored as ReconciliationCase rows AND ReconciliationItems
 *     within a ReconciliationRun for the full audit trail.
 *   - Critical severity cases trigger Log::critical().
 */
class SwapReconciliationService
{
    // ── Configuration ─────────────────────────────────────────────────────────

    /** How long (minutes) before a settlement_pending order is flagged. */
    private const SETTLEMENT_STALE_MINUTES = 30;

    /** How long (minutes) before a payout_pending order is flagged. */
    private const PAYOUT_STALE_MINUTES = 15;

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Run all four swap reconciliation scopes and return a summary.
     *
     * Creates a ReconciliationRun per scope for audit trail.
     */
    public function runAll(): array
    {
        $scopes    = ['payout_missing', 'provider_status_mismatch', 'deposit_mismatch', 'settlement_pending_too_long'];
        $runs      = [];
        $totalBreaks = 0;
        $today     = now()->toDateString();

        foreach ($scopes as $scope) {
            $run = $this->createRun($scope, $today);

            try {
                match ($scope) {
                    'payout_missing'             => $this->reconcilePayoutMissing($run),
                    'provider_status_mismatch'   => $this->reconcileProviderStatusMismatch($run),
                    'deposit_mismatch'           => $this->reconcileDepositMismatch($run),
                    'settlement_pending_too_long'=> $this->reconcileSettlementPendingTooLong($run),
                };
            } catch (\Throwable $e) {
                $run->markFailed($e->getMessage());
                Log::error("SwapReconciliationService scope [{$scope}] failed: {$e->getMessage()}");
                $runs[] = $run->fresh();
                continue;
            }

            $runs[]       = $run->fresh();
            $totalBreaks += $run->fresh()->total_breaks;
        }

        Log::info("SwapReconciliationService: completed. total_breaks={$totalBreaks}");

        return ['runs' => $runs, 'total_breaks' => $totalBreaks];
    }

    /**
     * Run a single swap reconciliation scope.
     */
    public function runScope(string $scope): ReconciliationRun
    {
        $run = $this->createRun($scope, now()->toDateString());

        try {
            match ($scope) {
                'payout_missing'              => $this->reconcilePayoutMissing($run),
                'provider_status_mismatch'    => $this->reconcileProviderStatusMismatch($run),
                'deposit_mismatch'            => $this->reconcileDepositMismatch($run),
                'settlement_pending_too_long' => $this->reconcileSettlementPendingTooLong($run),
                default => throw new \InvalidArgumentException("Unknown swap reconciliation scope: {$scope}"),
            };
        } catch (\Throwable $e) {
            $run->markFailed($e->getMessage());
            Log::error("SwapReconciliationService scope [{$scope}] failed: {$e->getMessage()}");
        }

        return $run->fresh();
    }

    // ── Scope 1: Payout missing ───────────────────────────────────────────────

    /**
     * Find orders in settlement_pending / payout_pending that:
     *   (a) have no BlockchainPayout record, OR
     *   (b) have a BlockchainPayout in a failed state (mismatch, amount_low, failed)
     *
     * These orders cannot complete without manual or automated resolution.
     */
    private function reconcilePayoutMissing(ReconciliationRun $run): void
    {
        $checked = $breaks = $matched = 0;

        // Orders that should have a payout but might not
        $orders = Order::whereIn('status', ['settlement_pending', 'payout_pending', 'payout_verified'])
            ->whereNotNull('provider_execution_id')
            ->with(['buyCurrency', 'buyNetwork', 'providerExecution'])
            ->get();

        foreach ($orders as $order) {
            $checked++;

            $payout = BlockchainPayout::where('order_id', $order->id)->first();

            // Case A: No payout record at all after being in settlement_pending > 10 min
            if (! $payout) {
                $ageMinutes = $order->updated_at->diffInMinutes(now());
                if ($ageMinutes < 10) {
                    $matched++; // Too early to flag — VerifyPayout may still be in queue
                    continue;
                }

                $breaks++;
                $this->createCase($run, $order, ReconciliationCase::TYPE_PAYOUT_MISSING, [
                    'severity'       => 'high',
                    'expected_state' => 'payout record exists',
                    'actual_state'   => 'no blockchain_payout record',
                    'description'    => "Order {$order->uuid} has been in {$order->status} for {$ageMinutes}m but has no blockchain_payout record.",
                    'metadata'       => ['age_minutes' => $ageMinutes, 'order_status' => $order->status],
                ]);
                continue;
            }

            // Case B: Payout record exists but is in a failed state
            if ($payout->requiresReconciliation()) {
                $breaks++;

                $caseType = match ($payout->status) {
                    'mismatch'   => ReconciliationCase::TYPE_PAYOUT_ADDRESS_MISMATCH,
                    'amount_low' => ReconciliationCase::TYPE_PAYOUT_AMOUNT_MISMATCH,
                    default      => ReconciliationCase::TYPE_PAYOUT_MISSING,
                };

                $this->createCase($run, $order, $caseType, [
                    'severity'       => 'critical',
                    'expected_state' => 'payout verified',
                    'actual_state'   => "payout status: {$payout->status}",
                    'description'    => "Order {$order->uuid} payout verification failed. Payout status: {$payout->status}. Notes: {$payout->verification_notes}",
                    'metadata'       => [
                        'payout_id'          => $payout->id,
                        'payout_status'      => $payout->status,
                        'tx_hash'            => $payout->tx_hash,
                        'received_amount'    => $payout->received_amount,
                        'expected_amount'    => $payout->expected_amount,
                        'payout_address'     => $payout->payout_address,
                        'expected_address'   => $payout->expected_address,
                        'verification_notes' => $payout->verification_notes,
                    ],
                ]);
                continue;
            }

            $matched++;
        }

        $run->markCompleted($checked, $matched, $breaks);
        Log::info("SwapReconciliationService payout_missing: checked={$checked} matched={$matched} breaks={$breaks}");
    }

    // ── Scope 2: Provider status mismatch ─────────────────────────────────────

    /**
     * Find orders where our internal status is inconsistent with the last
     * known provider execution status.
     *
     * Example breaks:
     *   - Order is 'provider_execution_pending' but ProviderExecution is 'completed'
     *   - Order is 'settlement_pending' but ProviderExecution is 'failed'
     *   - Order is 'completed' but ProviderExecution is 'failed'
     */
    private function reconcileProviderStatusMismatch(ReconciliationRun $run): void
    {
        $checked = $breaks = $matched = 0;

        // Only check orders that have an active execution
        $executions = ProviderExecution::whereNotIn('status', ['completed', 'cancelled'])
            ->with('order')
            ->get();

        foreach ($executions as $execution) {
            $order = $execution->order;
            if (! $order) continue;
            $checked++;

            // Skip terminal orders — mismatches on terminal orders need manual review,
            // not automated reconciliation
            if ($order->isTerminal()) {
                $matched++;
                continue;
            }

            $conflict = $this->detectStatusConflict($order->status, $execution->status);

            if ($conflict === null) {
                $matched++;
                continue;
            }

            $breaks++;
            $this->createCase($run, $order, ReconciliationCase::TYPE_PROVIDER_STATUS_MISMATCH, [
                'severity'       => $conflict['severity'],
                'expected_state' => $conflict['expected'],
                'actual_state'   => $conflict['actual'],
                'description'    => "Order {$order->uuid} status mismatch: internal={$order->status} provider_execution={$execution->status}. {$conflict['description']}",
                'metadata'       => [
                    'order_status'     => $order->status,
                    'execution_status' => $execution->status,
                    'execution_id'     => $execution->provider_execution_id,
                ],
            ]);
        }

        $run->markCompleted($checked, $matched, $breaks);
        Log::info("SwapReconciliationService provider_status_mismatch: checked={$checked} matched={$matched} breaks={$breaks}");
    }

    // ── Scope 3: Deposit mismatch ─────────────────────────────────────────────

    /**
     * Find orders with blockchain_deposits in underpaid/overpaid/mismatch
     * status that haven't been reconciled yet.
     */
    private function reconcileDepositMismatch(ReconciliationRun $run): void
    {
        $checked = $breaks = $matched = 0;

        $deposits = BlockchainDeposit::whereIn('status', ['underpaid', 'overpaid', 'mismatch'])
            ->with('order')
            ->get();

        foreach ($deposits as $deposit) {
            $order = $deposit->order;
            if (! $order) continue;
            $checked++;

            // Skip if already in amount_mismatch — it's already flagged
            if ($order->isAmountMismatch() || $order->isReconciliationRequired() || $order->isTerminal()) {
                $matched++;
                continue;
            }

            $breaks++;
            $severity = $deposit->status === 'overpaid' ? 'medium' : 'high';

            $this->createCase($run, $order, ReconciliationCase::TYPE_DEPOSIT_MISMATCH, [
                'severity'       => $severity,
                'expected_state' => "deposit {$deposit->expected_amount} {$deposit->currency_code}",
                'actual_state'   => "{$deposit->status}: received {$deposit->received_amount} {$deposit->currency_code}",
                'description'    => "Order {$order->uuid} deposit mismatch: expected={$deposit->expected_amount} received={$deposit->received_amount} diff={$deposit->amount_difference} status={$deposit->status}",
                'metadata'       => [
                    'deposit_id'       => $deposit->id,
                    'deposit_status'   => $deposit->status,
                    'tx_hash'          => $deposit->tx_hash,
                    'received_amount'  => $deposit->received_amount,
                    'expected_amount'  => $deposit->expected_amount,
                    'amount_difference'=> $deposit->amount_difference,
                    'network'          => $deposit->network_identifier,
                ],
            ]);
        }

        $run->markCompleted($checked, $matched, $breaks);
        Log::info("SwapReconciliationService deposit_mismatch: checked={$checked} matched={$matched} breaks={$breaks}");
    }

    // ── Scope 4: Settlement pending too long ──────────────────────────────────

    /**
     * Find orders stuck in settlement_pending or payout_pending beyond
     * the configured time thresholds.
     *
     * These indicate VerifyPayout is stuck, provider is slow, or something
     * failed silently.
     */
    private function reconcileSettlementPendingTooLong(ReconciliationRun $run): void
    {
        $checked = $breaks = $matched = 0;

        $settlementThreshold = now()->subMinutes(self::SETTLEMENT_STALE_MINUTES);
        $payoutThreshold     = now()->subMinutes(self::PAYOUT_STALE_MINUTES);

        $staleOrders = Order::where(function ($q) use ($settlementThreshold, $payoutThreshold) {
            $q->where(function ($q2) use ($settlementThreshold) {
                $q2->where('status', 'settlement_pending')
                   ->where('updated_at', '<', $settlementThreshold);
            })->orWhere(function ($q2) use ($payoutThreshold) {
                $q2->where('status', 'payout_pending')
                   ->where('updated_at', '<', $payoutThreshold);
            });
        })->whereNotIn('status', Order::TERMINAL_STATUSES)->get();

        foreach ($staleOrders as $order) {
            $checked++;
            $ageMinutes = $order->updated_at->diffInMinutes(now());

            $breaks++;
            $severity = $ageMinutes > 60 ? 'critical' : 'high';

            $this->createCase($run, $order, ReconciliationCase::TYPE_SETTLEMENT_PENDING_TOO_LONG, [
                'severity'       => $severity,
                'expected_state' => 'payout_verified or completed',
                'actual_state'   => "{$order->status} for {$ageMinutes} minutes",
                'description'    => "Order {$order->uuid} has been in {$order->status} for {$ageMinutes} minutes (threshold: " .
                    ($order->status === 'settlement_pending' ? self::SETTLEMENT_STALE_MINUTES : self::PAYOUT_STALE_MINUTES) . " min).",
                'metadata'       => [
                    'order_status' => $order->status,
                    'age_minutes'  => $ageMinutes,
                    'updated_at'   => $order->updated_at->toIso8601String(),
                    'settlement_txid' => $order->settlement_txid,
                ],
            ]);

            if ($severity === 'critical') {
                Log::critical("SwapReconciliationService: order {$order->uuid} stuck in {$order->status} for {$ageMinutes}m");
            }
        }

        $run->markCompleted($checked, $matched, $breaks);
        Log::info("SwapReconciliationService settlement_pending_too_long: checked={$checked} breaks={$breaks}");
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Detect a meaningful conflict between order status and execution status.
     * Returns null when there is no conflict (normal progression).
     */
    private function detectStatusConflict(string $orderStatus, string $executionStatus): ?array
    {
        // Completed execution but order is stuck in earlier states
        if ($executionStatus === 'completed' && in_array($orderStatus, ['provider_execution_pending', 'deposit_confirmed'], true)) {
            return [
                'severity'    => 'high',
                'expected'    => 'provider_executed or later',
                'actual'      => $orderStatus,
                'description' => 'ProviderExecution is completed but order has not advanced.',
            ];
        }

        // Execution failed but order is not in a failure or reconciliation state
        if ($executionStatus === 'failed' && ! in_array($orderStatus, [
            'failed', 'reconciliation_required', 'refund_pending', 'refunded',
            'provider_hold', 'cancelled',
        ], true)) {
            return [
                'severity'    => 'critical',
                'expected'    => 'failed or reconciliation_required',
                'actual'      => $orderStatus,
                'description' => 'ProviderExecution has failed but order is still in an active state.',
            ];
        }

        // Settlement pending execution but order is still in pre-settlement state
        if ($executionStatus === 'settlement_pending' && in_array($orderStatus, ['provider_execution_pending', 'deposit_confirmed'], true)) {
            return [
                'severity'    => 'medium',
                'expected'    => 'settlement_pending or later',
                'actual'      => $orderStatus,
                'description' => 'ProviderExecution is in settlement_pending but order status has not caught up.',
            ];
        }

        return null;
    }

    /**
     * Create a ReconciliationCase (idempotent) AND a ReconciliationItem within the run.
     */
    private function createCase(
        ReconciliationRun $run,
        Order $order,
        string $caseType,
        array $attributes,
    ): void {
        $execution = ProviderExecution::where('order_id', $order->id)->first();

        // Idempotent case creation
        ['case' => $case, 'created' => $created] = ReconciliationCase::openOrCreate(
            $order->id,
            $caseType,
            array_merge([
                'provider_identifier'     => $order->quote?->selected_provider_identifier
                    ?? $execution?->provider?->identifier,
                'provider_transaction_id' => $order->provider_execution_id,
            ], $attributes),
        );

        if (! $created) {
            Log::debug("SwapReconciliationService: case already exists for order #{$order->id} type={$caseType}");
        }

        // Always create a ReconciliationItem in the run (audit trail per run)
        ReconciliationItem::create([
            'reconciliation_run_id' => $run->id,
            'reference_type'        => 'order',
            'reference_id'          => $order->id,
            'break_type'            => $this->caseTypeToBreakType($caseType),
            'status'                => 'investigation',
            'expected_value'        => $attributes['expected_state'] ?? null,
            'actual_value'          => $attributes['actual_state']   ?? null,
            'difference'            => null,
            'description'           => $attributes['description']    ?? "Swap reconciliation case #{$case->id}",
        ]);

        // Escalate to critical log for critical severity cases
        if (($attributes['severity'] ?? 'medium') === 'critical') {
            Log::critical(
                "SwapReconciliationService: CRITICAL case for order {$order->uuid} type={$caseType} — " .
                ($attributes['description'] ?? '')
            );
        }
    }

    /**
     * Map ReconciliationCase type to ReconciliationItem break_type enum.
     */
    private function caseTypeToBreakType(string $caseType): string
    {
        return match ($caseType) {
            ReconciliationCase::TYPE_PAYOUT_MISSING,
            ReconciliationCase::TYPE_PAYOUT_AMOUNT_MISMATCH,
            ReconciliationCase::TYPE_PAYOUT_ADDRESS_MISMATCH,
            ReconciliationCase::TYPE_PAYOUT_NETWORK_MISMATCH => 'settlement_missing',

            ReconciliationCase::TYPE_DEPOSIT_MISMATCH,
            ReconciliationCase::TYPE_DUPLICATE_DEPOSIT       => 'amount_mismatch',

            ReconciliationCase::TYPE_PROVIDER_STATUS_MISMATCH,
            ReconciliationCase::TYPE_UNKNOWN_PROVIDER_STATE  => 'provider_timing',

            ReconciliationCase::TYPE_SETTLEMENT_PENDING_TOO_LONG => 'settlement_missing',

            default => 'missing_transaction',
        };
    }

    private function createRun(string $scope, string $date): ReconciliationRun
    {
        return ReconciliationRun::create([
            'period_date' => $date,
            'scope'       => $scope,
            'status'      => 'running',
            'started_at'  => now(),
        ]);
    }
}
