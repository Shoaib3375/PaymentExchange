<?php

namespace App\Services;

class ReferenceGenerator
{
    public static function exchange(): string
    {
        do {
            $reference = sprintf('AGIO-%04d-%04d', random_int(1000, 9999), random_int(1000, 9999));
        } while (\App\Models\ExchangeRequest::where('reference', $reference)->exists()
            || \App\Models\GuestExchange::where('reference', $reference)->exists());

        return $reference;
    }

    public static function subscription(): string
    {
        do {
            $reference = sprintf('SUB-%04d-%04d', random_int(1000, 9999), random_int(1000, 9999));
        } while (\App\Models\SubscriptionOrder::where('reference', $reference)->exists());

        return $reference;
    }
}
