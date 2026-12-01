<?php

declare(strict_types=1);

namespace App\Jobs\Fintech;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * RetryWorkflowStep — FE-M05 durable workflow engine (stub).
 *
 * Dispatched by WorkflowEngine::failStep() to re-enqueue a step after a
 * transient failure. The handle() method is a stub: real step execution is
 * not wired in this milestone.
 *
 * The job is dispatched with a computed delay (exponential back-off) via
 * RetryWorkflowStep::dispatch($workflowId, $stepName)->delay($seconds).
 */
class RetryWorkflowStep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly string $workflowId,
        public readonly string $stepName,
    ) {}

    public function handle(): void
    {
        Log::info(
            "FE-M05 stub: RetryWorkflowStep dispatched for {$this->workflowId}/{$this->stepName} — real execution not wired"
        );
    }
}
