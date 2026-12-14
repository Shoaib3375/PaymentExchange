<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * ReconciliationCase — M12 swap-specific reconciliation problem record.
 *
 * Each case represents a specific discrepancy detected between the internal
 * DB, the provider API, and/or the blockchain for a particular swap order.
 *
 * Key design properties:
 *   - Idempotent creation: only one OPEN case per (order_id, case_type).
 *     Use ReconciliationCase::openOrCreate() — never use firstOrCreate() directly.
 *   - Status transitions are guarded: only valid moves are allowed.
 *   - Every resolution requires a reason (audit trail rule).
 *   - Auto-resolved cases are distinct from human-resolved cases.
 *
 * @property int         $id
 * @property string      $uuid
 * @property int         $order_id
 * @property string|null $provider_identifier
 * @property string|null $provider_transaction_id
 * @property string      $case_type
 * @property string      $severity
 * @property string|null $expected_state
 * @property string|null $actual_state
 * @property string      $description
 * @property string      $status
 * @property int|null    $assigned_to
 * @property string|null $resolution
 * @property int|null    $resolved_by
 * @property \Carbon\Carbon|null $resolved_at
 * @property array|null  $metadata
 */
class ReconciliationCase extends Model
{
    use HasFactory;
    // ── Case types ────────────────────────────────────────────────────────────

    public const TYPE_PAYOUT_MISSING             = 'payout_missing';
    public const TYPE_PAYOUT_AMOUNT_MISMATCH     = 'payout_amount_mismatch';
    public const TYPE_PAYOUT_ADDRESS_MISMATCH    = 'payout_address_mismatch';
    public const TYPE_PAYOUT_NETWORK_MISMATCH    = 'payout_network_mismatch';
    public const TYPE_PROVIDER_STATUS_MISMATCH   = 'provider_status_mismatch';
    public const TYPE_DEPOSIT_MISMATCH           = 'deposit_mismatch';
    public const TYPE_DUPLICATE_DEPOSIT          = 'duplicate_deposit';
    public const TYPE_SETTLEMENT_PENDING_TOO_LONG = 'settlement_pending_too_long';
    public const TYPE_PROVIDER_API_ERROR         = 'provider_api_error';
    public const TYPE_PROVIDER_HOLD              = 'provider_hold';
    public const TYPE_UNKNOWN_PROVIDER_STATE     = 'unknown_provider_state';
    public const TYPE_REFUND_REQUIRED            = 'refund_required';

    // Guest-order reconciliation (migration 2027_02_02_000001).
    public const TYPE_GUEST_DEPOSIT_NOT_PROGRESSED   = 'guest_deposit_not_progressed';
    public const TYPE_GUEST_COMPLETED_WITHOUT_PAYOUT = 'guest_completed_without_payout';
    public const TYPE_GUEST_PAYOUT_UNVERIFIED        = 'guest_payout_unverified';
    public const TYPE_GUEST_PAYOUT_WITHOUT_ORDER     = 'guest_payout_without_order';
    public const TYPE_GUEST_ORDER_STALLED            = 'guest_order_stalled';
    public const TYPE_GUEST_MANUAL_REVIEW_STALE      = 'guest_manual_review_stale';

    // ── Severity ──────────────────────────────────────────────────────────────

    public const SEVERITY_LOW      = 'low';
    // Withdrawal hold repair case type (migration 2027_06_02_000003).
    public const TYPE_HOLD_REPAIR_AMBIGUOUS = 'hold_repair_ambiguous';
    public const SEVERITY_MEDIUM   = 'medium';
    public const SEVERITY_HIGH     = 'high';
    public const SEVERITY_CRITICAL = 'critical';

    // ── Status ────────────────────────────────────────────────────────────────

    public const STATUS_OPEN             = 'open';
    public const STATUS_INVESTIGATING    = 'investigating';
    public const STATUS_ACTION_REQUIRED  = 'action_required';
    public const STATUS_RESOLVED         = 'resolved';
    public const STATUS_AUTO_RESOLVED    = 'auto_resolved';

    // Added with migration 2027_01_22_000001 (M08 admin workflow statuses).
    public const STATUS_AWAITING_PROVIDER = 'awaiting_provider';
    public const STATUS_AWAITING_APPROVAL = 'awaiting_approval';
    public const STATUS_REJECTED          = 'rejected';
    public const STATUS_ESCALATED         = 'escalated';

    public const OPEN_STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_INVESTIGATING,
        self::STATUS_ACTION_REQUIRED,
        self::STATUS_AWAITING_PROVIDER,
        self::STATUS_AWAITING_APPROVAL,
        self::STATUS_ESCALATED,
    ];

    public const CLOSED_STATUSES = [
        self::STATUS_RESOLVED,
        self::STATUS_AUTO_RESOLVED,
        self::STATUS_REJECTED,
    ];

    /**
     * Single source of truth for admin status transitions (from => allowed targets).
     * resolved, auto_resolved and rejected are terminal (no outgoing edges except the self-edge).
     * Every status has a self-edge: PATCH to the current status is an idempotent no-op
     * (HTTP 200 {unchanged:true}, no write, event, audit or outbox record).
     * Edges added with the four new statuses are marked "new"; the rest existed
     * implicitly before (the old endpoint accepted any of the six target statuses
     * from any non-resolved case).
     */
    public const STATUS_TRANSITIONS = [
        self::STATUS_OPEN => [
            self::STATUS_OPEN,              // self-edge (idempotent no-op)
            self::STATUS_INVESTIGATING,
            self::STATUS_AWAITING_PROVIDER, // new
            self::STATUS_AWAITING_APPROVAL, // new
            self::STATUS_ESCALATED,         // new
            self::STATUS_REJECTED,          // new
            self::STATUS_RESOLVED,
        ],
        self::STATUS_INVESTIGATING => [
            self::STATUS_INVESTIGATING,     // self-edge
            self::STATUS_AWAITING_PROVIDER,
            self::STATUS_AWAITING_APPROVAL,
            self::STATUS_ESCALATED,
            self::STATUS_REJECTED,
            self::STATUS_RESOLVED,
        ],
        self::STATUS_ACTION_REQUIRED => [
            self::STATUS_ACTION_REQUIRED,   // self-edge
            self::STATUS_INVESTIGATING,
            self::STATUS_AWAITING_PROVIDER,
            self::STATUS_AWAITING_APPROVAL,
            self::STATUS_ESCALATED,
            self::STATUS_REJECTED,
            self::STATUS_RESOLVED,
        ],
        self::STATUS_AWAITING_PROVIDER => [
            self::STATUS_AWAITING_PROVIDER, // self-edge
            self::STATUS_INVESTIGATING,
            self::STATUS_RESOLVED,
            self::STATUS_REJECTED,
            self::STATUS_ESCALATED,
        ],
        self::STATUS_AWAITING_APPROVAL => [
            self::STATUS_AWAITING_APPROVAL, // self-edge
            self::STATUS_INVESTIGATING,
            self::STATUS_RESOLVED,
            self::STATUS_REJECTED,
            self::STATUS_ESCALATED,
        ],
        self::STATUS_ESCALATED => [
            self::STATUS_ESCALATED,         // self-edge
            self::STATUS_INVESTIGATING,
            self::STATUS_RESOLVED,
            self::STATUS_REJECTED,
        ],
        // Terminal: the only edge is the self-edge (same-status PATCH is a no-op 200).
        self::STATUS_RESOLVED      => [self::STATUS_RESOLVED],
        self::STATUS_AUTO_RESOLVED => [self::STATUS_AUTO_RESOLVED],
        self::STATUS_REJECTED      => [self::STATUS_REJECTED],
    ];

    /** Statuses an admin may request through the status endpoint. */
    public const ADMIN_TARGET_STATUSES = [
        self::STATUS_INVESTIGATING,
        self::STATUS_AWAITING_PROVIDER,
        self::STATUS_AWAITING_APPROVAL,
        self::STATUS_RESOLVED,
        self::STATUS_REJECTED,
        self::STATUS_ESCALATED,
    ];

    /** @return list<string> */
    public static function allowedTransitionsFrom(string $status): array
    {
        return self::STATUS_TRANSITIONS[strtolower($status)] ?? [];
    }

    public function canTransitionTo(string $target): bool
    {
        return in_array(strtolower($target), self::allowedTransitionsFrom((string) $this->status), true);
    }

    protected $fillable = [
        'uuid',
        'order_id',
        'provider_identifier',
        'provider_transaction_id',
        'case_type',
        'severity',
        'expected_state',
        'actual_state',
        'description',
        'status',
        'assigned_to',
        'resolution',
        'resolved_by',
        'resolved_at',
        'metadata',
        // M08 additions
        'reconciliation_run_id',
        'internal_ref',
        'external_ref',
        'expected_amount',
        'actual_amount',
        'asset_code',
        'difference_amount',
        'root_cause',
        'correcting_journal_ref',
        'responsible_operator_id',
        'approver_id',
        'evidence',
        'opened_at',
        'escalated_at',
        'owner_id',
        'sla_due_at',
        'source_a',
        'source_b',
        'amount_a',
        'amount_b',
    ];

    protected function casts(): array
    {
        return [
            'metadata'    => 'array',
            'evidence'    => 'array',
            'resolved_at' => 'datetime',
            'opened_at'   => 'datetime',
            'escalated_at'=> 'datetime',
            'sla_due_at'  => 'datetime',
        ];
    }

    // ── Boot ─────────────────────────────────────────────────────────────────

    protected static function booted(): void
    {
        static::creating(function (ReconciliationCase $case) {
            if (empty($case->uuid)) {
                $case->uuid = (string) Str::uuid();
            }
        });
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    // ── Status helpers ────────────────────────────────────────────────────────

    public function isOpen(): bool          { return in_array($this->status, self::OPEN_STATUSES, true); }
    public function isResolved(): bool      { return in_array($this->status, self::CLOSED_STATUSES, true); }
    public function isCritical(): bool      { return $this->severity === self::SEVERITY_CRITICAL; }
    public function isHighPriority(): bool  { return in_array($this->severity, [self::SEVERITY_HIGH, self::SEVERITY_CRITICAL], true); }

    // ── State mutations ───────────────────────────────────────────────────────

    /**
     * Resolve the case with a human-provided reason.
     *
     * @throws \InvalidArgumentException when case is already resolved
     */
    public function resolve(int $userId, string $resolution): void
    {
        if ($this->isResolved()) {
            throw new \InvalidArgumentException("Case #{$this->id} is already resolved.");
        }

        $this->update([
            'status'      => self::STATUS_RESOLVED,
            'resolution'  => $resolution,
            'resolved_by' => $userId,
            'resolved_at' => now(),
        ]);
    }

    /**
     * Mark as auto-resolved by the system (e.g. payout found after delay).
     */
    public function autoResolve(string $resolution): void
    {
        if ($this->isResolved()) {
            return; // idempotent
        }

        $this->update([
            'status'      => self::STATUS_AUTO_RESOLVED,
            'resolution'  => $resolution,
            'resolved_at' => now(),
        ]);
    }

    /**
     * Escalate to action_required.
     */
    public function escalate(): void
    {
        // Legacy flow only: cases in the M08 workflow statuses are escalated
        // through the admin status endpoint, not by this method.
        if (! in_array($this->status, [self::STATUS_OPEN, self::STATUS_INVESTIGATING, self::STATUS_ACTION_REQUIRED], true)) {
            return;
        }

        $this->update(['status' => self::STATUS_ACTION_REQUIRED]);
    }

    /**
     * Mark as under active investigation.
     */
    public function investigate(): void
    {
        if ($this->status === self::STATUS_OPEN) {
            $this->update(['status' => self::STATUS_INVESTIGATING]);
        }
    }

    // ── Idempotent creation ───────────────────────────────────────────────────

    /**
     * Find an existing open case for this order+type, or create a new one.
     *
     * M12 idempotency rule: only one OPEN case per (order_id, case_type).
     * Running reconciliation twice must not create duplicate cases.
     *
     * @param  int     $orderId
     * @param  string  $caseType   One of the TYPE_* constants
     * @param  array   $attributes Additional fields for the new case
     * @return array{case: ReconciliationCase, created: bool}
     */
    public static function openOrCreate(
        int $orderId,
        string $caseType,
        array $attributes = [],
    ): array {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($orderId, $caseType, $attributes) {
            // lockForUpdate prevents two concurrent workers from both passing
            // the existence check and creating duplicate open cases.
            $existing = static::where('order_id', $orderId)
                ->where('case_type', $caseType)
                ->whereIn('status', self::OPEN_STATUSES)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return ['case' => $existing, 'created' => false];
            }

            $case = static::create(array_merge([
                'order_id'  => $orderId,
                'case_type' => $caseType,
                'status'    => self::STATUS_OPEN,
            ], $attributes));

            return ['case' => $case, 'created' => true];
        });
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopeOpen($query)
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function scopeCritical($query)
    {
        return $query->where('severity', self::SEVERITY_CRITICAL);
    }

    public function scopeHighPriority($query)
    {
        return $query->whereIn('severity', [self::SEVERITY_HIGH, self::SEVERITY_CRITICAL]);
    }

    public function scopeForOrder($query, int $orderId)
    {
        return $query->where('order_id', $orderId);
    }
}
