<?php

declare(strict_types=1);

namespace App\Services\Governance;

use App\Listeners\PermissionChangeListener;
use App\Models\PermissionChange;
use App\Models\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * Detects the two silent failure modes of permission history (permission_changes):
 * the Spatie events flag is off, or PermissionChangeListener is not registered
 * exactly once per Spatie event (auto-discovery off or listener double-registered).
 *
 * Read-only apart from the optional self-test, which runs in a transaction that is
 * always rolled back. Never changes business behavior; it only reports.
 */
final class PermissionHistoryHealth
{
    /** Spatie event => handler method on PermissionChangeListener. */
    public const EVENTS = [
        PermissionAttachedEvent::class => 'handlePermissionAttached',
        PermissionDetachedEvent::class => 'handlePermissionDetached',
        RoleAttachedEvent::class => 'handleRoleAttached',
        RoleDetachedEvent::class => 'handleRoleDetached',
    ];

    private const WARN_TTL_SECONDS = 86400;

    public function __construct(private readonly Dispatcher $events) {}

    /**
     * @return array<string, string> problem code => human message
     */
    public function problems(): array
    {
        $problems = [];

        if (! (bool) config('permission.events_enabled')) {
            $problems['events_flag_off'] = 'permission.events_enabled (PERMISSION_EVENTS_ENABLED) is false: Spatie dispatches no events, so permission_changes is not written.';
        }

        foreach (self::EVENTS as $event => $method) {
            $count = $this->registrations($event, $method);
            if ($count !== 1) {
                $short = substr((string) strrchr($event, '\\'), 1);
                $problems["listener_{$short}"] = $count === 0
                    ? "PermissionChangeListener@{$method} is not registered for {$short} (event auto-discovery off or listener removed)."
                    : "PermissionChangeListener@{$method} is registered {$count} times for {$short}: every change would be recorded {$count} times.";
            }
        }

        return $problems;
    }

    /** Number of times PermissionChangeListener@$method is registered for $event. */
    public function registrations(string $event, string $method): int
    {
        $wanted = PermissionChangeListener::class.'@'.$method;
        $count = 0;

        foreach ($this->events->getListeners($event) as $closure) {
            try {
                $listener = (new \ReflectionFunction($closure))->getStaticVariables()['listener'] ?? null;
            } catch (Throwable) {
                continue;
            }
            if ($listener === $wanted || $listener === [PermissionChangeListener::class, $method]) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * End-to-end check: grant a permission to a real user inside a transaction, confirm a
     * permission_changes row appeared, then roll everything back.
     *
     * @return array{status: 'passed'|'failed'|'skipped', detail: string}
     */
    public function selfTest(): array
    {
        $permissionModel = config('permission.models.permission');

        DB::beginTransaction();
        try {
            $user = User::query()->orderBy('id')->first();
            if ($user === null) {
                return ['status' => 'skipped', 'detail' => 'No user exists to run the self-test on.'];
            }
            $permission = $permissionModel::query()
                ->whereNotIn('id', $user->getDirectPermissions()->pluck('id'))
                ->orderBy('id')
                ->first();
            if ($permission === null) {
                return ['status' => 'skipped', 'detail' => 'No ungranted permission available for the self-test.'];
            }

            $before = PermissionChange::query()->where('user_id', $user->id)->count();
            $user->givePermissionTo($permission);
            $after = PermissionChange::query()->where('user_id', $user->id)->count();

            return $after === $before + 1
                ? ['status' => 'passed', 'detail' => 'A grant wrote exactly one permission_changes row (rolled back).']
                : ['status' => 'failed', 'detail' => 'A grant wrote '.($after - $before).' permission_changes rows, expected 1 (rolled back).'];
        } catch (Throwable $e) {
            return ['status' => 'failed', 'detail' => 'Self-test raised '.$e::class.'.'];
        } finally {
            DB::rollBack();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    /**
     * Boot-time warning. Only when governance enforcement is on and a problem exists.
     * Deduplicated through the cache (one record per distinct problem set per 24h per
     * cache store) so it is not logged on every request.
     *
     * @return bool true when a warning was written
     */
    public function warnIfBroken(): bool
    {
        if (! (bool) config('fintech.governance.enforce')) {
            return false;
        }

        $problems = $this->problems();
        if ($problems === []) {
            return false;
        }

        $codes = array_keys($problems);
        sort($codes);

        try {
            if (! Cache::add('fintech:permission-history-health:'.md5(implode(',', $codes)), 1, self::WARN_TTL_SECONDS)) {
                return false;
            }
        } catch (Throwable) {
            // Cache unavailable: log anyway rather than stay quiet.
        }

        Log::critical('permission_history.broken', [
            'problems' => $codes,
            'governance_enforce' => true,
            'action' => 'Run php artisan fintech:permission-history-check; see docs/fintech/MAKER_CHECKER.md section 10.',
        ]);

        return true;
    }
}
