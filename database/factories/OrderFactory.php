<?php

namespace Database\Factories;

use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        return [
            'uuid'                => (string) Str::uuid(),
            'user_id'             => null,  // guest order by default
            'sell_amount'         => '100.00',
            'buy_amount'          => '99.00',
            'fee_amount'          => '1.00',
            'rate'                => '0.99000000',
            'destination_address' => 'T' . Str::random(33),
            'status'              => 'execution_pending',
            'risk_status'         => 'approved',
        ];
    }
}
