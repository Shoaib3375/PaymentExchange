<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\OutboxEvent;
use App\Services\Outbox\ConsumerIdempotencyGuard;
use App\Services\Outbox\EventSchemaRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Base class for Laravel jobs that consume outbox events from RabbitMQ.
 *
 * Subclasses:
 *   1. Declare a $consumerName constant (or override consumerName()).
 *   2. Implement processEvent(array $envelope): void — the business logic.
 *      The envelope is the full decoded JSON from the RabbitMQ message body.
 *
 * This base class handles:
 *   - Extracting event_id from the envelope.
 *   - FE-M07 §8: schema version compatibility check via EventSchemaRegistry.
 *   - Calling ConsumerIdempotencyGuard::isDuplicate() before any work.
 *   - FE-M07 §9b: structured dedup_hit log when a duplicate is detected.
 *   - Wrapping processEvent() + markProcessed() in a single DB::transaction.
 *   - ACKing (returning silently) on duplicate detection.
 *   - Never logging payload content.
 *
 * Example subclass:
 *
 *   class HandleKycApprovedJob extends ProcessOutboxEventJob
 *   {
 *       protected string $consumerName = 'kyc-approved-handler';
 *
 *       protected function processEvent(array $envelope): void
 *       {
 *           // Business logic using $envelope['data'] ...
 *       }
 *   }
 */
abstract class ProcessOutboxEventJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Override in each concrete subclass to identify the consumer uniquely. */
    protected string $consumerName = 'base-outbox-consumer';

    /** The decoded event envelope (set by handle()). */
    protected array $envelope = [];

    public function __construct(protected array $rawEnvelope)
    {
    }

    /**
     * Entry point called by Laravel's queue worker.
     *
     * Idempotency and schema validation are enforced here.
     * Subclasses must not override handle().
     */
    final public function handle(ConsumerIdempotencyGuard $guard): void
    {
        $this->envelope = $this->rawEnvelope;
        $eventId        = $this->envelope['event_id']      ?? null;
        $eventType      = $this->envelope['event_type']    ?? null;
        $schemaVersion  = $this->envelope['event_version'] ?? '1.0';

        if (! $eventId) {
            Log::warning('ProcessOutboxEventJob: missing event_id in envelope', [
                'consumer' => $this->consumerName,
            ]);
            return;
        }

        // ── FE-M07 §8: Schema version compatibility check ─────────────────
        // Unknown event_type or incompatible version → dead-letter and stop.
        if ($eventType !== null && ! EventSchemaRegistry::isCompatible($eventType, (string) $schemaVersion)) {
            $outboxEventId = $this->resolveOutboxEventId($eventId);

            // §9d: schema_mismatch structured log
            Log::warning('outbox.schema_mismatch', [
                'outbox_event_id' => $outboxEventId,
                'event_type'      => $eventType,
                'schema_version'  => $schemaVersion,
                'result'          => 'schema_mismatch',
            ]);

            $this->deadLetterUnknownSchema($eventId, $eventType, (string) $schemaVersion, $outboxEventId);

            return;
        }

        // ── Fast path: check for duplicate before opening a transaction ───
        if ($guard->isDuplicate($eventId, $this->consumerName)) {
            // FE-M07 §9b: structured dedup_hit log
            Log::info('outbox.consumer.dedup_hit', [
                'outbox_event_id' => $this->resolveOutboxEventId($eventId),
                'event_type'      => $eventType,
                'consumer'        => $this->consumerName,
                'result'          => 'skipped',
            ]);
            return;
        }

        DB::transaction(function () use ($guard, $eventId, $eventType) {
            // Re-check inside the transaction for race-condition safety.
            if ($guard->isDuplicate($eventId, $this->consumerName)) {
                // FE-M07 §9b: structured dedup_hit log (inner race-condition guard)
                Log::info('outbox.consumer.dedup_hit', [
                    'outbox_event_id' => $this->resolveOutboxEventId($eventId),
                    'event_type'      => $eventType,
                    'consumer'        => $this->consumerName,
                    'result'          => 'skipped',
                ]);
                return;
            }

            $this->processEvent($this->envelope);
            $guard->markProcessed($eventId, $this->consumerName);
        });
    }

    /**
     * Implement the business logic for this consumer.
     *
     * Called inside a DB::transaction after idempotency check passes.
     * Do NOT call markProcessed() — the base class handles that.
     *
     * @param  array  $envelope  The full decoded event envelope.
     */
    abstract protected function processEvent(array $envelope): void;

    /**
     * Resolve the outbox_events row ID for the given event_id UUID (best-effort).
     * Returns the event_id string itself as fallback when the row is not found.
     */
    private function resolveOutboxEventId(string $eventId): string
    {
        $row = OutboxEvent::where('event_id', $eventId)->first(['id']);
        return $row ? (string) $row->id : $eventId;
    }

    /**
     * FE-M07 §8: Move the outbox row to DEAD when schema version is unknown or incompatible.
     *
     * Sets last_error='unknown_schema_version:<version>' and inserts a
     * system.dead_letter_detected notification event. Never drops the row silently.
     */
    private function deadLetterUnknownSchema(
        string $eventId,
        string $eventType,
        string $schemaVersion,
        string $outboxEventId,
    ): void {
        DB::transaction(function () use ($eventId, $eventType, $schemaVersion) {
            // Mark the original row DEAD.
            OutboxEvent::where('event_id', $eventId)->update([
                'status'     => 'DEAD',
                'last_error' => 'unknown_schema_version:' . $schemaVersion,
            ]);

            // Insert a system.dead_letter_detected notification event.
            OutboxEvent::create([
                'event_id'       => (string) Str::uuid(),
                'event_type'     => 'system.dead_letter_detected',
                'payload'        => [
                    'original_event_id' => $eventId,
                    'event_type'        => $eventType,
                    'reason'            => 'unknown_schema_version:' . $schemaVersion,
                    'retry_count'       => 0,
                ],
                'status'         => 'PENDING',
                'retry_count'    => 0,
                'max_retries'    => 5,
                'schema_version' => '1.0',
            ]);
        });
    }
}
