<?php

declare(strict_types=1);

namespace App\Domain\GuestReview;

use RuntimeException;

/**
 * A workflow rule was refused. Carries a stable machine code and the HTTP status the API should answer with.
 * Codes are part of the admin API contract; do not rename them.
 */
final class GuestReviewException extends RuntimeException
{
    // 403 separation of duties
    public const SOD_RECOMMENDER_IS_APPROVER = 'GUEST_REVIEW_SOD_RECOMMENDER_IS_APPROVER';

    public const SOD_APPROVER_IS_RECORDER = 'GUEST_REVIEW_SOD_APPROVER_IS_RECORDER';

    public const SOD_ESCALATOR_IS_COMPLIANCE_DECIDER = 'GUEST_REVIEW_SOD_ESCALATOR_IS_COMPLIANCE_DECIDER';

    public const SOD_COMPLIANCE_DECIDER_IS_REFUND_APPROVER = 'GUEST_REVIEW_SOD_COMPLIANCE_DECIDER_IS_REFUND_APPROVER';

    public const SOD_CONFLICTING_CASE_ROLES = 'GUEST_REVIEW_SOD_CONFLICTING_CASE_ROLES';

    public const SOD_CODES = [
        self::SOD_RECOMMENDER_IS_APPROVER,
        self::SOD_APPROVER_IS_RECORDER,
        self::SOD_ESCALATOR_IS_COMPLIANCE_DECIDER,
        self::SOD_COMPLIANCE_DECIDER_IS_REFUND_APPROVER,
        self::SOD_CONFLICTING_CASE_ROLES,
    ];

    // other
    public const FORBIDDEN = 'GUEST_REVIEW_FORBIDDEN';

    public const NOT_FOUND = 'GUEST_REVIEW_CASE_NOT_FOUND';

    public const INVALID_TRANSITION = 'GUEST_REVIEW_INVALID_TRANSITION';

    public const INVALID_INPUT = 'GUEST_REVIEW_INVALID_INPUT';

    public const NOTE_CONTAINS_PERSONAL_DATA = 'GUEST_REVIEW_NOTE_CONTAINS_PERSONAL_DATA';

    public const REFUND_AMOUNT_MISMATCH = 'GUEST_REVIEW_REFUND_AMOUNT_MISMATCH';

    public const TX_REF_DUPLICATE = 'GUEST_REVIEW_TX_REF_DUPLICATE';

    public const ORDER_NOT_CANCELLABLE = 'GUEST_REVIEW_ORDER_NOT_CANCELLABLE';

    public const ORDER_NOT_RESOLVABLE = 'GUEST_REVIEW_ORDER_NOT_RESOLVABLE';

    public const NO_DEPOSIT_ADDRESS = 'GUEST_REVIEW_NO_DEPOSIT_ADDRESS';

    public const ALREADY_RECORDED_DIFFERENTLY = 'GUEST_REVIEW_ALREADY_RECORDED_DIFFERENTLY';

    /** Set by the service when the refusal is an attempt worth an audit row (written after rollback). */
    public ?int $caseId = null;

    public ?string $orderUuid = null;

    public ?string $fromState = null;

    public string $attemptedAction = '';

    /** @param  array<string, mixed>  $context */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly array $context = [],
    ) {
        parent::__construct($message);
    }

    public function isSod(): bool
    {
        return in_array($this->errorCode, self::SOD_CODES, true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['code' => $this->errorCode, 'message' => $this->getMessage()] + $this->context;
    }
}
