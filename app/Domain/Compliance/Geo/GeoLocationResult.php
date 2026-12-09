<?php

declare(strict_types=1);

namespace App\Domain\Compliance\Geo;

final class GeoLocationResult
{
    public const NOT_RESOLVED = 'not_resolved';

    public const RESOLVED = 'resolved';

    public const ERROR = 'error';

    public function __construct(
        public readonly string $status,
        public readonly string $driver,
        public readonly ?string $countryCode = null,
    ) {}
}
