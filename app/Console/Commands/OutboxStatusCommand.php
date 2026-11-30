<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * FE-M07 §5 — Outbox health status command.
 *
 * READ-ONLY: this command never writes to any table.
 *
 * Exit codes:
 *   0 — healthy (dead-letter count <= threshold AND oldest pending age <= threshold)
 *   1 — unhealthy (at least one threshold exceeded)
 *
 * Usage:
 *   php artisan fintech:outbox-status
 *   php artisan fintech:outbox-status --format=json
 *   php artisan fintech:outbox-status --dead-threshold=5 --pending-age-threshold=15
 */
class OutboxStatusCommand extends Command
{
    protected $signature = 'fintech:outbox-status
                            {--format=text : Output format: text or json}
                            {--dead-threshold= : Max acceptable DEAD event count before exit 1}
                            {--pending-age-threshold= : Max acceptable oldest-pending age in minutes before exit 1}';

    protected $description = 'Report outbox event queue health (read-only). Exits 1 when thresholds are exceeded.';

    public function handle(): int
    {
        $format           = $this->option('format') ?? 'text';
        $deadThreshold    = (int) ($this->option('dead-threshold')
            ?? config('outbox.monitoring.dead_threshold', 10));
        $pendingThreshold = (int) ($this->option('pending-age-threshold')
            ?? config('outbox.monitoring.pending_age_threshold_minutes', 30));

        // ── 1. Count by status ─────────────────────────────────────────────
        $counts = DB::table('outbox_events')
            ->selectRaw("status, COUNT(*) AS cnt")
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->toArray();

        $statusCounts = [
            'PENDING'    => (int) ($counts['PENDING']    ?? 0),
            'PUBLISHING' => (int) ($counts['PUBLISHING'] ?? 0),
            'PUBLISHED'  => (int) ($counts['PUBLISHED']  ?? 0),
            'FAILED'     => (int) ($counts['FAILED']     ?? 0),
            'DEAD'       => (int) ($counts['DEAD']       ?? 0),
        ];

        // ── 2. Oldest pending event age ────────────────────────────────────
        $oldestPendingCreatedAt = DB::table('outbox_events')
            ->where('status', 'PENDING')
            ->min('created_at');

        $oldestPendingAgeMinutes = null;
        if ($oldestPendingCreatedAt !== null) {
            $oldestPendingAgeMinutes = (int) round(
                now()->diffInSeconds(\Illuminate\Support\Carbon::parse($oldestPendingCreatedAt)) / 60
            );
        }

        // ── 3. Dead-letter count (also in $statusCounts['DEAD']) ───────────
        $deadCount = $statusCounts['DEAD'];

        // ── 4. Publishing lag (avg seconds for PUBLISHED events in last 24h) ─
        $publishingLagSeconds = null;

        $lagRow = DB::table('outbox_events')
            ->selectRaw("AVG(EXTRACT(EPOCH FROM (published_at - created_at))) AS avg_lag")
            ->where('status', 'PUBLISHED')
            ->where('published_at', '>=', now()->subHours(24))
            ->whereNotNull('published_at')
            ->first();

        if ($lagRow && $lagRow->avg_lag !== null) {
            $publishingLagSeconds = round((float) $lagRow->avg_lag, 3);
        }

        // ── 5. Build report ────────────────────────────────────────────────
        $report = [
            'status_counts'                => $statusCounts,
            'oldest_pending_age_minutes'   => $oldestPendingAgeMinutes,
            'dead_letter_count'            => $deadCount,
            'publishing_lag_seconds_24h'   => $publishingLagSeconds,
            'thresholds' => [
                'dead_threshold'              => $deadThreshold,
                'pending_age_threshold_minutes' => $pendingThreshold,
            ],
        ];

        // ── 6. Determine health ────────────────────────────────────────────
        $unhealthy = false;
        $violations = [];

        if ($deadCount > $deadThreshold) {
            $unhealthy    = true;
            $violations[] = "dead_letter_count={$deadCount} exceeds threshold={$deadThreshold}";
        }

        if ($oldestPendingAgeMinutes !== null && $oldestPendingAgeMinutes > $pendingThreshold) {
            $unhealthy    = true;
            $violations[] = "oldest_pending_age={$oldestPendingAgeMinutes}m exceeds threshold={$pendingThreshold}m";
        }

        $report['healthy']    = ! $unhealthy;
        $report['violations'] = $violations;

        // ── 7. Output ──────────────────────────────────────────────────────
        if ($format === 'json') {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->outputText($report, $violations);
        }

        // ── 8. Structured log (no payload content) ────────────────────────
        Log::info('outbox.status.checked', [
            'status_counts'              => $statusCounts,
            'oldest_pending_age_minutes' => $oldestPendingAgeMinutes,
            'dead_letter_count'          => $deadCount,
            'publishing_lag_seconds_24h' => $publishingLagSeconds,
            'healthy'                    => ! $unhealthy,
            'violations'                 => $violations,
        ]);

        return $unhealthy ? 1 : 0;
    }

    private function outputText(array $report, array $violations): void
    {
        $this->line('');
        $this->line('<info>Outbox Status Report</info>');
        $this->line(str_repeat('─', 50));

        $this->line('Status counts:');
        foreach ($report['status_counts'] as $status => $count) {
            $this->line("  {$status}: {$count}");
        }

        $age = $report['oldest_pending_age_minutes'] ?? 'n/a';
        $this->line("Oldest pending age: {$age} minutes");
        $this->line("Dead-letter count:  {$report['dead_letter_count']}");

        $lag = $report['publishing_lag_seconds_24h'] ?? 'n/a';
        $this->line("Avg publish lag (24h): {$lag} seconds");

        $this->line('');

        if ($report['healthy']) {
            $this->line('<info>Health: OK</info>');
        } else {
            $this->line('<error>Health: UNHEALTHY</error>');
            foreach ($violations as $v) {
                $this->line("  ✗ {$v}");
            }
        }

        $this->line('');
    }
}
