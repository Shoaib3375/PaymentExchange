<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Console\Concerns\ReportsCheckOutcome;
use App\Exceptions\ReconciliationDisabledException;
use App\Services\ReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * fintech:reconcile — FE-M08 (shadow-only)
 *
 * Run (or dry-run) the M08 reconciliation engine for a given type and period.
 *
 * Usage:
 *   php artisan fintech:reconcile WALLET_BALANCE
 *   php artisan fintech:reconcile BLOCKCHAIN_DEPOSIT --from=2026-12-01 --to=2026-12-02
 *   php artisan fintech:reconcile WALLET_BALANCE --dry-run
 *
 * Exits:
 *   0  — run completed with zero breaks
 *   1  — run completed with breaks found
 *   2  — run itself failed (exception, unknown type)
 *   3  — SKIPPED: reconciliation is disabled (Phase 2B-2, fix 4; previously 2, the same code as a
 *        failed run). --allow-skip turns 3 into 0.
 */
class ReconcileCommand extends Command
{
    use ReportsCheckOutcome;

    protected $signature = 'fintech:reconcile
                            {type : Reconciliation run type (WALLET_BALANCE, BLOCKCHAIN_DEPOSIT, etc.)}
                            {--from= : Period start (ISO datetime; default: yesterday midnight)}
                            {--to=   : Period end   (ISO datetime; default: today midnight)}
                            {--dry-run : Fetch sources but write nothing to DB}
                            {--allow-skip : Exit 0 instead of 3 when skipped because reconciliation is disabled}';

    protected $description = 'Run the FE-M08 reconciliation engine for a given type and period (shadow-only).';

    private const ALLOWED_TYPES = [
        'WALLET_BALANCE',
        'BLOCKCHAIN_DEPOSIT',
        'BLOCKCHAIN_PAYOUT',
        'PROVIDER_SETTLEMENT',
        'FEE_RECONCILIATION',
        'LEDGER_INTEGRITY',
    ];

    public function __construct(private readonly ReconciliationService $service)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        if (! config('fintech.reconciliation.enabled', false)) {
            return $this->skipped('Reconciliation is disabled. Set FINTECH_RECONCILIATION_ENABLED=true to enable. No reconciliation was run.');
        }

        $type = strtoupper($this->argument('type'));

        if (! in_array($type, self::ALLOWED_TYPES, true)) {
            $this->error("Unknown reconciliation type: {$type}");
            $this->line('Allowed types: ' . implode(', ', self::ALLOWED_TYPES));
            return 2;
        }

        $from   = $this->option('from')
            ? Carbon::parse($this->option('from'))->startOfDay()
            : Carbon::yesterday()->startOfDay();

        $to     = $this->option('to')
            ? Carbon::parse($this->option('to'))->endOfDay()
            : Carbon::today()->startOfDay();

        $isDryRun = (bool) $this->option('dry-run');

        $this->line(sprintf(
            '<info>Reconciliation run started</info> [type=%s from=%s to=%s dry=%s]',
            $type,
            $from->toDateString(),
            $to->toDateString(),
            $isDryRun ? 'true' : 'false',
        ));

        if ($isDryRun) {
            $this->line('[DRY RUN] No DB writes. Results are not persisted.');
        }

        $startTime = microtime(true);

        try {
            if ($isDryRun) {
                $summary = $this->service->runDry($type, $from, $to);

                $this->table(
                    ['Metric', 'Count'],
                    [
                        ['Records fetched',    $summary['records_fetched']],
                        ['Estimated matches',  $summary['estimated_matches']],
                        ['Estimated cases',    $summary['estimated_cases']],
                    ]
                );

                if (! empty($summary['by_case_type'])) {
                    $this->line('By case type:');
                    foreach ($summary['by_case_type'] as $caseType => $count) {
                        $this->line("  {$caseType}: {$count}");
                    }
                }

                $elapsed = round(microtime(true) - $startTime, 2);
                $this->line("[DRY RUN] Completed in {$elapsed}s");

                return $summary['estimated_cases'] > 0 ? 1 : 0;
            }

            $run     = $this->service->run($type, $from, $to, 'system');
            $elapsed = round(microtime(true) - $startTime, 2);

            $breaks = $run->records_unmatched ?? $run->total_breaks ?? 0;

            $this->line(sprintf(
                '<info>Run completed</info> [uuid=%s] total_breaks=%d elapsed=%ss',
                $run->uuid,
                $breaks,
                $elapsed,
            ));

            $this->table(
                ['Metric', 'Count'],
                [
                    ['Records fetched',   $run->records_fetched ?? 0],
                    ['Records matched',   $run->records_matched ?? 0],
                    ['Records unmatched', $run->records_unmatched ?? 0],
                ]
            );

            return $breaks > 0 ? 1 : 0;
        } catch (ReconciliationDisabledException $e) {
            $this->error($e->getMessage());
            return 2;
        } catch (\Throwable $e) {
            $this->error("Reconciliation run failed: {$e->getMessage()}");
            return 2;
        }
    }
}
