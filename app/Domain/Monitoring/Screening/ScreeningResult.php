<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Screening;

final class ScreeningResult
{
    public const NOT_SCREENED = 'not_screened';

    public const CLEAR = 'clear';

    public const HIT = 'hit';

    public const ERROR = 'error';

    public function __construct(
        public readonly string $status,
        public readonly string $driver,
        public readonly ?string $listVersion = null,
        public readonly ?string $providerRef = null,
    ) {}
}
