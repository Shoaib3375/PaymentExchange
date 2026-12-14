<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Dto;

use App\Models\User;

/** Validated customer input for a transfer create. Holds addresses in memory only; never dumped. */
final readonly class CreateTransferInput
{
    public function __construct(
        public string $quoteUuid,
        public string $recipientAddress,
        public ?string $recipientExtraId,
        public ?string $refundAddress,
        public ?string $refundExtraId,
        public bool $acknowledgeFee,
        public ?User $user,
        public ?string $guestToken,
        public ?string $country,
        public ?string $jurisdictionRef,
        public ?string $ip,
    ) {}

    public function __debugInfo(): array
    {
        return ['quoteUuid' => $this->quoteUuid, 'recipientAddress' => '[REDACTED]', 'refundAddress' => '[REDACTED]'];
    }
}
