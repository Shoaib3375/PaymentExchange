<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin'            => \App\Http\Middleware\EnsureUserIsAdmin::class,
            'api.maintenance'  => \App\Http\Middleware\CheckMaintenanceMode::class,
            'webhook.provider' => \App\Http\Middleware\VerifyProviderWebhook::class,
            'jurisdiction'     => \App\Http\Middleware\CheckJurisdiction::class,
        ]);
    })
    ->withProviders([
        // Rate limiters defined here so Redis is used for atomic counters
    ])
    ->booted(function () {
        RateLimiter::for('api', fn (Request $r) =>
            Limit::perMinute(120)->by($r->user()?->id ?: $r->ip())
        );

        RateLimiter::for('guest-exchange', fn (Request $r) =>
            Limit::perHour(10)->by($r->ip())
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
