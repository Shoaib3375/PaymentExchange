<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Outbox\ConsumerIdempotencyGuard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
 *   - Calling ConsumerIdempotencyGuard::isDuplicate() before any work.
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
     * Idempotency is enforced here. Subclasses must not override handle().
     */
    final public function handle(ConsumerIdempotencyGuard $guard): void
    {
        $this->envelope = $this->rawEnvelope;
        $eventId        = $this->envelope['event_id'] ?? null;

        if (! $eventId) {
            Log::warning('ProcessOutboxEventJob: missing event_id in envelope', [
                'consumer' => $this->consumerName,
            ]);
            return;
        }

        // Fast path: check for duplicate before opening a transaction.
        if ($guard->isDuplicate($eventId, $this->consumerName)) {
            Log::info('ProcessOutboxEventJob: duplicate event — acking without processing', [
                'event_id' => $eventId,
                'consumer' => $this->consumerName,
            ]);
            return;
        }

        DB::transaction(function () use ($guard, $eventId) {
            // Re-check inside the transaction for race-condition safety.
            if ($guard->isDuplicate($eventId, $this->consumerName)) {
                Log::info('ProcessOutboxEventJob: duplicate detected inside transaction — skipping', [
                    'event_id' => $eventId,
                    'consumer' => $this->consumerName,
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
}
