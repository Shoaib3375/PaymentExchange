<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Compliance\Fraud\FraudSignalProviderInterface;
use App\Domain\Compliance\Fraud\NullFraudSignalProvider;
use App\Domain\Compliance\Geo\GeoLocationProviderInterface;
use App\Domain\Compliance\Geo\NullGeoLocationProvider;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

/**
 * Bindings for the compliance integration seams. Only null drivers exist: an unsupported configured value
 * is logged and treated as null, never as "assessed". No outbound call is made here.
 */
class ComplianceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FraudSignalProviderInterface::class, function () {
            $this->warnIfUnsupported('fraud', config('fintech.compliance.fraud.provider', 'null'));

            return new NullFraudSignalProvider;
        });

        $this->app->singleton(GeoLocationProviderInterface::class, function () {
            $this->warnIfUnsupported('geo', config('fintech.compliance.jurisdiction.geo_provider', 'null'));

            return new NullGeoLocationProvider;
        });
    }

    private function warnIfUnsupported(string $seam, mixed $configured): void
    {
        if ($configured !== 'null') {
            Log::warning('compliance.driver_unsupported_using_null', ['seam' => $seam, 'configured' => is_string($configured) ? $configured : gettype($configured)]);
        }
    }
}
