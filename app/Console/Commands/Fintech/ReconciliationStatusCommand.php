<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Models\ReconciliationCase;
use App\Models\ReconciliationRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * fintech:reconciliation-status — FE-M08 (shadow-only)
 *
 * Outputs a summary table showing:
 *   - Open cases by severity (CRITICAL/HIGH/MEDIUM/LOW)
 *   - Aging buckets (>1d, >7d, >30d)
 *   - Outstanding amounts by asset_code
 *   - Last run info
 *   - Dead-man status
 *
 * Always exits 0 (status command — read-only).
 */
class ReconciliationStatusCommand extends Command
{
    protected $signature = 'fintech:reconciliation-status';

    protected $description = 'Show reconciliation engine status (open cases, aging, outstanding amounts). Read-only (FE-M08).';

    public function handle(): int
    {
        $enabled = config('fintech.reconciliation.enabled', false);

        $this->line('');
        $this->line('<info>Reconciliation Status</info>');
        $this->line('=====================');

        $flagLabel = $enabled ? '<info>ENABLED</info>' : '<comment>DISABLED</comment>';
        $this->line("Feature flag:        {$flagLabel} (FINTECH_RECONCILIATION_ENABLED=" . ($enabled ? 'true' : 'false') . ')');

        if (! $enabled) {
            $this->line('');
            $this->warn('[SHADOW MODE: flag is OFF. Data shown is from existing DB rows only.]');
        }

        // Last run info
        $lastFull = ReconciliationRun::where('status', 'completed')
            ->latest('completed_at')
            ->first();

        if ($lastFull) {
            $ago    = $lastFull->completed_at?->diffForHumans();
            $breaks = $lastFull->total_breaks ?? 0;
            $this->line("Last completed run:  {$lastFull->completed_at?->toDateTimeString()} UTC [{$lastFull->status}, {$breaks} breaks] ({$ago})");
        } else {
            $this->line('Last completed run:  None');
        }

        // Dead-man switch check
        $deadManThreshold = (int) config('fintech.reconciliation.dead_man_threshold_hours', 25);
        $threshold        = now()->subHours($deadManThreshold);
        $recentRun        = ReconciliationRun::where('status', 'completed')
            ->where('completed_at', '>=', $threshold)
            ->exists();

        if ($recentRun) {
            $this->line("Dead-man status:     <info>OK</info> (threshold={$deadManThreshold}h)");
        } else {
            $this->line("Dead-man status:     <error>OVERDUE</error> — no completed run in {$deadManThreshold} hours!");
        }

        $this->line('');

        // Open cases by severity
        $openStatuses = \App\Models\ReconciliationCase::OPEN_STATUSES;

        $bySeverity = DB::table('reconciliation_cases')
            ->whereIn('status', $openStatuses)
            ->selectRaw('severity, COUNT(*) as count')
            ->groupBy('severity')
            ->pluck('count', 'severity')
            ->all();

        $critical = $bySeverity['critical'] ?? $bySeverity['CRITICAL'] ?? 0;
        $high     = $bySeverity['high']     ?? $bySeverity['HIGH']     ?? 0;
        $medium   = $bySeverity['medium']   ?? $bySeverity['MEDIUM']   ?? 0;
        $low      = $bySeverity['low']      ?? $bySeverity['LOW']      ?? 0;
        $total    = $critical + $high + $medium + $low;

        $this->line("Open cases:          {$total}  ({$critical} critical, {$high} high, {$medium} medium, {$low} low)");

        $this->table(
            ['Severity', 'Open Cases'],
            [
                ['CRITICAL', $critical],
                ['HIGH',     $high],
                ['MEDIUM',   $medium],
                ['LOW',      $low],
                ['TOTAL',    $total],
            ]
        );

        // Aging buckets
        $over1d  = DB::table('reconciliation_cases')->whereIn('status', $openStatuses)->where('created_at', '<', now()->subDay())->count();
        $over7d  = DB::table('reconciliation_cases')->whereIn('status', $openStatuses)->where('created_at', '<', now()->subDays(7))->count();
        $over30d = DB::table('reconciliation_cases')->whereIn('status', $openStatuses)->where('created_at', '<', now()->subDays(30))->count();

        $this->line('');
        $this->table(
            ['Aging Bucket', 'Count'],
            [
                ['Open > 1 day',   $over1d],
                ['Open > 7 days',  $over7d],
                ['Open > 30 days', $over30d],
            ]
        );

        // Outstanding amounts by asset_code
        $outstanding = DB::table('reconciliation_cases')
            ->whereIn('status', $openStatuses)
            ->whereNotNull('asset_code')
            ->whereNotNull('difference_amount')
            ->selectRaw('asset_code, SUM(ABS(difference_amount)) as total')
            ->groupBy('asset_code')
            ->get();

        if ($outstanding->isNotEmpty()) {
            $this->line('');
            $this->line('Outstanding discrepancy by asset:');
            $this->table(
                ['Asset', 'Outstanding Amount'],
                $outstanding->map(fn ($r) => [$r->asset_code, (string) $r->total])->all()
            );
        }

        if (! $enabled) {
            $this->line('');
            $this->warn('[SHADOW MODE: flag is OFF. These results are from existing DB rows.]');
        }

        return 0;
    }
}
