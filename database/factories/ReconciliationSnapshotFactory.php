<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ReconciliationRun;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * FE-M08 — ReconciliationSnapshotFactory
 *
 * reconciliation_snapshots is append-only: no updated_at.
 */
class ReconciliationSnapshotFactory extends Factory
{
    protected $table = 'reconciliation_snapshots';

    // No Eloquent model — use DB::table() or the factory's raw() helper.
    // We provide this factory mainly for seeding via raw data.

    public function definition(): array
    {
        return [
            'uuid'          => (string) Str::uuid(),
            'run_id'        => ReconciliationRun::factory(),
            'source_name'   => $this->faker->randomElement(['ledger', 'wallet', 'blockchain_deposit']),
            'snapshot_data' => json_encode(['records' => []]),
            'fetched_at'    => now(),
            'record_count'  => 0,
            'source_ref'    => null,
            'asset_code'    => 'USDT',
            'direction'     => 'CR',
            'amount'        => '100.00000000',
            'status'        => 'raw',
            'created_at'    => now(),
        ];
    }
}
