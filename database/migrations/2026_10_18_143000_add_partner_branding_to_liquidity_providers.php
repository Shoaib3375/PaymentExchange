<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('liquidity_providers', function (Blueprint $table) {
            if (!Schema::hasColumn('liquidity_providers', 'logo_svg')) {
                $table->longText('logo_svg')->nullable()->after('logo_url');
            }
            if (!Schema::hasColumn('liquidity_providers', 'sort_order')) {
                $table->integer('sort_order')->default(0)->after('active');
            }
            if (!Schema::hasColumn('liquidity_providers', 'is_partner_featured')) {
                $table->boolean('is_partner_featured')->default(true)->after('sort_order');
            }
        });
    }

    public function down(): void
    {
        Schema::table('liquidity_providers', function (Blueprint $table) {
            $table->dropColumn([
                'logo_svg',
                'sort_order',
                'is_partner_featured',
            ]);
        });
    }
};
