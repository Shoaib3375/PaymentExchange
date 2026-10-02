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
            'idempotency'      => \App\Http\Middleware\IdempotencyKey::class,
            'token.query'      => \App\Http\Middleware\AuthorizeTokenFromQuery::class,
            'stream.token'     => \App\Http\Middleware\AuthorizeStreamToken::class,
        ]);
    })
    ->withProviders([
        // Rate limiters are defined in AppServiceProvider::boot()
    ])
    ->booted(function () {
        // intentionally empty — rate limiters live in AppServiceProvider
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
