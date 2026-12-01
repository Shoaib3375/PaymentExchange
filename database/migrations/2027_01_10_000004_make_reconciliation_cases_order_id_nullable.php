<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

/**
 * FE-M08 — Make reconciliation_cases.order_id nullable.
 *
 * The original M12 migration created order_id as NOT NULL because every M12
 * case was tied to a specific swap order. FE-M08 introduces engine-level
 * cases (wallet drift, trial balance break, etc.) that are NOT tied to any
 * order. Making order_id nullable is additive and backward-compatible:
 * existing M12 cases already have an order_id and are unaffected.
 *
 * INV-REC-1: This migration makes no financial data changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            // Drop the NOT NULL constraint on order_id while keeping the FK
            DB::statement('ALTER TABLE reconciliation_cases ALTER COLUMN order_id DROP NOT NULL');
        } else {
            Schema::table('reconciliation_cases', function (Blueprint $table) {
                $table->foreignId('order_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Restore NOT NULL only if no NULL rows exist
        $nullCount = DB::table('reconciliation_cases')->whereNull('order_id')->count();
        if ($nullCount > 0) {
            throw new \RuntimeException(
                "Cannot restore NOT NULL on reconciliation_cases.order_id: {$nullCount} row(s) have NULL order_id. " .
                'Remove M08-engine cases first.'
            );
        }

        $driver = DB::getDriverName();
        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE reconciliation_cases ALTER COLUMN order_id SET NOT NULL');
        } else {
            Schema::table('reconciliation_cases', function (Blueprint $table) {
                $table->foreignId('order_id')->nullable(false)->change();
            });
        }
    }
};
