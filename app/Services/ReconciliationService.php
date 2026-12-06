<?php

namespace App\Services;

use App\Exceptions\ReconciliationDisabledException;
use App\Models\LedgerPosting;
use App\Models\Order;
use App\Models\OutboxEvent;
use App\Models\ProviderExecution;
use App\Models\ReconciliationCase;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationRun;
use App\Models\Wallet;
use App\Models\WebhookEvent;
use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationMatcher;
use App\Services\Reconciliation\SeverityClassifier;
use App\Services\Reconciliation\SourceRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
    // ── FE-M08 Public API ─────────────────────────────────────────────────────

    /**
     * Run a named reconciliation type over a period.
     *
     * Guards: throws ReconciliationDisabledException when feature flag is off.
     * Creates a reconciliation_run row, fetches source records, persists snapshots,
     * runs the matcher, creates cases for discrepancies, emits outbox events.
     *
     * Transaction strategy:
     *   - Run creation: single transaction
     *   - Each snapshot: individual insert
     *   - Each case: individual insert
     *   - Run completion update: single transaction + outbox event in same tx
     *
     * @param  string      $type         e.g. 'WALLET_BALANCE', 'BLOCKCHAIN_DEPOSIT'
     * @param  Carbon      $periodFrom
     * @param  Carbon      $periodTo
     * @param  int|string  $initiatedBy  user_id (int) or 'system' (string)
     * @param  array       $options      ['dry_run' => bool, 'asset_codes' => string[]]
     */
    public function run(
        string $type,
        Carbon $periodFrom,
        Carbon $periodTo,
        int|string $initiatedBy,
        array $options = []
    ): ReconciliationRun {
        if (! config('fintech.reconciliation.enabled', false)) {
            throw new ReconciliationDisabledException();
        }

        // Create the run row (single small transaction)
        $run = DB::transaction(function () use ($type, $periodFrom, $periodTo, $initiatedBy) {
            return ReconciliationRun::create([
                'uuid'         => (string) Str::uuid(),
                'type'         => $type,
                'period_date'  => $periodFrom->toDateString(),   // legacy NOT NULL column
                'period_from'  => $periodFrom,
                'period_to'    => $periodTo,
                'initiated_by' => is_int($initiatedBy) ? (string) $initiatedBy : $initiatedBy,
                'is_dry_run'   => false,
                'status'       => 'running',
                'started_at'   => now(),
                // Legacy scope column — set to 'wallet_balance' as placeholder (not null constraint)
                'scope'        => 'wallet_balance',
            ]);
        });

        $run->update(['status' => 'running']);

        $totalFetched  = 0;
        $totalMatched  = 0;
        $totalUnmatched = 0;
        $casesCreated  = [];
        $hadError      = false;

        try {
            $registry = $this->buildSourceRegistry();
            $sources  = $registry->getForType($type);
            $range    = new DateRange($periodFrom, $periodTo);
            $matcher  = ReconciliationMatcher::make();

            $allRecords = [];

            foreach ($sources as $source) {
                try {
                    $records = $source->fetch($range, $options);
                    $totalFetched += count($records);

                    // Persist snapshot for this source (individual insert per source)
                    DB::statement(
                        "INSERT INTO reconciliation_snapshots 
                            (uuid, run_id, source_name, snapshot_data, fetched_at, record_count, created_at)
                         VALUES (gen_random_uuid(), ?, ?, ?::jsonb, NOW(), ?, NOW())",
                        [
                            $run->id,
                            $source->getName(),
                            json_encode(['records' => array_map(fn ($r) => $r->toArray(), $records)]),
                            count($records),
                        ]
                    );

                    $allRecords[$source->getName()] = $records;
                } catch (\Throwable $e) {
                    $hadError = true;
                    Log::error("ReconciliationService run [{$type}] source [{$source->getName()}] failed: {$e->getMessage()}");
                }
            }

            // Split records into internal vs external for matching
            $internalSources = ['ledger', 'wallet'];
            $internalRecords = [];
            $externalRecords = [];

            foreach ($allRecords as $sourceName => $records) {
                if (in_array($sourceName, $internalSources, true)) {
                    $internalRecords = array_merge($internalRecords, $records);
                } else {
                    $externalRecords = array_merge($externalRecords, $records);
                }
            }

            // Run matcher if we have records on both sides
            if (! empty($internalRecords) && ! empty($externalRecords)) {
                $matchResults = $matcher->match($internalRecords, $externalRecords);
                $classifier   = SeverityClassifier::fromConfig();

                $internalByRef = [];
                foreach ($internalRecords as $rec) {
                    $internalByRef[$rec->sourceRef] ??= $rec;
                }
                $externalByRef = [];
                foreach ($externalRecords as $rec) {
                    $externalByRef[$rec->sourceRef] ??= $rec;
                }

                foreach ($matchResults as $result) {
                    if ($result->isUnmatched() || $result->requiresReview()) {
                        $totalUnmatched++;

                        // Create a reconciliation case for each discrepancy
                        try {
                            $caseType = $result->isUnmatched() ? 'MISSING_INTERNAL' : 'AMOUNT_MISMATCH';

                            // Severity is derived from config (no hardcoded value). Classification
                            // only: it never changes balances or the ledger (INV-REC-1).
                            [$difference, $assetCode] = $this->discrepancyFor($result, $internalByRef, $externalByRef);
                            $decision = $classifier->classifyDetailed($caseType, $difference, $assetCode, null, $type);
                            $severity = $decision['severity'];

                            // Backward compatible: the original evidence (a list of source refs) keeps
                            // its entries at the top level in the same JSON-encoded form; the
                            // normalization record is ONE additional top-level key. Readers should
                            // go through App\Support\Reconciliation\CaseEvidence.
                            $evidence = $decision['normalization'] === null
                                ? $result->evidence
                                : array_merge($result->evidence, ['severity_normalization' => $decision['normalization']]);

                            $case = DB::transaction(function () use ($run, $result, $caseType, $severity, $difference, $assetCode, $evidence) {
                                return ReconciliationCase::create([
                                    'reconciliation_run_id' => $run->id,
                                    'case_type'             => $caseType,
                                    'severity'              => $severity,
                                    'status'                => ReconciliationCase::STATUS_OPEN,
                                    'internal_ref'          => $result->leftRef,
                                    'external_ref'          => $result->rightRef,
                                    'asset_code'            => $assetCode,
                                    'difference_amount'     => $difference,
                                    'description'           => $result->discrepancyNote ?? 'Reconciliation discrepancy detected',
                                    'evidence'              => json_encode($evidence),
                                ]);
                            });

                            $casesCreated[] = $case;

                            // Emit outbox event for CRITICAL cases
                            if ($severity === ReconciliationCase::SEVERITY_CRITICAL) {
                                $this->emitCriticalCaseEvent($case);
                            }
                        } catch (\Throwable $e) {
                            $hadError = true;
                            Log::error("ReconciliationService: failed to create case: {$e->getMessage()}");
                        }
                    } else {
                        $totalMatched++;
                    }
                }
            }
        } catch (\Throwable $e) {
            $hadError = true;
            Log::error("ReconciliationService run [{$type}] failed: {$e->getMessage()}");
            $run->markFailed($e->getMessage());
        }

        if (! $run->wasChanged('status') || $run->status === 'running') {
            // Complete the run and emit outbox event in the same transaction
            DB::transaction(function () use ($run, $totalFetched, $totalMatched, $totalUnmatched, $hadError, $casesCreated) {
                $finalStatus = $hadError ? 'partial' : 'completed';
                $run->update([
                    'status'            => $finalStatus,
                    'records_fetched'   => $totalFetched,
                    'records_matched'   => $totalMatched,
                    'records_unmatched' => $totalUnmatched,
                    'completed_at'      => now(),
                ]);

                // Emit run.completed outbox event
                OutboxEvent::create([
                    'event_id'       => (string) Str::uuid(),
                    'event_type'     => 'reconciliation.run.completed',
                    'aggregate_type' => 'reconciliation_run',
                    'aggregate_id'   => $run->uuid,
                    'schema_version' => '1.0',
                    'payload'        => [
                        'run_id'        => $run->uuid,
                        'type'          => $run->type,
                        'status'        => $finalStatus,
                        'total_checked' => $totalFetched,
                        'total_matched' => $totalMatched,
                        'total_breaks'  => $totalUnmatched,
                        'is_dry_run'    => false,
                        'period_from'   => $run->period_from?->toIso8601String(),
                        'period_to'     => $run->period_to?->toIso8601String(),
                        'completed_at'  => now()->toIso8601String(),
                    ],
                    'status'         => 'PENDING',
                    'retry_count'    => 0,
                    'max_retries'    => 3,
                ]);
            });
        }

        Log::info("ReconciliationService run [{$type}] complete: fetched={$totalFetched} matched={$totalMatched} unmatched={$totalUnmatched} cases=" . count($casesCreated));

        return $run->fresh();
    }

    /**
     * Dry run: fetch all sources but write NOTHING to DB.
     *
     * Returns summary: ['records_fetched', 'estimated_matches', 'estimated_cases', 'by_case_type']
     *
     * @throws ReconciliationDisabledException
     */
    public function runDry(
        string $type,
        Carbon $periodFrom,
        Carbon $periodTo
    ): array {
        if (! config('fintech.reconciliation.enabled', false)) {
            throw new ReconciliationDisabledException();
        }

        $registry = $this->buildSourceRegistry();
        $sources  = $registry->getForType($type);
        $range    = new DateRange($periodFrom, $periodTo);
        $matcher  = ReconciliationMatcher::make();

        $totalFetched   = 0;
        $allRecords     = [];

        foreach ($sources as $source) {
            try {
                $records = $source->fetch($range);
                $totalFetched += count($records);
                $allRecords[$source->getName()] = $records;
            } catch (\Throwable $e) {
                Log::warning("ReconciliationService runDry source [{$source->getName()}] error: {$e->getMessage()}");
            }
        }

        $internalSources = ['ledger', 'wallet'];
        $internalRecords = [];
        $externalRecords = [];

        foreach ($allRecords as $sourceName => $records) {
            if (in_array($sourceName, $internalSources, true)) {
                $internalRecords = array_merge($internalRecords, $records);
            } else {
                $externalRecords = array_merge($externalRecords, $records);
            }
        }

        $estimatedMatches = 0;
        $estimatedCases   = 0;
        $byCaseType       = [];

        if (! empty($internalRecords) && ! empty($externalRecords)) {
            $matchResults = $matcher->match($internalRecords, $externalRecords);

            foreach ($matchResults as $result) {
                if ($result->isUnmatched() || $result->requiresReview()) {
                    $estimatedCases++;
                    $caseType = $result->isUnmatched() ? 'MISSING_INTERNAL' : 'AMOUNT_MISMATCH';
                    $byCaseType[$caseType] = ($byCaseType[$caseType] ?? 0) + 1;
                } else {
                    $estimatedMatches++;
                }
            }
        }

        return [
            'records_fetched'   => $totalFetched,
            'estimated_matches' => $estimatedMatches,
            'estimated_cases'   => $estimatedCases,
            'by_case_type'      => $byCaseType,
        ];
    }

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
                'wallet_balance'    => $this->runWalletBalanceScope($run),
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

    /**
     * M08 public API: compare wallet balances (vs tx sum AND vs ledger).
     *
     * @param  int[]  $walletIds  empty = all wallets
     * @return array{checked: int, discrepancies: int, cases_created: array}
     */
    public function reconcileWalletBalances(array $walletIds = []): array
    {
        $checked      = 0;
        $discrepancies = 0;
        $casesCreated = [];

        $query = Wallet::with('currency');
        if (! empty($walletIds)) {
            $query->whereIn('id', $walletIds);
        }

        $query->chunk(200, function ($wallets) use (&$checked, &$discrepancies, &$casesCreated) {
            foreach ($wallets as $wallet) {
                $checked++;

                $txSum   = (string) DB::table('wallet_transactions')
                    ->where('wallet_id', $wallet->id)
                    ->sum('amount');
                $txSum   = $txSum ?: '0';
                $balance = (string) $wallet->balance;

                // Check wallet.balance vs SUM(wallet_transactions.amount)
                if (bccomp($balance, $txSum, 8) !== 0) {
                    $discrepancies++;
                    $diff = bcsub($balance, $txSum, 8);

                    // Create a ReconciliationCase with MISSING_INTERNAL type, severity=CRITICAL
                    // INV-REC-1: NO auto-correction
                    try {
                        $case = DB::transaction(function () use ($wallet, $balance, $txSum, $diff) {
                            return ReconciliationCase::create([
                                'case_type'         => 'MISSING_INTERNAL',
                                'severity'          => ReconciliationCase::SEVERITY_CRITICAL,
                                'status'            => ReconciliationCase::STATUS_OPEN,
                                'internal_ref'      => 'wallet:' . $wallet->id,
                                'expected_amount'   => $txSum,
                                'actual_amount'     => $balance,
                                'difference_amount' => $diff,
                                'asset_code'        => $wallet->currency?->code,
                                'description'       => "Wallet {$wallet->id} (user {$wallet->user_id}, {$wallet->currency?->code}): balance={$balance} txSum={$txSum} diff={$diff}",
                            ]);
                        });

                        $casesCreated[] = $case->id;

                        // Emit critical case outbox event (INV-REC-1: no balance writes)
                        $this->emitCriticalCaseEvent($case);
                    } catch (\Throwable $e) {
                        Log::error("ReconciliationService reconcileWalletBalances: failed to create case for wallet {$wallet->id}: {$e->getMessage()}");
                    }

                    Log::critical("ReconciliationService: wallet_drift wallet_id={$wallet->id} user_id={$wallet->user_id} diff={$diff}");
                }
            }
        });

        return [
            'checked'       => $checked,
            'discrepancies' => $discrepancies,
            'cases_created' => $casesCreated,
        ];
    }

    // ── Legacy scope 1 (used by runScope) ────────────────────────────────────

    private function runWalletBalanceScope(ReconciliationRun $run): void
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

    // ── M08 Private helpers ───────────────────────────────────────────────────

    /**
     * Absolute difference (BCMath decimal string, scale 8) and asset code for a match result.
     * Both sides present: |left - right|. One side only: that record's absolute amount.
     * Records can't be resolved (e.g. batch refs): [null, null].
     *
     * @param  array<string, \App\Services\Reconciliation\ReconciliationRecord>  $internalByRef
     * @param  array<string, \App\Services\Reconciliation\ReconciliationRecord>  $externalByRef
     * @return array{0: string|null, 1: string|null}
     */
    private function discrepancyFor(\App\Services\Reconciliation\MatchResult $result, array $internalByRef, array $externalByRef): array
    {
        $left  = $result->leftRef !== null ? ($internalByRef[$result->leftRef] ?? null) : null;
        $right = $result->rightRef !== null ? ($externalByRef[$result->rightRef] ?? null) : null;

        if ($left !== null && $right !== null) {
            $diff = bcsub($left->amount, $right->amount, 8);

            return [ltrim($diff, '-'), $left->assetCode];
        }

        $only = $left ?? $right;

        return $only === null ? [null, null] : [ltrim(bcadd($only->amount, '0', 8), '-'), $only->assetCode];
    }

    /**
     * Build a SourceRegistry with all registered real sources.
     * Sources that cannot be constructed are skipped silently.
     */
    private function buildSourceRegistry(): SourceRegistry
    {
        $registry = new SourceRegistry();

        $sourceClasses = [
            \App\Services\Reconciliation\Sources\LedgerSource::class,
            \App\Services\Reconciliation\Sources\WalletBalanceSource::class,
            \App\Services\Reconciliation\Sources\BlockchainDepositSource::class,
            \App\Services\Reconciliation\Sources\BlockchainPayoutSource::class,
            \App\Services\Reconciliation\Sources\ProviderApiLogSource::class,
            \App\Services\Reconciliation\Sources\WebhookEventSource::class,
            \App\Services\Reconciliation\Sources\TatumSource::class,
            \App\Services\Reconciliation\Sources\LiquidityProviderSource::class,
            \App\Services\Reconciliation\Sources\LocalPaymentSource::class,
            \App\Services\Reconciliation\Sources\BankSettlementSource::class,
            \App\Services\Reconciliation\Sources\ProviderFeeSource::class,
            \App\Services\Reconciliation\Sources\NetworkFeeSource::class,
        ];

        foreach ($sourceClasses as $class) {
            try {
                $source = app($class);
                $registry->register($source);
            } catch (\Throwable $e) {
                Log::warning("ReconciliationService: could not register source {$class}: {$e->getMessage()}");
            }
        }

        return $registry;
    }

    /**
     * Emit a reconciliation.case.critical outbox event.
     * Written outside any outer transaction — each case gets its own commit.
     */
    private function emitCriticalCaseEvent(ReconciliationCase $case): void
    {
        try {
            OutboxEvent::create([
                'event_id'       => (string) Str::uuid(),
                'event_type'     => 'reconciliation.case.critical',
                'aggregate_type' => 'reconciliation_case',
                'aggregate_id'   => $case->uuid,
                'schema_version' => '1.0',
                'payload'        => [
                    'case_id'           => $case->uuid,
                    'case_type'         => $case->case_type,
                    'severity'          => $case->severity,
                    'asset_code'        => $case->asset_code ?? null,
                    'difference_amount' => $case->difference_amount ? (string) $case->difference_amount : null,
                    'sla_due_at'        => $case->sla_due_at?->toIso8601String(),
                    'created_at'        => $case->created_at?->toIso8601String(),
                ],
                'status'         => 'PENDING',
                'retry_count'    => 0,
                'max_retries'    => 3,
            ]);
        } catch (\Throwable $e) {
            Log::error("ReconciliationService: failed to emit critical case event for case {$case->id}: {$e->getMessage()}");
        }
    }
}
