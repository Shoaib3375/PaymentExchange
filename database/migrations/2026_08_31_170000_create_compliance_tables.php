<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 8 — KYC/AML controls
 *
 * Creates:
 *   - jurisdiction_rules  : configurable country/product/asset eligibility matrix
 *   - risk_cases          : manual review cases for transactions/customers
 *   - screening_results   : results from KYC/AML screening checks
 *
 * Rules (09_risk_compliance.md):
 *   - Never hard-code jurisdiction rules in application logic.
 *   - Flags do not automatically mean wrongdoing — they create a review case.
 *   - Audit retention periods must be configurable.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── Jurisdiction rules ───────────────────────────────────────────────
        Schema::create('jurisdiction_rules', function (Blueprint $table) {
            $table->id();

            // Country (ISO 3166-1 alpha-2). '*' means applies to all countries
            $table->string('country_code', 2);

            // Customer type: 'individual' | 'business' | '*'
            $table->string('customer_type', 20)->default('*');

            // Which product: 'exchange' | 'deposit' | 'withdrawal' | '*'
            $table->string('product', 30)->default('*');

            // Asset code or '*' for all
            $table->string('asset_code', 20)->default('*');

            // Whether transactions matching this rule are permitted
            $table->boolean('allowed')->default(false);

            // Minimum KYC level required (0-3)
            $table->unsignedTinyInteger('kyc_level_required')->default(1);

            // Transaction limits (null = no limit)
            $table->decimal('daily_limit', 30, 2)->nullable();
            $table->decimal('monthly_limit', 30, 2)->nullable();
            $table->decimal('per_transaction_limit', 30, 2)->nullable();

            // Whether transactions require manual review
            $table->boolean('manual_review_required')->default(false);

            // Human-readable reason for the rule
            $table->string('reason')->nullable();

            $table->boolean('active')->default(true);
            $table->timestamps();

            // Unique rule per combination
            $table->unique(['country_code', 'customer_type', 'product', 'asset_code'], 'jurisdiction_rules_unique');
            $table->index(['country_code', 'allowed']);
            $table->index('active');
        });

        // ── Risk cases (manual review) ────────────────────────────────────────
        Schema::create('risk_cases', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Optional order link
            $table->foreignId('order_id')
                ->nullable()
                ->constrained('orders')
                ->nullOnDelete();

            // Why the case was opened
            $table->string('reason');
            $table->enum('severity', ['low', 'medium', 'high', 'critical'])->default('medium');

            // Case lifecycle (09_risk_compliance.md)
            $table->enum('status', [
                'open',
                'investigating',
                'customer_contacted',
                'escalated',
                'cleared',
                'rejected',
            ])->default('open');

            // Assigned reviewer
            $table->foreignId('reviewer_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->text('notes')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'severity']);
        });

        // ── Screening results ─────────────────────────────────────────────────
        Schema::create('screening_results', function (Blueprint $table) {
            $table->id();

            // What was screened
            $table->string('subject_type');           // 'user' | 'wallet_address' | 'transaction'
            $table->unsignedBigInteger('subject_id');

            // Which screening provider / check type
            $table->string('provider', 50)->default('internal');
            $table->string('check_type', 50);        // 'sanctions' | 'pep' | 'adverse_media' | 'kyc_document'

            $table->enum('result', [
                'clear',
                'review',
                'match',
                'error',
            ])->default('clear');

            $table->decimal('risk_score', 5, 2)->nullable(); // 0.00 - 100.00
            $table->json('raw_response')->nullable();
            $table->text('notes')->nullable();

            // Link to risk case if escalated
            $table->foreignId('risk_case_id')
                ->nullable()
                ->constrained('risk_cases')
                ->nullOnDelete();

            $table->timestamp('screened_at')->useCurrent();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['result', 'screened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('screening_results');
        Schema::dropIfExists('risk_cases');
        Schema::dropIfExists('jurisdiction_rules');
    }
};
