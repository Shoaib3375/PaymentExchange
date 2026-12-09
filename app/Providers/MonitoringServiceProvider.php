<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Monitoring\JurisdictionPolicy;
use App\Domain\Monitoring\Observers\MonitoringSignalObserver;
use App\Domain\Monitoring\OrderSignals;
use App\Domain\Monitoring\RuleRegistry;
use App\Domain\Monitoring\Rules\AddressReuseRule;
use App\Domain\Monitoring\Rules\AddressVelocityRule;
use App\Domain\Monitoring\Rules\JurisdictionFlagRule;
use App\Domain\Monitoring\Rules\ManualReviewStallRule;
use App\Domain\Monitoring\Rules\ProviderLimitProximityRule;
use App\Domain\Monitoring\Rules\RepeatedCancellationRule;
use App\Domain\Monitoring\Rules\SanctionsScreeningRule;
use App\Domain\Monitoring\Screening\NullSanctionsScreening;
use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Models\BlockchainDeposit;
use App\Models\Order;
use App\Models\ProviderApiLog;
use App\Services\Reconciliation\AssetUsdRateResolver;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

/**
 * Shadow risk monitoring wiring (detect-only). Observers are registered on shared models and check
 * fintech.monitoring.enabled themselves, so with the flag off they return on their first line.
 * No guest or provider file references any class registered here.
 */
class MonitoringServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SanctionsScreeningInterface::class, function () {
            $driver = config('fintech.monitoring.sanctions.provider', 'null');
            if ($driver !== 'null') {
                // Only the null driver exists. No vendor is chosen. Treated as null, never as "screened".
                Log::warning('monitoring.sanctions.driver_unsupported_using_null', ['configured' => is_string($driver) ? $driver : gettype($driver)]);
            }

            return new NullSanctionsScreening;
        });

        $this->app->singleton(OrderSignals::class);
        $this->app->singleton(JurisdictionPolicy::class);

        $this->app->singleton(RuleRegistry::class, function ($app) {
            $signals = $app->make(OrderSignals::class);

            return new RuleRegistry([
                new ProviderLimitProximityRule(fn (string $asset) => AssetUsdRateResolver::fromConfig()->resolve($asset)),
                new AddressVelocityRule($signals),
                new AddressReuseRule($signals),
                new RepeatedCancellationRule($signals),
                new ManualReviewStallRule($signals),
                new JurisdictionFlagRule($app->make(JurisdictionPolicy::class)),
                new SanctionsScreeningRule($app->make(SanctionsScreeningInterface::class)),
            ]);
        });
    }

    public function boot(): void
    {
        Order::observe(MonitoringSignalObserver::class);
        BlockchainDeposit::observe(MonitoringSignalObserver::class);
        ProviderApiLog::observe(MonitoringSignalObserver::class);
    }
}
