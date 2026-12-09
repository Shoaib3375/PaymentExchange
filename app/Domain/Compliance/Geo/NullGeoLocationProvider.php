<?php

declare(strict_types=1);

namespace App\Domain\Compliance\Geo;

/** Default driver: resolves nothing and makes no network call. */
final class NullGeoLocationProvider implements GeoLocationProviderInterface
{
    public function locate(string $ip): GeoLocationResult
    {
        return new GeoLocationResult(GeoLocationResult::NOT_RESOLVED, $this->driver());
    }

    public function driver(): string
    {
        return 'null';
    }
}
