<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use App\Domain\Investigation\OpaqueId;
use Illuminate\Http\Request;

/** FE-M11.2: maker-checker approval event (schema approval-event.v1.schema.json). Payload and reason text are never exposed. */
class ApprovalEventResource extends InvestigationResource
{
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return $this->withCommon([
            'id'                  => $r->id,
            'operation_type'      => $r->operation_type,
            'status'              => $r->status,
            'maker_id'            => OpaqueId::encode('user', $r->maker_id),
            'checker_id'          => OpaqueId::encode('user', $r->checker_id),
            'escalated_to_id'     => OpaqueId::encode('user', $r->escalated_to_id),
            'requires_step_up'    => Fmt::bool($r->requires_step_up),
            'emergency_override'  => Fmt::bool($r->emergency_override),
            'has_override_reason' => Fmt::bool($r->has_override_reason),
            'has_decision_reason' => Fmt::bool($r->has_decision_reason),
            'payload_hash'        => $r->payload_hash,
            'expires_at'          => Fmt::ts($r->expires_at),
            'decided_at'          => Fmt::ts($r->decided_at),
            'created_at'          => Fmt::ts($r->created_at),
            'updated_at'          => Fmt::ts($r->updated_at),
        ], null);
    }
}
