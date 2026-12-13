<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\PrivateSend\Console\PrivateSendReadinessCommand;
use App\Domain\PrivateSend\PrivateSendBootGuard;
use App\Domain\PrivateSend\PrivateSendFlags;
use App\Domain\PrivateSend\PrivateSendReadiness;
use Illuminate\Support\ServiceProvider;

/**
 * Registered by bootstrap/providers.php only when AGIO_PRIVATE_SEND_ENABLED is true.
 * In production it stays inert unless the readiness checklist passes (design D6, proposal 6.4).
 */
class PrivateSendServiceProvider extends ServiceProvider
{
    private bool $inert = false;

    public function register(): void
    {
        $this->app->singleton(PrivateSendReadiness::class);

        if ($this->app->environment('production') && ! $this->app->make(PrivateSendReadiness::class)->productionAllowed()) {
            $this->inert = true;
            PrivateSendBootGuard::run($this->app->make(PrivateSendReadiness::class));
        }
    }

    public function isInert(): bool
    {
        return $this->inert;
    }

    public function boot(): void
    {
        if ($this->inert || ! PrivateSendFlags::enabled()) {
            return;
        }

        if ($this->app->runningInConsole()) {
            $this->commands([PrivateSendReadinessCommand::class]);
        }

        if (! $this->app->environment('production')) {
            PrivateSendBootGuard::run($this->app->make(PrivateSendReadiness::class));
        }
    }
}
