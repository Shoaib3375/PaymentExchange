<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M01 part B (S1 "expand"): canonical asset registry columns (AT-M01-05..07, INV-ASSET-1..3).
 *
 * Additive only. Every new column is nullable or has a default, so existing rows,
 * existing queries and existing API responses are unchanged. No existing column is
 * altered, no row is rewritten, no balance table is touched, and no data is backfilled
 * (backfill is a documented, dry-run-only command). Guest Exchange tables are not touched.
 *
 * Constraints added here can only be violated by rows that set the new columns, which
 * no existing code does. The one constraint on an existing column (`decimals` range) is
 * NOT VALID, so it checks new writes and never scans or rejects existing rows.
 *
 * PostgreSQL only (partial unique indexes, CHECK ... NOT VALID, jsonb).
 *
 * Rollback: down() drops the new indexes, constraints and columns. Data stored in the
 * new columns is lost; nothing else depends on them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('networks', function (Blueprint $table) {
            $table->string('code', 20)->nullable()->after('identifier');
            $table->string('family', 20)->nullable()->after('code');
        });
        DB::statement("ALTER TABLE networks ADD CONSTRAINT networks_family_check CHECK (family IS NULL OR family IN ('bitcoin','evm','tron','solana'))");
        DB::statement('CREATE UNIQUE INDEX networks_code_unique ON networks (code) WHERE code IS NOT NULL');

        Schema::table('currencies', function (Blueprint $table) {
            $table->string('asset_key', 120)->nullable();
            $table->string('asset_type', 20)->nullable();
            $table->unsignedBigInteger('underlying_currency_id')->nullable();
            $table->boolean('legacy_pooled')->default(false);

            $table->foreign('underlying_currency_id', 'currencies_underlying_currency_fk')
                ->references('id')->on('currencies')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE currencies ADD CONSTRAINT currencies_asset_type_check CHECK (asset_type IS NULL OR asset_type IN ('fiat','native','token','stablecoin','wrapped','bridged'))");
        DB::statement('ALTER TABLE currencies ADD CONSTRAINT currencies_underlying_not_self_check CHECK (underlying_currency_id IS NULL OR underlying_currency_id <> id)');
        DB::statement('CREATE UNIQUE INDEX currencies_asset_key_unique ON currencies (asset_key) WHERE asset_key IS NOT NULL');

        Schema::table('asset_networks', function (Blueprint $table) {
            $table->string('contract_address_normalized', 128)->nullable();
            $table->boolean('is_native')->default(false);
            $table->string('status', 20)->default('active');
            $table->unsignedInteger('required_confirmations')->nullable();
            $table->jsonb('metadata')->nullable();
        });
        DB::statement("ALTER TABLE asset_networks ADD CONSTRAINT asset_networks_status_check CHECK (status IN ('active','disabled','deprecated'))");
        DB::statement('ALTER TABLE asset_networks ADD CONSTRAINT asset_networks_native_no_contract_check CHECK (NOT is_native OR contract_address_normalized IS NULL)');
        DB::statement('ALTER TABLE asset_networks ADD CONSTRAINT asset_networks_decimals_range_check CHECK (decimals BETWEEN 0 AND 36) NOT VALID');
        DB::statement('CREATE UNIQUE INDEX asset_networks_network_contract_unique ON asset_networks (network_id, contract_address_normalized) WHERE contract_address_normalized IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX asset_networks_one_native_per_network ON asset_networks (network_id) WHERE is_native');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS asset_networks_one_native_per_network');
        DB::statement('DROP INDEX IF EXISTS asset_networks_network_contract_unique');
        DB::statement('ALTER TABLE asset_networks DROP CONSTRAINT IF EXISTS asset_networks_decimals_range_check');
        DB::statement('ALTER TABLE asset_networks DROP CONSTRAINT IF EXISTS asset_networks_native_no_contract_check');
        DB::statement('ALTER TABLE asset_networks DROP CONSTRAINT IF EXISTS asset_networks_status_check');
        Schema::table('asset_networks', function (Blueprint $table) {
            $table->dropColumn(['contract_address_normalized', 'is_native', 'status', 'required_confirmations', 'metadata']);
        });

        DB::statement('DROP INDEX IF EXISTS currencies_asset_key_unique');
        DB::statement('ALTER TABLE currencies DROP CONSTRAINT IF EXISTS currencies_underlying_not_self_check');
        DB::statement('ALTER TABLE currencies DROP CONSTRAINT IF EXISTS currencies_asset_type_check');
        Schema::table('currencies', function (Blueprint $table) {
            $table->dropForeign('currencies_underlying_currency_fk');
            $table->dropColumn(['asset_key', 'asset_type', 'underlying_currency_id', 'legacy_pooled']);
        });

        DB::statement('DROP INDEX IF EXISTS networks_code_unique');
        DB::statement('ALTER TABLE networks DROP CONSTRAINT IF EXISTS networks_family_check');
        Schema::table('networks', function (Blueprint $table) {
            $table->dropColumn(['code', 'family']);
        });
    }
};
