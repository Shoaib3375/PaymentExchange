<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1 hardening: index supporting ApprovalRequestService::expireStale()
 * (WHERE status = 'PENDING' AND expires_at < now()).
 *
 * Additive and idempotent (IF NOT EXISTS / IF EXISTS). CREATE INDEX CONCURRENTLY
 * is intentionally not used: approval_requests is small/new, and CONCURRENTLY
 * cannot run inside the migration transaction.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'CREATE INDEX IF NOT EXISTS approval_requests_status_expires_at_index ON approval_requests (status, expires_at)'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS approval_requests_status_expires_at_index');
    }
};
