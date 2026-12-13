<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Dto;

use Carbon\CarbonImmutable;

final readonly class Estimate
{
    /**
     * @param  string  $fromAmount  decimal string, what the sender must deposit
     * @param  string  $toAmount  decimal string, what the recipient receives
     */
    public function __construct(
        public string $fromAmount,
        public string $toAmount,
        public string $rateId,
        public CarbonImmutable $validUntil,
        public ?string $warningMessage = null,
    ) {}

    /** The rate id is an opaque credential for create: keep it out of dumps. */
    public function __debugInfo(): array
    {
        return ['fromAmount' => $this->fromAmount, 'toAmount' => $this->toAmount, 'rateId' => '[REDACTED]', 'validUntil' => $this->validUntil->toIso8601String()];
    }
}
