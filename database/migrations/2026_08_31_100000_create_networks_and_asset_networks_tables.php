<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 1 — Network/chain model
 *
 * Creates:
 *   - networks          : supported blockchain networks (TRC-20, ERC-20, SOL, etc.)
 *   - asset_networks    : which assets are available on which network, with the
 *                         token contract address and per-network configuration
 *
 * Design rules (from 12_database.md):
 *   - Decimal precision for money columns.
 *   - Never assume an asset is available on every network.
 *   - Contract address changes require strong approval — the column is here but
 *     application logic must guard updates behind an admin approval flow.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('networks', function (Blueprint $table) {
            $table->id();
            $table->string('name');                         // e.g. "TRON (TRC-20)"
            $table->string('identifier', 32)->unique();     // e.g. "TRC20", "ERC20", "SOL"
            $table->string('chain_id')->nullable();         // EVM chain id where applicable
            $table->unsignedTinyInteger('required_confirmations')->default(1);
            $table->boolean('deposit_enabled')->default(true);
            $table->boolean('withdrawal_enabled')->default(true);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('asset_networks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('currency_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->foreignId('network_id')
                ->constrained()
                ->cascadeOnDelete();
            // Token contract address (null for native assets like ETH/TRX)
            $table->string('contract_address')->nullable();
            // Asset-specific decimal precision on this network
            // (e.g. USDT-TRC20 = 6 decimals, USDT-ERC20 = 6 decimals)
            $table->unsignedTinyInteger('decimals')->default(6);
            $table->decimal('min_deposit', 30, 8)->default('0.00000000');
            $table->decimal('max_deposit', 30, 8)->nullable();
            $table->decimal('min_withdrawal', 30, 8)->default('0.00000000');
            $table->decimal('max_withdrawal', 30, 8)->nullable();
            $table->decimal('withdrawal_fee', 30, 8)->default('0.00000000');
            $table->boolean('deposit_enabled')->default(true);
            $table->boolean('withdrawal_enabled')->default(true);
            $table->timestamps();

            $table->unique(['currency_id', 'network_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_networks');
        Schema::dropIfExists('networks');
    }
};
