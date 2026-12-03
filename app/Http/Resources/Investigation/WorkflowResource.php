<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use App\Domain\Investigation\OpaqueId;
use Illuminate\Http\Request;

/**
 * FE-M11.2: financial workflow with steps and events (schema workflow.v1.schema.json).
 * Context, step output, event payloads, failure text and the idempotency key are never exposed.
 * steps and events are present on the detail view only.
 */
class WorkflowResource extends InvestigationResource
{
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        $data = [
            'id'           => $r->id,
            'type'         => $r->type,
            'state'        => $r->state,
            'current_step' => $r->current_step,
            'reference'    => Fmt::reference($r->reference_type, $r->reference_id, $r->reference_order_uuid),
            'actor_id'     => OpaqueId::encode('user', $r->actor_id),
            'retry_count'  => Fmt::int($r->retry_count),
            'max_retries'  => Fmt::int($r->max_retries),
            'has_failure'  => Fmt::bool($r->has_failure),
            'expires_at'   => Fmt::ts($r->expires_at),
            'created_at'   => Fmt::ts($r->created_at),
            'updated_at'   => Fmt::ts($r->updated_at),
            'completed_at' => Fmt::ts($r->completed_at),
            'failed_at'    => Fmt::ts($r->failed_at),
            'compensated_at' => Fmt::ts($r->compensated_at),
        ];

        if (isset($r->steps)) {
            $data['steps'] = array_map(fn ($s) => [
                'step_name'     => $s->step_name,
                'state'         => $s->state,
                'attempt_count' => Fmt::int($s->attempt_count),
                'max_attempts'  => Fmt::int($s->max_attempts),
                'has_failure'   => Fmt::bool($s->has_failure),
                'output_hash'   => $s->output_hash,
                'started_at'    => Fmt::ts($s->started_at),
                'completed_at'  => Fmt::ts($s->completed_at),
                'failed_at'     => Fmt::ts($s->failed_at),
            ], $r->steps);
        }

        if (isset($r->events)) {
            $data['events'] = array_map(fn ($e) => [
                'event_type'   => $e->event_type,
                'step_name'    => $e->step_name,
                'payload_hash' => $e->payload_hash,
                'created_at'   => Fmt::ts($e->created_at),
            ], $r->events);
        }

        return $this->withCommon($data, $r->correlation_id);
    }
}
