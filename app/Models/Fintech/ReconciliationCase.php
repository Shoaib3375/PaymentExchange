<?php

namespace App\Models\Fintech;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * FE-M08 — ReconciliationCase (Fintech namespace model).
 *
 * Uses the same underlying table as App\Models\ReconciliationCase but adds
 * M08-specific columns and scopes. This is the canonical M08 reference.
 *
 * Case types include both M12 swap-specific types and M08 financial engine types.
 * Severity follows the standard LOW/MEDIUM/HIGH/CRITICAL escalation path.
 *
 * INV-REC-1: No auto-correction. Cases are created for human review only.
 * No case creation ever modifies wallet balances or posts journal entries.
 *
 * @property int              $id
 * @property string           $uuid
 * @property string           $case_type
 * @property string           $severity
 * @property string           $status
 * @property int|null         $reconciliation_run_id
 * @property string|null      $internal_ref
 * @property string|null      $external_ref
 * @property string|null      $expected_amount   BCMath decimal string
 * @property string|null      $actual_amount     BCMath decimal string
 * @property string|null      $asset_code
 * @property string|null      $difference_amount BCMath decimal string
 * @property string|null      $root_cause
 * @property string|null      $resolution
 * @property string|null      $correcting_journal_ref
 * @property string|null      $responsible_operator_id
 * @property string|null      $approver_id
 * @property array|null       $evidence
 * @property \Carbon\Carbon|null $opened_at
 * @property \Carbon\Carbon|null $resolved_at
 * @property \Carbon\Carbon|null $escalated_at
 * @property int|null         $owner_id
 * @property \Carbon\Carbon|null $sla_due_at
 */
class ReconciliationCase extends Model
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

    // ── Severity ──────────────────────────────────────────────────────────────

    public const SEVERITY_LOW      = 'LOW';
    public const SEVERITY_MEDIUM   = 'MEDIUM';
    public const SEVERITY_HIGH     = 'HIGH';
    public const SEVERITY_CRITICAL = 'CRITICAL';

    // ── Status ────────────────────────────────────────────────────────────────

    public const STATUS_OPEN               = 'OPEN';
    public const STATUS_INVESTIGATING      = 'INVESTIGATING';
    public const STATUS_AWAITING_PROVIDER  = 'AWAITING_PROVIDER';
    public const STATUS_AWAITING_APPROVAL  = 'AWAITING_APPROVAL';
    public const STATUS_RESOLVED           = 'RESOLVED';
    public const STATUS_REJECTED           = 'REJECTED';
    public const STATUS_ESCALATED          = 'ESCALATED';

    public const OPEN_STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_INVESTIGATING,
        self::STATUS_AWAITING_PROVIDER,
        self::STATUS_AWAITING_APPROVAL,
        self::STATUS_ESCALATED,
    ];

    public const CLOSED_STATUSES = [
        self::STATUS_RESOLVED,
        self::STATUS_REJECTED,
    ];

    protected $fillable = [
        'uuid',
        // Legacy M12 columns
        'order_id', 'provider_identifier', 'provider_transaction_id',
        'case_type', 'severity', 'expected_state', 'actual_state', 'description',
        'status', 'assigned_to', 'resolution', 'resolved_by', 'resolved_at', 'metadata',
        // M08 columns
        'reconciliation_run_id',
        'internal_ref', 'external_ref',
        'expected_amount', 'actual_amount', 'asset_code', 'difference_amount',
        'root_cause', 'correcting_journal_ref',
        'responsible_operator_id', 'approver_id',
        'evidence',
        'opened_at', 'escalated_at',
        'owner_id', 'sla_due_at',
        'source_a', 'source_b', 'amount_a', 'amount_b',
    ];

    protected function casts(): array
    {
        return [
            'metadata'    => 'array',
            'evidence'    => 'array',
            'resolved_at' => 'datetime',
            'opened_at'   => 'datetime',
            'escalated_at' => 'datetime',
            'sla_due_at'  => 'datetime',
            // amount fields stored as strings — do NOT cast to float
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ReconciliationCase $case) {
            if (empty($case->uuid)) {
                $case->uuid = (string) Str::uuid();
            }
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

    public function isOpen(): bool      { return in_array($this->status, self::OPEN_STATUSES, true); }
    public function isResolved(): bool  { return in_array($this->status, self::CLOSED_STATUSES, true); }
    public function isCritical(): bool  { return $this->severity === self::SEVERITY_CRITICAL; }
    public function isHighOrAbove(): bool
    {
        return in_array($this->severity, [self::SEVERITY_HIGH, self::SEVERITY_CRITICAL], true);
    }

    public function isPastSla(): bool
    {
        return $this->sla_due_at !== null && $this->sla_due_at->isPast() && $this->isOpen();
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function scopeBySeverity(Builder $query, string $severity): Builder
    {
        return $query->where('severity', $severity);
    }

    public function scopeCritical(Builder $query): Builder
    {
        return $query->where('severity', self::SEVERITY_CRITICAL);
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
