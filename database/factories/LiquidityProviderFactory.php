<?php

namespace Database\Factories;

use App\Models\LiquidityProvider;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<LiquidityProvider>
 */
class LiquidityProviderFactory extends Factory
{
    protected $model = LiquidityProvider::class;

    public function definition(): array
    {
        return [
            'identifier'             => 'test-' . Str::random(6),
            'legal_name'             => $this->faker->company(),
            'jurisdiction'           => 'US',
            'status'                 => 'approved',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '50000.00',
            'max_daily_volume'       => '100000.00',
            'circuit_open'           => false,
            'circuit_open_until'     => null,
            'consecutive_failures'   => 0,
            'degraded'               => false,
            'active'                 => true,
        ];
    }
}
