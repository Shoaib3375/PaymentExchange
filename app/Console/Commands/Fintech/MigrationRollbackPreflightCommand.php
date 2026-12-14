<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Console\Concerns\ReportsCheckOutcome;
use App\Support\Fintech\AuditActivationGate;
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
 *  - Exit 0 PASSED: every listed Phase 2 migration is SAFE (unregistered migrations are reported as
 *    NOT_EVALUATED: this command does not know their conditions).
 *  - Exit 1 FAILED: at least one is UNSAFE, or the migration list could not be read.
 *  - Exit 2 USAGE: invalid --steps.
 *  - Exit 3 SKIPPED (Phase 2B-2, fix 4): nothing was evaluated, because no migration would roll back or
 *    none of the planned migrations is a registered Phase 2 migration. Previously exit 0. --allow-skip
 *    turns it into 0. This is a REQUIRED operational check: it never exits 0 when nothing was evaluated.
 *
 * --steps=0 lists the last batch (what `migrate:rollback` without --step runs).
 *
 * Phase 2B-3 (O6): prints the AUDIT_REQUIRED gate line; gate FAILED (an activation flag on while audit is
 * off) makes the outcome FAILED (exit 1) even when every migration is SAFE or nothing was evaluated.
 * Review R2 (decision A): gate DISABLED (the same state with required_for_activation=false) does too.
 * Gate NOT_APPLICABLE (no activation flag on) does not change the exit.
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
    use ReportsCheckOutcome;

    protected $signature = 'fintech:migration-rollback-preflight {--steps=1 : Number of migrations (migrate:rollback --step=N); 0 = last batch}
                            {--allow-skip : Exit 0 instead of 3 when nothing was evaluated (no Phase 2 migration in the planned list)}';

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

        $registered = array_filter($planned, static fn ($row) => PhaseTwoRollbackGuard::isRegistered((string) $row->migration));

        // Phase 2B-3: a failing (FAILED or, review R2, DISABLED) AUDIT_REQUIRED gate is never reported as a skip.
        $earlyGate = AuditActivationGate::checkLine();
        if (($planned === [] || $registered === []) && AuditActivationGate::failsReadiness($earlyGate)) {
            $this->error($earlyGate['line']);

            return $this->failed(AuditActivationGate::readinessReason($earlyGate).'; no Phase 2 migration was evaluated.');
        }

        if ($planned === []) {
            return $this->skipped('fintech:migration-rollback-preflight: no migrations would be rolled back; nothing was evaluated.');
        }

        if ($registered === []) {
            $skip = $this->skipped('fintech:migration-rollback-preflight: none of the '.count($planned).' planned migration(s) is a registered Phase 2 migration; their refusal conditions are unknown to this command, nothing was evaluated.');
            foreach (array_values($planned) as $i => $row) {
                $this->line(sprintf('%d. %s NOT_EVALUATED', $i + 1, (string) $row->migration));
            }

            return $skip;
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

        // Phase 2B-3 (O6): AUDIT_REQUIRED gate line. FAILED and (review R2) DISABLED make the overall outcome FAILED.
        $gate = AuditActivationGate::checkLine();
        $gateFails = AuditActivationGate::failsReadiness($gate);
        $gateFails ? $this->error($gate['line']) : $this->line($gate['line']);

        if ($unsafe > 0) {
            $this->error("OVERALL: UNSAFE ({$unsafe} migration(s) would refuse). Do not run the rollback. Nothing was changed.");

            return $this->failed("{$unsafe} Phase 2 migration(s) UNSAFE.");
        }

        if ($gateFails) {
            $this->error('OVERALL: FAILED (the migrations are SAFE but the AUDIT_REQUIRED gate is '.$gate['outcome'].'). Nothing was changed.');

            return $this->failed(AuditActivationGate::readinessReason($gate).'.');
        }

        $this->info('OVERALL: SAFE (no registered Phase 2 refusal condition is violated). Nothing was changed.');

        return $this->passed(count($registered).' Phase 2 migration(s) SAFE'.($notEvaluated > 0 ? ", {$notEvaluated} NOT_EVALUATED" : '').'.');
    }
}
