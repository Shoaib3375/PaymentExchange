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
        ?float $volumeUsd = null,
        ?\App\Models\PaymentProvider $provider = null
    ): array {
        $amount = $this->normalize($amount);

        if (bccomp($amount, '0', 8) <= 0) {
            throw new InvalidArgumentException('Amount must be greater than zero.');
        }

        $rate = $this->crossRate($from, $to, $type, $provider);

        $percentCharge = $type === 'buy' ? (string) $from->buy_percent_charge : (string) $from->sell_percent_charge;
        $fixedCharge = $type === 'buy' ? (string) $from->buy_fixed_charge : (string) $from->sell_fixed_charge;

        $tierPercent = $this->tierFeePercent($type, $volumeUsd);
        if ($tierPercent !== null) {
            $percentCharge = $tierPercent;
        }

        // Fee is in from-currency; deduct before converting so receive_amount is correct
        $feePercentAmount = bcmul($amount, bcdiv($percentCharge, '100', 8), 8);
        $fee = bcadd($feePercentAmount, $fixedCharge, 8);

        $netAmount = bcsub($amount, $fee, 8);

        if (bccomp($netAmount, '0', 8) <= 0) {
            throw new InvalidArgumentException('Receive amount would be zero or negative after fees.');
        }

        $receiveAmount = bcmul($netAmount, $rate, 8);

        return [
            'rate' => $rate,
            'fee' => $this->normalize($fee),
            'receive_amount' => $this->normalize($receiveAmount),
            'fee_percent' => $percentCharge,
        ];
    }

    public function crossRate(Currency $from, Currency $to, string $type = 'buy', ?\App\Models\PaymentProvider $provider = null): string
    {
        // Use provider rate if specified, otherwise use default currency rate
        if ($provider) {
            $fromRate = (string) $provider->rate_to_base;
        } else {
            $fromRate = (string) $from->rate_to_base;
        }

        $toRate = (string) $to->rate_to_base;

        if (bccomp($fromRate, '0', 8) === 0) {
            throw new InvalidArgumentException('Invalid from currency rate.');
        }

        if ($type === 'buy') {
            $fromAdj = bcmul($fromRate, bcdiv((string) $from->percent_decrease_for_buy, '100', 8), 8);
            $fromRate = bcsub($fromRate, $fromAdj, 8);
        } else {
            $fromAdj = bcmul($fromRate, bcdiv((string) $from->percent_increase_for_sell, '100', 8), 8);
            $fromRate = bcadd($fromRate, $fromAdj, 8);
        }

        // Avoid division by zero if adjusted rate is 0
        if (bccomp($fromRate, '0', 8) === 0) {
            $fromRate = '0.00000001';
        }

        return bcdiv($toRate, $fromRate, 8);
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
        if (str_contains($value, '.')) {
            return rtrim(rtrim($value, '0'), '.') ?: '0';
        }
        return $value ?: '0';
    }
}
