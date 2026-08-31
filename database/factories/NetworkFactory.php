<?php

namespace Database\Factories;

use App\Models\Network;
use Illuminate\Database\Eloquent\Factories\Factory;

class NetworkFactory extends Factory
{
    protected $model = Network::class;

    public function definition(): array
    {
        return [
            'name'                   => 'Test Network ' . $this->faker->unique()->randomNumber(4),
            'identifier'             => strtoupper($this->faker->unique()->lexify('???')),
            'chain_id'               => null,
            'required_confirmations' => 1,
            'deposit_enabled'        => true,
            'withdrawal_enabled'     => true,
            'active'                 => true,
        ];
    }
}
