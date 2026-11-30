<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M06: Add evidence columns to blockchain_payouts.
 *
 * New columns:
 *   evidence_source       — where independent verification came from, e.g. 'tatum_rest'
 *   verified_at           — when independent verification completed (table already has
 *                           a verified_at from the base migration; using evidence_verified_at
 *                           here to avoid collision — see NOTE below)
 *   evidence_block_hash   — block hash from the evidence source
 *   evidence_block_height — block height from the evidence source
 *
 * NOTE: blockchain_payouts already has a verified_at column (confirmed from the base
 * migration 2026_09_29_000004). We therefore add evidence_verified_at to avoid a
 * duplicate-column error.
 *
 * Pre-existing columns (confirmed from base migration + 2026_11_12 migration):
 *   id, order_id, provider_execution_id, tx_hash, currency_code, network_identifier,
 *   payout_address, expected_address, expected_memo, received_amount, expected_amount,
 *   amount_difference, confirmations, required_confirmations, address_verified,
 *   network_verified, currency_verified, amount_verified, confirmations_verified,
 *   status, verification_notes, raw_data, detected_at, verified_at, block_number,
 *   created_at, updated_at
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blockchain_payouts', function (Blueprint $table) {
            $table->string('evidence_source', 32)->nullable()->after('raw_data');
            $table->timestamp('evidence_verified_at')->nullable()->after('evidence_source');
            $table->string('evidence_block_hash', 128)->nullable()->after('evidence_verified_at');
            $table->unsignedBigInteger('evidence_block_height')->nullable()->after('evidence_block_hash');
        });
    }

    public function down(): void
    {
        Schema::table('blockchain_payouts', function (Blueprint $table) {
            $table->dropColumn([
                'evidence_source',
                'evidence_verified_at',
                'evidence_block_hash',
                'evidence_block_height',
            ]);
        });
    }
};
