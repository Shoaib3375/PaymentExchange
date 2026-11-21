<?php

namespace App\Domain\Ledger;

use App\Models\OutboxEvent;
use Illuminate\Support\Str;

/**
 * Default LedgerOutboxWriter: inserts into outbox_events (relayed by the existing
 * PublishOutboxEvents command). Same envelope keys as OutboxEventFactory.
 */
class OutboxTableWriter implements LedgerOutboxWriter
{
    public function write(string $eventType, string $entityType, string $entityId, array $data, ?string $correlationId = null): void
    {
        $eventId = (string) Str::uuid();
        OutboxEvent::query()->create([
            'event_id'   => $eventId,
            'event_type' => $eventType,
            'payload'    => [
                'event_id'       => $eventId,
                'event_type'     => $eventType,
                'event_version'  => '1.0',
                'occurred_at'    => now()->toIso8601ZuluString(),
                'producer'       => 'agio-paymentexchange',
                'correlation_id' => $correlationId ?? (string) Str::uuid(),
                'causation_id'   => null,
                'entity'         => ['type' => $entityType, 'id' => $entityId],
                'data'           => $data,
            ],
        ]);
    }
}