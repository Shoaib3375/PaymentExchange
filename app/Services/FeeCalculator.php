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
        /**
         * conversion_rate for each currency = how many units of BASE CURRENCY (BDT) = 1 unit of this currency
         * 
         * Examples:
         * - USD: 1 USD = 120 BDT (conversion_rate = 120)
         * - EUR: 1 EUR = 130 BDT (conversion_rate = 130)
         * - BDT: 1 BDT = 1 BDT (conversion_rate = 1)
         * 
         * To find cross rate FROM → TO:
         * - Convert 1 unit of FROM to BDT: use from->conversion_rate
         * - Convert X BDT to TO: X / to->conversion_rate
         * - Cross rate = from->conversion_rate / to->conversion_rate
         * 
         * Example: USD to EUR
         * - 1 USD = 120 BDT
         * - 120 BDT = 120 / 130 EUR
         * - So 1 USD = (120 / 130) EUR = 0.923 EUR
         */
        
        if ($type === 'buy') {
            // User is buying TO currency (sending FROM currency)
            $fromConversion = (string) $from->conversion_rate;
            $toConversion = (string) $to->conversion_rate;
            
            if (bccomp($fromConversion, '0', 8) === 0) {
                throw new InvalidArgumentException('Invalid from currency conversion rate.');
            }
            
            if (bccomp($toConversion, '0', 8) === 0) {
                throw new InvalidArgumentException('Invalid to currency conversion rate.');
            }
            
            // Cross rate = fromConversion / toConversion
            // This gives us units of TO per 1 unit of FROM
            $rate = bcdiv($fromConversion, $toConversion, 8);
            
            // Apply percent_decrease_for_buy to the rate (reduce what user gets)
            $decrease = bcdiv((string)$from->percent_decrease_for_buy, '100', 8);
            $adjustedRate = bcmul($rate, bcsub('1', $decrease, 8), 8);
            
            return $adjustedRate;
        } else {
            // User is selling FROM currency (receiving TO currency)
            $fromConversion = (string) $from->conversion_rate;
            $toConversion = (string) $to->conversion_rate;
            
            if (bccomp($fromConversion, '0', 8) === 0) {
                throw new InvalidArgumentException('Invalid from currency conversion rate.');
            }
            
            if (bccomp($toConversion, '0', 8) === 0) {
                throw new InvalidArgumentException('Invalid to currency conversion rate.');
            }
            
            // Cross rate for receiving
            $rate = bcdiv($fromConversion, $toConversion, 8);
            
            // Apply percent_increase_for_sell to the rate (give more when user sells)
            $increase = bcdiv((string)$to->percent_increase_for_sell, '100', 8);
            $adjustedRate = bcmul($rate, bcadd('1', $increase, 8), 8);
            
            return $adjustedRate;
        }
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
        // Pad to 8 decimal places for consistency
        if (!str_contains($value, '.')) {
            return $value . '.00000000';
        }
        
        $parts = explode('.', $value);
        $decimals = strlen($parts[1] ?? '');
        
        if ($decimals < 8) {
            return $value . str_repeat('0', 8 - $decimals);
        }
        
        return $value;
    }
}
