<?php

namespace App\Console\Commands;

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
     */
    public function handle(OutboxPublisherService $publisher): int
    {
        $this->alertCappedRows();

        return DB::transaction(function () use ($publisher): int {
            // ── 1. Fetch up to 100 unpublished events, skipping rows locked by another relay
            $events = OutboxEvent::whereNull('published_at')
                ->where('attempts', '<', self::MAX_ATTEMPTS)
                ->orderBy('created_at')
                ->limit(100)
                ->lock('FOR UPDATE SKIP LOCKED')
                ->get();

            if ($events->isEmpty()) {
                Log::debug('PublishOutboxEvents: no pending events.');
                return 0;
            }

            // ── 2. Attempt broker connection (no attempt is consumed if the broker is down)
            try {
                $publisher->connect();
            } catch (BrokerUnavailableException $e) {
                Log::warning('PublishOutboxEvents: broker unavailable — ' . $e->getMessage());
                return 1;
            }

            $published = 0;
            $failed    = 0;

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
                                'attempts'   => $event->attempts + 1,
                                'last_error' => $rowError->getMessage(),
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
    }

    /** Success does not consume an attempt: attempts counts failures only. */
    private function markPublished(OutboxEvent $event): void
    {
        $event->update(['published_at' => now()]);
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
