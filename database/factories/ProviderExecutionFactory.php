<?php

namespace Database\Factories;

use App\Models\ProviderExecution;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ProviderExecution>
 */
class ProviderExecutionFactory extends Factory
{
    protected $model = ProviderExecution::class;

    public function definition(): array
    {
        return [
            'provider_execution_id' => 'TEST-' . strtoupper(Str::random(10)),
            'status'                => 'pending',
            'intent_state'          => null,
            'client_reference'      => (string) Str::uuid(),
            'attempt'               => 1,
        ];
    }
}
