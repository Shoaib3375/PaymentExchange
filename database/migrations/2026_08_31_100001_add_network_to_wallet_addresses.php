<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 1 — Tag wallet_addresses with a network.
 *
 * A deposit address is always network-specific.
 * e.g. the same platform might have a TRC-20 USDT address AND a separate
 * ERC-20 USDT address — these must not be mixed up.
 *
 * network_id is nullable to avoid breaking existing rows; it should be
 * treated as required in application logic for any new address.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_addresses', function (Blueprint $table) {
            $table->foreignId('network_id')
                ->nullable()
                ->after('currency_id')
                ->constrained()
                ->nullOnDelete();

            // A given address string is unique per network (same address could
            // theoretically appear on two different networks, e.g. EVM-compatible
            // chains, but we treat them as distinct deposit targets).
            $table->dropUnique(['address']);
            $table->unique(['address', 'network_id']);
        });
    }

    public function down(): void
    {
        Schema::table('wallet_addresses', function (Blueprint $table) {
            $table->dropUnique(['address', 'network_id']);
            $table->dropConstrainedForeignId('network_id');
            $table->unique('address');
        });
    }
};
