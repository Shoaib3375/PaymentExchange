<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Domain\Money\DecimalString;
use Brick\Math\RoundingMode;

/** Display formatting for stored decimal strings. Never a float. Rounds up so a shown deposit is never short. */
final class PrivateSendMoney
{
    public const DISPLAY_SCALE = 8;

    public static function display(string $value): string
    {
        return (string) DecimalString::parse($value)->toScale(self::DISPLAY_SCALE, RoundingMode::Up);
    }

    public static function difference(string $larger, string $smaller): string
    {
        return (string) DecimalString::parse($larger)->minus(DecimalString::parse($smaller))->toScale(self::DISPLAY_SCALE, RoundingMode::Up);
    }
}
