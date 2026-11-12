<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('blockchain_deposits', function (Blueprint $table) {
            $table->string('from_address')->nullable()->after('deposit_address');
            $table->unsignedBigInteger('block_number')->nullable()->after('from_address');
        });
    }

    public function down(): void
    {
        Schema::table('blockchain_deposits', function (Blueprint $table) {
            $table->dropColumn(['from_address', 'block_number']);
        });
    }
};
