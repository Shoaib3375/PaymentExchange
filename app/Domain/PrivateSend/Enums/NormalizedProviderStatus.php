<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Enums;

/**
 * The only provider vocabulary the state machine sees. Produced by ChangeNowStatusMapper.
 * All mappings to AGIO states are ASSUMED for Private Transfers (contract section 5, addendum a).
 */
enum NormalizedProviderStatus: string
{
    case Awaiting = 'awaiting';
    case Confirming = 'confirming';
    case Exchanging = 'exchanging';
    case Verifying = 'verifying';
    case Sending = 'sending';
    case Finished = 'finished';
    case Failed = 'failed';
    case Refunded = 'refunded';
    /** A status string the mapper does not know. Never maps to a state. */
    case Unmapped = 'unmapped';
    /** The provider has no such record (HTTP 400 with numeric error 404). Not a failure. */
    case NotFound = 'not_found';

    public function toTransferState(): ?TransferState
    {
        return match ($this) {
            self::Awaiting => TransferState::AwaitingDeposit,
            self::Confirming => TransferState::DepositDetected,
            self::Exchanging => TransferState::Processing,
            self::Verifying => TransferState::ProviderReview,
            self::Sending => TransferState::PayoutPending,
            self::Finished => TransferState::Completed,
            self::Failed => TransferState::Failed,
            self::Refunded => TransferState::Refunded,
            self::Unmapped, self::NotFound => null,
        };
    }
}
