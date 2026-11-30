<?php

namespace App\Console\Commands;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Exceptions\BrokerUnavailableException;
use App\Models\OutboxEvent;
use App\Services\OperatorAlert;
use App\Services\OutboxPublisherService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

#[Signature('app:publish-outbox-events')]
#[Description('Publish pending outbox events to RabbitMQ (transactional outbox publisher)')]
class PublishOutboxEvents extends Command
{
    private const MAX_ATTEMPTS = 5;

    /** Dedup window for the "row reached the attempt cap" alert (once per row). */
    private const DEAD_ROW_ALERT_TTL_SECONDS = 30 * 24 * 3600;

    /**
     * Execute the console command.
     *
     * The row lock (FOR UPDATE SKIP LOCKED) is held for the whole run: the
     * transaction spans select, publish and mark, so a concurrent relay skips
     * rows this run is publishing. A crash between broker ACK and commit still
     * re-publishes those rows (at-least-once); consumers must dedupe on event_id.
     *
     * FE-M07 additions (all additive — original logic preserved):
     *   - Batch size from config('outbox.relay.batch_size', 100).
     *   - scheduled_at support: WHERE scheduled_at IS NULL OR scheduled_at <= NOW().
     *   - max_retries enforcement: rows exceeding retry_count >= max_retries are dead-lettered.
     *   - Dead-letter rows: status=DEAD + system.dead_letter_detected outbox row.
     *   - Structured log at end of batch (no payload content).
     *   - Log::critical when dead-letter count exceeds configured threshold.
     */
    public function handle(OutboxPublisherService $publisher): int
    {
        $startTime = microtime(true);

        $this->alertCappedRows();

        // ── FE-M07: Dead-letter rows whose retry_count >= max_retries ─────────
        $deadLettered = $this->processDeadLetterRows();

        $published    = 0;
        $failed       = 0;
        $brokerDown   = false;

        $batchSize = (int) app('config')->get('outbox.relay.batch_size', 100);

        $exitCode = DB::transaction(function () use ($publisher, $batchSize, &$published, &$failed, &$brokerDown): int {
            // ── 1. Fetch up to N unpublished events, skipping rows locked by another relay.
            //       We keep whereNull('published_at') for backward-compat with pre-M07 rows
            //       (which have no status column value set to PUBLISHED).
            //       FE-M07 adds scheduled_at filter and retry_count / max_retries gate.
            $queryStart = microtime(true);
            $events = OutboxEvent::whereNull('published_at')
                ->where('attempts', '<', self::MAX_ATTEMPTS)
                ->where(function ($q) {
                    // FE-M07: respect scheduled_at for delayed retries
                    $q->whereNull('scheduled_at')
                      ->orWhere('scheduled_at', '<=', now());
                })
                ->where(function ($q) {
                    // FE-M07: exclude rows whose retry_count has hit max_retries
                    // NULL retry_count means pre-M07 row; allow it through.
                    $q->whereNull('retry_count')
                      ->orWhereRaw('retry_count < max_retries');
                })
                ->orderBy('created_at')
                ->limit($batchSize)
                ->lock('FOR UPDATE SKIP LOCKED')
                ->get();

            if ($events->isEmpty()) {
                Log::debug('PublishOutboxEvents: no pending events.');
                return 0;
            }

            // ── FE-M07 §9a: Batch start log (no payload content) ─────────
            $queryTimeMs = (int) round((microtime(true) - $queryStart) * 1000);
            Log::info('outbox.relay.batch_start', [
                'batch_size'    => $events->count(),
                'query_time_ms' => $queryTimeMs,
            ]);

            try {
                $publisher->connect();
            } catch (BrokerUnavailableException $e) {
                Log::warning('PublishOutboxEvents: broker unavailable — ' . $e->getMessage());
                $brokerDown = true;
                return 1;
            }

            try {
                // ── 3. Publish batch; on failure retry row by row so one NACK does not fail all
                try {
                    $publisher->publishBatch($events->map(fn (OutboxEvent $e) => $e->payload)->values()->all());

                    foreach ($events as $event) {
                        $this->markPublished($event);
                        $published++;
                    }
                } catch (\Throwable $batchError) {
                    Log::warning('PublishOutboxEvents: batch publish failed, retrying rows individually — ' . $batchError->getMessage());

                    foreach ($events as $event) {
                        try {
                            $publisher->publish($event->payload);
                            $this->markPublished($event);
                            $published++;
                        } catch (\Throwable $rowError) {
                            $event->update([
                                'attempts'    => $event->attempts + 1,
                                'retry_count' => ($event->retry_count ?? 0) + 1,
                                'last_error'  => $rowError->getMessage(),
                                'status'      => 'FAILED',
                            ]);
                            $failed++;
                        }
                    }
                }
            } finally {
                $publisher->disconnect();
            }

            Log::info("PublishOutboxEvents: published={$published} failed={$failed}");
            $this->info("Published: {$published} | Failed: {$failed}");

            return 0;
        });

        // ── FE-M07: Structured batch-complete log (no payload content) ────────
        $durationMs = (int) round((microtime(true) - $startTime) * 1000);

        Log::info('outbox.relay.batch_complete', [
            'batch_size'    => $batchSize,
            'published'     => $published,
            'failed'        => $failed,
            'dead_lettered' => $deadLettered,
            'duration_ms'   => $durationMs,
        ]);

        // ── FE-M07: Alert if dead-letter count exceeds configured threshold ───
        $threshold = (int) config('outbox.relay.dead_letter_alert_threshold', 3);
        if ($deadLettered > $threshold) {
            Log::critical('outbox.relay.dead_letter_threshold_exceeded', [
                'count' => $deadLettered,
            ]);
        }

        return $exitCode;
    }

    /**
     * FE-M07: Move rows where retry_count >= max_retries to DEAD status and
     * emit a system.dead_letter_detected outbox row for each.
     *
     * Covers FE-M07 §7 poison-message requirements:
     *   a) FinancialAuditWriter::write() when outbox.audit.enabled is true.
     *   b) Log::critical('outbox.poison_message', [...]) with required fields.
     *   c) Insert system.dead_letter_detected outbox event (never drop silently).
     *
     * Returns the number of rows dead-lettered in this pass.
     */
    private function processDeadLetterRows(): int
    {
        $deadRows = OutboxEvent::whereNull('published_at')
            ->where(function ($q) {
                $q->whereNull('status')
                  ->orWhereNotIn('status', ['PUBLISHED', 'DEAD']);
            })
            ->whereNotNull('retry_count')
            ->whereRaw('retry_count >= max_retries')
            ->orderBy('created_at')
            ->limit(100)
            ->get(['id', 'event_id', 'event_type', 'aggregate_id', 'retry_count', 'max_retries', 'last_error']);

        $count = 0;

        foreach ($deadRows as $row) {
            DB::transaction(function () use ($row, &$count) {
                // ── a) Mark original row DEAD ─────────────────────────────
                $row->update(['status' => 'DEAD']);

                // ── b) Log::critical with required fields (no payload content) ─
                Log::critical('outbox.poison_message', [
                    'outbox_event_id' => $row->event_id,
                    'event_type'      => $row->event_type,
                    'aggregate_id'    => $row->aggregate_id,
                    'retry_count'     => $row->retry_count,
                    'last_error'      => $row->last_error,
                ]);

                // ── c) Insert system.dead_letter_detected outbox event ────
                // Payload contains only identifiers, never the original payload.
                OutboxEvent::create([
                    'event_id'       => (string) Str::uuid(),
                    'event_type'     => 'system.dead_letter_detected',
                    'payload'        => [
                        'original_event_id' => $row->event_id,
                        'event_type'        => $row->event_type,
                        'reason'            => $row->last_error,
                        'retry_count'       => $row->retry_count,
                    ],
                    'status'         => 'PENDING',
                    'retry_count'    => 0,
                    'max_retries'    => 5,
                    'schema_version' => '1.0',
                ]);

                // ── a) Audit write (guarded by flag) ──────────────────────
                if (config('outbox.audit.enabled', false)) {
                    app(FinancialAuditWriter::class)->write(new FinancialAuditEntry(
                        action:     'outbox_dead_letter',
                        entityType: $row->event_type,
                        entityId:   $row->event_id,
                        actorType:  'system',
                        afterState: [
                            'reason'      => $row->last_error,
                            'retry_count' => $row->retry_count,
                            'last_error'  => $row->last_error,
                        ],
                    ));
                }

                $count++;
            });
        }

        return $count;
    }

    /** Success does not consume an attempt: attempts counts failures only. */
    private function markPublished(OutboxEvent $event): void
    {
        $event->update([
            'published_at' => now(),
            'status'       => 'PUBLISHED',
        ]);
    }

    /**
     * Rows at the attempt cap are never selected again. Raise one alert per row
     * (cache dedup, no schema change). The row stays queryable with last_error.
     * Context carries ids and counters only, never the payload.
     */
    private function alertCappedRows(): void
    {
        $capped = OutboxEvent::whereNull('published_at')
            ->where('attempts', '>=', self::MAX_ATTEMPTS)
            ->orderBy('created_at')
            ->limit(100)
            ->get(['id', 'event_id', 'event_type', 'attempts']);

        foreach ($capped as $row) {
            if (! Cache::add('outbox_dead_row_alert:' . $row->event_id, true, self::DEAD_ROW_ALERT_TTL_SECONDS)) {
                continue;
            }

            app(OperatorAlert::class)->critical('outbox.event_dead', [
                'event_id'    => $row->event_id,
                'event_type'  => $row->event_type,
                'attempts'    => $row->attempts,
                'fingerprint' => 'outbox_dead:' . $row->event_id,
            ]);
        }
    }
}
