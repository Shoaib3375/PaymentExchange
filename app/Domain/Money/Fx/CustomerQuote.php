<?php

namespace App\Domain\Money\Fx;

use App\Domain\Money\Exceptions\AssetMismatchException;
use App\Domain\Money\Exceptions\MoneyException;
use App\Domain\Money\Money;
use App\Domain\Money\RoundingAdjustment;
use App\Domain\Money\RoundingMode;
use DateTimeImmutable;

/**
 * Customer-facing quote built from a Rate (FE-M01, AT-M01-04).
 *
 * baseAmount is the base-asset side the customer asked for (BUY: receives it;
 * SELL: gives it). quoteAmount is the other side, computed once from the stored
 * rate, rounded once with the declared mode, and never recomputed later: a quote
 * rehydrated from a rate snapshot carries these stored values.
 * $fee is informational and charged in the quote asset on top of quoteAmount.
 * Fee policy and who bears the rounding residual are PROPOSED (Q4) and not applied here.
 */
final class CustomerQuote
{
    public function __construct(
        public readonly Rate $rate,
        public readonly Direction $direction,
        public readonly Money $baseAmount,
        public readonly Money $quoteAmount,
        public readonly Money $fee,
        public readonly RoundingAdjustment $rounding,
        public readonly DateTimeImmutable $quotedAt,
        public readonly DateTimeImmutable $expiresAt,
        public readonly string $pricingVersion,
    ) {
        if (! $baseAmount->asset()->equals($rate->base) || ! $quoteAmount->asset()->equals($rate->quote)) {
            throw new AssetMismatchException('Quote amounts must match the rate base and quote assets.');
        }
        if (! $fee->asset()->equals($rate->quote)) {
            throw new AssetMismatchException('Quote fee must be in the quote asset.');
        }
        if ($expiresAt <= $quotedAt) {
            throw new MoneyException('Quote expiry must be after the quote time.');
        }
        if ($pricingVersion === '' || strlen($pricingVersion) > 20) {
            throw new MoneyException('Pricing version must be 1-20 characters.');
        }
    }

    public static function create(
        Rate $rate,
        Direction $direction,
        Money $baseAmount,
        RoundingMode $mode,
        DateTimeImmutable $quotedAt,
        int $ttlSeconds,
        string $pricingVersion = 'v1',
        ?Money $fee = null,
        string $operation = 'quote',
    ): self {
        if ($ttlSeconds < 1) {
            throw new MoneyException('Quote TTL must be at least one second.');
        }
        if (! $baseAmount->asset()->equals($rate->base)) {
            throw new AssetMismatchException('Base amount must be in the rate base asset.');
        }
        if (! $baseAmount->isPositive()) {
            throw new MoneyException('Base amount must be positive.');
        }

        $exact = $baseAmount->convertTo($rate->quote, (string) $rate->rateFor($direction));
        $result = $exact->round($mode, $operation);

        return new self(
            $rate,
            $direction,
            $baseAmount,
            $result->money,
            $fee ?? Money::zero($rate->quote),
            $result->adjustment,
            $quotedAt,
            $quotedAt->modify("+{$ttlSeconds} seconds"),
            $pricingVersion,
        );
    }

    /** Rate the customer was quoted (ask for BUY, bid for SELL). */
    public function customerRate(): string
    {
        return (string) $this->rate->rateFor($this->direction);
    }

    public function isExpiredAt(DateTimeImmutable $now): bool
    {
        return $now >= $this->expiresAt;
    }
}
