<?php

declare(strict_types=1);

namespace Tests\Unit\Outbox;

use App\Models\OutboxEvent;
use App\Services\Outbox\EventSchemaRegistry;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * FE-M07 Test G — EventSchemaRegistry and schema-mismatch dead-letter flow.
 *
 * Verifies:
 *   - isCompatible() returns false for an unknown version.
 *   - isCompatible() returns true for a known version.
 *   - A consumer processing an event with an incompatible schema version moves
 *     the row to DEAD and sets last_error containing 'unknown_schema_version'.
 */
class EventSchemaRegistryTest extends TestCase
{
    public function test_is_compatible_returns_false_for_unknown_version(): void
    {
        $this->assertFalse(
            EventSchemaRegistry::isCompatible('order.created', '99.9'),
            'Unknown schema version must return false'
        );
    }

    public function test_is_compatible_returns_false_for_unknown_event_type(): void
    {
        $this->assertFalse(
            EventSchemaRegistry::isCompatible('some.unknown.event.type', '1.0'),
            'Unknown event_type must return false'
        );
    }

    public function test_is_compatible_returns_true_for_known_version(): void
    {
        $this->assertTrue(
            EventSchemaRegistry::isCompatible('order.created', '1.0'),
            'Known event_type + compatible version must return true'
        );
    }

    public function test_current_version_returns_1_0_for_known_type(): void
    {
        $this->assertSame('1.0', EventSchemaRegistry::currentVersion('order.created'));
    }

    public function test_current_version_returns_1_0_for_unknown_type(): void
    {
        // Falls back to '1.0' for safety rather than throwing.
        $this->assertSame('1.0', EventSchemaRegistry::currentVersion('totally.unknown.type'));
    }

    public function test_all_schemas_returns_array_with_known_entries(): void
    {
        $schemas = EventSchemaRegistry::allSchemas();

        $this->assertIsArray($schemas);
        $this->assertArrayHasKey('order.created', $schemas);
        $this->assertArrayHasKey('withdrawal.submitted', $schemas);
        $this->assertArrayHasKey('system.dead_letter_detected', $schemas);
    }

    /**
     * Integration: ProcessOutboxEventJob moves an event to DEAD and sets
     * last_error='unknown_schema_version:<version>' when schema is incompatible.
     */
    public function test_consumer_moves_incompatible_schema_event_to_dead(): void
    {
        // Insert a PENDING event with schema_version='99.9' for 'order.created'.
        $eventId = (string) Str::uuid();
        OutboxEvent::create([
            'event_id'       => $eventId,
            'event_type'     => 'order.created',
            'payload'        => ['event_id' => $eventId, 'event_type' => 'order.created', 'event_version' => '99.9'],
            'status'         => 'PENDING',
            'retry_count'    => 0,
            'max_retries'    => 5,
            'schema_version' => '99.9',
        ]);

        // Simulate the consumer by dispatching a concrete ProcessOutboxEventJob subclass.
        // We use an anonymous subclass since the base class is abstract.
        $consumer = new class (['event_id' => $eventId, 'event_type' => 'order.created', 'event_version' => '99.9']) extends \App\Jobs\ProcessOutboxEventJob {
            protected string $consumerName = 'test-schema-mismatch-consumer';

            protected function processEvent(array $envelope): void
            {
                // Business logic — must NOT be reached for incompatible schema.
                throw new \RuntimeException('processEvent must not be called for schema-mismatch events');
            }
        };

        // Dispatch synchronously via the guard.
        $guard = new \App\Services\Outbox\ConsumerIdempotencyGuard();
        $consumer->handle($guard);

        // Assert: the event is now DEAD.
        $row = OutboxEvent::where('event_id', $eventId)->first();
        $this->assertNotNull($row);
        $this->assertSame('DEAD', $row->status,
            'Event with incompatible schema version must be moved to DEAD');

        $this->assertStringContainsString(
            'unknown_schema_version',
            $row->last_error ?? '',
            'last_error must contain "unknown_schema_version"'
        );

        // Assert: system.dead_letter_detected notification inserted.
        $notification = OutboxEvent::where('event_type', 'system.dead_letter_detected')
            ->whereRaw("payload->>'original_event_id' = ?", [$eventId])
            ->first();
        $this->assertNotNull($notification,
            'system.dead_letter_detected outbox event must be inserted for schema mismatch');
    }
}
