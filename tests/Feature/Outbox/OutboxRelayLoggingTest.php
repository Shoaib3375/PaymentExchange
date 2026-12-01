<?php

declare(strict_types=1);

namespace Tests\Feature\Outbox;

use App\Models\OutboxEvent;
use App\Services\OutboxPublisherService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * FE-M07 Test H — Relay batch structured log contains required fields.
 *
 * Verifies:
 *   - The 'outbox.relay.batch_complete' log entry is emitted with:
 *       batch_size, published, failed, dead_lettered, duration_ms.
 *   - No payload content appears in any log entry emitted by the relay.
 */
class OutboxRelayLoggingTest extends TestCase
{
    public function test_batch_complete_log_contains_required_fields(): void
    {
        // Arrange: insert a PENDING event so the relay has something to process.
        $eventId = (string) Str::uuid();
        OutboxEvent::create([
            'event_id'       => $eventId,
            'event_type'     => 'order.created',
            'payload'        => ['event_id' => $eventId, 'event_type' => 'order.created', 'secret' => 'TOP_SECRET_DATA'],
            'status'         => 'PENDING',
            'retry_count'    => 0,
            'max_retries'    => 5,
            'schema_version' => '1.0',
        ]);

        // Capture log calls.
        $batchCompleteCalls = [];
        $allLogContexts     = [];

        Log::shouldReceive('info')
            ->withArgs(function (string $channel, array $context = []) use (&$batchCompleteCalls, &$allLogContexts) {
                $allLogContexts[] = ['channel' => $channel, 'context' => $context];
                if ($channel === 'outbox.relay.batch_complete') {
                    $batchCompleteCalls[] = $context;
                }
                return true;
            })
            ->zeroOrMoreTimes();

        Log::shouldReceive('debug')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('error')->zeroOrMoreTimes();
        Log::shouldReceive('critical')->zeroOrMoreTimes();

        // Stub publisher to succeed.
        $publisher = $this->createMock(OutboxPublisherService::class);
        // publishBatch and publish declare void — no return value needed.
        $publisher->method('publishBatch');
        $publisher->method('publish');
        $this->app->instance(OutboxPublisherService::class, $publisher);

        // Act: run the relay.
        $this->artisan('app:publish-outbox-events')->assertExitCode(0);

        // Assert 1: batch_complete log was emitted.
        $this->assertNotEmpty($batchCompleteCalls,
            'outbox.relay.batch_complete log entry must be emitted');

        $entry = $batchCompleteCalls[0];
        $this->assertArrayHasKey('batch_size',    $entry, 'batch_size field required');
        $this->assertArrayHasKey('published',     $entry, 'published field required');
        $this->assertArrayHasKey('failed',        $entry, 'failed field required');
        $this->assertArrayHasKey('dead_lettered', $entry, 'dead_lettered field required');
        $this->assertArrayHasKey('duration_ms',   $entry, 'duration_ms field required');

        // Assert 2: no log entry contains payload content.
        // The relay must never log the word 'TOP_SECRET_DATA' or any payload field.
        foreach ($allLogContexts as $log) {
            $serialised = json_encode($log['context']);
            $this->assertStringNotContainsString('TOP_SECRET_DATA', $serialised,
                "Log entry '{$log['channel']}' must not contain payload content");
        }
    }
}
