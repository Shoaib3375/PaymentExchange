<?php

namespace App\Domain\Money\Fx;

use App\Domain\Money\AssetId;
use App\Domain\Money\DecimalString;
use App\Domain\Money\Exceptions\MoneyException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode as BrickRoundingMode;
use DateTimeImmutable;

/**
 * Market rate for a base/quote pair: quote units per one base unit (FE-M01, gap 1.9).
 *
 * bid <= mid <= ask. The customer SELLs base at the bid and BUYs base at the ask.
 * $providerRate is the raw provider rate before any platform spread, when known.
 * Rates carry at most RATE_SCALE decimal places and are stored as decimal strings.
 * Additive: no existing exchange path uses this class.
 */
final class Rate
{
    public const RATE_SCALE = 18;

    private function __construct(
        public readonly AssetId $base,
        public readonly AssetId $quote,
        public readonly BigDecimal $bid,
        public readonly BigDecimal $ask,
        public readonly BigDecimal $mid,
        public readonly ?BigDecimal $providerRate,
        public readonly string $source,
        public readonly DateTimeImmutable $observedAt,
    ) {
    }

    public static function of(
        AssetId $base,
        AssetId $quote,
        string $bid,
        string $ask,
        string $source,
        DateTimeImmutable $observedAt,
        ?string $mid = null,
        ?string $providerRate = null,
    ): self {
        if ($base->key === $quote->key) {
            throw new MoneyException('Rate base and quote must be different assets.');
        }
        if ($source === '' || strlen($source) > 100) {
            throw new MoneyException('Rate source must be 1-100 characters.');
        }

        $bidD = self::positiveRate($bid);
        $askD = self::positiveRate($ask);
        if ($bidD->isGreaterThan($askD)) {
            throw new MoneyException('Bid must not exceed ask.');
        }

        $midD = $mid === null
            ? $bidD->plus($askD)->dividedBy('2', self::RATE_SCALE, BrickRoundingMode::HalfEven)
            : self::positiveRate($mid);
        if ($midD->isLessThan($bidD) || $midD->isGreaterThan($askD)) {
            throw new MoneyException('Mid must lie between bid and ask.');
        }

        return new self(
            $base,
            $quote,
            $bidD,
            $askD,
            $midD,
            $providerRate === null ? null : self::positiveRate($providerRate),
            $source,
            $observedAt,
        );
    }

    /** Rate the customer gets for the direction (ask for BUY, bid for SELL). */
    public function rateFor(Direction $direction): BigDecimal
    {
        return $direction === Direction::BUY ? $this->ask : $this->bid;
    }

    /** ask - bid, plain decimal string. */
    public function spread(): string
    {
        return (string) $this->ask->minus($this->bid);
    }

    /** (ask - bid) / mid in basis points, 8 decimal places, HALF_UP. */
    public function spreadBps(): string
    {
        return (string) $this->ask->minus($this->bid)
            ->multipliedBy('10000')
            ->dividedBy($this->mid, 8, BrickRoundingMode::HalfUp);
    }

    private static function positiveRate(string $value): BigDecimal
    {
        $d = DecimalString::parse($value, self::RATE_SCALE, false);
        if ($d->isZero()) {
            throw new MoneyException('Rate must be positive.');
        }

        return $d;
    }
}
