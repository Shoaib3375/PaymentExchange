<?php

namespace App\Domain\Ledger;

use Carbon\CarbonImmutable;

/**
 * Input of LedgerPostingService::post(). Immutable. The caller never sets booking time,
 * period or posting reference: the service owns them.
 */
final class JournalDraft
{
    /**
     * @param list<JournalLine> $lines
     */
    public function __construct(
        public readonly string $idempotencyKey,
        public readonly string $entryKind,
        public readonly string $referenceType,
        public readonly int $referenceId,
        public readonly string $description,
        public readonly array $lines,
        public readonly string $actorType = 'system',
        public readonly ?int $actorId = null,
        public readonly ?string $approverType = null,
        public readonly ?int $approverId = null,
        public readonly ?string $reason = null,
        public readonly ?CarbonImmutable $valueDate = null,
        public readonly ?string $correlationId = null,
        public readonly ?string $workflowId = null,
        public readonly ?string $sourceEventId = null,
        public readonly ?int $rateSnapshotId = null,
    ) {
    }

    /** Copy with some constructor arguments replaced. @param array<string,mixed> $changes */
    public function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }
}