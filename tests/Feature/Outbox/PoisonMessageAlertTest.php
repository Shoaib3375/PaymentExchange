<?php

declare(strict_types=1);

namespace Tests\Feature\Outbox;

use App\Models\OutboxEvent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * FE-M07 Test I — Poison message triggers critical alert.
 *
 * Verifies:
 *   - When an event is dead-lettered, Log::critical('outbox.poison_message', …) is called.
 *   - Required fields: outbox_event_id, event_type, aggregate_id, retry_count, last_error.
 */
class PoisonMessageAlertTest extends TestCase
{
    public function test_dead_lettered_event_triggers_critical_log_with_required_fields(): void
    {
        // Arrange: insert an event at max_retries.
        $eventId     = (string) Str::uuid();
        $aggregateId = 'agg-' . uniqid();

        OutboxEvent::create([
            'event_id'       => $eventId,
            'event_type'     => 'withdrawal.submitted',
            'aggregate_id'   => $aggregateId,
            'payload'        => ['event_id' => $eventId, 'event_type' => 'withdrawal.submitted'],
            'status'         => 'PENDING',
            'retry_count'    => 5,
            'max_retries'    => 5,
            'last_error'     => 'broker timed out',
            'schema_version' => '1.0',
        ]);

        // Capture critical log calls.
        $poisonMessageCalls = [];

        Log::shouldReceive('critical')
            ->withArgs(function (string $channel, array $context = []) use (&$poisonMessageCalls) {
                if ($channel === 'outbox.poison_message') {
                    $poisonMessageCalls[] = $context;
                }
                return true;
            })
            ->zeroOrMoreTimes();

        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('debug')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('error')->zeroOrMoreTimes();

        // Act: run the relay — processDeadLetterRows() should fire.
        $this->artisan('app:publish-outbox-events')->assertExitCode(0);

        // Assert: at least one outbox.poison_message critical log was emitted.
        $this->assertNotEmpty($poisonMessageCalls,
            'Log::critical(outbox.poison_message) must be called for dead-lettered events');

        // Find the call for our specific event.
        $matched = array_filter($poisonMessageCalls, function (array $context) use ($eventId) {
            return ($context['outbox_event_id'] ?? null) === $eventId;
        });

        $this->assertNotEmpty($matched,
            'outbox.poison_message log call must reference our event_id');

        $call = array_values($matched)[0];
        $this->assertArrayHasKey('outbox_event_id', $call, 'outbox_event_id field required');
        $this->assertArrayHasKey('event_type',      $call, 'event_type field required');
        $this->assertArrayHasKey('aggregate_id',    $call, 'aggregate_id field required');
        $this->assertArrayHasKey('retry_count',     $call, 'retry_count field required');
        $this->assertArrayHasKey('last_error',      $call, 'last_error field required');

        $this->assertSame('withdrawal.submitted', $call['event_type']);
        $this->assertSame($aggregateId, $call['aggregate_id']);
        $this->assertSame(5, $call['retry_count']);
    }
}
