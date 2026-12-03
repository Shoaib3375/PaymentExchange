<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use App\Domain\Investigation\OpaqueId;
use Illuminate\Http\Request;

/**
 * FE-M11.2: webhook evidence metadata (schema webhook-evidence.v1.schema.json).
 * Payload, raw body, signature value, headers, source ip and error text are never exposed.
 * payload_hash is the SHA-256 of the stored body, so evidence can be matched without the body.
 */
class WebhookEvidenceResource extends InvestigationResource
{
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return $this->withCommon([
            'id'                  => $r->uuid,
            'provider_id'         => OpaqueId::encode('provider', $r->provider_id),
            'provider_event_id'   => $r->provider_event_id,
            'event_type'          => $r->event_type,
            'order_id'            => $r->order_uuid,
            'status'              => $r->status,
            'processing_status'   => $r->processing_status,
            'processing_attempts' => Fmt::int($r->processing_attempts),
            'attempt_count'       => Fmt::int($r->attempt_count),
            'source'              => $r->source,
            'signature_algo'      => $r->signature_algo,
            'signature_present'   => Fmt::bool($r->signature_present),
            'has_error'           => Fmt::bool($r->has_error),
            'payload_hash'        => $r->payload_hash,
            'payload_bytes'       => Fmt::int($r->payload_bytes),
            'processed_at'        => Fmt::ts($r->processed_at),
            'received_at'         => Fmt::ts($r->created_at),
        ], null);
    }
}
