<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Dto;

final readonly class CreateResult
{
    public function __construct(
        public string $providerTransferId,
        public string $payinAddress,
        public ?string $payinExtraId,
        public string $fromAmount,
        public string $toAmount,
    ) {}

    public function __debugInfo(): array
    {
        return ['providerTransferId' => $this->providerTransferId, 'payinAddress' => '[REDACTED]', 'fromAmount' => $this->fromAmount, 'toAmount' => $this->toAmount];
    }
}
