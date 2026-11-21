<?php

namespace App\Domain\Ledger;

use Carbon\CarbonImmutable;

/** Result of a posting. `replayed` is true when the idempotency key matched an earlier posting. */
final class PostingResult
{
    public function __construct(
        public readonly int $journalId,
        public readonly string $uuid,
        public readonly string $postingReference,
        public readonly string $contentHash,
        public readonly CarbonImmutable $bookedAt,
        public readonly string $periodCode,
        public readonly bool $replayed,
    ) {
    }

    public function asReplay(): self
    {
        return new self($this->journalId, $this->uuid, $this->postingReference, $this->contentHash, $this->bookedAt, $this->periodCode, true);
    }
}