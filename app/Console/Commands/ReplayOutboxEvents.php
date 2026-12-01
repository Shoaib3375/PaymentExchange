<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Models\OutboxEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * FE-M07: Replay outbox events from PUBLISHED or DEAD status.
 *
 * Usage:
 *   # Dry-run (default) — list what would be replayed
 *   php artisan fintech:replay-outbox --event-type=withdrawal.submitted
 *
 *   # Actually replay (opt-in with --confirm)
 *   php artisan fintech:replay-outbox --event-type=withdrawal.submitted --confirm
 *
 * This command NEVER mutates the original row. It inserts new PENDING rows
 * with new event_ids and replay_of pointing to the original event_id.
 *
 * This command is for explicit operator use only — it is NOT scheduled.
 */
class ReplayOutboxEvents extends Command
{
    protected $signature = 'fintech:replay-outbox
        {--event-id=    : Filter to a single event UUID}
        {--aggregate-id= : Filter by aggregate_id}
        {--event-type=  : Filter by event_type}
        {--from=        : Start of datetime range (ISO8601, e.g. 2026-01-01T00:00:00Z)}
        {--to=          : End of datetime range (ISO8601)}
        {--dry-run      : [deprecated] Dry-run is ON by default; use --confirm to actually replay}
        {--confirm      : Opt-in to actually replay (without this flag the command only lists)}';

    protected $description = 'Replay PUBLISHED or DEAD outbox events by inserting new PENDING rows (dry-run by default; use --confirm to replay)';

    public function handle(FinancialAuditWriter $auditWriter): int
    {
        $confirmed = (bool) $this->option('confirm');
        $dryRun    = ! $confirmed;

        $filters = [
            'event_id'     => $this->option('event-id') ?: null,
            'aggregate_id' => $this->option('aggregate-id') ?: null,
            'event_type'   => $this->option('event-type') ?: null,
            'from'         => $this->option('from') ?: null,
            'to'           => $this->option('to') ?: null,
        ];

        $query = OutboxEvent::whereIn('status', ['PUBLISHED', 'DEAD']);

        if ($filters['event_id']) {
            $query->where('event_id', $filters['event_id']);
        }
        if ($filters['aggregate_id']) {
            $query->where('aggregate_id', $filters['aggregate_id']);
        }
        if ($filters['event_type']) {
            $query->where('event_type', $filters['event_type']);
        }
        if ($filters['from']) {
            $query->where('created_at', '>=', $filters['from']);
        }
        if ($filters['to']) {
            $query->where('created_at', '<=', $filters['to']);
        }

        $events = $query->orderBy('created_at')->get();

        $count = $events->count();

        if ($dryRun) {
            $this->line("Dry-run mode (use --confirm to actually replay)");
            $this->line("Matching events: {$count}");
            $this->newLine();

            if ($count === 0) {
                $this->info('No matching events found.');
                return 0;
            }

            $headers = ['event_id', 'event_type', 'aggregate_type', 'aggregate_id', 'status', 'created_at'];
            $rows    = $events->map(fn (OutboxEvent $e) => [
                $e->event_id,
                $e->event_type,
                $e->aggregate_type ?? '—',
                $e->aggregate_id ?? '—',
                $e->status,
                $e->created_at?->toIso8601String() ?? '—',
            ])->all();

            $this->table($headers, $rows);
            $this->line("Would replay: {$count} event(s). Pass --confirm to proceed.");

            Log::info('outbox.replay.dry_run', [
                'matching_count' => $count,
                'filters'        => $filters,
            ]);

            return 0;
        }

        // ── Live replay ──────────────────────────────────────────────────────
        if ($count === 0) {
            $this->info('No matching events found. Nothing replayed.');
            return 0;
        }

        $this->line("Replaying {$count} event(s)...");

        $replayed = 0;
        $errors   = 0;

        foreach ($events as $event) {
            try {
                $newEventId = (string) Str::uuid();

                DB::transaction(function () use ($event, $newEventId, $auditWriter, $filters) {
                    OutboxEvent::create([
                        'event_id'       => $newEventId,
                        'event_type'     => $event->event_type,
                        'aggregate_type' => $event->aggregate_type,
                        'aggregate_id'   => $event->aggregate_id,
                        'schema_version' => $event->schema_version ?? '1.0',
                        'correlation_id' => $event->correlation_id,
                        'causation_id'   => $event->causation_id,
                        'payload'        => $event->payload,
                        'status'         => 'PENDING',
                        'retry_count'    => 0,
                        'max_retries'    => $event->max_retries ?? 5,
                        'replay_of'      => $event->event_id,
                    ]);

                    Log::info('outbox.replay.event_queued', [
                        'original_event_id' => $event->event_id,
                        'new_event_id'      => $newEventId,
                        'event_type'        => $event->event_type,
                    ]);

                    // ── Audit trail (guarded by config flag) ─────────────────
                    if (config('outbox.audit.enabled')) {
                        $entry = new FinancialAuditEntry(
                            action:      'outbox_replay',
                            entityType:  'outbox_event',
                            entityId:    $event->event_id,
                            actorId:     null,
                            actorType:   'system',
                            afterState:  [
                                'original_event_id' => $event->event_id,
                                'new_event_id'      => $newEventId,
                                'filters_used'      => $filters,
                            ],
                        );

                        $auditWriter->write($entry);
                    }
                });

                $replayed++;
                $this->line("  Replayed: {$event->event_id} → {$newEventId}");
            } catch (\Throwable $e) {
                $errors++;
                $this->error("  Failed to replay event {$event->event_id}: " . $e->getMessage());
                Log::error('outbox.replay.event_failed', [
                    'original_event_id' => $event->event_id,
                    'error'             => $e->getMessage(),
                ]);
            }
        }

        $this->newLine();
        $this->info("Replay complete. Replayed: {$replayed} | Errors: {$errors}");

        Log::info('outbox.replay.complete', [
            'replayed' => $replayed,
            'errors'   => $errors,
            'filters'  => $filters,
        ]);

        return $errors > 0 ? 1 : 0;
    }
}
