<?php

namespace App\Domain\Money;

/**
 * A rounded Money together with the adjustment that produced it.
 */
final class RoundingResult
{
    public function __construct(
        public readonly Money $money,
        public readonly RoundingAdjustment $adjustment,
    ) {
    }
}
