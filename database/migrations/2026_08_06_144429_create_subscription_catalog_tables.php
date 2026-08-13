<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_services', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('provider');
            $table->string('category'); // ai, streaming, music, software, cloud, social
            $table->string('badge', 10);
            $table->string('color', 20)->default('#12212B');
            $table->string('image_path')->nullable();
            $table->text('description')->nullable();
            $table->enum('status', ['active', 'disabled'])->default('active');
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_service_id')->constrained()->cascadeOnDelete();
            $table->string('label');           // e.g. "Pro — 1 Month", "Max — 12 Months"
            $table->string('tier')->nullable(); // basic, pro, max, ultra, etc.
            $table->integer('duration_months');
            $table->decimal('price_usd', 10, 2);
            $table->boolean('is_popular')->default(false);
            $table->enum('status', ['active', 'disabled'])->default('active');
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_plans');
        Schema::dropIfExists('subscription_services');
    }
};
