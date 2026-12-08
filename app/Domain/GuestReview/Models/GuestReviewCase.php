<?php

declare(strict_types=1);

namespace App\Domain\GuestReview\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Operator case for a guest order in manual review. References the order by uuid only (no PII).
 * Recording a state here moves no money: refund states are a manual record of an externally executed refund.
 *
 * @property int $id
 * @property string $uuid
 * @property string $order_uuid
 * @property string $state
 */
class GuestReviewCase extends Model
{
    public const STATE_PENDING_REVIEW = 'pending_review';

    public const STATE_IN_REVIEW = 'in_review';

    public const STATE_RESOLVED_RELEASE = 'resolved_release';

    public const STATE_CANCEL_REQUESTED = 'cancel_requested';

    public const STATE_ESCALATED_COMPLIANCE = 'escalated_compliance';

    public const STATE_REFUND_RECOMMENDED = 'refund_recommended';

    public const STATE_CANCELLED = 'cancelled';

    public const STATE_CLEARED = 'cleared';

    public const STATE_COMPLIANCE_HOLD = 'compliance_hold';

    public const STATE_EXTERNAL_REPORT_PENDING = 'external_report_pending';

    public const STATE_REFUND_APPROVED = 'refund_approved';

    public const STATE_REFUND_REJECTED = 'refund_rejected';

    public const STATE_REFUND_RECORDED = 'refund_recorded';

    public const STATES = [
        self::STATE_PENDING_REVIEW, self::STATE_IN_REVIEW, self::STATE_RESOLVED_RELEASE,
        self::STATE_CANCEL_REQUESTED, self::STATE_ESCALATED_COMPLIANCE, self::STATE_REFUND_RECOMMENDED,
        self::STATE_CANCELLED, self::STATE_CLEARED, self::STATE_COMPLIANCE_HOLD,
        self::STATE_EXTERNAL_REPORT_PENDING, self::STATE_REFUND_APPROVED, self::STATE_REFUND_REJECTED,
        self::STATE_REFUND_RECORDED,
    ];

    public const COMPLIANCE_DECISIONS = ['clear', 'hold', 'report_escalate'];

    protected $table = 'guest_review_cases';

    protected $guarded = ['id'];

    protected $casts = [
        'opened_at' => 'datetime',
        'initial_review_due_at' => 'datetime',
        'resolution_due_at' => 'datetime',
        'first_reviewed_at' => 'datetime',
        'resolved_at' => 'datetime',
        'escalated_at' => 'datetime',
        'compliance_decided_at' => 'datetime',
        'refund_recommended_at' => 'datetime',
        'refund_decided_at' => 'datetime',
        'refund_recorded_at' => 'datetime',
    ];

    /** Decimal strings are kept as strings (no float casts). */
    public function transitions()
    {
        return $this->hasMany(GuestReviewTransition::class, 'case_id')->orderBy('id');
    }

    public function slaMarkers()
    {
        return $this->hasMany(GuestReviewSlaMarker::class, 'case_id');
    }
}
