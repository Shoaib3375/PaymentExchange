<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tatum address subscription tracking table.
 *
 * One row per (order_id, network_identifier) pair.
 * Tracks whether an address has been subscribed for real-time Tatum webhooks,
 * the Tatum subscription ID needed to cancel, and the last time we polled
 * transaction history for reconciliation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tatum_webhook_subscriptions', function (Blueprint $table) {
            $table->id();

            // The order this subscription belongs to
            $table->foreignId('order_id')
                ->constrained('orders')
                ->cascadeOnDelete();

            // Deposit address being monitored
            $table->string('deposit_address');

            // Our internal network identifier (e.g. "TRC20", "ETH", "BTC", "BSC")
            $table->string('network_identifier', 32);

            // Tatum subscription ID — null until subscription is confirmed created
            $table->string('tatum_subscription_id')->nullable()->index();

            // Status of this subscription
            $table->enum('status', [
                'pending',      // not yet submitted to Tatum
                'active',       // Tatum confirmed — receiving webhooks
                'failed',       // Tatum rejected or unreachable — will retry
                'cancelled',    // order completed / terminal — unsubscribed
            ])->default('pending');

            // Last time we successfully polled transaction history for this address
            // (used by ReconcileBlockchainDeposits to avoid redundant API calls)
            $table->timestamp('last_polled_at')->nullable();

            // Number of consecutive subscription failures (resets on success)
            $table->unsignedSmallInteger('failure_count')->default(0);

            $table->text('last_error')->nullable();

            $table->timestamps();

            // One subscription per order+network (no duplicates)
            $table->unique(['order_id', 'network_identifier'], 'tatum_subs_order_network_unique');

            $table->index(['status', 'network_identifier']);
            $table->index('deposit_address');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tatum_webhook_subscriptions');
    }
};
