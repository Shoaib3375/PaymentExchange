<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\FeeTier;
use InvalidArgumentException;

class FeeCalculator
{
    /**
     * @return array{rate: string, fee: string, receive_amount: string, fee_percent: string}
     */
    public function calculate(
        Currency $from,
        Currency $to,
        string $amount,
        string $type,
        ?float $volumeUsd = null
    ): array {
        $amount = $this->normalize($amount);

        if (bccomp($amount, '0', 8) <= 0) {
            throw new InvalidArgumentException('Amount must be greater than zero.');
        }

        $rate = $this->crossRate($from, $to);
        $grossReceive = bcmul($amount, $rate, 8);

        $feeType = $type === 'buy' ? $from->buy_fee_type : $from->sell_fee_type;
        $feeValue = $type === 'buy' ? (string) $from->buy_fee_value : (string) $from->sell_fee_value;

        $tierPercent = $this->tierFeePercent($type, $volumeUsd);
        if ($tierPercent !== null) {
            $feeType = 'percent';
            $feeValue = $tierPercent;
        }

        $fee = $feeType === 'percent'
            ? bcmul($amount, bcdiv($feeValue, '100', 8), 8)
            : $this->normalize($feeValue);

        $receiveAmount = bcsub($grossReceive, $fee, 8);

        if (bccomp($receiveAmount, '0', 8) <= 0) {
            throw new InvalidArgumentException('Receive amount would be zero or negative after fees.');
        }

        return [
            'rate' => $rate,
            'fee' => $fee,
            'receive_amount' => $receiveAmount,
            'fee_percent' => $feeType === 'percent' ? $feeValue : '0',
        ];
    }

    public function crossRate(Currency $from, Currency $to): string
    {
        if (bccomp((string) $from->rate_to_base, '0', 8) === 0) {
            throw new InvalidArgumentException('Invalid from currency rate.');
        }

        return bcdiv((string) $to->rate_to_base, (string) $from->rate_to_base, 8);
    }

    private function tierFeePercent(string $type, ?float $volumeUsd): ?string
    {
        if ($volumeUsd === null) {
            return null;
        }

        $tier = FeeTier::query()
            ->where('min_volume_usd', '<=', $volumeUsd)
            ->where(function ($q) use ($volumeUsd) {
                $q->whereNull('max_volume_usd')->orWhere('max_volume_usd', '>=', $volumeUsd);
            })
            ->orderByDesc('min_volume_usd')
            ->first();

        if (! $tier) {
            return null;
        }

        $percent = $type === 'buy' ? $tier->buy_fee_percent : $tier->sell_fee_percent;

        return (string) $percent;
    }

    private function normalize(string $value): string
    {
        return rtrim(rtrim($value, '0'), '.') ?: '0';
    }
}
