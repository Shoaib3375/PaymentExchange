<?php

namespace Database\Factories;

use App\Models\Currency;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Quote>
 */
class QuoteFactory extends Factory
{
    protected $model = Quote::class;

    public function definition(): array
    {
        return [
            'uuid'             => (string) Str::uuid(),
            'user_id'          => User::factory(),
            'sell_currency_id' => Currency::factory(),
            'buy_currency_id'  => Currency::factory(),
            'sell_network_id'  => null,
            'buy_network_id'   => null,
            'sell_amount'      => '100.00000000',
            'buy_amount'       => '100.00000000',
            'fee_amount'       => '0.00000000',
            'fee_percent'      => '0.0000',
            'rate'             => '1.00000000',
            'provider_fee'     => '0.00000000',
            'network_cost'     => '0.00000000',
            'platform_fee'     => '0.00000000',
            'customer_output'  => '100.00000000',
            'pricing_version'  => 'v1',
            'status'           => 'pending',
            'expires_at'       => now()->addMinutes(5),
            'accepted_at'      => null,
        ];
    }
}
