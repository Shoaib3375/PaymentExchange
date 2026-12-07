<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Guest manual review (Part B). Additive, idempotent, nullable columns on orders:
 *   - manual_review_reason : stable reason code (NO_DEPOSIT_ADDRESS, PROVIDER_VERIFICATION_REQUIRED, PROVIDER_UNAVAILABLE)
 *   - manual_review_at     : when the order was flagged
 *
 * No status is added, so orders_status_check is untouched. Nothing writes these columns unless
 * fintech.guest.manual_review.enabled is true (default false).
 *
 * down() refuses to drop the columns while any order carries a manual-review flag.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'manual_review_reason')) {
            Schema::table('orders', function ($table) {
                $table->string('manual_review_reason', 64)->nullable();
            });
        }
        if (! Schema::hasColumn('orders', 'manual_review_at')) {
            Schema::table('orders', function ($table) {
                $table->timestamp('manual_review_at')->nullable();
            });
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX IF NOT EXISTS orders_manual_review_at_idx ON orders (manual_review_at) WHERE manual_review_at IS NOT NULL');
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'manual_review_reason')) {
            $count = DB::table('orders')->whereNotNull('manual_review_reason')->count();
            if ($count > 0) {
                throw new RuntimeException(
                    "Cannot roll back guest manual review columns: {$count} order(s) are flagged for manual review. "
                    .'Resolve or archive the flags first.'
                );
            }
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS orders_manual_review_at_idx');
        }
        foreach (['manual_review_reason', 'manual_review_at'] as $col) {
            if (Schema::hasColumn('orders', $col)) {
                Schema::table('orders', function ($table) use ($col) {
                    $table->dropColumn($col);
                });
            }
        }
    }
};
