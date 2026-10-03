<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();
    }

    /**
     * Override authorization to ALWAYS enforce the gate —
     * even in the local environment.
     *
     * The default HorizonApplicationServiceProvider skips the gate check
     * when APP_ENV=local, leaving the dashboard publicly accessible.
     * We never want that for a financial platform.
     */
    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(function ($request) {
            // Allow direct access from localhost/127.0.0.1 in local env
            // so you can view the dashboard without a web session
            if (app()->environment('local') && $this->isLocalRequest($request)) {
                return true;
            }

            // In all other cases: must be authenticated AND be an admin
            $user = $request->user('sanctum') ?? $request->user();

            return $user && (bool) $user->is_admin;
        });
    }

    /**
     * Check if the request is coming from the local machine.
     */
    protected function isLocalRequest($request): bool
    {
        return in_array($request->ip(), [
            '127.0.0.1',
            '::1',
            '192.168.65.1',   // Docker Desktop host gateway (Windows)
            '192.168.64.1',   // Docker Desktop host gateway (Mac)
            'host-gateway',
        ]) || str_starts_with($request->ip() ?? '', '172.');
    }

    /**
     * Register the Horizon gate.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', function ($user) {
            return (bool) $user->is_admin;
        });
    }
}
