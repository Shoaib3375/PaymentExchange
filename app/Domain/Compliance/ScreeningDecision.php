<?php

declare(strict_types=1);

namespace App\Domain\Compliance;

use App\Services\OrderManualReviewService;

final class ScreeningDecision
{
    public const PROCEED = 'PROCEED';

    public const PAUSE_SCREENING_UNAVAILABLE = 'PAUSE_SCREENING_UNAVAILABLE';

    public const PAUSE_SCREENING_HIT = 'PAUSE_SCREENING_HIT';

    public function __construct(
        public readonly string $outcome,
        public readonly string $driver = 'null',
        /** Internal code only. Never shown to the customer. */
        public readonly ?string $detail = null,
    ) {}

    public function isPause(): bool
    {
        return $this->outcome !== self::PROCEED;
    }

    /** Internal manual-review reason code for a pause. Null for PROCEED. */
    public function manualReviewReason(): ?string
    {
        return match ($this->outcome) {
            self::PAUSE_SCREENING_UNAVAILABLE => OrderManualReviewService::REASON_SCREENING_UNAVAILABLE,
            self::PAUSE_SCREENING_HIT => OrderManualReviewService::REASON_SCREENING_HIT,
            default => null,
        };
    }
}
