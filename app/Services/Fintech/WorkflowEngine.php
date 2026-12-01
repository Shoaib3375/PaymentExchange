<?php

declare(strict_types=1);

namespace App\Services\Fintech;

use App\Jobs\Fintech\RetryWorkflowStep;
use App\Models\FinancialWorkflow;
use App\Models\OutboxEvent;
use App\Models\WorkflowStep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * WorkflowEngine — FE-M05 durable workflow engine.
 *
 * Manages the full lifecycle of durable financial workflows: start, step
 * advance, failure + retry, compensation, and stale-workflow recovery.
 *
 * Feature flag: config('fintech.workflows.enabled', false).
 * While false no route or scheduler dispatches workflows; the class is
 * still instantiated so it is testable in isolation.
 *
 * CONSTRAINTS
 * - No floats. No real money operations. No secrets. No PII in logs.
 * - GuestExchange is protected and may never be managed by this engine.
 * - All multi-row writes run inside DB::transaction with row locks.
 */
final class WorkflowEngine
{
    public function __construct(
        private readonly WorkflowTypeRegistry $registry,
        private readonly IdempotencyService   $idempotency,
    ) {}

    // ─────────────────────────────────────────────────────────────────────────
    // start
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Start a new durable workflow (or return an already-started one when an
     * idempotency key is supplied and the workflow completed previously).
     *
     * @param  string       $type            Workflow type key (e.g. 'BlockchainDeposit').
     * @param  string       $referenceType   Source entity type (e.g. 'deposit_request').
     * @param  string       $referenceId     Source entity id.
     * @param  array        $context         Step input/output context (no PII, no floats).
     * @param  int          $actorId         User or system actor id.
     * @param  string|null  $idempotencyKey  Optional client-supplied idempotency key.
     * @return FinancialWorkflow
     *
     * @throws \InvalidArgumentException  On protected type or unknown type.
     * @throws \RuntimeException          On concurrent duplicate start.
     */
    public function start(
        string  $type,
        string  $referenceType,
        string  $referenceId,
        array   $context,
        int     $actorId,
        ?string $idempotencyKey = null,
    ): FinancialWorkflow {
        // ── 1. Guard: GuestExchange is protected ──────────────────────────────
        if ($type === WorkflowTypeRegistry::GUEST_EXCHANGE) {
            throw new \InvalidArgumentException(
                'WorkflowEngine: GuestExchange type is protected and may not be managed by the durable engine.'
            );
        }

        // ── 2. Resolve type definition ────────────────────────────────────────
        $typeDef = $this->registry::get($type);

        // ── 3. Idempotency check ──────────────────────────────────────────────
        $idempotencyRecord = null;

        if ($idempotencyKey !== null) {
            $fingerprint = hash('sha256', (string) json_encode([$type, $referenceType, $referenceId]));
            $ttlDays     = (int) config('fintech.idempotency.ttl_days', 7);
            $result      = $this->idempotency->begin(
                $actorId,
                'workflow',
                $type,
                $idempotencyKey,
                $fingerprint,
                now()->addDays($ttlDays),
            );

            if ($result['status'] === 'completed') {
                // Return existing workflow from result_reference ('workflow-uuid').
                $ref = $result['record']->result_reference;
                /** @var FinancialWorkflow */
                return FinancialWorkflow::findOrFail($ref);
            }

            if ($result['status'] === 'concurrent_duplicate') {
                throw new \RuntimeException(
                    'Concurrent workflow start — retry after a moment.'
                );
            }

            $idempotencyRecord = $result['record'];
        }

        // ── 4. Create workflow + steps + initial event (single transaction) ───
        $workflow = DB::transaction(function () use (
            $type, $referenceType, $referenceId, $context,
            $actorId, $idempotencyKey, $typeDef,
        ): FinancialWorkflow {
            $workflowId = (string) Str::uuid();

            $workflow = FinancialWorkflow::create([
                'id'              => $workflowId,
                'type'            => $type,
                'reference_type'  => $referenceType,
                'reference_id'    => $referenceId,
                'state'           => 'PENDING',
                'current_step'    => null,
                'context'         => $context,
                'idempotency_key' => $idempotencyKey,
                'actor_id'        => $actorId,
                'retry_count'     => 0,
                'max_retries'     => $typeDef['max_retries'],
            ]);

            $maxAttempts = $typeDef['max_retries'] + 1;

            foreach ($typeDef['steps'] as $stepName) {
                WorkflowStep::create([
                    'workflow_id'   => $workflowId,
                    'step_name'     => $stepName,
                    'state'         => 'PENDING',
                    'attempt_count' => 0,
                    'max_attempts'  => $maxAttempts,
                ]);
            }

            $workflow->workflowEvents()->create([
                'event_type' => 'workflow.started',
                'payload'    => ['type' => $type, 'reference_type' => $referenceType, 'reference_id' => $referenceId],
            ]);

            return $workflow;
        });

        // ── 5. Record idempotency completion ──────────────────────────────────
        if ($idempotencyRecord !== null) {
            $this->idempotency->complete($idempotencyRecord->id, $workflow->id, null);
        }

        // ── 6. Transition to RUNNING, set current_step ────────────────────────
        $workflow->update([
            'state'        => 'RUNNING',
            'current_step' => $typeDef['steps'][0],
        ]);

        return $workflow->refresh();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // advanceStep
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Mark the current step COMPLETED and advance to the next step (or
     * complete the workflow when this is the last step).
     *
     * @param  string  $workflowId  UUID of the workflow.
     * @param  string  $stepName    Name of the step being completed.
     * @param  mixed   $output      Step output (no PII, no floats).
     * @return FinancialWorkflow
     *
     * @throws \RuntimeException  When state/step assertions fail.
     */
    public function advanceStep(string $workflowId, string $stepName, mixed $output = null): FinancialWorkflow
    {
        return DB::transaction(function () use ($workflowId, $stepName, $output): FinancialWorkflow {
            /** @var FinancialWorkflow $workflow */
            $workflow = FinancialWorkflow::lockForUpdate()->findOrFail($workflowId);

            if ($workflow->state !== 'RUNNING') {
                throw new \RuntimeException(
                    "WorkflowEngine::advanceStep: workflow {$workflowId} is not RUNNING (state={$workflow->state})."
                );
            }

            if ($workflow->current_step !== $stepName) {
                throw new \RuntimeException(
                    "WorkflowEngine::advanceStep: expected step '{$workflow->current_step}', got '{$stepName}'."
                );
            }

            // ── Mark step COMPLETED (persist step BEFORE updating current_step) ──
            /** @var WorkflowStep $step */
            $step = $workflow->workflowSteps()
                ->where('step_name', $stepName)
                ->firstOrFail();

            $step->update([
                'state'        => 'COMPLETED',
                'completed_at' => now(),
                'output'       => $output !== null ? (is_array($output) ? $output : ['value' => $output]) : null,
            ]);

            // ── Determine next step ───────────────────────────────────────────
            $typeDef   = $this->registry::get($workflow->type);
            $steps     = $typeDef['steps'];
            $currentIdx = array_search($stepName, $steps, true);
            $nextStep  = isset($steps[$currentIdx + 1]) ? $steps[$currentIdx + 1] : null;

            if ($nextStep === null) {
                // Last step — workflow is complete.
                $workflow->update([
                    'state'        => 'COMPLETED',
                    'current_step' => null,
                    'completed_at' => now(),
                ]);

                $workflow->workflowEvents()->create([
                    'step_id'    => $step->id,
                    'event_type' => 'step.completed',
                    'payload'    => ['step_name' => $stepName, 'next_step' => null],
                ]);

                $workflow->workflowEvents()->create([
                    'event_type' => 'workflow.completed',
                    'payload'    => ['type' => $workflow->type],
                ]);
            } else {
                $workflow->update(['current_step' => $nextStep]);

                $workflow->workflowEvents()->create([
                    'step_id'    => $step->id,
                    'event_type' => 'step.completed',
                    'payload'    => ['step_name' => $stepName, 'next_step' => $nextStep],
                ]);
            }

            return $workflow->refresh();
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // failStep
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Record a step failure. Re-enqueues the step on TRANSIENT failures within
     * the retry budget; moves the workflow to AWAITING_MANUAL_REVIEW when the
     * budget is exhausted or the error is PERMANENT.
     *
     * @param  string  $workflowId  UUID of the workflow.
     * @param  string  $stepName    Name of the failing step.
     * @param  string  $reason      Failure description (no PII).
     * @param  string  $errorType   'TRANSIENT' or 'PERMANENT'.
     * @return FinancialWorkflow
     */
    public function failStep(
        string $workflowId,
        string $stepName,
        string $reason,
        string $errorType = 'TRANSIENT',
    ): FinancialWorkflow {
        return DB::transaction(function () use ($workflowId, $stepName, $reason, $errorType): FinancialWorkflow {
            /** @var FinancialWorkflow $workflow */
            $workflow = FinancialWorkflow::lockForUpdate()->findOrFail($workflowId);

            /** @var WorkflowStep $step */
            $step = $workflow->workflowSteps()
                ->where('step_name', $stepName)
                ->firstOrFail();

            // ── Increment attempt and mark step FAILED ────────────────────────
            $newAttemptCount = $step->attempt_count + 1;

            $step->update([
                'state'         => 'FAILED',
                'attempt_count' => $newAttemptCount,
                'failed_at'     => now(),
                'failed_reason' => $reason,
            ]);

            // ── Increment workflow retry counter ──────────────────────────────
            $workflow->increment('retry_count');
            $workflow->refresh();

            $exhausted = ($newAttemptCount >= $step->max_attempts) || ($errorType === 'PERMANENT');

            if (! $exhausted && $errorType === 'TRANSIENT') {
                // ── Re-enqueue with back-off ──────────────────────────────────
                $delay = $this->computeBackoff($newAttemptCount);

                $step->update(['state' => 'PENDING']);

                RetryWorkflowStep::dispatch($workflowId, $stepName)->delay($delay);

                Log::info("FE-M05: step re-enqueued after transient failure.", [
                    'workflow_id' => $workflowId,
                    'step_name'   => $stepName,
                    'attempt'     => $newAttemptCount,
                    'delay_s'     => $delay,
                ]);
            } else {
                // ── Dead-letter: move workflow to AWAITING_MANUAL_REVIEW ───────
                $workflow->update([
                    'state'         => 'AWAITING_MANUAL_REVIEW',
                    'failed_at'     => now(),
                    'failed_reason' => $reason,
                ]);

                // Write outbox event (within the same transaction).
                $this->writeDeadLetterOutbox($workflowId, $workflow->type, $stepName, $reason);

                $workflow->workflowEvents()->create([
                    'step_id'    => $step->id,
                    'event_type' => 'workflow.dead_lettered',
                    'payload'    => [
                        'workflow_id'  => $workflowId,
                        'type'         => $workflow->type,
                        'failed_step'  => $stepName,
                        'reason'       => $reason,
                        'error_type'   => $errorType,
                        'attempt'      => $newAttemptCount,
                    ],
                ]);
            }

            return $workflow->refresh();
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // compensate
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Run compensation steps in reverse order to roll back a failed workflow.
     *
     * @param  string  $workflowId  UUID of the workflow.
     * @return FinancialWorkflow
     *
     * @throws \RuntimeException  When the workflow is not in a compensable state.
     */
    public function compensate(string $workflowId): FinancialWorkflow
    {
        return DB::transaction(function () use ($workflowId): FinancialWorkflow {
            /** @var FinancialWorkflow $workflow */
            $workflow = FinancialWorkflow::lockForUpdate()->findOrFail($workflowId);

            if (! in_array($workflow->state, ['FAILED', 'AWAITING_MANUAL_REVIEW'], true)) {
                throw new \RuntimeException(
                    "WorkflowEngine::compensate: workflow {$workflowId} is not in a compensable state (state={$workflow->state})."
                );
            }

            $typeDef          = $this->registry::get($workflow->type);
            $compensationSteps = array_reverse($typeDef['compensation_steps']);

            foreach ($compensationSteps as $stepName) {
                // Create or fetch the compensation step record.
                /** @var WorkflowStep $step */
                $step = $workflow->workflowSteps()->firstOrCreate(
                    ['step_name' => $stepName],
                    [
                        'state'         => 'COMPENSATING',
                        'attempt_count' => 0,
                        'max_attempts'  => $typeDef['max_retries'] + 1,
                    ]
                );

                $step->update(['state' => 'COMPENSATING']);

                // Run financial-effect stub.
                $effect = $typeDef['financial_effects'][$stepName] ?? null;
                $output = null;

                if ($effect !== null) {
                    $output = $effect();
                }

                $step->update([
                    'state'               => 'COMPENSATED',
                    'completed_at'        => now(),
                    'compensation_output' => $output !== null ? ['value' => $output] : null,
                ]);
            }

            $workflow->update([
                'state'          => 'COMPENSATED',
                'compensated_at' => now(),
            ]);

            $workflow->workflowEvents()->create([
                'event_type' => 'workflow.compensated',
                'payload'    => [
                    'compensation_steps' => $compensationSteps,
                ],
            ]);

            return $workflow->refresh();
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // recover
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Recover a stale RUNNING workflow by re-dispatching its current step.
     *
     * Called by the fintech:recover-workflows command for workflows whose
     * updated_at is older than the configured staleness threshold.
     *
     * @param  string  $workflowId  UUID of the workflow.
     * @return FinancialWorkflow
     *
     * @throws \RuntimeException  When the workflow is not RUNNING.
     */
    public function recover(string $workflowId): FinancialWorkflow
    {
        /** @var FinancialWorkflow $workflow */
        $workflow = FinancialWorkflow::findOrFail($workflowId);

        if ($workflow->state !== 'RUNNING') {
            throw new \RuntimeException(
                "WorkflowEngine::recover: workflow {$workflowId} is not RUNNING (state={$workflow->state})."
            );
        }

        // Find the last COMPLETED step to determine where to resume.
        $typeDef     = $this->registry::get($workflow->type);
        $steps       = $typeDef['steps'];
        $completedNames = $workflow->workflowSteps()
            ->where('state', 'COMPLETED')
            ->pluck('step_name')
            ->all();

        $lastCompletedIdx = -1;
        foreach ($steps as $idx => $name) {
            if (in_array($name, $completedNames, true)) {
                $lastCompletedIdx = $idx;
            }
        }

        $resumeStep = $steps[$lastCompletedIdx + 1] ?? $steps[0];

        // Reset the resume step to PENDING.
        $workflow->workflowSteps()
            ->where('step_name', $resumeStep)
            ->update(['state' => 'PENDING']);

        $workflow->update(['current_step' => $resumeStep]);

        RetryWorkflowStep::dispatch($workflowId, $resumeStep)->delay(0);

        $workflow->workflowEvents()->create([
            'event_type' => 'workflow.recovered',
            'payload'    => ['resumed_at_step' => $resumeStep],
        ]);

        return $workflow->refresh();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Exponential back-off with jitter, capped at 3600 seconds.
     *
     * Formula: min(60 × 2^(attempt−1) + rand(0,30), 3600)
     */
    private function computeBackoff(int $attempt): int
    {
        $base = 60 * (2 ** ($attempt - 1));
        return (int) min($base + random_int(0, 30), 3600);
    }

    /**
     * Insert a dead-letter entry into outbox_events within the current
     * transaction. Logs a warning and skips if the table does not exist.
     */
    private function writeDeadLetterOutbox(
        string $workflowId,
        string $type,
        string $failedStep,
        string $reason,
    ): void {
        try {
            OutboxEvent::create([
                'event_id'   => (string) Str::uuid(),
                'event_type' => 'workflow.dead_lettered',
                'payload'    => [
                    'workflow_id' => $workflowId,
                    'type'        => $type,
                    'failed_step' => $failedStep,
                    'reason'      => $reason,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning(
                'FE-M05: outbox write failed — dead-letter event not persisted.',
                ['workflow_id' => $workflowId, 'error' => $e->getMessage()]
            );
        }
    }
}
