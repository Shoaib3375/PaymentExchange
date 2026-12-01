<?php

declare(strict_types=1);

namespace Tests\Feature\Outbox;

use App\Console\Commands\PublishOutboxEvents;
use App\Models\OutboxEvent;
use App\Services\OutboxPublisherService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * FE-M07 Test A — scheduled_at skipping in the relay.
 *
 * Verifies that the relay respects the scheduled_at column:
 *   - A PENDING event with scheduled_at = NOW() + 1 hour is NOT published.
 *   - A PENDING event with scheduled_at = NULL IS processed.
 */
class OutboxRelayScheduledAtTest extends TestCase
{
    public function test_event_with_future_scheduled_at_is_not_published(): void
    {
        // Arrange: insert a PENDING event scheduled for 1 hour from now.
        $futureEventId = (string) Str::uuid();
        OutboxEvent::create([
            'event_id'       => $futureEventId,
            'event_type'     => 'order.created',
            'payload'        => ['event_id' => $futureEventId, 'event_type' => 'order.created'],
            'status'         => 'PENDING',
            'retry_count'    => 0,
            'max_retries'    => 5,
            'schema_version' => '1.0',
            'scheduled_at'   => now()->addHour(),
        ]);

        // Act: run the relay — use a publisher mock that tracks calls.
        $publisher = $this->createMock(OutboxPublisherService::class);
        $publisher->expects($this->never())->method('publish');
        $publisher->expects($this->never())->method('publishBatch');

        $this->app->instance(OutboxPublisherService::class, $publisher);
        $this->artisan('app:publish-outbox-events')->assertExitCode(0);

        // Assert: row is still PENDING with no published_at.
        $row = OutboxEvent::where('event_id', $futureEventId)->first();
        $this->assertNotNull($row);
        $this->assertSame('PENDING', $row->status);
        $this->assertNull($row->published_at);
    }

    public function test_event_with_null_scheduled_at_is_processed(): void
    {
        // Arrange: insert a PENDING event with no scheduled_at delay.
        $eventId = (string) Str::uuid();
        OutboxEvent::create([
            'event_id'       => $eventId,
            'event_type'     => 'order.created',
            'payload'        => ['event_id' => $eventId, 'event_type' => 'order.created'],
            'status'         => 'PENDING',
            'retry_count'    => 0,
            'max_retries'    => 5,
            'schema_version' => '1.0',
            'scheduled_at'   => null,
        ]);

        // Act: publish succeeds — use a stub that does nothing.
        $publisher = $this->createMock(OutboxPublisherService::class);
        // publishBatch and publish declare void — no return value needed.
        $publisher->expects($this->atLeastOnce())->method('publishBatch');
        $publisher->method('publish');

        $this->app->instance(OutboxPublisherService::class, $publisher);
        $this->artisan('app:publish-outbox-events')->assertExitCode(0);

        // Assert: the row now has published_at set (or status=PUBLISHED).
        $row = OutboxEvent::where('event_id', $eventId)->first();
        $this->assertNotNull($row);
        $this->assertNotNull($row->published_at,
            'Event with null scheduled_at should be published');
    }
}
