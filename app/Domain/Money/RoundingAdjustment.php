<?php

namespace App\Domain\Money;

/**
 * Record of one rounding step (FE-M01, AT-M01-02).
 *
 * residual = exact - rounded. Positive: the rounded amount is smaller than the exact
 * one (the platform keeps the difference unallocated). The recipient of the residual
 * (a rounding account) is PROPOSED, pending owner decision Q4. M01 only records it;
 * nothing is posted to a ledger.
 */
final class RoundingAdjustment
{
    public function __construct(
        public readonly string $operation,
        public readonly RoundingMode $mode,
        public readonly Money $exact,
        public readonly Money $rounded,
        public readonly Money $residual,
    ) {
    }

    public function isZero(): bool
    {
        return $this->residual->isZero();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation,
            'mode' => $this->mode->value,
            'asset_key' => $this->rounded->asset()->key,
            'exact' => $this->exact->toExactString(),
            'rounded' => $this->rounded->toString(),
            'residual' => $this->residual->toExactString(),
        ];
    }
}
