<?php

declare(strict_types=1);

namespace App\Services\Outbox;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Guards RabbitMQ consumers against duplicate event processing.
 *
 * Usage pattern (caller is responsible for the DB::transaction wrapper):
 *
 *   DB::transaction(function () use ($guard, $event) {
 *       if ($guard->isDuplicate($event['event_id'], 'my-consumer')) {
 *           return; // already processed — ack and return
 *       }
 *       // ... business logic ...
 *       $guard->markProcessed($event['event_id'], 'my-consumer');
 *   });
 *
 * The unique constraint on (event_id, consumer_name) in processed_outbox_events
 * ensures the guard is race-condition safe under concurrent delivery:
 * the second INSERT will throw a unique-violation exception, which rolls back
 * the outer transaction and leaves the event unprocessed for the next attempt.
 *
 * NEVER log event payload content from this class.
 */
final class ConsumerIdempotencyGuard
{
    /**
     * Check whether the given event has already been processed by this consumer.
     *
     * @param  string  $eventId       The stable UUID from the outbox event envelope.
     * @param  string  $consumerName  Unique name for the consumer (e.g. 'kyc-approval-handler').
     * @return bool  True if already processed; false if safe to process.
     */
    public function isDuplicate(string $eventId, string $consumerName): bool
    {
        return DB::table('processed_outbox_events')
            ->where('event_id', $eventId)
            ->where('consumer_name', $consumerName)
            ->exists();
    }

    /**
     * Record that this consumer has successfully processed the event.
     *
     * MUST be called inside the same DB::transaction as the business effect so
     * that the idempotency record and the business state change commit atomically.
     *
     * @param  string  $eventId       The stable UUID from the outbox event envelope.
     * @param  string  $consumerName  Unique name for this consumer.
     * @param  string  $result        Short outcome label; default 'ok'.
     */
    public function markProcessed(string $eventId, string $consumerName, string $result = 'ok'): void
    {
        DB::table('processed_outbox_events')->insert([
            'event_id'      => $eventId,
            'consumer_name' => $consumerName,
            'processed_at'  => now(),
            'result'        => $result,
            'created_at'    => now(),
        ]);

        Log::debug('ConsumerIdempotencyGuard: event marked processed', [
            'event_id'      => $eventId,
            'consumer_name' => $consumerName,
            'result'        => $result,
        ]);
    }
}
