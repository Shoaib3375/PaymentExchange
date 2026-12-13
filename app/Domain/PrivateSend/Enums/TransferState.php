<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Enums;

enum TransferState: string
{
    case CreateRequested = 'create_requested';
    case CreateUnknown = 'create_unknown';
    case CreateFailed = 'create_failed';
    case AwaitingDeposit = 'awaiting_deposit';
    case Expired = 'expired';
    case DepositDetected = 'deposit_detected';
    case Processing = 'processing';
    case ProviderReview = 'provider_review';
    case PayoutPending = 'payout_pending';
    case Completed = 'completed';
    case Failed = 'failed';
    case RefundPending = 'refund_pending';
    case Refunded = 'refunded';
    case Abandoned = 'abandoned';

    /** Terminal: no further transition (self-edge only). */
    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::Refunded, self::CreateFailed, self::Abandoned], true);
    }

    /** States that the poller asks the provider about. */
    public function isPollable(): bool
    {
        return in_array($this, [
            self::AwaitingDeposit, self::Expired, self::DepositDetected, self::Processing,
            self::ProviderReview, self::PayoutPending, self::Failed, self::RefundPending,
        ], true);
    }

    /** States in which a provider transfer id and pay-in address must exist (mirrors the DB CHECK). */
    public function requiresProviderTransfer(): bool
    {
        return ! in_array($this, [self::CreateRequested, self::CreateUnknown, self::CreateFailed], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}
