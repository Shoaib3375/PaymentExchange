<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ReconciliationRun;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * FE-M08 — ReconciliationRunFactory
 */
class ReconciliationRunFactory extends Factory
{
    protected $model = ReconciliationRun::class;

    public function definition(): array
    {
        $from = now()->subDay();
        $to   = now();

        return [
            'uuid'               => (string) Str::uuid(),
            'type'               => $this->faker->randomElement(['LEDGER_INTEGRITY', 'WALLET_BALANCE', 'BLOCKCHAIN_DEPOSIT']),
            'scope'              => 'wallet_balance',
            'status'             => 'completed',
            'period_date'        => $from->toDateString(),
            'period_from'        => $from,
            'period_to'          => $to,
            'initiated_by'       => 'system',
            'is_dry_run'         => false,
            'total_checked'      => 0,
            'total_matched'      => 0,
            'total_breaks'       => 0,
            'total_warnings'     => 0,
            'records_fetched'    => 0,
            'records_matched'    => 0,
            'records_unmatched'  => 0,
            'started_at'         => now(),
            'completed_at'       => now(),
        ];
    }

    public function running(): static
    {
        return $this->state(['status' => 'running', 'completed_at' => null]);
    }

    public function failed(): static
    {
        return $this->state(['status' => 'failed']);
    }

    public function dryRun(): static
    {
        return $this->state(['is_dry_run' => true]);
    }
}
