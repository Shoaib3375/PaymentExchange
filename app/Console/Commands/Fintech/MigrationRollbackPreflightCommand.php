<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Support\Fintech\PhaseTwoRollbackGuard;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\MigrationRepositoryInterface;
use Throwable;

/**
 * fintech:migration-rollback-preflight {--steps=N} (Phase 2B-1, additional fix 1). READ-ONLY.
 *
 * Run BEFORE `php artisan migrate:rollback --step=N`. Lists, in the exact order Laravel would reverse
 * them, the migrations that a rollback of N migrations would run, evaluates every Phase 2 refusal
 * condition against live data WITHOUT running anything, and reports SAFE / UNSAFE per migration and
 * overall.
 *
 *  - Exit 0: every listed Phase 2 migration is SAFE (unregistered migrations are reported as
 *    NOT_EVALUATED: this command does not know their conditions).
 *  - Exit 1: at least one is UNSAFE, or the migration list could not be read.
 *
 * --steps=0 lists the last batch (what `migrate:rollback` without --step runs).
 *
 * Why every down() shares one guard: a multi-step rollback commits migration by migration. A refusal
 * in the second migration used to leave the first already rolled back. Every Phase 2 down() now calls
 * PhaseTwoRollbackGuard, so the COMMON conditions refuse at whichever Phase 2 migration runs first,
 * before any change. Migration-specific conditions (storage history, wallet_holds rows) are checked
 * only by their own migration, so newer SAFE migrations in the list would still roll back first; the
 * PARTIAL ROLLBACK RISK warning reports that case. A non-Phase-2 migration placed before them in the
 * list is NOT covered either; the warning below says so.
 */
class MigrationRollbackPreflightCommand extends Command
{
    protected $signature = 'fintech:migration-rollback-preflight {--steps=1 : Number of migrations (migrate:rollback --step=N); 0 = last batch}';

    protected $description = 'Read-only: report whether the next rollback would be refused by the Phase 2 guards (SAFE/UNSAFE per migration).';

    public function handle(): int
    {
        /** @var MigrationRepositoryInterface $repository */
        $repository = app('migration.repository');

        $steps = $this->option('steps');
        if (! is_numeric($steps) || (int) $steps < 0) {
            $this->error('USAGE: --steps must be a non-negative integer.');

            return 2;
        }
        $steps = (int) $steps;

        try {
            $planned = $steps === 0 ? $repository->getLast() : $repository->getMigrations($steps);
        } catch (Throwable $e) {
            $this->error('FAILED: could not read the migrations table ('.$e->getMessage().'). Nothing was evaluated.');

            return 1;
        }

        if ($planned === []) {
            $this->line('No migrations would be rolled back.');

            return 0;
        }

        $this->line('Rollback order (migrate:rollback '.($steps === 0 ? '' : "--step={$steps}").'):');

        $rows = [];
        $unsafe = 0;
        $notEvaluated = 0;
        $safeBeforeFirstUnsafe = 0;
        $firstNonPhaseTwoBeforePhaseTwo = false;
        $seenPhaseTwo = false;
        foreach ($planned as $i => $row) {
            $name = (string) $row->migration;
            if (! PhaseTwoRollbackGuard::isRegistered($name)) {
                $rows[] = [$i + 1, $name, 'NOT_EVALUATED', 'not a Phase 2 migration; this command does not know its refusal conditions'];
                $notEvaluated++;
                if (! $seenPhaseTwo) {
                    $firstNonPhaseTwoBeforePhaseTwo = true;
                }

                continue;
            }
            $seenPhaseTwo = true;
            $violations = PhaseTwoRollbackGuard::evaluate($name);
            if ($violations === []) {
                $rows[] = [$i + 1, $name, 'SAFE', '-'];
                if ($unsafe === 0) {
                    $safeBeforeFirstUnsafe++;
                }
            } else {
                $rows[] = [$i + 1, $name, 'UNSAFE', implode(' ', $violations)];
                $unsafe++;
            }
        }

        $this->table(['#', 'migration', 'status', 'reasons (counts only)'], $rows);

        $this->warn('A multi-step rollback commits migration by migration and can partially apply. Every Phase 2 down() calls the shared PhaseTwoRollbackGuard first; the common conditions (active holds, hold operation records, hold-backed pending withdrawals, repair cases) are checked by every Phase 2 migration, so they refuse at the first Phase 2 migration to run. Migration-specific conditions are checked only by their own migration.');
        if ($unsafe > 0 && $safeBeforeFirstUnsafe > 0) {
            $this->warn("PARTIAL ROLLBACK RISK: the first {$safeBeforeFirstUnsafe} Phase 2 migration(s) in this list are SAFE and would be rolled back and committed before the first UNSAFE migration refuses. Use a smaller --steps or drain first.");
        }
        if ($firstNonPhaseTwoBeforePhaseTwo) {
            $this->warn('A non-Phase-2 migration runs BEFORE the first Phase 2 migration in this list. Its own down() is not covered by the guard and may change the schema before a Phase 2 refusal.');
        }
        if ($notEvaluated > 0) {
            $this->warn("{$notEvaluated} migration(s) are NOT_EVALUATED by this command.");
        }

        if ($unsafe > 0) {
            $this->error("OVERALL: UNSAFE ({$unsafe} migration(s) would refuse). Do not run the rollback. Nothing was changed.");

            return 1;
        }

        $this->info('OVERALL: SAFE (no registered Phase 2 refusal condition is violated). Nothing was changed.');

        return 0;
    }
}
