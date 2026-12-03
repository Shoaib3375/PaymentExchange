<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use App\Domain\Investigation\OpaqueId;
use Illuminate\Http\Request;

/**
 * FE-M11.2: financial audit event (schema audit-event.v1.schema.json).
 * State snapshots, reason text and source ip are never exposed. The consumer receives the key
 * names that changed and a hash of each snapshot, which is enough to compare evidence.
 */
class AuditEventResource extends InvestigationResource
{
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        $before = $r->before_state === null ? null : (is_string($r->before_state) ? $r->before_state : json_encode($r->before_state));
        $after  = $r->after_state === null ? null : (is_string($r->after_state) ? $r->after_state : json_encode($r->after_state));

        return $this->withCommon([
            'id'                     => OpaqueId::encode('audit_entry', $r->id),
            'stream_id'              => $r->stream_id,
            'sequence'               => Fmt::int($r->sequence),
            'entry_hash'             => $r->entry_hash,
            'prev_hash'              => $r->prev_hash,
            'action'                 => $r->action,
            'actor'                  => Fmt::party($r->actor_type, $r->actor_id),
            'entity'                 => [
                'type' => $r->entity_type,
                'id'   => OpaqueId::refOut($r->entity_type, $r->entity_id),
            ],
            'related_transaction_id' => $r->related_transaction_id,
            'approval_reference'     => $r->approval_reference,
            'has_reason'             => Fmt::bool($r->has_reason),
            'before_state_keys'      => Fmt::jsonKeys($before),
            'after_state_keys'       => Fmt::jsonKeys($after),
            'before_state_hash'      => Fmt::hashOf($before),
            'after_state_hash'       => Fmt::hashOf($after),
            'request_id'             => $r->request_id,
            'created_at'             => Fmt::ts($r->created_at),
        ], $r->correlation_id);
    }
}
