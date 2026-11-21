<?php

namespace App\Domain\Ledger;

use App\Models\LedgerAuditEvent;
use LogicException;

/**
 * Writes append-only ledger audit evidence. `meta` keys are restricted to an allow-list so no
 * PII or secret can be stored by mistake. The full audit trail is FE-M03.
 */
class LedgerAuditWriter
{
    private const META_KEYS = ['posting_reference', 'entry_kind', 'reference_type', 'reference_id', 'period',
        'original_posting_reference', 'assets'];

    /** @param array<string,mixed> $meta */
    public function write(
        string $event,
        ?int $journalId,
        ?int $periodId,
        string $actorType,
        ?int $actorId,
        ?string $approverType,
        ?int $approverId,
        ?string $reason,
        ?string $contentHash,
        ?string $correlationId,
        array $meta = [],
    ): void {
        $unknown = array_diff(array_keys($meta), self::META_KEYS);
        if ($unknown !== []) {
            throw new LogicException('Ledger audit meta keys not allowed: ' . implode(', ', $unknown));
        }
        LedgerAuditEvent::query()->create([
            'event'                => $event,
            'journal_entry_id'     => $journalId,
            'accounting_period_id' => $periodId,
            'actor_type'           => $actorType,
            'actor_id'             => $actorId,
            'approver_type'        => $approverType,
            'approver_id'          => $approverId,
            'reason'               => $reason,
            'content_hash'         => $contentHash,
            'correlation_id'       => $correlationId,
            'meta'                 => $meta,
        ]);
    }
}
