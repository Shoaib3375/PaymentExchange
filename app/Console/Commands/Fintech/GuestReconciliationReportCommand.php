<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Models\ReconciliationCase;
use App\Services\Reconciliation\GuestOrderReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * fintech:guest-reconciliation-report
 *
 * Read-only exception report for guest-order reconciliation: open guest cases by case type and severity,
 * aging, and guest orders with a detectable exception but no open case ("without coverage").
 * Writes nothing (the detector runs in dry-run mode). No PII: order references and counts only.
 * Does nothing while fintech.reconciliation.enabled is false.
 */
class GuestReconciliationReportCommand extends Command
{
    protected $signature = 'fintech:guest-reconciliation-report
                            {--days= : Look-back window in days (default: fintech.guest.reconciliation.lookback_days)}';

    protected $description = 'Read-only report of guest-order reconciliation cases, aging and uncovered exceptions.';

    public function handle(GuestOrderReconciliationService $service): int
    {
        if (! GuestOrderReconciliationService::enabled()) {
            $this->warn('Reconciliation is disabled (fintech.reconciliation.enabled=false). Nothing was read or written.');

            return self::SUCCESS;
        }

        $days = $this->option('days') !== null ? (int) $this->option('days') : null;
        $open = ReconciliationCase::OPEN_STATUSES;

        $cases = DB::table('reconciliation_cases')
            ->where('source_a', 'guest_order')
            ->whereIn('status', $open);

        // 1. Open cases by type and severity.
        $rows = (clone $cases)->selectRaw('case_type, severity, COUNT(*) as n')
            ->groupBy('case_type', 'severity')->orderBy('case_type')->orderBy('severity')->get();

        $this->line('Open guest-order reconciliation cases: '.$rows->sum('n'));
        if ($rows->isNotEmpty()) {
            $this->table(['Case type', 'Severity', 'Count'], $rows->map(fn ($r) => [$r->case_type, $r->severity, $r->n])->all());
        }

        // 2. Aging.
        $aging = [
            'under 1 day' => (clone $cases)->where('created_at', '>=', now()->subDay())->count(),
            '1 to 7 days' => (clone $cases)->where('created_at', '<', now()->subDay())->where('created_at', '>=', now()->subDays(7))->count(),
            '7 to 30 days' => (clone $cases)->where('created_at', '<', now()->subDays(7))->where('created_at', '>=', now()->subDays(30))->count(),
            'over 30 days' => (clone $cases)->where('created_at', '<', now()->subDays(30))->count(),
        ];
        $this->table(['Age of open case', 'Count'], array_map(fn ($k, $v) => [$k, $v], array_keys($aging), array_values($aging)));

        // 3. Coverage: exceptions the detector sees now that have no open case yet.
        $result = $service->run(dryRun: true, lookbackDays: $days);
        $uncovered = [];
        foreach ($result['findings'] as $f) {
            $has = DB::table('reconciliation_cases')
                ->where('order_id', $f['order_id'])->where('case_type', $f['case_type'])->whereIn('status', $open)->exists();
            if (! $has) {
                $uncovered[] = [$f['internal_ref'], $f['case_type'], $f['severity'], implode(',', $f['triggers'])];
            }
        }

        $this->line("Guest orders examined: {$result['checked']}. Exceptions without an open case: ".count($uncovered));
        if ($uncovered !== []) {
            $this->table(['Order reference', 'Case type', 'Severity', 'Trigger'], $uncovered);
        }

        return self::SUCCESS;
    }
}
