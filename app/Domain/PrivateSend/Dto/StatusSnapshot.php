<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Dto;

use App\Domain\PrivateSend\Enums\NormalizedProviderStatus;

final readonly class StatusSnapshot
{
    public function __construct(
        public bool $found,
        public NormalizedProviderStatus $status,
        public ?string $rawStatus = null,
        public ?string $amountFrom = null,
        public ?string $amountTo = null,
        public ?string $payinHash = null,
        public ?string $payoutHash = null,
        public ?string $refundHash = null,
        public ?string $payinAddress = null,
        public ?string $payinExtraId = null,
    ) {}

    public static function notFound(): self
    {
        return new self(false, NormalizedProviderStatus::NotFound);
    }

    public function __debugInfo(): array
    {
        return ['found' => $this->found, 'status' => $this->status->value, 'rawStatus' => $this->rawStatus];
    }
}
