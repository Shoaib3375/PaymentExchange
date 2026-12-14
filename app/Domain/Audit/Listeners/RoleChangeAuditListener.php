<?php

declare(strict_types=1);

namespace App\Domain\Audit\Listeners;

use App\Domain\Audit\AuditContext;
use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;

/**
 * Writes financial_audit_entries when a role is assigned to or revoked from
 * a user (spatie/laravel-permission events).
 *
 * Supported events (verified present in spatie/laravel-permission ^8.3):
 *  - Spatie\Permission\Events\RoleAttachedEvent  → action: permission.role_assigned
 *  - Spatie\Permission\Events\RoleDetachedEvent  → action: permission.role_revoked
 *
 * Registration: wired via AuditServiceProvider (Laravel event-subscriber pattern
 * via AppServiceProvider Event::listen calls, or directly in AuditServiceProvider).
 *
 * No PII. entity_type = User::class, entity_id = user id.
 *
 * Design ref: m03-design.md §D.6.
 */
final class RoleChangeAuditListener
{
    public function __construct(
        private readonly FinancialAuditWriter $writer,
    ) {}

    /**
     * Handle RoleAttachedEvent.
     * spatie dispatches: new RoleAttachedEvent($model, $rolesOrIds)
     * where $model is the User (or any HasRoles model).
     */
    public function handleRoleAttached(RoleAttachedEvent $event): void
    {
        $userId = $event->model instanceof User ? $event->model->id : null;

        $this->writer->write(new FinancialAuditEntry(
            action:        'permission.role_assigned',
            entityType:    User::class,
            entityId:      (string) ($userId ?? $event->model->getKey()),
            actorId:       Auth::id(),
            actorType:     Auth::id() !== null ? User::class : 'System',
            afterState:    ['roles_or_ids' => $this->normaliseRolesOrIds($event->rolesOrIds)],
            sourceIp:      request()->ip(),
            requestId:     AuditContext::requestId(),
            correlationId: AuditContext::correlationId(),
            streamId:      'permission:' . now()->format('Y-m'),
        ));
    }

    /**
     * Handle RoleDetachedEvent.
     */
    public function handleRoleDetached(RoleDetachedEvent $event): void
    {
        $userId = $event->model instanceof User ? $event->model->id : null;

        $this->writer->write(new FinancialAuditEntry(
            action:        'permission.role_revoked',
            entityType:    User::class,
            entityId:      (string) ($userId ?? $event->model->getKey()),
            actorId:       Auth::id(),
            actorType:     Auth::id() !== null ? User::class : 'System',
            beforeState:   ['roles_or_ids' => $this->normaliseRolesOrIds($event->rolesOrIds)],
            sourceIp:      request()->ip(),
            requestId:     AuditContext::requestId(),
            correlationId: AuditContext::correlationId(),
            streamId:      'permission:' . now()->format('Y-m'),
        ));
    }

    /**
     * Phase 2B-3 (O6): direct permission grant. Runs synchronously inside the caller's transaction, so with
     * audit on a failed write rolls the grant back (fail-closed).
     */
    public function handlePermissionAttached(PermissionAttachedEvent $event): void
    {
        $this->writePermissionChange('permission.granted', $event->model, $event->permissionsOrIds, false);
    }

    /** Phase 2B-3 (O6): direct permission revocation. */
    public function handlePermissionDetached(PermissionDetachedEvent $event): void
    {
        $this->writePermissionChange('permission.revoked', $event->model, $event->permissionsOrIds, true);
    }

    private function writePermissionChange(string $action, mixed $model, mixed $permissionsOrIds, bool $revoked): void
    {
        $state = ['permissions_or_ids' => $this->normaliseRolesOrIds($permissionsOrIds)];

        $this->writer->write(new FinancialAuditEntry(
            action:        $action,
            entityType:    $model instanceof User ? User::class : $model::class,
            entityId:      (string) $model->getKey(),
            actorId:       Auth::id(),
            actorType:     Auth::id() !== null ? User::class : 'System',
            beforeState:   $revoked ? $state : null,
            afterState:    $revoked ? null : $state,
            sourceIp:      request()->ip(),
            requestId:     AuditContext::requestId(),
            correlationId: AuditContext::correlationId(),
            streamId:      'permission:' . now()->format('Y-m'),
        ));
    }

    /**
     * Normalise the rolesOrIds payload (can be int, string, Role object,
     * array, or Collection) to a plain string array for JSON storage.
     *
     * @param  mixed  $rolesOrIds
     * @return list<string>
     */
    private function normaliseRolesOrIds(mixed $rolesOrIds): array
    {
        if ($rolesOrIds instanceof \Illuminate\Support\Collection) {
            $rolesOrIds = $rolesOrIds->all();
        }

        $items = is_array($rolesOrIds) ? $rolesOrIds : [$rolesOrIds];

        return array_values(array_map(
            static fn ($item) => is_object($item) ? (string) ($item->name ?? $item->id ?? '') : (string) $item,
            $items,
        ));
    }
}
