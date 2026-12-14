<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Dto;

use App\Domain\PrivateSend\Enums\ProviderErrorKind;

/** Metadata of one provider call. Contains no address, header or raw body. */
final readonly class ProviderCallOutcome
{
    public function __construct(
        public string $operation,
        public string $outcome,
        public ?int $httpStatus = null,
        public ?ProviderErrorKind $errorKind = null,
        public ?int $latencyMs = null,
        public ?string $providerStatusRaw = null,
        public ?string $requestId = null,
    ) {}
}
