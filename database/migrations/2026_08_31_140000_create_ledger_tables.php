<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 5 — Double-entry ledger
 *
 * Creates:
 *   - ledger_accounts   : chart of accounts (one row per account)
 *   - journal_entries   : each financial event (balanced pair header)
 *   - ledger_postings   : individual debit/credit lines (append-only)
 *   - balance_holds     : holds on accounts without destroying history
 *
 * Invariants enforced at the service layer (LedgerService):
 *   sum(debit postings) == sum(credit postings)  for every journal_entry
 *   balance >= 0  for all normal account types
 *   No updates/deletes on ledger_postings (append-only)
 *
 * Design (from 06_ledger.md / 12_database.md):
 *   - UUID for public IDs; decimal(30,8) for all money; never float.
 *   - journal_entries reference_type/id links back to the business object
 *     (order_id, exchange_request_id, deposit_request_id, etc.).
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── Chart of accounts ────────────────────────────────────────────────
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();   // e.g. "CUST-1-USDT", "FEE-REVENUE-USDT"
            $table->string('name');

            // Who owns this account
            $table->string('owner_type');       // 'user' | 'platform' | 'provider'
            $table->unsignedBigInteger('owner_id')->nullable();

            // Foreign key to currency (what asset this account tracks)
            $table->foreignId('currency_id')->constrained()->cascadeOnDelete();

            // Account type drives balance-sign rules
            $table->enum('account_type', [
                'customer_asset',       // what the customer holds
                'customer_liability',   // what the platform owes the customer
                'platform_treasury',    // platform operating funds
                'provider_receivable',  // funds sent to provider, not yet settled
                'provider_payable',     // platform owes the provider
                'fee_revenue',          // platform earned fees
                'network_expense',      // gas/network fees paid
                'provider_expense',     // provider trading fees paid
                'refund_liability',     // funds earmarked for refund
                'suspense',             // unmatched / exception amounts
            ]);

            // Negative balances are only allowed for liability/payable accounts
            $table->boolean('allow_negative')->default(false);

            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['owner_type', 'owner_id']);
            $table->index(['currency_id', 'account_type']);
        });

        // ── Journal entries (balanced event headers) ─────────────────────────
        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();

            // What business event produced this entry
            $table->string('reference_type');   // 'order' | 'deposit' | 'withdrawal' | 'adjustment' | …
            $table->unsignedBigInteger('reference_id');

            // Human-readable description
            $table->string('description');

            // Status: pending allows holds before final settlement
            $table->enum('status', ['pending', 'posted', 'reversed'])->default('posted');

            // Link to the reversal entry (for corrections — rule: never edit, create reversal)
            $table->foreignId('reversal_of')
                ->nullable()
                ->constrained('journal_entries')
                ->nullOnDelete();

            // Actor who created this entry
            $table->string('actor_type');       // 'system' | 'user' | 'admin' | 'provider'
            $table->unsignedBigInteger('actor_id')->nullable();

            $table->timestamps();

            $table->index(['reference_type', 'reference_id']);
            $table->index('status');
        });

        // ── Ledger postings (append-only debit/credit lines) ─────────────────
        Schema::create('ledger_postings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')
                ->constrained('journal_entries')
                ->cascadeOnDelete();
            $table->foreignId('ledger_account_id')
                ->constrained('ledger_accounts')
                ->cascadeOnDelete();

            // Exactly one of debit/credit is non-zero per posting
            $table->decimal('debit', 30, 8)->default('0.00000000');
            $table->decimal('credit', 30, 8)->default('0.00000000');

            // Denormalised for fast balance queries without joining journal_entries
            $table->foreignId('currency_id')->constrained();

            $table->string('description')->nullable();

            // Immutable — only created_at
            $table->timestamp('created_at')->useCurrent();

            $table->index(['ledger_account_id', 'created_at']);
            $table->index(['currency_id', 'created_at']);
        });

        // ── Balance holds ────────────────────────────────────────────────────
        Schema::create('balance_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ledger_account_id')
                ->constrained('ledger_accounts')
                ->cascadeOnDelete();
            $table->decimal('amount', 30, 8);
            $table->string('reason');
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->enum('status', ['active', 'released', 'consumed'])->default('active');
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->index(['ledger_account_id', 'status']);
            $table->index(['reference_type', 'reference_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('balance_holds');
        Schema::dropIfExists('ledger_postings');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('ledger_accounts');
    }
};
