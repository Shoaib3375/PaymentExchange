<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M06: Add evidence and raw-unit columns to blockchain_deposits.
 *
 * New columns:
 *   raw_amount_units      — raw on-chain integer units as a string (uint256 max = 78 digits)
 *   asset_decimals        — number of decimal places for this asset (tinyint)
 *   evidence_source       — where the independent verification came from, e.g. 'tatum_rest'
 *   verified_at           — when independent verification completed
 *   evidence_block_hash   — block hash from the evidence source (128 chars for SHA-512 hex)
 *   evidence_block_height — block height from the evidence source
 *
 * Pre-existing columns (confirmed from base migration + 2026_11_12 migration):
 *   id, order_id, tx_hash, network_identifier, currency_code, deposit_address,
 *   from_address, block_number, received_amount, expected_amount, amount_difference,
 *   confirmations, required_confirmations, status, raw_data, detected_at, confirmed_at,
 *   created_at, updated_at
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blockchain_deposits', function (Blueprint $table) {
            $table->string('raw_amount_units', 78)->nullable()->after('received_amount');
            $table->tinyInteger('asset_decimals')->nullable()->after('raw_amount_units');
            $table->string('evidence_source', 32)->nullable()->after('raw_data');
            $table->timestamp('verified_at')->nullable()->after('evidence_source');
            $table->string('evidence_block_hash', 128)->nullable()->after('verified_at');
            $table->unsignedBigInteger('evidence_block_height')->nullable()->after('evidence_block_hash');
        });
    }

    public function down(): void
    {
        Schema::table('blockchain_deposits', function (Blueprint $table) {
            $table->dropColumn([
                'raw_amount_units',
                'asset_decimals',
                'evidence_source',
                'verified_at',
                'evidence_block_hash',
                'evidence_block_height',
            ]);
        });
    }
};
