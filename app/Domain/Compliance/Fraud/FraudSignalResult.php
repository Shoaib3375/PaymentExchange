<?php

declare(strict_types=1);

namespace App\Domain\Compliance\Fraud;

final class FraudSignalResult
{
    public const NOT_ASSESSED = 'not_assessed';

    public const CLEAR = 'clear';

    public const REVIEW = 'review';

    public const ERROR = 'error';

    public function __construct(
        public readonly string $status,
        public readonly string $driver,
        public readonly ?string $providerRef = null,
    ) {}
}
