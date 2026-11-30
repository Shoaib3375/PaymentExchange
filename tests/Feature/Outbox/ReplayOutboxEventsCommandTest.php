<?php

declare(strict_types=1);

namespace Tests\Feature\Outbox;

use App\Models\OutboxEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * FE-M07 Test E — Replay command inserts new PENDING rows, never mutates originals.
 *
 * Verifies:
 *   - Original PUBLISHED row is unchanged after replay (same event_id, same status).
 *   - A new PENDING row is inserted with replay_of = original event_id.
 *   - Without --confirm, nothing is inserted (dry-run default).
 */
class ReplayOutboxEventsCommandTest extends TestCase
{
    public function test_replay_inserts_new_pending_row_and_does_not_mutate_original(): void
    {
        // Arrange: insert a PUBLISHED event.
        $originalEventId = (string) Str::uuid();
        OutboxEvent::create([
            'event_id'       => $originalEventId,
            'event_type'     => 'order.created',
            'aggregate_type' => 'order',
            'aggregate_id'   => 'order-' . uniqid(),
            'payload'        => ['event_id' => $originalEventId, 'event_type' => 'order.created'],
            'status'         => 'PUBLISHED',
            'retry_count'    => 0,
            'max_retries'    => 5,
            'schema_version' => '1.0',
            'published_at'   => now()->subMinutes(5),
        ]);

        $countBefore = OutboxEvent::count();

        // Act: replay with --confirm.
        $this->artisan('fintech:replay-outbox', [
            '--event-id' => $originalEventId,
            '--confirm'  => true,
        ])->assertExitCode(0);

        // Assert 1: original row is unchanged.
        $original = OutboxEvent::where('event_id', $originalEventId)->first();
        $this->assertNotNull($original);
        $this->assertSame('PUBLISHED', $original->status,
            'Original row must remain PUBLISHED after replay');
        $this->assertSame($originalEventId, $original->event_id,
            'Original event_id must not change');

        // Assert 2: a new PENDING row was inserted.
        $this->assertSame($countBefore + 1, OutboxEvent::count(),
            'Exactly one new outbox_events row must be inserted');

        $replay = OutboxEvent::where('replay_of', $originalEventId)->first();
        $this->assertNotNull($replay,
            'New row must have replay_of = original event_id');
        $this->assertSame('PENDING', $replay->status,
            'New replay row must have status=PENDING');
        $this->assertNotSame($originalEventId, $replay->event_id,
            'Replay row must have a different event_id');
    }

    public function test_without_confirm_nothing_is_inserted(): void
    {
        // Arrange: insert a PUBLISHED event.
        $originalEventId = (string) Str::uuid();
        OutboxEvent::create([
            'event_id'       => $originalEventId,
            'event_type'     => 'order.created',
            'payload'        => ['event_id' => $originalEventId],
            'status'         => 'PUBLISHED',
            'retry_count'    => 0,
            'max_retries'    => 5,
            'schema_version' => '1.0',
            'published_at'   => now()->subMinutes(5),
        ]);

        $countBefore = OutboxEvent::count();

        // Act: dry-run (no --confirm).
        $this->artisan('fintech:replay-outbox', [
            '--event-id' => $originalEventId,
        ])->assertExitCode(0);

        // Assert: no new row inserted.
        $this->assertSame($countBefore, OutboxEvent::count(),
            'Without --confirm, no rows should be inserted');
    }

    public function test_replay_works_for_dead_events_too(): void
    {
        // Arrange: insert a DEAD event.
        $deadEventId = (string) Str::uuid();
        OutboxEvent::create([
            'event_id'       => $deadEventId,
            'event_type'     => 'withdrawal.submitted',
            'payload'        => ['event_id' => $deadEventId],
            'status'         => 'DEAD',
            'retry_count'    => 5,
            'max_retries'    => 5,
            'last_error'     => 'broker unreachable',
            'schema_version' => '1.0',
        ]);

        $countBefore = OutboxEvent::count();

        $this->artisan('fintech:replay-outbox', [
            '--event-id' => $deadEventId,
            '--confirm'  => true,
        ])->assertExitCode(0);

        // Original is still DEAD.
        $original = OutboxEvent::where('event_id', $deadEventId)->first();
        $this->assertSame('DEAD', $original->status);

        // A new PENDING row was inserted.
        $this->assertGreaterThan($countBefore, OutboxEvent::count());
        $replay = OutboxEvent::where('replay_of', $deadEventId)->first();
        $this->assertNotNull($replay);
        $this->assertSame('PENDING', $replay->status);
    }
}
