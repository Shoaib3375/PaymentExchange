<?php

namespace App\Domain\Ledger;

use Carbon\CarbonImmutable;

/**
 * Context of a reversal or a difference adjustment: who, why, who approved, and the caller's
 * idempotency key (for example "reversal:<posting_reference>"). Immutable.
 */
final class CorrectionRequest
{
    public function __construct(
        public readonly string $idempotencyKey,
        public readonly string $reason,
        public readonly string $actorType,
        public readonly ?int $actorId,
        public readonly ?string $approverType = null,
        public readonly ?int $approverId = null,
        public readonly ?CarbonImmutable $valueDate = null,
        public readonly ?string $correlationId = null,
        public readonly ?string $workflowId = null,
        public readonly ?string $sourceEventId = null,
    ) {
    }
}