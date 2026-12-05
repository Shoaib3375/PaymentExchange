<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1 hardening, decision 2 — extend reconciliation_cases_status_check.
 *
 * The M08 admin API (PATCH reconciliation-engine/cases/{id}/status) accepts
 * awaiting_provider, awaiting_approval, rejected and escalated, but the CHECK
 * constraint only allowed the legacy statuses, so those requests failed with a
 * database error (HTTP 500).
 *
 * up():   drop + recreate the CHECK allowing the five legacy values AND the four
 *         new lowercase values. Purely additive: no row can violate the wider list.
 * down(): restores the legacy list, but ONLY when no row uses a new value.
 *         Otherwise it aborts; data is never deleted or rewritten.
 *
 * Idempotent in both directions. PostgreSQL only (other drivers have no named
 * CHECK on this table to alter).
 */
return new class extends Migration
{
    private const CONSTRAINT = 'reconciliation_cases_status_check';

    private const LEGACY = ['open', 'investigating', 'action_required', 'resolved', 'auto_resolved'];

    private const ADDED = ['awaiting_provider', 'awaiting_approval', 'rejected', 'escalated'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $this->replaceConstraint(array_merge(self::LEGACY, self::ADDED));
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $inUse = DB::table('reconciliation_cases')->whereIn('status', self::ADDED)->count();

        if ($inUse > 0) {
            throw new \RuntimeException(
                "Cannot restore the previous reconciliation_cases_status_check: {$inUse} row(s) use one of ("
                . implode(', ', self::ADDED) . '). Move those cases to a legacy status first; no data was changed.'
            );
        }

        $this->replaceConstraint(self::LEGACY);
    }

    /** @param list<string> $values */
    private function replaceConstraint(array $values): void
    {
        $list = implode(', ', array_map(fn (string $v) => "'" . $v . "'", $values));

        DB::transaction(function () use ($list) {
            DB::statement('ALTER TABLE reconciliation_cases DROP CONSTRAINT IF EXISTS ' . self::CONSTRAINT);
            DB::statement(
                'ALTER TABLE reconciliation_cases ADD CONSTRAINT ' . self::CONSTRAINT
                . " CHECK (status::text IN ({$list})) NOT VALID"
            );
            DB::statement('ALTER TABLE reconciliation_cases VALIDATE CONSTRAINT ' . self::CONSTRAINT);
        });
    }
};
