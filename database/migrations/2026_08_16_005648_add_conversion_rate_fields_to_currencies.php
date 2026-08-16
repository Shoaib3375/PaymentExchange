<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('currencies', function (Blueprint $table) {
            // Add conversion_rate field (base rate between currencies, needs 20,8 for large values like BTC)
            $table->decimal('conversion_rate', 20, 8)->nullable()->default(null)->after('rate_to_base');
            
            // Add buy_at field (calculated: conversion_rate × (1 - percent_decrease_for_buy/100))
            $table->decimal('buy_at', 20, 8)->nullable()->default(null)->after('conversion_rate');
            
            // Add sell_at field (calculated: conversion_rate × (1 + percent_increase_for_sell/100))
            $table->decimal('sell_at', 20, 8)->nullable()->default(null)->after('buy_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('currencies', function (Blueprint $table) {
            $table->dropColumn(['conversion_rate', 'buy_at', 'sell_at']);
        });
    }
};
