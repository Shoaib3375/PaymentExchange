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
        // Return null for API requests so unauthenticated responses are 401 JSON,
        // not a redirect to a non-existent 'login' route.
        $middleware->redirectGuestsTo(function (Request $request): ?string {
            if ($request->is('api/*') || $request->expectsJson()) {
                return null;
            }
            return route('login');
        });

        $middleware->alias([
            // FE-M05: database-backed idempotency (shadow — fintech.idempotency.enabled=false).
            // Not applied to any route group or specific route. Opt-in per route when enabled.
            'fintech.idempotency' => \App\Http\Middleware\IdempotencyMiddleware::class,
            'admin'            => \App\Http\Middleware\EnsureUserIsAdmin::class,
            'api.maintenance'  => \App\Http\Middleware\CheckMaintenanceMode::class,
            'webhook.provider' => \App\Http\Middleware\VerifyProviderWebhook::class,
            'jurisdiction'     => \App\Http\Middleware\CheckJurisdiction::class,
            'guest.legacy.deprecated' => \App\Http\Middleware\DeprecateLegacyGuestExchange::class,
            'idempotency'      => \App\Http\Middleware\IdempotencyKey::class,
            'token.query'      => \App\Http\Middleware\AuthorizeTokenFromQuery::class,
            'stream.token'     => \App\Http\Middleware\AuthorizeStreamToken::class,
            'request.id'       => \App\Http\Middleware\RequestId::class,
            'log.context'      => \App\Http\Middleware\LogContext::class,
            'db.replica.log'   => \App\Http\Middleware\DbReplicaLogger::class,
            'auth.internal'          => \App\Http\Middleware\VerifyInternalServiceToken::class,
            // FE-M06 Section B — webhook pipeline hardening
            'webhook.timestamp'      => \App\Http\Middleware\WebhookTimestampValidator::class,
            'webhook.ip_allowlist'   => \App\Http\Middleware\WebhookIpAllowlistMiddleware::class,
            // FE-M09a — step-up authentication gate
            'step-up'                => \App\Http\Middleware\StepUpAuthMiddleware::class,
            // FE-M11 — AGIO investigation read-only API
            'abilities'                    => \Laravel\Sanctum\Http\Middleware\CheckAbilities::class,
            'ability'                      => \Laravel\Sanctum\Http\Middleware\CheckForAnyAbility::class,
            'investigation.enabled'        => \App\Http\Middleware\Investigation\EnsureInvestigationEnabled::class,
            'investigation.identity'       => \App\Http\Middleware\Investigation\EnsureInvestigationServiceIdentity::class,
            // Phase 2B-3: per-action permission, enforced ONLY while fintech.governance.enforce is true.
            'governed.can'                 => \App\Http\Middleware\RequirePermissionWhenGoverned::class,
        ]);

        // FE-M11.1: audit every request under /api/internal/investigation/v1/* (global so that
        // 401, 404, 405, 429 and flag-off 503 responses are audited too). No-op for other paths.
        $middleware->append(\App\Http\Middleware\Investigation\AuditInvestigationRequest::class);

        // Middleware execution order per API request:
        //   1. RequestMetrics — record HTTP latency, status, error rate (first in, last out)
        //   2. RequestId      — generate / validate X-Request-ID, inject into Log context
        //   3. LogContext     — inject service/env/release/user_id into Log context
        //   4. DbReplicaLogger — attach DB::listen() to track primary vs replica usage
        $middleware->prependToGroup('api', \App\Http\Middleware\RequestMetrics::class);
        $middleware->prependToGroup('api', \App\Http\Middleware\RequestId::class);
        // FE-M11.1: the read-only investigation token is refused on every route outside its own API.
        $middleware->prependToGroup('api', \App\Http\Middleware\Investigation\RestrictInvestigationTokenScope::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\LogContext::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\DbReplicaLogger::class);
    })
    ->withProviders([
        // Rate limiters are defined in AppServiceProvider::boot()
        \App\Providers\HorizonServiceProvider::class,
    ])
    ->booted(function () {
        // intentionally empty — rate limiters live in AppServiceProvider
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // Phase 2B-3 (O6): fail-closed audit and the AUDIT_REQUIRED activation gate. Stable codes, HTTP 503.
        $exceptions->render(function (\App\Exceptions\Fintech\AuditUnavailableException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => $e->getMessage(), 'code' => $e::CODE], 503);
            }
        });
        $exceptions->render(function (\App\Exceptions\Fintech\AuditRequiredException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => $e->getMessage(), 'code' => $e::CODE], 503);
            }
        });
    })->create();
