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
        Schema::create('subscription_payment_methods', function (Blueprint $table) {
            $table->id();
            $table->enum('method_type', ['bkash', 'nagad', 'bank'])->unique();
            $table->string('method_name'); // e.g., "bKash", "Nagad", "First Ledger Bank"
            $table->string('account_number'); // e.g., "01890 000 214"
            $table->string('account_label')->nullable(); // e.g., "(Merchant)"
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscription_payment_methods');
    }
};
