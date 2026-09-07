<?php

namespace App\Providers;

use App\Exchange\LiquidityRouter;
use App\Exchange\ProviderAdapterFactory;
use App\Services\LedgerService;
use App\Services\WalletLedgerService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // LedgerService is a singleton — all callers share the same instance
        $this->app->singleton(LedgerService::class);

        // WalletLedgerService gets LedgerService injected so every wallet
        // operation emits a balanced journal entry
        $this->app->singleton(WalletLedgerService::class, function ($app) {
            return new WalletLedgerService($app->make(LedgerService::class));
        });

        // ProviderAdapterFactory and LiquidityRouter are singletons
        $this->app->singleton(ProviderAdapterFactory::class);
        $this->app->singleton(LiquidityRouter::class);

        // Compliance services
        $this->app->singleton(\App\Services\JurisdictionService::class);
        $this->app->singleton(\App\Services\ScreeningService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('api', fn (Request $request) =>
            Limit::perMinute(300)->by($request->user()?->id ?: $request->ip())
        );

        RateLimiter::for('guest-exchange', fn (Request $request) =>
            Limit::perMinute(30)->by($request->ip())
        );
    }
}
