<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use Illuminate\Http\Request;

/** FE-M11.2: outbox event metadata (schema outbox-event.v1.schema.json). Payload and error text are never exposed. */
class OutboxEventResource extends InvestigationResource
{
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return $this->withCommon([
            'id'             => $r->event_id,
            'event_type'     => $r->event_type,
            'aggregate'      => [
                'type' => $r->aggregate_type,
                'id'   => $r->aggregate_type === null ? null : \App\Domain\Investigation\OpaqueId::refOut($r->aggregate_type, $r->aggregate_id),
            ],
            'schema_version' => $r->schema_version,
            'causation_id'   => $r->causation_id,
            'status'         => $r->status,
            'attempts'       => Fmt::int($r->attempts),
            'retry_count'    => Fmt::int($r->retry_count),
            'max_retries'    => Fmt::int($r->max_retries),
            'has_error'      => Fmt::bool($r->has_error),
            'replay_of'      => $r->replay_of,
            'payload_hash'   => $r->payload_hash,
            'created_at'     => Fmt::ts($r->created_at),
            'scheduled_at'   => Fmt::ts($r->scheduled_at),
            'published_at'   => Fmt::ts($r->published_at),
        ], $r->correlation_id);
    }
}
