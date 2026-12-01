<?php

namespace App\Domain\Money;

use App\Domain\Money\Exceptions\AssetMismatchException;
use App\Domain\Money\Exceptions\InvalidAmountException;
use App\Domain\Money\Exceptions\MoneyException;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use JsonSerializable;

/**
 * Immutable amount of one canonical asset (FE-M01, AT-M01-01/02/03).
 *
 * Arithmetic uses brick/math BigDecimal (declared in composer.json, installed, D-10).
 * brick/money's Currency/Money classes are not used: they key amounts by an ISO-style
 * currency object, while this domain keys amounts by the canonical `asset_key` with
 * registry decimals. The decision is recorded in m01-impl-money.md. No floats are
 * accepted or produced anywhere.
 *
 * Two states:
 *  - rounded:   scale equals the asset decimals. Created by of(), zero(), ofMinorUnits(),
 *               round() and allocate(). Only a rounded amount can be serialized for APIs.
 *  - intermediate: scale above the asset decimals, produced by multiply()/divide().
 *               Keeps full precision until the declared rounding boundary.
 *
 * Additive: no existing code uses this class.
 */
final class Money implements JsonSerializable
{
    /** Scale used for division when the caller gives none (at least the asset decimals). */
    public const INTERMEDIATE_SCALE = 18;

    private function __construct(
        private readonly AssetId $asset,
        private readonly BigDecimal $amount,
    ) {
    }

    /**
     * Strict boundary constructor: canonical decimal string, at most the asset decimals.
     *
     * @throws InvalidAmountException
     */
    public static function of(AssetId $asset, mixed $amount): self
    {
        $decimal = DecimalString::parse($amount, $asset->decimals);

        return new self($asset, $decimal->toScale($asset->decimals));
    }

    /**
     * Rehydrate a stored intermediate or exact amount (any scale). For persistence
     * layers only; user input must go through of().
     *
     * @throws InvalidAmountException
     */
    public static function ofExact(AssetId $asset, mixed $amount): self
    {
        $decimal = DecimalString::parse($amount);
        if ($decimal->getScale() < $asset->decimals) {
            $decimal = $decimal->toScale($asset->decimals);
        }

        return new self($asset, $decimal);
    }

    public static function zero(AssetId $asset): self
    {
        return new self($asset, BigDecimal::zero()->toScale($asset->decimals));
    }

    /**
     * From integer base units (for example wei, sun, lamports, satoshi).
     *
     * @throws InvalidAmountException
     */
    public static function ofMinorUnits(AssetId $asset, mixed $units): self
    {
        if (! is_string($units) || preg_match('/\A-?(0|[1-9][0-9]*)\z/', $units) !== 1 || strlen($units) > DecimalString::MAX_DIGITS + 2) {
            throw new InvalidAmountException('Minor units must be an integer string.');
        }

        return new self($asset, BigDecimal::ofUnscaledValue($units, $asset->decimals));
    }

    /**
     * @param array{amount?: mixed, asset?: mixed, decimals?: mixed} $data
     *
     * @throws MoneyException
     */
    public static function fromArray(array $data): self
    {
        if (! isset($data['amount'], $data['asset'], $data['decimals']) || ! is_string($data['asset']) || ! is_int($data['decimals'])) {
            throw new MoneyException('Money array needs string amount, string asset and int decimals.');
        }

        return self::of(AssetId::of($data['asset'], $data['decimals']), $data['amount']);
    }

    public function asset(): AssetId
    {
        return $this->asset;
    }

    public function add(self $other): self
    {
        $this->assertSameAsset($other);

        return new self($this->asset, $this->amount->plus($other->amount));
    }

    public function subtract(self $other): self
    {
        $this->assertSameAsset($other);

        return new self($this->asset, $this->amount->minus($other->amount));
    }

    /**
     * Exact product with a decimal-string factor. Precision is kept (intermediate).
     */
    public function multiply(string $factor): self
    {
        return new self($this->asset, $this->amount->multipliedBy(DecimalString::parse($factor)));
    }

    /**
     * Quotient with a decimal-string divisor at $scale places (default: max(18, asset
     * decimals)). The $mode applies to the division itself. Keep $scale high and round
     * once at the boundary with round().
     */
    public function divide(string $divisor, RoundingMode $mode = RoundingMode::FLOOR, ?int $scale = null): self
    {
        $parsed = DecimalString::parse($divisor);
        if ($parsed->isZero()) {
            throw new MoneyException('Division by zero.');
        }
        $scale ??= max(self::INTERMEDIATE_SCALE, $this->asset->decimals);
        if ($scale < $this->asset->decimals) {
            throw new MoneyException('Division scale must not be below the asset decimals.');
        }

        return new self($this->asset, $this->amount->dividedBy($parsed, $scale, $mode->toBrick()));
    }

    /**
     * Exact conversion into another asset at a decimal-string rate (quote units per
     * base unit). The result is an intermediate amount of $to; round() it at the boundary.
     */
    public function convertTo(AssetId $to, string $rate): self
    {
        if ($to->key === $this->asset->key) {
            throw new AssetMismatchException('Cannot convert an asset into itself.');
        }
        $parsed = DecimalString::parse($rate, null, false);
        if ($parsed->isZero()) {
            throw new MoneyException('Rate must be positive.');
        }

        return new self($to, $this->amount->multipliedBy($parsed));
    }

    public function negate(): self
    {
        return new self($this->asset, $this->amount->negated());
    }

    public function abs(): self
    {
        return $this->amount->isNegative() ? $this->negate() : $this;
    }

    /**
     * Round to the asset decimals and record the adjustment.
     */
    public function round(RoundingMode $mode, string $operation = 'unspecified'): RoundingResult
    {
        $rounded = new self($this->asset, $this->amount->toScale($this->asset->decimals, $mode->toBrick()));
        $residual = new self($this->asset, $this->amount->minus($rounded->amount));

        return new RoundingResult($rounded, new RoundingAdjustment($operation, $mode, $this, $rounded, $residual));
    }

    /**
     * Resolve the mode from a policy, then round.
     */
    public function roundWith(RoundingPolicy $policy, string $operation): RoundingResult
    {
        return $this->round($policy->resolve($operation, $this->asset->key), $operation);
    }

    /**
     * Split into parts proportional to non-negative integer weights, in minor units,
     * using largest remainder. The parts always sum to the original amount
     * (split conservation). Ties go to the earlier index.
     *
     * @param list<int|string> $weights
     *
     * @return list<self>
     */
    public function allocate(array $weights): array
    {
        if ($weights === [] || ! array_is_list($weights)) {
            throw new MoneyException('Allocation needs a non-empty list of weights.');
        }
        $this->assertRounded();

        $big = [];
        $totalWeight = BigInteger::zero();
        foreach ($weights as $weight) {
            if (! (is_int($weight) || is_string($weight)) || preg_match('/\A(0|[1-9][0-9]*)\z/', (string) $weight) !== 1) {
                throw new MoneyException('Allocation weights must be non-negative integers.');
            }
            $w = BigInteger::of((string) $weight);
            $big[] = $w;
            $totalWeight = $totalWeight->plus($w);
        }
        if ($totalWeight->isZero()) {
            throw new MoneyException('Allocation weights must not all be zero.');
        }

        $units = $this->amount->getUnscaledValue();
        $negative = $units->isNegative();
        $units = $units->abs();

        $shares = [];
        $remainders = [];
        $allocated = BigInteger::zero();
        foreach ($big as $i => $w) {
            [$q, $r] = $units->multipliedBy($w)->quotientAndRemainder($totalWeight);
            $shares[$i] = $q;
            $remainders[$i] = $r;
            $allocated = $allocated->plus($q);
        }

        $left = $units->minus($allocated)->toInt();
        $order = array_keys($remainders);
        usort($order, static fn (int $a, int $b): int => $remainders[$b]->compareTo($remainders[$a]) ?: $a <=> $b);
        for ($k = 0; $k < $left; $k++) {
            $i = $order[$k];
            $shares[$i] = $shares[$i]->plus(1);
        }

        return array_map(
            fn (BigInteger $s): self => new self(
                $this->asset,
                BigDecimal::ofUnscaledValue($negative ? $s->negated() : $s, $this->asset->decimals)
            ),
            $shares
        );
    }

    public function compareTo(self $other): int
    {
        $this->assertSameAsset($other);

        return $this->amount->compareTo($other->amount);
    }

    public function equals(self $other): bool
    {
        return $this->asset->equals($other->asset) && $this->amount->compareTo($other->amount) === 0;
    }

    public function greaterThan(self $other): bool
    {
        return $this->compareTo($other) > 0;
    }

    public function lessThan(self $other): bool
    {
        return $this->compareTo($other) < 0;
    }

    public function isZero(): bool
    {
        return $this->amount->isZero();
    }

    public function isNegative(): bool
    {
        return $this->amount->isNegative();
    }

    public function isPositive(): bool
    {
        return $this->amount->isPositive();
    }

    public function isRounded(): bool
    {
        return $this->amount->getScale() === $this->asset->decimals;
    }

    /**
     * API decimal string: exactly the asset decimals, no exponent. Throws for an
     * intermediate amount; call round() first.
     */
    public function toString(): string
    {
        $this->assertRounded();

        return (string) $this->amount;
    }

    /**
     * Plain decimal string at the amount's own scale (also for intermediate amounts).
     * For storage of exact values and audit records, not for API responses.
     */
    public function toExactString(): string
    {
        return (string) $this->amount;
    }

    /**
     * Integer base units. Throws for an intermediate amount.
     */
    public function toMinorUnits(): string
    {
        $this->assertRounded();

        return (string) $this->amount->getUnscaledValue();
    }

    /** @return array{amount: string, asset: string, decimals: int} */
    public function toArray(): array
    {
        return [
            'amount' => $this->toString(),
            'asset' => $this->asset->key,
            'decimals' => $this->asset->decimals,
        ];
    }

    /** @return array{amount: string, asset: string, decimals: int} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    private function assertSameAsset(self $other): void
    {
        if (! $this->asset->equals($other->asset)) {
            throw new AssetMismatchException(
                "Asset mismatch: {$this->asset->key}/{$this->asset->decimals} vs {$other->asset->key}/{$other->asset->decimals}."
            );
        }
    }

    private function assertRounded(): void
    {
        if (! $this->isRounded()) {
            throw new MoneyException('Amount carries intermediate precision; round() it first.');
        }
    }
}
