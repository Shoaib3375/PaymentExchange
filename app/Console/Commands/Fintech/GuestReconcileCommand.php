<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Exceptions\ReconciliationDisabledException;
use App\Services\Reconciliation\GuestOrderReconciliationService;
use Illuminate\Console\Command;

/**
 * fintech:guest-reconcile
 *
 * Detects guest-order exceptions and opens reconciliation cases (never corrects anything).
 * Idempotent: a rerun creates no duplicate open case. --dry-run writes nothing.
 * Not scheduled: scheduling it is an owner decision.
 *
 * Exits: 0 clean or cases handled, 1 exceptions found, 2 disabled.
 */
class GuestReconcileCommand extends Command
{
    protected $signature = 'fintech:guest-reconcile
                            {--dry-run : Detect and print, create no cases}
                            {--days= : Look-back window in days (default: fintech.guest.reconciliation.lookback_days)}';

    protected $description = 'Detect guest-order reconciliation exceptions and open cases (no automatic correction).';

    public function handle(GuestOrderReconciliationService $service): int
    {
        try {
            $result = $service->run(
                (bool) $this->option('dry-run'),
                $this->option('days') !== null ? (int) $this->option('days') : null,
            );
        } catch (ReconciliationDisabledException) {
            $this->error('Reconciliation is disabled. Set FINTECH_RECONCILIATION_ENABLED=true to enable.');

            return 2;
        }

        $this->line(sprintf(
            'Guest orders examined: %d. Exceptions: %d. Cases created: %d. Already open: %d.%s',
            $result['checked'], count($result['findings']), $result['created'], $result['existing'],
            $result['dry_run'] ? ' (dry run, nothing written)' : '',
        ));

        if ($result['findings'] !== []) {
            $this->table(['Order reference', 'Case type', 'Severity', 'Trigger'], array_map(
                fn ($f) => [$f['internal_ref'], $f['case_type'], $f['severity'], implode(',', $f['triggers'])],
                $result['findings'],
            ));
        }

        return $result['findings'] === [] ? self::SUCCESS : 1;
    }
}
