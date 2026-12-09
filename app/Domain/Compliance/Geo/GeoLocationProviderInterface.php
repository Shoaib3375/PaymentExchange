<?php

declare(strict_types=1);

namespace App\Domain\Compliance\Geo;

/**
 * Geolocation source seam. Country-level precision only (fintech.compliance.privacy.geo_precision).
 * A driver must not persist the raw IP unless fintech.compliance.privacy.store_raw_ip is approved.
 */
interface GeoLocationProviderInterface
{
    public function locate(string $ip): GeoLocationResult;

    public function driver(): string;
}
