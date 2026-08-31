<?php

namespace Database\Factories;

use App\Models\Currency;
use Illuminate\Database\Eloquent\Factories\Factory;

class CurrencyFactory extends Factory
{
    protected $model = Currency::class;

    public function definition(): array
    {
        return [
            'code'                     => strtoupper($this->faker->unique()->lexify('???')),
            'name'                     => $this->faker->words(2, true),
            'symbol'                   => $this->faker->lexify('?'),
            'type'                     => 'stablecoin',
            'status'                   => 'active',
            'rate_to_base'             => '1.00000000',
            'conversion_rate'          => '1.00000000',
            'reserve'                  => '0.00000000',
            'min_buy'                  => '10.00000000',
            'max_buy'                  => '5000.00000000',
            'min_sell'                 => '10.00000000',
            'max_sell'                 => '5000.00000000',
            'buy_fixed_charge'         => '0.00000000',
            'buy_percent_charge'       => 0.0,
            'sell_fixed_charge'        => '0.00000000',
            'sell_percent_charge'      => 0.0,
            'percent_decrease_for_buy' => 0.0,
            'percent_increase_for_sell'=> 0.0,
            'available_for_buy'        => true,
            'available_for_sell'       => true,
            'auto_rate_update'         => false,
            'decimal_places'           => 6,
        ];
    }
}
