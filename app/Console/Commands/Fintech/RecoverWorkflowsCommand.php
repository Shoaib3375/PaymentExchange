<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Models\FinancialWorkflow;
use App\Services\Fintech\WorkflowEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * fintech:recover-workflows — FE-M05 durable workflow engine.
 *
 * Finds RUNNING financial_workflows whose updated_at is older than
 * fintech.workflows.recovery_staleness_minutes and re-dispatches their
 * current step via WorkflowEngine::recover().
 *
 * --dry-run lists candidates without making any changes.
 *
 * The command is idempotent: re-running when there are no stale workflows
 * exits cleanly with code 0.
 *
 * Schedule: registered in routes/console.php.
 */
class RecoverWorkflowsCommand extends Command
{
    protected $signature = 'fintech:recover-workflows
                            {--dry-run : List stale workflows without re-enqueuing}';

    protected $description = 'Re-enqueue stale RUNNING financial workflows (FE-M05).';

    public function __construct(private readonly WorkflowEngine $engine)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $staleMinutes = (int) config('fintech.workflows.recovery_staleness_minutes', 10);
        $cutoff       = now()->subMinutes($staleMinutes);
        $dryRun       = (bool) $this->option('dry-run');

        $stale = FinancialWorkflow::where('state', 'RUNNING')
            ->where('updated_at', '<', $cutoff)
            ->orderBy('updated_at')
            ->get(['id', 'type', 'current_step', 'updated_at']);

        if ($stale->isEmpty()) {
            $this->info('fintech:recover-workflows: no stale workflows found.');
            return 0;
        }

        $rows = $stale->map(fn ($w) => [
            $w->id,
            $w->type,
            $w->current_step ?? '(none)',
            (string) $w->updated_at,
            $dryRun ? 'skipped (dry-run)' : 'recovering',
        ])->all();

        $this->table(
            ['workflow_id', 'type', 'current_step', 'updated_at', 'action'],
            $rows,
        );

        if ($dryRun) {
            $this->info(sprintf('[dry-run] %d stale workflow(s) found — no changes made.', $stale->count()));
            return 0;
        }

        $recovered = 0;
        $failed    = 0;

        foreach ($stale as $workflow) {
            try {
                $this->engine->recover($workflow->id);
                $recovered++;
                Log::info('fintech:recover-workflows: recovered workflow.', [
                    'workflow_id'  => $workflow->id,
                    'type'         => $workflow->type,
                    'current_step' => $workflow->current_step,
                ]);
            } catch (\Throwable $e) {
                $failed++;
                Log::error('fintech:recover-workflows: failed to recover workflow.', [
                    'workflow_id' => $workflow->id,
                    'error'       => $e->getMessage(),
                ]);
                $this->error("Failed to recover {$workflow->id}: {$e->getMessage()}");
            }
        }

        $this->info("Recovered: {$recovered}  Failed: {$failed}");
        return 0;
    }
}
