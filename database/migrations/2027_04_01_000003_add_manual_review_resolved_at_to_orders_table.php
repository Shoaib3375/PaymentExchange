<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Resolved marker for guest manual review (sign-off B). Additive nullable orders.manual_review_resolved_at.
 *
 * Today the review state never clears: manual_review_reason stays set, so a flag-on order whose deposit address
 * is provisioned later stays hidden. A non-null resolved_at lets a later step (resolve_release) end the visible
 * review state without erasing the original reason and flag time (they stay as history).
 * Nothing writes this column in this migration. Idempotent. down() refuses while any order has the marker.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'manual_review_resolved_at')) {
            Schema::table('orders', function ($table) {
                $table->timestamp('manual_review_resolved_at')->nullable();
            });
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX IF NOT EXISTS orders_manual_review_resolved_at_idx ON orders (manual_review_resolved_at) WHERE manual_review_resolved_at IS NOT NULL');
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'manual_review_resolved_at')) {
            $count = DB::table('orders')->whereNotNull('manual_review_resolved_at')->count();
            if ($count > 0) {
                throw new RuntimeException(
                    "Cannot roll back manual_review_resolved_at: {$count} order(s) carry a resolved marker. Archive them first."
                );
            }
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS orders_manual_review_resolved_at_idx');
        }
        if (Schema::hasColumn('orders', 'manual_review_resolved_at')) {
            Schema::table('orders', function ($table) {
                $table->dropColumn('manual_review_resolved_at');
            });
        }
    }
};
