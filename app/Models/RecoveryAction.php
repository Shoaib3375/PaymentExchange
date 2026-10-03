<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * RecoveryAction — M13 individual remediation step audit record.
 *
 * Each row records a single action taken (or attempted) to resolve a problem
 * with a swap order. This is the "what was done" complement to
 * ReconciliationCase's "what is wrong".
 *
 * @property int         $id
 * @property string      $uuid
 * @property int         $order_id
 * @property int|null    $reconciliation_case_id
 * @property string      $action_type
 * @property string      $status
 * @property int|null    $requested_by
 * @property string      $reason
 * @property string|null $provider_identifier
 * @property array|null  $metadata
 * @property string|null $result
 * @property \Carbon\Carbon|null $completed_at
 */
class RecoveryAction extends Model
{
    // ── Action types ──────────────────────────────────────────────────────────

    public const ACTION_RETRY_PROVIDER_STATUS      = 'retry_provider_status';
    public const ACTION_RETRY_PAYOUT_VERIFICATION  = 'retry_payout_verification';
    public const ACTION_RETRY_PROVIDER_REQUEST     = 'retry_provider_request';
    public const ACTION_REQUEST_PROVIDER_REFUND    = 'request_provider_refund';
    public const ACTION_VERIFY_REFUND              = 'verify_refund';
    public const ACTION_VERIFY_PAYOUT              = 'verify_payout';
    public const ACTION_RESUME_FROM_HOLD           = 'resume_from_hold';
    public const ACTION_RESUME_FROM_RECONCILIATION = 'resume_from_reconciliation';
    public const ACTION_MARK_MANUAL_REVIEW         = 'mark_manual_review';
    public const ACTION_CONTACT_PROVIDER           = 'contact_provider';
    public const ACTION_MARK_REFUNDED              = 'mark_refunded';
    public const ACTION_FORCE_COMPLETE             = 'force_complete';

    public const ADMIN_ACTIONS = [
        self::ACTION_RETRY_PAYOUT_VERIFICATION,
        self::ACTION_REQUEST_PROVIDER_REFUND,
        self::ACTION_VERIFY_PAYOUT,
        self::ACTION_RESUME_FROM_HOLD,
        self::ACTION_RESUME_FROM_RECONCILIATION,
        self::ACTION_MARK_MANUAL_REVIEW,
        self::ACTION_CONTACT_PROVIDER,
        self::ACTION_MARK_REFUNDED,
        self::ACTION_FORCE_COMPLETE,
    ];

    // ── Statuses ──────────────────────────────────────────────────────────────

    public const STATUS_PENDING     = 'pending';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED   = 'completed';
    public const STATUS_FAILED      = 'failed';
    public const STATUS_CANCELLED   = 'cancelled';

    protected $fillable = [
        'uuid',
        'order_id',
        'reconciliation_case_id',
        'action_type',
        'status',
        'requested_by',
        'reason',
        'provider_identifier',
        'metadata',
        'result',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata'     => 'array',
            'completed_at' => 'datetime',
        ];
    }

    // ── Boot ─────────────────────────────────────────────────────────────────

    protected static function booted(): void
    {
        static::creating(function (RecoveryAction $action) {
            if (empty($action->uuid)) {
                $action->uuid = (string) Str::uuid();
            }
        });
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function reconciliationCase(): BelongsTo
    {
        return $this->belongsTo(ReconciliationCase::class, 'reconciliation_case_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    // ── Status helpers ────────────────────────────────────────────────────────

    public function isPending(): bool     { return $this->status === self::STATUS_PENDING; }
    public function isInProgress(): bool  { return $this->status === self::STATUS_IN_PROGRESS; }
    public function isCompleted(): bool   { return $this->status === self::STATUS_COMPLETED; }
    public function isFailed(): bool      { return $this->status === self::STATUS_FAILED; }
    public function isCancelled(): bool   { return $this->status === self::STATUS_CANCELLED; }
    public function isFinished(): bool    { return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_FAILED, self::STATUS_CANCELLED], true); }

    // ── Lifecycle mutations ───────────────────────────────────────────────────

    public function markInProgress(): void
    {
        $this->update(['status' => self::STATUS_IN_PROGRESS]);
    }

    public function markCompleted(string $result = ''): void
    {
        $this->update([
            'status'       => self::STATUS_COMPLETED,
            'result'       => $result ?: null,
            'completed_at' => now(),
        ]);
    }

    public function markFailed(string $reason): void
    {
        $this->update([
            'status'       => self::STATUS_FAILED,
            'result'       => $reason,
            'completed_at' => now(),
        ]);
    }

    public function cancel(): void
    {
        if (! $this->isFinished()) {
            $this->update(['status' => self::STATUS_CANCELLED]);
        }
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopeForOrder($query, int $orderId)
    {
        return $query->where('order_id', $orderId);
    }

    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }
}
