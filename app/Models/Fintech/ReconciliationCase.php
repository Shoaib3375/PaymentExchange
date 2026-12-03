<?php

namespace App\Models\Fintech;

use App\Models\ReconciliationCase as BaseReconciliationCase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * FE-M08 — ReconciliationCase (Fintech namespace model).
 *
 * @deprecated Use App\Models\ReconciliationCase, the canonical model for the
 *             reconciliation_cases table. This class is a thin subclass kept so
 *             existing references (Fintech\ReconciliationRun::cases()) keep working.
 *
 * Phase 1 hardening (item 6): this class used to be a second, independent model
 * with UPPERCASE severity/status constants. The database CHECK constraints
 * (reconciliation_cases_severity_check / _status_check) only allow lowercase
 * values, so the UPPERCASE constants could never be stored. Severity and status
 * constants are now inherited from the canonical model (lowercase). The M08
 * case type constants below are unchanged: they match the case_type CHECK list.
 *
 * INV-REC-1: No auto-correction. Cases are created for human review only.
 */
class ReconciliationCase extends BaseReconciliationCase
{
    protected $table = 'reconciliation_cases';

    // ── Case types (M08) ──────────────────────────────────────────────────────

    public const TYPE_MISSING_INTERNAL         = 'MISSING_INTERNAL';
    public const TYPE_MISSING_EXTERNAL         = 'MISSING_EXTERNAL';
    public const TYPE_AMOUNT_MISMATCH          = 'AMOUNT_MISMATCH';
    public const TYPE_ASSET_MISMATCH           = 'ASSET_MISMATCH';
    public const TYPE_STATUS_MISMATCH          = 'STATUS_MISMATCH';
    public const TYPE_DUPLICATE_DETECTED       = 'DUPLICATE_DETECTED';
    public const TYPE_DELAYED_SETTLEMENT       = 'DELAYED_SETTLEMENT';
    public const TYPE_UNMATCHED_DEPOSIT        = 'UNMATCHED_DEPOSIT';
    public const TYPE_FEE_DISCREPANCY          = 'FEE_DISCREPANCY';

    // Legacy M12 types (kept for compatibility)
    public const TYPE_WALLET_LEDGER_DRIFT      = 'wallet_ledger_drift';
    public const TYPE_TRIAL_BALANCE_BREAK      = 'trial_balance_break';
    public const TYPE_DUPLICATE_POSTING        = 'duplicate_posting';

    // ── Deprecated status names ───────────────────────────────────────────────
    // Not allowed by reconciliation_cases_status_check; they cannot be stored as
    // written. Retained only so no public symbol is removed. Do not use.

    public const STATUS_AWAITING_PROVIDER  = 'AWAITING_PROVIDER';
    public const STATUS_AWAITING_APPROVAL  = 'AWAITING_APPROVAL';
    public const STATUS_REJECTED           = 'REJECTED';
    public const STATUS_ESCALATED          = 'ESCALATED';

    protected static function booted(): void
    {
        parent::booted();

        static::creating(function (ReconciliationCase $case) {
            if (empty($case->opened_at)) {
                $case->opened_at = now();
            }
        });
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function run(): BelongsTo
    {
        return $this->belongsTo(ReconciliationRun::class, 'reconciliation_run_id');
    }

    // ── Status helpers ────────────────────────────────────────────────────────

    public function isHighOrAbove(): bool
    {
        return $this->isHighPriority();
    }

    public function isPastSla(): bool
    {
        return $this->sla_due_at !== null && $this->sla_due_at->isPast() && $this->isOpen();
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopeBySeverity(Builder $query, string $severity): Builder
    {
        return $query->where('severity', $severity);
    }

    public function scopeForRun(Builder $query, int $runId): Builder
    {
        return $query->where('reconciliation_run_id', $runId);
    }

    public function scopePastSla(Builder $query): Builder
    {
        return $query->whereNotNull('sla_due_at')
            ->where('sla_due_at', '<', now())
            ->whereIn('status', self::OPEN_STATUSES);
    }
}
