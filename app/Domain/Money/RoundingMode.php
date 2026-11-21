<?php

namespace App\Domain\Money;

use Brick\Math\RoundingMode as BrickRoundingMode;

/**
 * Rounding modes available to a policy (FE-M01, AT-M01-02).
 *
 * HALF_UP    ties away from zero.
 * HALF_EVEN  ties to the even neighbour (banker's rounding).
 * FLOOR      towards negative infinity. For positive values this equals the
 *            truncation used by today's code.
 * CEILING    towards positive infinity.
 */
enum RoundingMode: string
{
    case HALF_UP = 'HALF_UP';
    case HALF_EVEN = 'HALF_EVEN';
    case FLOOR = 'FLOOR';
    case CEILING = 'CEILING';

    public function toBrick(): BrickRoundingMode
    {
        return match ($this) {
            self::HALF_UP => BrickRoundingMode::HalfUp,
            self::HALF_EVEN => BrickRoundingMode::HalfEven,
            self::FLOOR => BrickRoundingMode::Floor,
            self::CEILING => BrickRoundingMode::Ceiling,
        };
    }
}
