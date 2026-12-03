<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ReconciliationCase;
use App\Models\ReconciliationRun;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * FE-M08 — ReconciliationCaseFactory
 */
class ReconciliationCaseFactory extends Factory
{
    protected $model = ReconciliationCase::class;

    public function definition(): array
    {
        return [
            'uuid'             => (string) Str::uuid(),
            'case_type'        => 'MISSING_INTERNAL',
            'severity'         => ReconciliationCase::SEVERITY_MEDIUM,
            'status'           => ReconciliationCase::STATUS_OPEN,
            'description'      => $this->faker->sentence(),
            'internal_ref'     => 'ledger:' . $this->faker->numberBetween(1, 9999),
            'external_ref'     => null,
            'asset_code'       => 'USDT',
            'expected_amount'  => '100.00000000',
            'actual_amount'    => '99.50000000',
            'difference_amount' => '0.50000000',
        ];
    }

    public function critical(): static
    {
        return $this->state(['severity' => ReconciliationCase::SEVERITY_CRITICAL]);
    }

    public function high(): static
    {
        return $this->state(['severity' => ReconciliationCase::SEVERITY_HIGH]);
    }

    public function resolved(): static
    {
        return $this->state([
            'status'      => ReconciliationCase::STATUS_RESOLVED,
            'resolved_at' => now(),
        ]);
    }

    public function forRun(ReconciliationRun $run): static
    {
        return $this->state(['reconciliation_run_id' => $run->id]);
    }

    public function ofType(string $caseType): static
    {
        return $this->state(['case_type' => $caseType]);
    }
}
