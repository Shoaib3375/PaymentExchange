<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 4 — Provider adapter infrastructure
 *
 * Creates:
 *   - liquidity_providers : one row per contracted external provider
 *   - provider_accounts   : operational account / credential reference per provider
 *   - provider_quotes     : provider-side quote snapshots (populated by adapter)
 *   - provider_executions : provider-side execution records (populated by adapter)
 *
 * Security rules (10_security.md / 08_liquidity_provider.md):
 *   - Credentials are NEVER stored here. provider_accounts.credentials_ref
 *     stores a reference key to fetch from a secret manager.
 *   - exposure limits are stored here and enforced by LiquidityRouter.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── Providers ────────────────────────────────────────────────────────
        Schema::create('liquidity_providers', function (Blueprint $table) {
            $table->id();
            // Short stable code that matches the adapter class identifier
            $table->string('identifier', 32)->unique();
            $table->string('legal_name');
            $table->string('jurisdiction')->nullable();
            // Tier: candidate | approved | production | suspended
            $table->enum('status', ['candidate', 'approved', 'production', 'suspended'])
                ->default('candidate');
            $table->enum('risk_rating', ['low', 'medium', 'high'])->default('medium');
            $table->string('contract_reference')->nullable(); // internal doc reference
            // Exposure limits (all in USD equivalent; decimal, never float)
            $table->decimal('max_unsettled_exposure', 30, 2)->default('500.00');
            $table->decimal('max_daily_volume', 30, 2)->default('5000.00');
            // Circuit breaker state
            $table->boolean('circuit_open')->default(false);
            $table->timestamp('circuit_open_until')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->boolean('active')->default(false); // must be explicitly enabled
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // ── Provider accounts (credentials reference) ────────────────────────
        Schema::create('provider_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')
                ->constrained('liquidity_providers')
                ->cascadeOnDelete();
            // Reference key used to fetch credentials from the secret manager.
            // NEVER store the actual key/secret here.
            $table->string('credentials_ref')->nullable();
            $table->enum('environment', ['sandbox', 'production'])->default('sandbox');
            $table->enum('status', ['active', 'suspended'])->default('active');
            $table->decimal('current_balance', 30, 8)->default('0.00000000');
            $table->decimal('reserved_balance', 30, 8)->default('0.00000000');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['provider_id', 'environment']);
        });

        // ── Provider-side quote snapshots ────────────────────────────────────
        Schema::create('provider_quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quote_id')->constrained('quotes')->cascadeOnDelete();
            $table->foreignId('provider_id')->constrained('liquidity_providers');
            $table->string('provider_quote_id')->index();
            $table->decimal('provider_buy_amount', 30, 8);
            $table->decimal('provider_fee', 30, 8)->default('0.00000000');
            $table->decimal('network_cost', 30, 8)->default('0.00000000');
            $table->decimal('rate', 30, 8);
            $table->timestamp('provider_expires_at')->nullable();
            $table->json('raw_response')->nullable(); // full provider response for audit
            $table->timestamps();
        });

        // ── Provider-side execution records ──────────────────────────────────
        Schema::create('provider_executions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('provider_id')->constrained('liquidity_providers');
            $table->string('provider_execution_id')->unique(); // provider's reference
            $table->enum('status', [
                'pending',
                'executed',
                'settlement_pending',
                'completed',
                'failed',
                'cancelled',
            ])->default('pending');
            $table->decimal('executed_sell_amount', 30, 8)->nullable();
            $table->decimal('executed_buy_amount', 30, 8)->nullable();
            $table->string('settlement_txid')->nullable();
            $table->json('raw_response')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_executions');
        Schema::dropIfExists('provider_quotes');
        Schema::dropIfExists('provider_accounts');
        Schema::dropIfExists('liquidity_providers');
    }
};
