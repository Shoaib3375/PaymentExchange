<?php

declare(strict_types=1);

namespace App\Domain\Audit;

use InvalidArgumentException;

/**
 * Value object / DTO for a single financial audit entry.
 *
 * Rules:
 *   - action, entity_type, entity_id must not be empty strings.
 *   - stream_id defaults to "default:YYYY-MM" of the current month.
 *   - before_state and after_state must NOT contain PII fields.
 *     The FinancialAuditWriter enforces this at write time; callers should
 *     also apply allow-lists before constructing this DTO.
 *   - Money amounts in before_state/after_state MUST be decimal strings,
 *     never PHP floats.
 */
final class FinancialAuditEntry
{
    public readonly string $streamId;

    /**
     * @param  array<string,mixed>|null  $beforeState  No PII. Amounts as decimal strings.
     * @param  array<string,mixed>|null  $afterState   No PII. Amounts as decimal strings.
     */
    public function __construct(
        public readonly string  $action,
        public readonly string  $entityType,
        public readonly string  $entityId,
        public readonly ?int    $actorId               = null,
        public readonly ?string $actorType             = null,
        public readonly ?array  $beforeState           = null,
        public readonly ?array  $afterState            = null,
        public readonly ?string $reason                = null,
        public readonly ?string $sourceIp              = null,
        public readonly ?string $requestId             = null,
        public readonly ?string $correlationId         = null,
        public readonly ?string $relatedTransactionId  = null,
        public readonly ?string $approvalReference     = null,
        ?string                 $streamId              = null,
    ) {
        if ($this->action === '') {
            throw new InvalidArgumentException('FinancialAuditEntry: action must not be empty.');
        }
        if ($this->entityType === '') {
            throw new InvalidArgumentException('FinancialAuditEntry: entity_type must not be empty.');
        }
        if ($this->entityId === '') {
            throw new InvalidArgumentException('FinancialAuditEntry: entity_id must not be empty.');
        }

        $this->streamId = $streamId ?? ('default:' . now()->format('Y-m'));
    }
}
