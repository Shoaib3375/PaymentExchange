<?php

namespace App\Console\Commands;

use App\Exceptions\BrokerUnavailableException;
use App\Models\OutboxEvent;
use App\Services\OutboxPublisherService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

#[Signature('app:publish-outbox-events')]
#[Description('Publish pending outbox events to RabbitMQ (transactional outbox publisher)')]
class PublishOutboxEvents extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(OutboxPublisherService $publisher): int
    {
        // ── 1. Fetch up to 100 unpublished events with a lock ─────────────────
        $events = DB::transaction(function () {
            return OutboxEvent::whereNull('published_at')
                ->where('attempts', '<', 5)
                ->orderBy('created_at')
                ->limit(100)
                ->lockForUpdate()
                ->get();
        });

        if ($events->isEmpty()) {
            Log::debug('PublishOutboxEvents: no pending events.');
            return 0;
        }

        // ── 2. Attempt broker connection ──────────────────────────────────────
        try {
            $publisher->connect();
        } catch (BrokerUnavailableException $e) {
            Log::warning('PublishOutboxEvents: broker unavailable — ' . $e->getMessage());
            return 1;
        }

        $published = 0;
        $failed    = 0;

        try {
            // ── 3. Build envelopes array ──────────────────────────────────────
            $envelopes = $events->map(fn (OutboxEvent $e) => $e->payload)->values()->all();

            // ── 4. Publish batch ──────────────────────────────────────────────
            try {
                $publisher->publishBatch($envelopes);

                // ── 5a. Mark all events published (only after broker ACK) ─────
                DB::transaction(function () use ($events, &$published) {
                    foreach ($events as $event) {
                        $event->update([
                            'published_at' => now(),
                            'attempts'     => $event->attempts + 1,
                        ]);
                        $published++;
                    }
                });
            } catch (\Throwable $e) {
                // ── 5b. Batch failed — increment attempt counters ─────────────
                DB::transaction(function () use ($events, $e, &$failed) {
                    foreach ($events as $event) {
                        $event->update([
                            'attempts'   => $event->attempts + 1,
                            'last_error' => $e->getMessage(),
                        ]);
                        $failed++;
                    }
                });

                Log::error('PublishOutboxEvents: batch publish failed — ' . $e->getMessage());
            }
        } finally {
            $publisher->disconnect();
        }

        Log::info("PublishOutboxEvents: published={$published} failed={$failed}");
        $this->info("Published: {$published} | Failed: {$failed}");

        return 0;
    }
}
