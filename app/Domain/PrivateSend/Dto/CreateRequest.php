<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Dto;

final readonly class CreateRequest
{
    public function __construct(
        public string $ticker,
        public string $network,
        public string $toAmount,
        public string $address,
        public string $rateId,
        public ?string $extraId = null,
        public ?string $refundAddress = null,
        public ?string $refundExtraId = null,
        /** Forwarded as x-forwarded-for only when private_send.provider.forward_end_user_ip is true. */
        public ?string $endUserIp = null,
        /** Transfer id and owner for the live-create lock. Not sent to the provider. */
        public ?int $ownerUserId = null,
        public bool $ownerIsGuest = false,
    ) {}

    public function __debugInfo(): array
    {
        return ['ticker' => $this->ticker, 'network' => $this->network, 'toAmount' => $this->toAmount, 'address' => '[REDACTED]', 'rateId' => '[REDACTED]'];
    }
}
