<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('liquidity_providers', function (Blueprint $table) {
            if (!Schema::hasColumn('liquidity_providers', 'logo_url')) {
                $table->string('logo_url')->nullable()->after('legal_name');
            }
            if (!Schema::hasColumn('liquidity_providers', 'website_url')) {
                $table->string('website_url')->nullable()->after('logo_url');
            }
            if (!Schema::hasColumn('liquidity_providers', 'founded_year')) {
                $table->integer('founded_year')->nullable()->after('jurisdiction');
            }
            if (!Schema::hasColumn('liquidity_providers', 'headquarters')) {
                $table->string('headquarters')->nullable()->after('founded_year');
            }
            if (!Schema::hasColumn('liquidity_providers', 'avg_speed_minutes')) {
                $table->integer('avg_speed_minutes')->default(15)->after('risk_rating');
            }
            if (!Schema::hasColumn('liquidity_providers', 'on_time_rate')) {
                $table->decimal('on_time_rate', 5, 2)->default(99.00)->after('avg_speed_minutes');
            }
            if (!Schema::hasColumn('liquidity_providers', 'kyc_policy_summary')) {
                $table->text('kyc_policy_summary')->nullable()->after('notes');
            }
            if (!Schema::hasColumn('liquidity_providers', 'no_kyc_limit_usd')) {
                $table->decimal('no_kyc_limit_usd', 12, 2)->nullable()->after('kyc_policy_summary');
            }
            if (!Schema::hasColumn('liquidity_providers', 'restricted_countries')) {
                $table->json('restricted_countries')->nullable()->after('no_kyc_limit_usd');
            }
            if (!Schema::hasColumn('liquidity_providers', 'supported_rate_types')) {
                $table->json('supported_rate_types')->nullable()->after('restricted_countries');
            }
        });
    }

    public function down(): void
    {
        Schema::table('liquidity_providers', function (Blueprint $table) {
            $table->dropColumn([
                'logo_url',
                'website_url',
                'founded_year',
                'headquarters',
                'avg_speed_minutes',
                'on_time_rate',
                'kyc_policy_summary',
                'no_kyc_limit_usd',
                'restricted_countries',
                'supported_rate_types',
            ]);
        });
    }
};
