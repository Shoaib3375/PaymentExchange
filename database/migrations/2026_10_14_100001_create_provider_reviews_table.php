<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('provider_reviews')) {
            Schema::create('provider_reviews', function (Blueprint $table) {
                $table->id();
                $table->foreignId('liquidity_provider_id')->constrained('liquidity_providers')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->uuid('order_id')->nullable()->index(); // optional link to orders.id
                $table->unsignedTinyInteger('rating'); // 1 to 5
                $table->unsignedTinyInteger('speed_rating')->default(5);
                $table->unsignedTinyInteger('rate_accuracy_rating')->default(5);
                $table->unsignedTinyInteger('reliability_rating')->default(5);
                $table->string('title', 120);
                $table->text('review_text');
                $table->string('swap_pair', 30)->nullable();
                $table->decimal('swap_amount_usd', 14, 2)->nullable();
                $table->boolean('is_verified_swap')->default(false);
                $table->unsignedInteger('helpful_votes')->default(0);
                $table->enum('status', ['pending', 'approved', 'rejected'])->default('approved');
                $table->timestamps();

                $table->index(['liquidity_provider_id', 'status', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_reviews');
    }
};
