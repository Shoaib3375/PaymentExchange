<?php

declare(strict_types=1);

namespace Tests\Feature\Outbox;

use App\Models\OutboxEvent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * FE-M07 Test B — Dead-letter after max_retries.
 *
 * Verifies that:
 *   - A PENDING event with retry_count >= max_retries is moved to DEAD.
 *   - A system.dead_letter_detected outbox event is inserted.
 *   - Log::critical('outbox.poison_message', …) is called.
 */
class OutboxRelayDeadLetterTest extends TestCase
{
    public function test_exhausted_event_is_moved_to_dead_and_notification_inserted(): void
    {
        // Arrange: insert a PENDING event with retry_count at max.
        $eventId = (string) Str::uuid();
        OutboxEvent::create([
            'event_id'       => $eventId,
            'event_type'     => 'withdrawal.submitted',
            'aggregate_id'   => 'agg-' . uniqid(),
            'payload'        => ['event_id' => $eventId, 'event_type' => 'withdrawal.submitted'],
            'status'         => 'PENDING',
            'retry_count'    => 5,   // == max_retries
            'max_retries'    => 5,
            'last_error'     => 'simulated broker timeout',
            'schema_version' => '1.0',
        ]);

        // Spy on Log::critical to capture outbox.poison_message calls.
        $criticalCalls = [];
        Log::shouldReceive('critical')
            ->withArgs(function (string $channel, array $context) use (&$criticalCalls) {
                if ($channel === 'outbox.poison_message') {
                    $criticalCalls[] = $context;
                }
                return true;
            })
            ->zeroOrMoreTimes();

        // Also allow other Log calls so the command does not blow up.
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('debug')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('error')->zeroOrMoreTimes();

        // Act: run the relay. publishBatch should NOT be called for this row.
        $this->artisan('app:publish-outbox-events')->assertExitCode(0);

        // Assert 1: original event is now DEAD.
        $row = OutboxEvent::where('event_id', $eventId)->first();
        $this->assertNotNull($row);
        $this->assertSame('DEAD', $row->status,
            'Event with retry_count >= max_retries must be moved to DEAD');

        // Assert 2: system.dead_letter_detected notification was inserted.
        // The relay may have already published it in the same run, so accept
        // PENDING or PUBLISHED — the row must exist regardless.
        $notification = OutboxEvent::where('event_type', 'system.dead_letter_detected')
            ->whereRaw("payload->>'original_event_id' = ?", [$eventId])
            ->first();
        $this->assertNotNull($notification,
            'system.dead_letter_detected outbox event must be inserted');
        $this->assertContains($notification->status, ['PENDING', 'PUBLISHED'],
            'Notification row must be PENDING or PUBLISHED (not DEAD/FAILED)');

        // Assert 3: Log::critical was called with 'outbox.poison_message'.
        $this->assertNotEmpty($criticalCalls,
            'Log::critical(outbox.poison_message) must be called for each dead-lettered event');

        $call = $criticalCalls[0];
        $this->assertArrayHasKey('outbox_event_id', $call);
        $this->assertArrayHasKey('event_type', $call);
        $this->assertArrayHasKey('retry_count', $call);
        $this->assertArrayHasKey('last_error', $call);
    }
}
