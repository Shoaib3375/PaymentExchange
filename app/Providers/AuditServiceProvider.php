<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Audit\Listeners\RoleChangeAuditListener;
use App\Domain\Audit\Observers\AssetConfigAuditObserver;
use App\Domain\Audit\Observers\DepositRequestAuditObserver;
use App\Domain\Audit\Observers\ExchangeRateAuditObserver;
use App\Domain\Audit\Observers\WithdrawRequestAuditObserver;
use App\Models\AssetNetwork;
use App\Models\Currency;
use App\Models\DepositRequest;
use App\Models\Network;
use App\Models\WithdrawRequest;
use App\Services\Governance\PermissionHistoryHealth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;

/**
 * Registers financial audit observers and listeners.
 *
 * All observers run alongside existing spatie activitylog observers — none are removed.
 * All writes are shadow-only: gated by config('fintech.audit.enabled', false).
 *
 * Guest Exchange guard: WithdrawRequestAuditObserver and DepositRequestAuditObserver
 * skip rows where user_id IS NULL — Guest Exchange orders are not intercepted.
 *
 * FE-M03 design ref: m03-design.md §D, §E.
 */
class AuditServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // ── Withdraw / Deposit lifecycle observers ────────────────────────────
        // These fire alongside the existing spatie LogsActivity observer.
        // Guest orders (user_id IS NULL) are skipped inside each observer.
        WithdrawRequest::observe(WithdrawRequestAuditObserver::class);
        DepositRequest::observe(DepositRequestAuditObserver::class);

        // ── Exchange rate / Currency rate change observer ─────────────────────
        // Fires on Currency updated/created events when rate_to_base or
        // conversion_rate changes. The AssetConfigAuditObserver is also
        // registered for Currency (non-rate fields) below.
        Currency::observe(ExchangeRateAuditObserver::class);

        // ── Asset / Config change observer ────────────────────────────────────
        // Single observer class registered against three models.
        Currency::observe(AssetConfigAuditObserver::class);
        AssetNetwork::observe(AssetConfigAuditObserver::class);
        Network::observe(AssetConfigAuditObserver::class);

        // ── Permission / role change listener ─────────────────────────────────
        // spatie/laravel-permission ^8.3 fires RoleAttachedEvent / RoleDetachedEvent.
        Event::listen(
            RoleAttachedEvent::class,
            [RoleChangeAuditListener::class, 'handleRoleAttached'],
        );
        Event::listen(
            RoleDetachedEvent::class,
            [RoleChangeAuditListener::class, 'handleRoleDetached'],
        );
        // Phase 2B-3 (O6): direct permission grant / revoke (permission.granted / permission.revoked).
        Event::listen(
            PermissionAttachedEvent::class,
            [RoleChangeAuditListener::class, 'handlePermissionAttached'],
        );
        Event::listen(
            PermissionDetachedEvent::class,
            [RoleChangeAuditListener::class, 'handlePermissionDetached'],
        );

        // ── FE-M09a: Permission change history (permission_changes table) ─────
        // Records every role/permission event for auditor and compliance queries.
        // PermissionChangeListener (app/Listeners) is registered by Laravel's event auto-discovery
        // (handle* methods type-hinted with the Spatie events). Registering it explicitly as
        // well made every change record twice, so it is intentionally not listed here.
        //
        // Loud failure mode: after all providers booted (so auto-discovery has run), log a
        // critical, cache-deduplicated warning if enforcement is on but history cannot be
        // written. Reports only; never changes behavior.
        $this->app->booted(function (): void {
            try {
                $this->app->make(PermissionHistoryHealth::class)->warnIfBroken();
            } catch (\Throwable) {
                // Health reporting must never break a request.
            }
        });
    }
}
