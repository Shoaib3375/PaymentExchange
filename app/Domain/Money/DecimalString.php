<?php

namespace App\Domain\Money;

use App\Domain\Money\Exceptions\InvalidAmountException;
use Brick\Math\BigDecimal;

/**
 * Strict decimal-string parsing and formatting (FE-M01, AT-M01-03, gap 1.11).
 *
 * Canonical form: optional leading '-', digits without leading zeros (except a
 * single "0"), optional '.' followed by at least one digit. No exponent, no '+',
 * no whitespace, no thousands separators. Only PHP strings are accepted: floats,
 * ints, bools and null are rejected so a float can never enter the money domain.
 *
 * Additive helper. No existing endpoint uses it (existing API contracts are unchanged).
 */
final class DecimalString
{
    public const MAX_DIGITS = 60;

    private const PATTERN = '/\A-?(0|[1-9][0-9]*)(\.[0-9]+)?\z/';

    public static function isValid(mixed $value, ?int $maxScale = null, bool $allowNegative = true): bool
    {
        try {
            self::parse($value, $maxScale, $allowNegative);

            return true;
        } catch (InvalidAmountException) {
            return false;
        }
    }

    /**
     * @throws InvalidAmountException
     */
    public static function parse(mixed $value, ?int $maxScale = null, bool $allowNegative = true): BigDecimal
    {
        if (! is_string($value)) {
            throw new InvalidAmountException('Amount must be a decimal string, got '.get_debug_type($value).'.');
        }
        if (strlen($value) > self::MAX_DIGITS + 2 || preg_match(self::PATTERN, $value) !== 1) {
            throw new InvalidAmountException('Amount is not a canonical decimal string.');
        }

        $decimal = BigDecimal::of($value);

        if (! $allowNegative && $decimal->isNegative()) {
            throw new InvalidAmountException('Negative amount not allowed.');
        }
        if ($maxScale !== null && $decimal->getScale() > $maxScale) {
            // Any digit beyond the asset precision is rejected, including trailing zeros.
            throw new InvalidAmountException("Amount has more than {$maxScale} decimal places.");
        }

        return $decimal;
    }

    /**
     * Plain decimal string at exactly $scale places (no exponent). The value must
     * already fit in $scale places.
     */
    public static function format(BigDecimal $value, int $scale): string
    {
        return (string) $value->toScale($scale);
    }
}
