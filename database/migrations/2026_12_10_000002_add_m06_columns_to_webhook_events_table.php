<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M06: Add hardening columns to webhook_events and change provider_id FK
 * from CASCADE to RESTRICT.
 *
 * New columns:
 *   source            — 'provider' (default) or 'tatum'
 *   signature_algo    — e.g. 'hmac_sha256', 'hmac_sha512_hex', 'rsa_sha256'
 *   received_ip       — originating IP (45 chars for IPv6)
 *   headers_redacted  — HTTP headers stored after redaction (JSON)
 *
 * FK change: provider_id ON DELETE from CASCADE → RESTRICT.
 * (Webhook evidence rows must not be silently removed if a provider is deleted.)
 *
 * New indexes:
 *   (source, created_at)
 *   (received_ip, created_at)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_events', function (Blueprint $table) {
            $table->string('source', 32)->default('provider')->after('uuid');
            $table->string('signature_algo', 32)->nullable()->after('signature');
            $table->string('received_ip', 45)->nullable()->after('signature_algo');
            $table->json('headers_redacted')->nullable()->after('received_ip');
        });

        // Drop and recreate provider_id FK as RESTRICT
        DB::statement('ALTER TABLE webhook_events DROP CONSTRAINT webhook_events_provider_id_foreign');
        DB::statement('ALTER TABLE webhook_events ADD CONSTRAINT webhook_events_provider_id_foreign FOREIGN KEY (provider_id) REFERENCES liquidity_providers(id) ON DELETE RESTRICT');

        Schema::table('webhook_events', function (Blueprint $table) {
            $table->index(['source', 'created_at'], 'webhook_events_source_created_at_index');
            $table->index(['received_ip', 'created_at'], 'webhook_events_received_ip_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('webhook_events', function (Blueprint $table) {
            $table->dropIndex('webhook_events_source_created_at_index');
            $table->dropIndex('webhook_events_received_ip_created_at_index');
            $table->dropColumn(['source', 'signature_algo', 'received_ip', 'headers_redacted']);
        });
        // Note: FK constraint change is not reversed in down() — forward-only for FK safety.
    }
};
