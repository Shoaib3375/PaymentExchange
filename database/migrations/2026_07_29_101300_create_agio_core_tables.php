<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table) {
            $table->id();
            $table->string('code', 10);
            $table->string('name');
            $table->string('symbol');
            $table->enum('type', ['fiat', 'crypto', 'stablecoin']);
            $table->decimal('rate_to_base', 24, 8);
            $table->string('wallet_id')->nullable();
            $table->decimal('reserve', 24, 8)->default(0);
            $table->decimal('min_reserve', 24, 8)->default(0);
            $table->decimal('min_buy', 24, 8);
            $table->decimal('max_buy', 24, 8);
            $table->decimal('min_sell', 24, 8);
            $table->decimal('max_sell', 24, 8);
            $table->decimal('daily_buy_limit', 24, 8)->nullable();
            $table->decimal('daily_sell_limit', 24, 8)->nullable();
            $table->enum('buy_fee_type', ['percent', 'fixed']);
            $table->decimal('buy_fee_value', 10, 4);
            $table->enum('sell_fee_type', ['percent', 'fixed']);
            $table->decimal('sell_fee_value', 10, 4);
            $table->boolean('requires_kyc')->default(false);
            $table->enum('status', ['active', 'disabled'])->default('active');
            $table->string('flag_icon_path')->nullable();
            $table->timestamps();
        });

        Schema::create('fee_tiers', function (Blueprint $table) {
            $table->id();
            $table->decimal('min_volume_usd', 24, 2);
            $table->decimal('max_volume_usd', 24, 2)->nullable();
            $table->decimal('buy_fee_percent', 6, 3);
            $table->decimal('sell_fee_percent', 6, 3);
        });

        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->enum('type', ['bank', 'card_gateway', 'mobile_wallet', 'crypto']);
            $table->foreignId('currency_id')->nullable()->constrained()->nullOnDelete();
            $table->json('account_details');
            $table->text('instructions')->nullable();
            $table->enum('status', ['active', 'disabled'])->default('active');
            $table->timestamps();
        });

        Schema::create('wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('currency_id')->constrained()->cascadeOnDelete();
            $table->decimal('balance', 24, 8)->default(0);
            $table->decimal('frozen_balance', 24, 8)->default(0);
            $table->decimal('pending_balance', 24, 8)->default(0);
            $table->enum('status', ['active', 'frozen'])->default('active');
            $table->timestamps();
            $table->unique(['user_id', 'currency_id']);
        });

        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['deposit', 'withdrawal', 'exchange_debit', 'exchange_credit', 'fee', 'adjustment']);
            $table->decimal('amount', 24, 8);
            $table->decimal('balance_after', 24, 8);
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['reference_type', 'reference_id']);
        });

        Schema::create('guest_exchanges', function (Blueprint $table) {
            $table->id();
            $table->string('reference')->unique();
            $table->foreignId('give_currency_id')->constrained('currencies');
            $table->foreignId('receive_currency_id')->constrained('currencies');
            $table->decimal('amount', 24, 8);
            $table->string('receiving_address');
            $table->string('receiving_account_name');
            $table->string('full_name');
            $table->text('national_id_number');
            $table->string('id_document_path');
            $table->string('payment_proof_path')->nullable();
            $table->string('email');
            $table->boolean('wants_account')->default(false);
            $table->string('temp_password_hash')->nullable();
            $table->timestamp('password_reset_deadline')->nullable();
            $table->timestamp('account_activated_at')->nullable();
            $table->foreignId('converted_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('status', ['pending_payment', 'under_review', 'approved', 'rejected', 'expired'])->default('pending_payment');
            $table->timestamps();
        });

        Schema::create('exchange_requests', function (Blueprint $table) {
            $table->id();
            $table->string('reference')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('guest_exchange_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('type', ['buy', 'sell']);
            $table->foreignId('from_currency_id')->constrained('currencies');
            $table->foreignId('to_currency_id')->constrained('currencies');
            $table->decimal('amount', 24, 8);
            $table->decimal('rate', 24, 8);
            $table->decimal('fee', 24, 8);
            $table->decimal('receive_amount', 24, 8);
            $table->foreignId('payment_method_id')->nullable()->constrained()->nullOnDelete();
            $table->string('proof_path')->nullable();
            $table->enum('status', ['pending', 'approved', 'completed', 'rejected'])->default('pending');
            $table->text('admin_notes')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('idempotency_key')->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('kyc_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['national_id', 'passport', 'driving_license', 'selfie', 'address_proof']);
            $table->string('file_path');
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->string('rejection_reason')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('subject');
            $table->enum('status', ['open', 'closed'])->default('open');
            $table->timestamps();
        });

        Schema::create('ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->enum('sender_type', ['user', 'admin']);
            $table->unsignedBigInteger('sender_id');
            $table->text('body');
            $table->string('attachment_path')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['exchange_approved', 'exchange_rejected', 'kyc_approved', 'kyc_rejected', 'system']);
            $table->string('title');
            $table->string('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('broadcasts', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('message');
            $table->json('channels');
            $table->foreignId('sent_by')->constrained('users');
            $table->timestamp('sent_at');
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('exchange_rate_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('currency_id')->constrained()->cascadeOnDelete();
            $table->decimal('rate', 24, 8);
            $table->timestamp('recorded_at');
            $table->index(['currency_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rate_history');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('broadcasts');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('ticket_messages');
        Schema::dropIfExists('support_tickets');
        Schema::dropIfExists('kyc_documents');
        Schema::dropIfExists('exchange_requests');
        Schema::dropIfExists('guest_exchanges');
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('wallets');
        Schema::dropIfExists('payment_methods');
        Schema::dropIfExists('fee_tiers');
        Schema::dropIfExists('currencies');
    }
};
