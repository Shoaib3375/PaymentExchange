<?php

declare(strict_types=1);

namespace Tests\Feature\Outbox;

use App\Models\OutboxEvent;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * FE-M07 Test C — Stuck event detection command.
 *
 * Verifies:
 *   - An event with status=PUBLISHING and updated_at > staleness threshold is
 *     reset to PENDING when the command runs without --dry-run.
 *   - With --dry-run the row status is NOT changed.
 *   - Idempotency: running twice on a row already reset to PENDING is safe.
 */
class DetectStuckOutboxCommandTest extends TestCase
{
    public function test_stuck_publishing_event_is_reset_to_pending(): void
    {
        // Arrange: insert event stuck in PUBLISHING with updated_at 10 minutes ago.
        $eventId = (string) Str::uuid();
        $row = OutboxEvent::create([
            'event_id'       => $eventId,
            'event_type'     => 'order.created',
            'payload'        => ['event_id' => $eventId],
            'status'         => 'PUBLISHING',
            'retry_count'    => 0,
            'max_retries'    => 5,
            'schema_version' => '1.0',
        ]);

        // Force updated_at to 10 minutes ago to exceed the default 5-minute threshold.
        OutboxEvent::where('event_id', $eventId)
            ->update(['updated_at' => now()->subMinutes(10)]);

        // Act: run command with a 300-second (5-minute) staleness threshold.
        $this->artisan('fintech:detect-stuck-outbox', ['--staleness-seconds' => 300])
            ->assertExitCode(0);

        // Assert: row is now PENDING.
        $updated = OutboxEvent::where('event_id', $eventId)->first();
        $this->assertSame('PENDING', $updated->status,
            'Stuck PUBLISHING event should be reset to PENDING');
    }

    public function test_dry_run_does_not_reset_stuck_event(): void
    {
        // Arrange: insert a stuck PUBLISHING event.
        $eventId = (string) Str::uuid();
        OutboxEvent::create([
            'event_id'       => $eventId,
            'event_type'     => 'order.created',
            'payload'        => ['event_id' => $eventId],
            'status'         => 'PUBLISHING',
            'retry_count'    => 0,
            'max_retries'    => 5,
            'schema_version' => '1.0',
        ]);

        // Force updated_at to 10 minutes ago.
        OutboxEvent::where('event_id', $eventId)
            ->update(['updated_at' => now()->subMinutes(10)]);

        // Act: run with --dry-run.
        $this->artisan('fintech:detect-stuck-outbox', [
            '--staleness-seconds' => 300,
            '--dry-run'           => true,
        ])->assertExitCode(0);

        // Assert: status still PUBLISHING after dry-run.
        $row = OutboxEvent::where('event_id', $eventId)->first();
        $this->assertSame('PUBLISHING', $row->status,
            '--dry-run must not reset stuck events');
    }

    public function test_idempotency_running_twice_is_safe(): void
    {
        // Arrange: insert a stuck PUBLISHING event.
        $eventId = (string) Str::uuid();
        OutboxEvent::create([
            'event_id'       => $eventId,
            'event_type'     => 'order.created',
            'payload'        => ['event_id' => $eventId],
            'status'         => 'PUBLISHING',
            'retry_count'    => 0,
            'max_retries'    => 5,
            'schema_version' => '1.0',
        ]);

        OutboxEvent::where('event_id', $eventId)
            ->update(['updated_at' => now()->subMinutes(10)]);

        // Act: run twice.
        $this->artisan('fintech:detect-stuck-outbox', ['--staleness-seconds' => 300])
            ->assertExitCode(0);
        $this->artisan('fintech:detect-stuck-outbox', ['--staleness-seconds' => 300])
            ->assertExitCode(0);

        // Assert: row ended up PENDING (the second run finds no PUBLISHING rows — idempotent).
        $row = OutboxEvent::where('event_id', $eventId)->first();
        $this->assertSame('PENDING', $row->status,
            'Row should be PENDING after first reset; second run should not error');
    }
}
