<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\PrivateSend\Console\PrivateSendReadinessCommand;
use App\Domain\PrivateSend\Console\PrivateSendStatusCommand;
use App\Domain\PrivateSend\Console\ResolveCreateUnknownCommand;
use App\Domain\PrivateSend\Jobs\DetectStuckPrivateSendTransfers;
use App\Domain\PrivateSend\Jobs\ExpirePrivateSendQuotes;
use App\Domain\PrivateSend\Jobs\ExpirePrivateSendTransfers;
use App\Domain\PrivateSend\Jobs\PollPrivateSendTransfers;
use App\Domain\PrivateSend\Jobs\PrunePrivateSendSensitiveData;
use App\Domain\PrivateSend\Jobs\ResolveStaleCreateIntents;
use App\Domain\PrivateSend\Metrics\PrivateSendMetricsCollector;
use App\Domain\PrivateSend\PrivateSendBootGuard;
use App\Domain\PrivateSend\PrivateSendEventFactory;
use App\Domain\PrivateSend\PrivateSendFlags;
use App\Domain\PrivateSend\PrivateSendReadiness;
use App\Http\Middleware\PrivateSend\EnsurePrivateSendCreateEnabled;
use App\Http\Middleware\PrivateSend\EnsurePrivateSendOperational;
use App\Http\Middleware\PrivateSend\PrivateSendJurisdiction;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Spatie\Prometheus\Facades\Prometheus;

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
            $this->commands([PrivateSendReadinessCommand::class, PrivateSendStatusCommand::class, ResolveCreateUnknownCommand::class]);
        }

        if (! $this->app->environment('production')) {
            PrivateSendBootGuard::run($this->app->make(PrivateSendReadiness::class));
        }

        $this->registerMiddlewareAliases();
        $this->registerRateLimiters();
        $this->registerRoutes();
        $this->registerSchedule();
        $this->registerOutboxSchemas();
        $this->registerMetrics();
    }

    private function registerMiddlewareAliases(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('private-send.operational', EnsurePrivateSendOperational::class);
        $router->aliasMiddleware('private-send.create', EnsurePrivateSendCreateEnabled::class);
        $router->aliasMiddleware('private-send.jurisdiction', PrivateSendJurisdiction::class);
    }

    /**
     * Scheduled work exists only while the flag is on: with it off this provider is never registered, so the schedule
     * list is identical to the base. No new queue name and no horizon.php change: jobs use default and low.
     */
    private function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(new PollPrivateSendTransfers)->name('private-send:poll')->everyMinute()->withoutOverlapping(5);
            $schedule->job(new ResolveStaleCreateIntents)->name('private-send:stale-intents')->everyMinute()->withoutOverlapping(5);
            $schedule->job(new ExpirePrivateSendQuotes)->name('private-send:expire-quotes')->everyMinute()->withoutOverlapping(5);
            $schedule->job(new ExpirePrivateSendTransfers)->name('private-send:expire-transfers')->everyFiveMinutes()->withoutOverlapping(10);
            $schedule->job(new DetectStuckPrivateSendTransfers)->name('private-send:detect-stuck')->everyFiveMinutes()->withoutOverlapping(10);
            $schedule->job(new PrunePrivateSendSensitiveData)->name('private-send:prune')->dailyAt('03:30')->withoutOverlapping(60);
        });
    }

    /**
     * Event schemas are added at runtime (config()->set style) and only when the outbox flag is on, so the shared
     * config/outbox_schemas.php is not edited and nothing changes while the flag is off.
     */
    private function registerOutboxSchemas(): void
    {
        if (! PrivateSendFlags::outboxEnabled()) {
            return;
        }
        config(['outbox_schemas' => array_merge((array) config('outbox_schemas', []), PrivateSendEventFactory::schemas())]);
    }

    /** Same registration style as AppServiceProvider. Only while the flag is on. */
    private function registerMetrics(): void
    {
        if (class_exists(Prometheus::class)) {
            Prometheus::registerCollectorClasses([PrivateSendMetricsCollector::class]);
        }
    }

    private function registerRoutes(): void
    {
        Route::middleware(['api', 'throttle:api', 'api.maintenance', 'private-send.operational'])
            ->prefix('api/v1/private-send')
            ->group(base_path('routes/private_send.php'));

        // Read-only operator API. Same auth stack as the other admin routes plus the dedicated permission.
        Route::middleware(['api', 'api.maintenance', 'private-send.operational', 'auth:sanctum', 'admin', 'can:view-private-send', 'throttle:admin'])
            ->prefix('api/v1/admin/private-send')
            ->group(base_path('routes/private_send_admin.php'));
    }

    /**
     * Limiters resolve the user with $request->user('sanctum') because these routes have no auth middleware for
     * the public paths, so $request->user() would treat every bearer token as an anonymous IP.
     * Every Limit in a returned array has its own key, otherwise the buckets would be shared.
     */
    private function registerRateLimiters(): void
    {
        RateLimiter::for('private-send-assets', function (Request $request): array {
            $user = $request->user('sanctum');

            return $user !== null
                ? [Limit::perMinute(120)->by('u:'.$user->id)]
                : [Limit::perMinute(60)->by('ip:'.$request->ip())];
        });

        RateLimiter::for('private-send-quote', function (Request $request): array {
            $user = $request->user('sanctum');

            return $user !== null
                ? [Limit::perMinute(20)->by('u:'.$user->id.':m'), Limit::perDay(200)->by('u:'.$user->id.':d')]
                : [Limit::perMinute(6)->by('ip:'.$request->ip().':m'), Limit::perHour(30)->by('ip:'.$request->ip().':h')];
        });

        RateLimiter::for('private-send-create', function (Request $request): array {
            $user = $request->user('sanctum');
            if ($user !== null) {
                return [Limit::perHour(10)->by('u:'.$user->id)];
            }
            $limits = [Limit::perHour(3)->by('ip:'.$request->ip())];
            $token = (string) $request->header('X-Guest-Token', '');
            if ($token !== '') {
                $limits[] = Limit::perHour(3)->by('tok:'.sha1($token));
            }

            return $limits;
        });

        RateLimiter::for('private-send-read', function (Request $request): array {
            $user = $request->user('sanctum');
            if ($user !== null) {
                return [Limit::perMinute(120)->by('u:'.$user->id)];
            }
            $limits = [Limit::perMinute(60)->by('ip:'.$request->ip())];
            $token = (string) $request->header('X-Guest-Token', '');
            if ($token !== '') {
                $limits[] = Limit::perMinute(60)->by('tok:'.sha1($token));
            }

            return $limits;
        });
    }
}
