<?php

namespace App\Domain\Ledger;

use App\Domain\Ledger\Exceptions\InvalidJournalException;
use App\Domain\Money\AssetId;
use App\Domain\Money\Money;

/**
 * Decimal-string helpers for ledger amounts. No floats, no bc* on user input.
 */
final class LedgerAmounts
{
    /**
     * Rehydrate a stored numeric (for example "100.000000000000000000") as Money at the asset
     * decimals. Digits beyond the asset decimals must be zero, otherwise the value is not
     * representable and an exception is raised (never rounded silently).
     */
    public static function fromStored(AssetId $asset, mixed $raw): Money
    {
        $raw = (string) $raw;
        $negative = str_starts_with($raw, '-');
        $unsigned = ltrim($raw, '-');
        [$int, $frac] = array_pad(explode('.', $unsigned, 2), 2, '');
        $frac = rtrim($frac, '0');
        if (strlen($frac) > $asset->decimals) {
            throw new InvalidJournalException('Stored amount has more decimals than the asset allows.');
        }
        $frac = str_pad($frac, $asset->decimals, '0');
        $canonical = ($negative ? '-' : '') . ($int === '' ? '0' : $int) . ($asset->decimals > 0 ? '.' . $frac : '');

        return Money::of($asset, $canonical);
    }

    /** Number of significant decimal places (trailing zeros ignored). */
    public static function significantScale(Money $amount): int
    {
        $text = $amount->toExactString();
        if (! str_contains($text, '.')) {
            return 0;
        }

        return strlen(rtrim(explode('.', $text, 2)[1], '0'));
    }
}