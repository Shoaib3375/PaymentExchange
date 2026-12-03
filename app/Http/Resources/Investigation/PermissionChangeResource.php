<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use App\Domain\Investigation\OpaqueId;
use Illuminate\Http\Request;

/** FE-M11.2: configuration/permission change (schema permission-change.v1.schema.json). Reason text and ip address are never exposed. */
class PermissionChangeResource extends InvestigationResource
{
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return $this->withCommon([
            'id'                 => OpaqueId::encode('permission_change', $r->id),
            'user_id'            => OpaqueId::encode('user', $r->user_id),
            'changed_by'         => OpaqueId::encode('user', $r->changed_by),
            'action'             => $r->action,
            'permission_or_role' => $r->permission_or_role,
            'has_reason'         => Fmt::bool($r->has_reason),
            'created_at'         => Fmt::ts($r->created_at),
        ], null);
    }
}
