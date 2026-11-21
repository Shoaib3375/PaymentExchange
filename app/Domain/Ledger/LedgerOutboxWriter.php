<?php

namespace App\Domain\Ledger;

/**
 * Writes the outbox event of a ledger operation. Must be called inside the posting transaction
 * so the event and the journal commit or roll back together.
 */
interface LedgerOutboxWriter
{
    /** @param array<string,mixed> $data PII-free event data */
    public function write(string $eventType, string $entityType, string $entityId, array $data, ?string $correlationId = null): void;
}