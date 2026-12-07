<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\PermissionChange;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;

/**
 * FE-M09a: Writes a permission_changes row for every Spatie permission/role event.
 *
 * Uses the four verified event classes from spatie/laravel-permission ^8.3:
 *   - RoleAttachedEvent     → ROLE_ASSIGNED
 *   - RoleDetachedEvent     → ROLE_REMOVED
 *   - PermissionAttachedEvent → GRANTED
 *   - PermissionDetachedEvent → REVOKED
 *
 * Registration: Laravel event auto-discovery (public handle* methods, event type-hinted
 * on the first parameter). There is no manual Event::listen. See docs/fintech/MAKER_CHECKER.md
 * section "Permission change history".
 *
 * No PII stored — only user IDs and permission/role names.
 */
final class PermissionChangeListener
{
    public function handleRoleAttached(RoleAttachedEvent $event): void
    {
        $userId = $this->resolveUserId($event->model);

        if ($userId === null) {
            return;
        }

        foreach ($this->normaliseNames($event->rolesOrIds, config('permission.models.role')) as $name) {
            PermissionChange::create([
                'user_id'            => $userId,
                'changed_by'         => $this->actorId(),
                'action'             => 'ROLE_ASSIGNED',
                'permission_or_role' => $name,
                'reason'             => null,
            ]);
        }
    }

    public function handleRoleDetached(RoleDetachedEvent $event): void
    {
        $userId = $this->resolveUserId($event->model);

        if ($userId === null) {
            return;
        }

        foreach ($this->normaliseNames($event->rolesOrIds, config('permission.models.role')) as $name) {
            PermissionChange::create([
                'user_id'            => $userId,
                'changed_by'         => $this->actorId(),
                'action'             => 'ROLE_REMOVED',
                'permission_or_role' => $name,
                'reason'             => null,
            ]);
        }
    }

    public function handlePermissionAttached(PermissionAttachedEvent $event): void
    {
        $userId = $this->resolveUserId($event->model);

        if ($userId === null) {
            return;
        }

        foreach ($this->normaliseNames($event->permissionsOrIds, config('permission.models.permission')) as $name) {
            PermissionChange::create([
                'user_id'            => $userId,
                'changed_by'         => $this->actorId(),
                'action'             => 'GRANTED',
                'permission_or_role' => $name,
                'reason'             => null,
            ]);
        }
    }

    public function handlePermissionDetached(PermissionDetachedEvent $event): void
    {
        $userId = $this->resolveUserId($event->model);

        if ($userId === null) {
            return;
        }

        foreach ($this->normaliseNames($event->permissionsOrIds, config('permission.models.permission')) as $name) {
            PermissionChange::create([
                'user_id'            => $userId,
                'changed_by'         => $this->actorId(),
                'action'             => 'REVOKED',
                'permission_or_role' => $name,
                'reason'             => null,
            ]);
        }
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function resolveUserId(mixed $model): ?int
    {
        if ($model instanceof User) {
            return $model->id;
        }

        // Only write history for User models — roles/permissions on other
        // model types (if any) are not tracked here.
        return null;
    }

    /**
     * Normalise roles or permissions payload (int|string|Role|Permission|array|Collection)
     * to a plain string array.
     *
     * @return list<string>
     */
    private function normaliseNames(mixed $payload, string $modelClass): array
    {
        if ($payload instanceof \Illuminate\Support\Collection) {
            $payload = $payload->all();
        }

        $items = is_array($payload) ? $payload : [$payload];

        // Spatie's HasRoles/HasPermissions pass primary keys (ints) on attach and
        // detach, so resolve ids to names to keep history human-readable.
        return array_values(array_filter(array_map(
            static function ($item) use ($modelClass): string {
                if (is_object($item)) {
                    return (string) ($item->name ?? $item->id ?? '');
                }

                if (is_int($item) || (is_string($item) && ctype_digit($item))) {
                    $name = $modelClass::query()->whereKey($item)->value('name');

                    return $name !== null ? (string) $name : (string) $item;
                }

                return (string) $item;
            },
            $items,
        )));
    }

    /**
     * Authenticated actor id, or null for console/seeder/system contexts.
     */
    private function actorId(): ?int
    {
        $id = Auth::id();

        return $id === null ? null : (int) $id;
    }
}
