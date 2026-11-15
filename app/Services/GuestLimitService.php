<?php

namespace App\Services;

use App\Exchange\QuoteEngine;
use App\Models\LiquidityProvider;
use App\Models\Quote;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * GuestLimitService - USD cap for guest (no account, no KYC) live orders.
 *
 * cap = min(provider.no_kyc_limit_usd, config('exchange.guest_max_order_usd'))
 *
 * Replaces the KYC / per-transaction limits a logged-in user is subject to.
 * Fails closed: if the order cannot be valued in USD the caller must reject it.
 */
class GuestLimitService
{
    /** Tickers (before the first "-") treated as 1 USD each. */
    private const USD_PEGGED = ['USDT', 'USDC', 'DAI', 'BUSD', 'TUSD', 'FDUSD'];

    private const VALUATION_ASSET = 'USDT-TRC20';

    public function __construct(
        private readonly QuoteEngine $quoteEngine,
    ) {}

    /**
     * Effective USD cap for a provider (null provider = platform cap only).
     */
    public function limitUsd(?LiquidityProvider $provider): string
    {
        $cap = (string) config('exchange.guest_max_order_usd', '5000');
        if (! is_numeric($cap)) {
            $cap = '5000';
        }

        $providerLimit = $provider?->no_kyc_limit_usd;
        if ($providerLimit !== null && is_numeric((string) $providerLimit)
            && bccomp((string) $providerLimit, $cap, 2) < 0) {
            $cap = (string) $providerLimit;
        }

        return bcadd($cap, '0', 2);
    }

    /**
     * USD value of the quote's sell amount, or null when it cannot be valued.
     */
    public function amountUsd(Quote $quote): ?string
    {
        $quote->loadMissing(['sellCurrency', 'sellNetwork', 'buyNetwork']);
        $sellCode = strtoupper((string) $quote->sellCurrency?->code);
        $amount   = (string) $quote->sell_amount;

        if ($sellCode === '' || ! is_numeric($amount)) {
            return null;
        }

        $ticker = explode('-', $sellCode)[0];
        if (in_array($ticker, self::USD_PEGGED, true)) {
            return bcadd($amount, '0', 2);
        }

        $sellNetwork = strtoupper((string) ($quote->sellNetwork?->identifier ?? ''));
        $key = 'guest-usd.' . md5("{$sellCode}.{$sellNetwork}.{$amount}");

        $usd = Cache::remember($key, 30, function () use ($sellCode, $sellNetwork, $amount) {
            try {
                $estimate = $this->quoteEngine->getEstimate([
                    'sell_asset'   => $sellCode,
                    'buy_asset'    => self::VALUATION_ASSET,
                    'sell_amount'  => $amount,
                    'sell_network' => $sellNetwork,
                    'buy_network'  => 'TRC20',
                ]);
            } catch (\Throwable $e) {
                Log::warning("GuestLimitService: valuation failed for {$sellCode}: {$e->getMessage()}");

                return null;
            }

            $out = $estimate['customer_output'] ?? null;

            return ($out !== null && is_numeric((string) $out) && bccomp((string) $out, '0', 8) > 0)
                ? bcadd((string) $out, '0', 2)
                : null;
        });

        return $usd;
    }
}
