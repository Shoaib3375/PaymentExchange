<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Dto;

final readonly class EstimateRequest
{
    /** @param string $toAmount decimal string, the amount the recipient receives */
    public function __construct(
        public string $ticker,
        public string $network,
        public string $toAmount,
    ) {}
}
