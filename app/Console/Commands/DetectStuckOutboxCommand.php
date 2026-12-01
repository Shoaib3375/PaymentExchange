<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OutboxEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * FE-M07 §6 — Detect and optionally reset outbox events stuck in PUBLISHING.
 *
 * "Stuck" = status=PUBLISHING AND updated_at < NOW() - staleness_seconds.
 *
 * --dry-run (default OFF): list stuck events and exit 0 without writes.
 * Without --dry-run:        reset each stuck row to status=PENDING with a
 *                           last_error note, then emit a structured warning log.
 *
 * Idempotent: running twice resets the same rows (they will have been picked
 * up by the relay in normal flow between runs).
 *
 * Usage:
 *   php artisan fintech:detect-stuck-outbox
 *   php artisan fintech:detect-stuck-outbox --dry-run
 *   php artisan fintech:detect-stuck-outbox --staleness-seconds=600
 */
class DetectStuckOutboxCommand extends Command
{
    protected $signature = 'fintech:detect-stuck-outbox
                            {--staleness-seconds= : Seconds before a PUBLISHING row is considered stuck}
                            {--dry-run : List stuck events without resetting them}';

    protected $description = 'Detect (and optionally reset) outbox events stuck in PUBLISHING status.';

    public function handle(): int
    {
        $stalenessSeconds = (int) ($this->option('staleness-seconds')
            ?? config('outbox.relay_staleness_threshold_seconds', 300));
        $isDryRun = (bool) $this->option('dry-run');

        $cutoff = now()->subSeconds($stalenessSeconds);

        $stuckEvents = OutboxEvent::where('status', 'PUBLISHING')
            ->where('updated_at', '<', $cutoff)
            ->orderBy('updated_at')
            ->get(['id', 'event_id', 'event_type', 'aggregate_id', 'updated_at', 'retry_count']);

        $count = $stuckEvents->count();

        if ($count === 0) {
            $this->line('No stuck PUBLISHING events found.');

            Log::info('outbox.stuck_events_detected', [
                'count'              => 0,
                'dry_run'            => $isDryRun,
                'staleness_seconds'  => $stalenessSeconds,
            ]);

            return 0;
        }

        // Output the list regardless of dry-run mode.
        $this->line("Found {$count} stuck PUBLISHING event(s) (staleness > {$stalenessSeconds}s):");
        $headers = ['ID', 'event_id', 'event_type', 'aggregate_id', 'updated_at', 'retry_count'];
        $rows = $stuckEvents->map(fn (OutboxEvent $e) => [
            $e->id,
            $e->event_id,
            $e->event_type,
            $e->aggregate_id ?? 'n/a',
            $e->updated_at,
            $e->retry_count ?? 0,
        ])->toArray();
        $this->table($headers, $rows);

        if ($isDryRun) {
            $this->line('<comment>Dry-run: no rows were reset.</comment>');

            Log::warning('outbox.stuck_events_detected', [
                'count'             => $count,
                'dry_run'           => true,
                'staleness_seconds' => $stalenessSeconds,
            ]);

            return 0;
        }

        // ── Reset each stuck row to PENDING ──────────────────────────────
        $resetAt = now()->toIso8601String();
        $resetNote = "reset from PUBLISHING by detect-stuck-outbox at {$resetAt}";

        foreach ($stuckEvents as $event) {
            $event->update([
                'status'     => 'PENDING',
                'last_error' => $resetNote,
            ]);
        }

        $this->line("<info>Reset {$count} stuck event(s) to PENDING.</info>");

        Log::warning('outbox.stuck_events_detected', [
            'count'             => $count,
            'dry_run'           => false,
            'staleness_seconds' => $stalenessSeconds,
        ]);

        return 0;
    }
}
