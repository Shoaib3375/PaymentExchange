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

        $rate = $this->crossRate($from, $to, $type);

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

    public function crossRate(Currency $from, Currency $to, string $type = 'buy'): string
    {
        /**
         * conversion_rate for each currency = how many USD = 1 unit of this currency
         * 
         * Examples:
         * - USD: 1 USD = 1 USD (conversion_rate = 1.00)
         * - EUR: 1 EUR = 1.09 USD (conversion_rate = 1.09)
         * - BDT: 1 BDT = 0.00893 USD (conversion_rate = 0.00893)
         * - BTC: 1 BTC = 65000 USD (conversion_rate = 65000)
         * 
         * To find cross rate FROM → TO:
         * - Convert 1 unit of FROM to USD: use from->conversion_rate
         * - Convert X USD to TO: X / to->conversion_rate
         * - Cross rate = from->conversion_rate / to->conversion_rate
         * 
         * Example: BTC to BDT
         * - 1 BTC = 65000 USD
         * - 65000 USD = 65000 / 0.00893 BDT
         * - So 1 BTC = (65000 / 0.00893) BDT = 7,282,350 BDT
         */
        
        // Get conversion rates, using rate_to_base as fallback if conversion_rate is null
        $fromConversion = $from->conversion_rate ?? $from->rate_to_base;
        $toConversion = $to->conversion_rate ?? $to->rate_to_base;
        
        $fromConversionStr = (string) $fromConversion;
        $toConversionStr = (string) $toConversion;
        
        if ($fromConversion === null || bccomp($fromConversionStr, '0', 8) === 0) {
            throw new InvalidArgumentException(
                "Currency '{$from->code}' (ID: {$from->id}) has an invalid conversion rate. " .
                "Please contact support or select a different currency."
            );
        }
        
        if ($toConversion === null || bccomp($toConversionStr, '0', 8) === 0) {
            throw new InvalidArgumentException(
                "Currency '{$to->code}' (ID: {$to->id}) has an invalid conversion rate. " .
                "Please contact support or select a different currency."
            );
        }
        
        if ($type === 'buy') {
            // User is buying TO currency (sending FROM currency)
            // Cross rate = fromConversion / toConversion
            // This gives us units of TO per 1 unit of FROM
            $rate = bcdiv($fromConversionStr, $toConversionStr, 8);
            
            // Apply percent_decrease_for_buy to the rate (reduce what user gets)
            $decrease = bcdiv((string)$from->percent_decrease_for_buy, '100', 8);
            $adjustedRate = bcmul($rate, bcsub('1', $decrease, 8), 8);
            
            return $adjustedRate;
        } else {
            // User is selling FROM currency (receiving TO currency)
            // Cross rate for receiving
            $rate = bcdiv($fromConversionStr, $toConversionStr, 8);
            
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
