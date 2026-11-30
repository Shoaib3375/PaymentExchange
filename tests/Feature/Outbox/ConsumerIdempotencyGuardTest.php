<?php

declare(strict_types=1);

namespace Tests\Feature\Outbox;

use App\Services\Outbox\ConsumerIdempotencyGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * FE-M07 Test D — Consumer idempotency guard.
 *
 * Verifies:
 *   - isDuplicate() returns true when a processed_outbox_events row exists.
 *   - isDuplicate() returns false for an unseen event_id.
 *   - markProcessed() inserts a row and subsequent isDuplicate() returns true.
 *   - A consumer that calls isDuplicate() early-returns without executing
 *     business logic when a duplicate is detected.
 */
class ConsumerIdempotencyGuardTest extends TestCase
{
    private ConsumerIdempotencyGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->guard = new ConsumerIdempotencyGuard();
    }

    public function test_is_duplicate_returns_true_for_existing_row(): void
    {
        $eventId      = (string) Str::uuid();
        $consumerName = 'TestConsumer';

        // Insert directly into processed_outbox_events.
        DB::table('processed_outbox_events')->insert([
            'event_id'      => $eventId,
            'consumer_name' => $consumerName,
            'processed_at'  => now(),
            'result'        => 'ok',
            'created_at'    => now(),
        ]);

        $this->assertTrue(
            $this->guard->isDuplicate($eventId, $consumerName),
            'isDuplicate() must return true when a processed_outbox_events row exists'
        );
    }

    public function test_is_duplicate_returns_false_for_new_event(): void
    {
        $eventId      = (string) Str::uuid();
        $consumerName = 'TestConsumer';

        $this->assertFalse(
            $this->guard->isDuplicate($eventId, $consumerName),
            'isDuplicate() must return false for an event not yet processed'
        );
    }

    public function test_mark_processed_inserts_row_and_subsequent_check_returns_true(): void
    {
        $eventId      = (string) Str::uuid();
        $consumerName = 'TestConsumer';

        $this->assertFalse($this->guard->isDuplicate($eventId, $consumerName));

        DB::transaction(function () use ($eventId, $consumerName) {
            $this->guard->markProcessed($eventId, $consumerName);
        });

        $this->assertTrue($this->guard->isDuplicate($eventId, $consumerName));
    }

    public function test_consumer_returns_early_on_duplicate_without_business_logic(): void
    {
        $eventId      = (string) Str::uuid();
        $consumerName = 'TestConsumerBusiness';

        // Pre-mark as processed.
        DB::table('processed_outbox_events')->insert([
            'event_id'      => $eventId,
            'consumer_name' => $consumerName,
            'processed_at'  => now(),
            'result'        => 'ok',
            'created_at'    => now(),
        ]);

        // Simulate a consumer that tracks whether business logic ran.
        $businessLogicExecuted = false;

        $guard = $this->guard;
        DB::transaction(function () use ($guard, $eventId, $consumerName, &$businessLogicExecuted) {
            if ($guard->isDuplicate($eventId, $consumerName)) {
                // Early return — business logic must NOT run.
                return;
            }

            $businessLogicExecuted = true;
            $guard->markProcessed($eventId, $consumerName);
        });

        $this->assertFalse(
            $businessLogicExecuted,
            'Business logic must not execute when a duplicate event is detected'
        );
    }

    public function test_different_consumers_process_same_event_independently(): void
    {
        $eventId        = (string) Str::uuid();
        $consumerA      = 'ConsumerA';
        $consumerB      = 'ConsumerB';

        // Mark processed by consumer A only.
        DB::table('processed_outbox_events')->insert([
            'event_id'      => $eventId,
            'consumer_name' => $consumerA,
            'processed_at'  => now(),
            'result'        => 'ok',
            'created_at'    => now(),
        ]);

        $this->assertTrue($this->guard->isDuplicate($eventId, $consumerA));
        $this->assertFalse($this->guard->isDuplicate($eventId, $consumerB),
            'Different consumers must track deduplication independently');
    }
}
