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
 * Registration: wired in AuditServiceProvider.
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

        foreach ($this->normaliseNames($event->rolesOrIds) as $name) {
            PermissionChange::create([
                'user_id'            => $userId,
                'changed_by'         => Auth::id(),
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

        foreach ($this->normaliseNames($event->rolesOrIds) as $name) {
            PermissionChange::create([
                'user_id'            => $userId,
                'changed_by'         => Auth::id(),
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

        foreach ($this->normaliseNames($event->permissionsOrIds) as $name) {
            PermissionChange::create([
                'user_id'            => $userId,
                'changed_by'         => Auth::id(),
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

        foreach ($this->normaliseNames($event->permissionsOrIds) as $name) {
            PermissionChange::create([
                'user_id'            => $userId,
                'changed_by'         => Auth::id(),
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
    private function normaliseNames(mixed $payload): array
    {
        if ($payload instanceof \Illuminate\Support\Collection) {
            $payload = $payload->all();
        }

        $items = is_array($payload) ? $payload : [$payload];

        return array_values(array_filter(array_map(
            static fn ($item): string => is_object($item)
                ? (string) ($item->name ?? $item->id ?? '')
                : (string) $item,
            $items,
        )));
    }
}
