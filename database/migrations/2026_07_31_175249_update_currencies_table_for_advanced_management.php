<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('currencies', function (Blueprint $table) {
            $table->dropColumn([
                'buy_fee_type',
                'buy_fee_value',
                'sell_fee_type',
                'sell_fee_value',
                'daily_buy_limit',
                'daily_sell_limit',
                'min_reserve',
                'requires_kyc'
            ]);

            $table->renameColumn('flag_icon_path', 'image_path');

            $table->string('gateway')->nullable()->after('type');
            $table->boolean('available_for_sell')->default(true)->after('gateway');
            $table->boolean('available_for_buy')->default(true)->after('available_for_sell');
            $table->boolean('show_rate')->default(true)->after('available_for_buy');
            $table->boolean('auto_rate_update')->default(false)->after('show_rate');
            
            $table->decimal('percent_decrease_for_buy', 10, 2)->default(0)->after('rate_to_base');
            $table->decimal('percent_increase_for_sell', 10, 2)->default(0)->after('percent_decrease_for_buy');
            $table->decimal('add_automatic_rate', 10, 2)->default(0)->after('percent_increase_for_sell');
            $table->integer('decimal_places')->default(2)->after('add_automatic_rate');
            
            $table->string('wallet_id')->nullable()->after('decimal_places');
            $table->decimal('buy_fixed_charge', 24, 8)->default(0)->after('max_buy');
            $table->decimal('buy_percent_charge', 10, 2)->default(0)->after('buy_fixed_charge');
            
            $table->decimal('sell_fixed_charge', 24, 8)->default(0)->after('max_sell');
            $table->decimal('sell_percent_charge', 10, 2)->default(0)->after('sell_fixed_charge');
            
            $table->longText('instruction')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('currencies', function (Blueprint $table) {
            $table->string('buy_fee_type')->default('percent');
            $table->decimal('buy_fee_value', 10, 4)->default(0);
            $table->string('sell_fee_type')->default('percent');
            $table->decimal('sell_fee_value', 10, 4)->default(0);
            $table->decimal('daily_buy_limit', 24, 8)->nullable();
            $table->decimal('daily_sell_limit', 24, 8)->nullable();
            $table->decimal('min_reserve', 24, 8)->default(0);
            $table->boolean('requires_kyc')->default(false);

            $table->renameColumn('image_path', 'flag_icon_path');

            $table->dropColumn([
                'gateway',
                'available_for_sell',
                'available_for_buy',
                'show_rate',
                'auto_rate_update',
                'percent_decrease_for_buy',
                'percent_increase_for_sell',
                'add_automatic_rate',
                'decimal_places',
                'wallet_id',
                'buy_fixed_charge',
                'buy_percent_charge',
                'sell_fixed_charge',
                'sell_percent_charge',
                'instruction',
            ]);
        });
    }
};
