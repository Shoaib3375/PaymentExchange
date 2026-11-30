<?php

namespace App\Jobs;

use App\Exceptions\ProviderLookupNotSupportedException;
use App\Exchange\ProviderAdapterFactory;
use App\Models\LiquidityProvider;
use App\Models\ProviderExecution;
use App\Models\ReconciliationCase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ReconcileProviderExecution — INV-PROV-1 guard job.
 *
 * FE-M06: Section 3.5 — INV-PROV-1 ProviderExecutionGuard Design.
 *
 * When a provider execution has intent_state = 'unknown', this job:
 *   1. Loads the original provider for the execution.
 *   2. If provider.supportsClientReferenceLookup() = true:
 *        - Calls findExecutionByClientReference(client_reference)
 *        - 'found': adopts the execution (intent_state = 'submitted', updates provider_execution_id)
 *        - 'not_found' (after visibility window): marks failed_safe; re-queues ProvisionDepositAddress
 *   3. If supportsClientReferenceLookup() = false:
 *        - Sets intent_state = 'case_open'
 *        - Creates a reconciliation_cases row (type = 'provider_execution_unknown')
 *        - Logs an operator alert at ALERT level
 *   4. After max_attempts without resolution: forces 'case_open' and creates a case.
 *
 * @group m06
 */
class ReconcileProviderExecution implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Maximum job attempts before forcing case_open.
     * Reads from config('providers.reconcile.max_attempts', 5).
     */
    public int $tries = 5;

    public function __construct(
        private readonly int    $providerExecutionId,
        private readonly int    $attempt = 1,
    ) {}

    public function handle(ProviderAdapterFactory $adapterFactory): void
    {
        $maxAttempts     = (int) config('providers.reconcile.max_attempts', 5);
        $visibilityDelay = (int) config('providers.reconcile.visibility_delay_seconds', 60);

        $execution = ProviderExecution::find($this->providerExecutionId);

        if (! $execution) {
            Log::warning('ReconcileProviderExecution: execution row not found', [
                'provider_execution_id' => $this->providerExecutionId,
            ]);
            return;
        }

        // Skip if already resolved
        if (! in_array($execution->intent_state ?? '', ['unknown', null], true)) {
            Log::info('ReconcileProviderExecution: execution already resolved, skipping', [
                'execution_id' => $execution->id,
                'intent_state' => $execution->intent_state,
            ]);
            return;
        }

        $provider = LiquidityProvider::find($execution->provider_id);

        if (! $provider) {
            Log::error('ReconcileProviderExecution: provider not found', [
                'provider_id' => $execution->provider_id,
            ]);
            $this->openReconciliationCase($execution, 'Provider record not found');
            return;
        }

        $adapter = $adapterFactory->makeForProvider($provider);

        // Check if provider supports client reference lookup
        if (! $adapter->supportsClientReferenceLookup()) {
            Log::info('ReconcileProviderExecution: provider does not support client reference lookup — opening case', [
                'provider'  => $provider->identifier,
                'execution' => $execution->id,
            ]);
            $this->openReconciliationCase(
                $execution,
                "Provider {$provider->identifier} does not support client reference lookup"
            );
            return;
        }

        $clientReference = $execution->client_reference;

        if (empty($clientReference)) {
            Log::error('ReconcileProviderExecution: execution has no client_reference', [
                'execution_id' => $execution->id,
            ]);
            $this->openReconciliationCase($execution, 'Execution has no client_reference UUID');
            return;
        }

        // Enforce visibility delay — the time after which "not found" is authoritative.
        // Before the delay, re-queue with backoff.
        $ageSeconds = now()->diffInSeconds($execution->created_at);

        if ($ageSeconds < $visibilityDelay && $this->attempt === 1) {
            $delay = max(0, $visibilityDelay - $ageSeconds);
            Log::info('ReconcileProviderExecution: within visibility window — re-queuing', [
                'execution_id'  => $execution->id,
                'delay_seconds' => $delay,
            ]);
            static::dispatch($this->providerExecutionId, $this->attempt)
                ->delay(now()->addSeconds((int) $delay));
            return;
        }

        // Check max attempts
        if ($this->attempt > $maxAttempts) {
            Log::warning('ReconcileProviderExecution: max attempts reached — opening case', [
                'execution_id' => $execution->id,
                'attempts'     => $this->attempt,
            ]);
            $this->openReconciliationCase($execution, 'Max reconciliation attempts reached');
            return;
        }

        // Attempt lookup
        try {
            $result = $adapter->findExecutionByClientReference($clientReference);

            if ($result->wasFound()) {
                // Found — adopt the execution
                $providerExecutionId = $result->data['provider_execution_id'] ?? null;

                DB::transaction(function () use ($execution, $providerExecutionId) {
                    $execution->update([
                        'intent_state'          => 'submitted',
                        'provider_execution_id' => $providerExecutionId ?? $execution->provider_execution_id,
                    ]);
                });

                Log::info('ReconcileProviderExecution: adopted execution from provider', [
                    'execution_id'          => $execution->id,
                    'provider_execution_id' => $providerExecutionId,
                    'normalized_status'     => $result->data['normalized_status'] ?? null,
                ]);

                // Dispatch status sync to pick up the execution state
                if ($execution->order_id) {
                    SyncProviderStatuses::dispatch();
                }

            } elseif ($result->isAuthoritativelyAbsent()) {
                // Authoritatively not found — mark failed_safe
                DB::transaction(function () use ($execution) {
                    $execution->update(['intent_state' => 'failed_safe']);
                });

                Log::info('ReconcileProviderExecution: execution authoritatively absent — marked failed_safe', [
                    'execution_id'    => $execution->id,
                    'client_reference' => $clientReference,
                ]);

                // Re-queue deposit address provisioning so the order can retry
                if ($execution->order_id) {
                    ProvisionDepositAddress::dispatch($execution->order_id);
                }

            } else {
                // Indeterminate result — re-queue with backoff
                $this->requeueWithBackoff($execution);
            }

        } catch (ProviderLookupNotSupportedException $e) {
            $this->openReconciliationCase($execution, $e->getMessage());

        } catch (\Throwable $e) {
            Log::warning('ReconcileProviderExecution: lookup failed with exception — re-queuing', [
                'execution_id' => $execution->id,
                'error'        => $e->getMessage(),
                'attempt'      => $this->attempt,
            ]);
            $this->requeueWithBackoff($execution);
        }
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Open a reconciliation case and set intent_state = 'case_open'.
     */
    private function openReconciliationCase(ProviderExecution $execution, string $description): void
    {
        DB::transaction(function () use ($execution, $description) {
            $execution->update(['intent_state' => 'case_open']);

            // Create a reconciliation_cases row if the model exists
            if (class_exists(ReconciliationCase::class)) {
                ReconciliationCase::firstOrCreate(
                    [
                        'reference_type' => 'provider_execution',
                        'reference_id'   => $execution->id,
                        'status'         => 'open',
                    ],
                    [
                        'type'                => 'provider_execution_unknown',
                        'description'         => $description,
                        'assigned_permission' => 'provider.execution.resolve',
                    ]
                );
            }
        });

        Log::alert('ReconcileProviderExecution: case opened', [
            'execution_id'    => $execution->id,
            'client_reference' => $execution->client_reference ?? 'N/A',
            'description'     => $description,
        ]);
    }

    /**
     * Re-queue this job with exponential backoff for the next attempt.
     */
    private function requeueWithBackoff(ProviderExecution $execution): void
    {
        $base       = 1000;
        $cap        = 30000;
        $exponential = min($cap, $base * (2 ** $this->attempt));
        $backoffMs  = mt_rand(0, (int) $exponential);
        $delaySec   = max(5, (int) ceil($backoffMs / 1000));

        Log::info('ReconcileProviderExecution: re-queuing with backoff', [
            'execution_id' => $execution->id,
            'attempt'      => $this->attempt,
            'delay_seconds' => $delaySec,
        ]);

        static::dispatch($this->providerExecutionId, $this->attempt + 1)
            ->delay(now()->addSeconds($delaySec));
    }
}
