<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Models\FinancialWorkflow;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * fintech:workflow-status — FE-M05 durable workflow engine.
 *
 * Read-only. Queries financial_workflows, groups by state and type, and
 * outputs a formatted summary table. No side effects.
 */
class WorkflowStatusCommand extends Command
{
    protected $signature = 'fintech:workflow-status';

    protected $description = 'Show a summary of financial_workflows grouped by state and type (read-only, FE-M05).';

    public function handle(): int
    {
        $rows = DB::table('financial_workflows')
            ->select('state', 'type', DB::raw('COUNT(*) as total'))
            ->groupBy('state', 'type')
            ->orderBy('state')
            ->orderBy('type')
            ->get();

        if ($rows->isEmpty()) {
            $this->info('fintech:workflow-status: no financial workflows found.');
            return 0;
        }

        $this->table(
            ['state', 'type', 'total'],
            $rows->map(fn ($r) => [(string) $r->state, (string) $r->type, (int) $r->total])->all(),
        );

        return 0;
    }
}
