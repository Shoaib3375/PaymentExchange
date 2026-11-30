<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M07: Consumer idempotency guard table.
 *
 * Records events that have been successfully processed by a named consumer.
 * The unique constraint on (event_id, consumer_name) ensures each consumer
 * processes each event exactly once; a duplicate insert is idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('processed_outbox_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('event_id');
            $table->string('consumer_name');
            $table->timestamp('processed_at')->useCurrent();
            $table->string('result', 50)->default('ok');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['event_id', 'consumer_name'], 'processed_outbox_events_event_consumer_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_outbox_events');
    }
};
