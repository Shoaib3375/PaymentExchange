<?php

declare(strict_types=1);

namespace App\Domain\GuestReview;

/**
 * The ONE place that defines which guest review case state may follow which.
 *
 * Every state has a self-edge: asking for the state the case is already in is an idempotent no-op
 * (HTTP 200 {unchanged:true}, no transition row, no audit row, no event).
 *
 * Differences from the sign-off wording, each flagged for the owner in docs/fintech/GUEST_MANUAL_REVIEW_WORKFLOW.md:
 *  - cleared -> in_review | resolved_release; refund_rejected -> in_review (as specified).
 *  - compliance_hold <-> external_report_pending <-> cleared are allowed (a compliance officer may revisit a decision).
 *  - refund_approved -> refund_rejected: revokes an approval. Needed so an amount mismatch at record time
 *    ("requires a new approval") is not a dead end. OWNER DECISION.
 */
final class GuestReviewTransitionMap
{
    public const TRANSITIONS = [
        'pending_review' => ['pending_review', 'in_review'],
        'in_review' => ['in_review', 'resolved_release', 'cancel_requested', 'escalated_compliance', 'refund_recommended'],
        'escalated_compliance' => ['escalated_compliance', 'cleared', 'compliance_hold', 'external_report_pending'],
        'compliance_hold' => ['compliance_hold', 'cleared', 'external_report_pending'],
        'external_report_pending' => ['external_report_pending', 'cleared', 'compliance_hold'],
        'cleared' => ['cleared', 'in_review', 'resolved_release'],
        'refund_recommended' => ['refund_recommended', 'refund_approved', 'refund_rejected'],
        'refund_approved' => ['refund_approved', 'refund_recorded', 'refund_rejected'],
        'refund_rejected' => ['refund_rejected', 'in_review'],
        'cancel_requested' => ['cancel_requested', 'cancelled'],
        'resolved_release' => ['resolved_release'],
        'cancelled' => ['cancelled'],
        'refund_recorded' => ['refund_recorded'],
    ];

    /** Terminal: only the self-edge. resolved_at is stamped when a case enters one of these. */
    public const TERMINAL = ['resolved_release', 'cancelled', 'refund_recorded'];

    /**
     * States a case is moved out of, to cancelled, by the SYSTEM when the guest cancels their own order.
     * Compliance and refund states are never closed by a guest action (the compliance/refund record stays open).
     */
    public const GUEST_CANCEL_FROM = ['pending_review', 'in_review', 'cancel_requested', 'cleared'];

    /** @return list<string> */
    public static function allowedFrom(string $state): array
    {
        return self::TRANSITIONS[$state] ?? [];
    }

    public static function canMove(string $from, string $to): bool
    {
        return in_array($to, self::allowedFrom($from), true);
    }

    public static function isTerminal(string $state): bool
    {
        return in_array($state, self::TERMINAL, true);
    }
}
