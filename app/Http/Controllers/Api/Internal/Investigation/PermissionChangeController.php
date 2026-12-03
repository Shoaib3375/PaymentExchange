<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal\Investigation;

use App\Domain\Investigation\OpaqueId;
use App\Http\Resources\Investigation\PermissionChangeResource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** FE-M11.1: GET permission-changes[/{id}] (configuration and permission change history). Read-only. */
class PermissionChangeController extends InvestigationController
{
    protected function resourceClass(): string
    {
        return PermissionChangeResource::class;
    }

    protected function query(): Builder
    {
        return DB::table('permission_changes as p')
            ->select(['p.id', 'p.user_id', 'p.changed_by', 'p.action', 'p.permission_or_role', 'p.created_at'])
            ->selectRaw("(p.reason is not null and p.reason <> '') as has_reason");
    }

    protected function order(Builder $query): Builder
    {
        return $query->orderBy('p.id');
    }

    protected function dateColumn(): string
    {
        return 'p.created_at';
    }

    protected function filters(): array
    {
        return [
            'user_id'    => $this->opaque('p.user_id', 'user'),
            'changed_by' => $this->opaque('p.changed_by', 'user'),
            'action'     => $this->eq('p.action', 'string|max:64'),
        ];
    }

    protected function find(string $id): ?object
    {
        $pk = OpaqueId::decode('permission_change', $id);

        return $pk === null ? null : $this->query()->where('p.id', $pk)->first();
    }
}
