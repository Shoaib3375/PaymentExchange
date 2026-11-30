<?php

namespace App\Services\Providers;

use App\Exceptions\ProviderExecutionAmbiguousException;
use App\Exceptions\ProviderLookupNotSupportedException;
use App\Models\LiquidityProvider;
use App\Models\ProviderExecution;
use App\Models\ReconciliationCase;
use Illuminate\Support\Facades\Log;

/**
 * ProviderExecutionGuard — INV-PROV-1 guard implementation.
 *
 * FE-M06: Section 3.5 — INV-PROV-1 ProviderExecutionGuard Design.
 *
 * Before any retry or failover, this guard calls getTransaction()/getSettlementStatus()
 * on the ORIGINAL provider using the original idempotency key. If the status is unknown
 * or ambiguous, it creates a reconciliation case record and throws
 * ProviderExecutionAmbiguousException instead of retrying.
 *
 * "Flag for manual review" mechanism chosen: ReconciliationCase row + OperatorAlert.
 *
 * The choice is documented here:
 *   This codebase already has ReconciliationCase (app/Models/ReconciliationCase.php)
 *   with openOrCreate() idempotency guard, case_type constants, and OperatorAlert
 *   integration in LiquidityProvider::recordFailure(). Using ReconciliationCase is
 *   consistent with existing manual_review patterns (ReconciliationService,
 *   SwapReconciliationService). No new 'manual_review_flags' table is introduced —
 *   the existing ReconciliationCase infrastructure serves the same purpose.
 *
 * Usage:
 *   $guard->assertCanProceed($providerExecution);
 *   // throws ProviderExecutionAmbiguousException if unknown/ambiguous
 */
class ProviderExecutionGuard
{
    /**
     * Intent states that are definitively ambiguous and must not be retried.
     * These map to the conditions described in m06-design.md §3.5.
     */
    private const AMBIGUOUS_STATES = [
        'unknown',   // HTTP fault after sending; outcome undetermined
        'case_open', // already flagged for human review
    ];

    /**
     * Assert that it is safe to proceed with a provider operation for the given
     * provider_executions row.
     *
     * If the row's intent_state is in AMBIGUOUS_STATES, this method:
     *   1. Attempts a status lookup on the original provider.
     *   2. If lookup succeeds, returns (allowing caller to handle the found state).
     *   3. If lookup is not supported or fails, creates a ReconciliationCase and
     *      throws ProviderExecutionAmbiguousException.
     *
     * @param  \App\Models\ProviderExecution  $execution
     * @throws ProviderExecutionAmbiguousException
     */
    public function assertCanProceed(ProviderExecution $execution): void
    {
        $intentState = $execution->intent_state ?? $execution->status;

        if (! in_array($intentState, self::AMBIGUOUS_STATES, true)) {
            return; // Safe to proceed
        }

        $providerIdentifier = $execution->provider?->identifier ?? 'unknown';
        $clientReference    = $execution->client_reference ?? $execution->provider_execution_id ?? 'unknown';

        Log::warning('ProviderExecutionGuard: ambiguous execution state detected', [
            'provider_execution_id' => $execution->id,
            'provider'              => $providerIdentifier,
            'client_reference'      => $clientReference,
            'intent_state'          => $intentState,
        ]);

        // Attempt status lookup on the original provider
        $lookupResult = $this->attemptStatusLookup($execution, $providerIdentifier, $clientReference);

        if ($lookupResult === 'found') {
            // Lookup succeeded and was handled by the caller chain.
            // The guard does NOT throw in this case — the caller can read
            // the updated execution state and proceed appropriately.
            return;
        }

        // Lookup failed or not supported: flag for manual review and block retry.
        $this->flagForManualReview($execution, $providerIdentifier, $clientReference, $lookupResult);

        throw new ProviderExecutionAmbiguousException(
            providerIdentifier: $providerIdentifier,
            clientReference:    $clientReference,
            reason:             $lookupResult,
        );
    }

    /**
     * Attempt to look up the execution on the original provider.
     *
     * @return string  'found' | 'not_found' | 'lookup_not_supported' | 'lookup_failed'
     */
    private function attemptStatusLookup(
        ProviderExecution $execution,
        string            $providerIdentifier,
        string            $clientReference,
    ): string {
        $provider = $execution->provider;

        if (! $provider) {
            return 'lookup_not_supported';
        }

        // Resolve the adapter from the provider's identifier
        try {
            $adapter = app(\App\Exchange\ProviderAdapterFactory::class)->make($providerIdentifier);
        } catch (\Throwable) {
            return 'lookup_not_supported';
        }

        if (! method_exists($adapter, 'supportsClientReferenceLookup')) {
            return 'lookup_not_supported';
        }

        if (! $adapter->supportsClientReferenceLookup()) {
            return 'lookup_not_supported';
        }

        try {
            $result = $adapter->findExecutionByClientReference($clientReference);

            if ($result->wasFound()) {
                return 'found';
            }

            if ($result->isAuthoritativelyAbsent()) {
                return 'not_found';
            }

            return 'lookup_failed';

        } catch (ProviderLookupNotSupportedException) {
            return 'lookup_not_supported';
        } catch (\Throwable $e) {
            Log::error('ProviderExecutionGuard: status lookup failed', [
                'provider'        => $providerIdentifier,
                'client_ref'      => $clientReference,
                'error'           => $e->getMessage(),
            ]);

            return 'lookup_failed';
        }
    }

    /**
     * Create a ReconciliationCase and emit an operator alert for the ambiguous execution.
     *
     * Mechanism chosen: ReconciliationCase::openOrCreate() (idempotent) + OperatorAlert.
     * See class-level docblock for the rationale behind this choice.
     */
    private function flagForManualReview(
        ProviderExecution $execution,
        string            $providerIdentifier,
        string            $clientReference,
        string            $reason,
    ): void {
        $orderId = $execution->order_id;

        if ($orderId === null) {
            Log::error('ProviderExecutionGuard: execution has no order_id — cannot create reconciliation case', [
                'provider_execution_id' => $execution->id,
            ]);
            return;
        }

        // Create or reuse an open reconciliation case (idempotent)
        $result = ReconciliationCase::openOrCreate(
            orderId:    $orderId,
            caseType:   ReconciliationCase::TYPE_UNKNOWN_PROVIDER_STATE,
            attributes: [
                'severity'                  => ReconciliationCase::SEVERITY_HIGH,
                'provider_identifier'       => $providerIdentifier,
                'provider_transaction_id'   => $clientReference,
                'description'               => sprintf(
                    "Provider '%s' execution for client reference '%s' could not be reconciled automatically (reason: %s). Manual review required.",
                    $providerIdentifier,
                    $clientReference,
                    $reason,
                ),
                'metadata' => [
                    'intent_state'     => $execution->intent_state ?? $execution->status,
                    'lookup_result'    => $reason,
                    'execution_row_id' => $execution->id,
                    'flagged_at'       => now()->toIso8601String(),
                ],
            ],
        );

        // Emit operator alert
        if (app()->bound(\App\Services\OperatorAlert::class)) {
            app(\App\Services\OperatorAlert::class)->critical(
                'provider_execution_case_open',
                [
                    'provider'              => $providerIdentifier,
                    'client_reference'      => $clientReference,
                    'order_id'              => $orderId,
                    'reconciliation_case_id' => $result['case']->id,
                    'lookup_result'         => $reason,
                    'fingerprint'           => "execution_ambiguous:{$providerIdentifier}:{$clientReference}",
                ],
            );
        } else {
            Log::critical('ProviderExecutionGuard: execution ambiguous — manual review required', [
                'provider'              => $providerIdentifier,
                'client_reference'      => $clientReference,
                'order_id'              => $orderId,
                'reconciliation_case_id' => $result['case']->id,
                'created'               => $result['created'],
            ]);
        }
    }
}
