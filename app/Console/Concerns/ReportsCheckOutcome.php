<?php

declare(strict_types=1);

namespace App\Console\Concerns;

use Illuminate\Support\Facades\Log;

/**
 * Phase 2B-2 (fix 4): one outcome convention for fintech check commands.
 *
 *   PASSED  exit 0  the check ran and found nothing wrong
 *   FAILED  exit 1  the check ran and found a problem (or could not run because of an error)
 *   SKIPPED exit 3  the check did NOT run (feature flag off, nothing to evaluate, schema missing)
 *
 * A skip prints "SKIPPED: <reason>" as the FIRST output line (text mode). With --json the payload carries
 * outcome = "skipped" and skip_reason instead, so the output stays valid JSON. A command that uses this trait
 * declares {--allow-skip} in its signature: with it a skip exits 0 (for callers that run the command on
 * purpose with the feature off, for example a scheduler). Without --allow-skip a skip is never exit 0.
 *
 * Phase 2B-3 (D2 monitoring): every outcome also writes one structured log line
 * "fintech.check.outcome command=<name> outcome=<PASSED|FAILED|SKIPPED>" (the Loki alert rules match it).
 * Console output and exit codes are unchanged.
 *
 * Command-specific extra codes (for example 2 = USAGE) stay with the command. See docs/fintech/COMMAND_OUTCOMES.md.
 */
trait ReportsCheckOutcome
{
    public const EXIT_PASSED = 0;

    public const EXIT_FAILED = 1;

    public const EXIT_SKIPPED = 3;

    /**
     * Report a skip. Text mode: "SKIPPED: <reason>" first. Returns 3, or 0 with --allow-skip.
     *
     * @param  array<string,mixed>  $json  extra JSON fields (only used with --json)
     */
    protected function skipped(string $reason, array $json = []): int
    {
        $allowed = $this->skipAllowed();

        if ($this->wantsJsonOutcome()) {
            $this->line((string) json_encode(
                ['outcome' => 'skipped', 'skip_reason' => $reason, 'allow_skip' => $allowed] + $json,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ));
        } else {
            $this->warn('SKIPPED: '.$reason);
            $this->line($allowed
                ? 'OUTCOME: SKIPPED (allowed by --allow-skip, exit 0). Nothing was executed.'
                : 'OUTCOME: SKIPPED (exit '.self::EXIT_SKIPPED.'). Nothing was executed; pass --allow-skip only if running it with the feature off is intended.');
        }

        $this->logCheckOutcome('SKIPPED', $reason);

        return $allowed ? self::EXIT_PASSED : self::EXIT_SKIPPED;
    }

    /** Final line of a check that ran and passed. Returns 0. */
    protected function passed(string $summary): int
    {
        if (! $this->wantsJsonOutcome()) {
            $this->info('OUTCOME: PASSED - '.$summary);
        }

        $this->logCheckOutcome('PASSED', $summary);

        return self::EXIT_PASSED;
    }

    /** Final line of a check that ran and failed. Returns 1. */
    protected function failed(string $summary): int
    {
        if (! $this->wantsJsonOutcome()) {
            $this->error('OUTCOME: FAILED - '.$summary);
        }

        $this->logCheckOutcome('FAILED', $summary);

        return self::EXIT_FAILED;
    }

    protected function skipAllowed(): bool
    {
        return $this->hasOption('allow-skip') && (bool) $this->option('allow-skip');
    }

    protected function wantsJsonOutcome(): bool
    {
        return $this->hasOption('json') && (bool) $this->option('json');
    }

    private function logCheckOutcome(string $outcome, string $summary): void
    {
        $message = 'fintech.check.outcome command='.($this->getName() ?? static::class).' outcome='.$outcome;
        $context = ['summary' => $summary];

        $outcome === 'FAILED' ? Log::warning($message, $context) : Log::info($message, $context);
    }
}
