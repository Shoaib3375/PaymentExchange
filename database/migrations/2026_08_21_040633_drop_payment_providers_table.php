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
        Schema::dropIfExists('payment_providers');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::create('payment_providers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->foreignId('currency_id')->constrained()->cascadeOnDelete();
            $table->string('wallet_id')->nullable();
            $table->decimal('rate_to_base', 20, 8)->default(0);
            $table->text('instructions')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
    }
};
