<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use App\Domain\Investigation\OpaqueId;
use Illuminate\Http\Request;

/**
 * FE-M11.2: provider API record (schema provider-record.v1.schema.json).
 * Bodies, headers, query strings and error text are never exposed, only hashes of the redacted bodies.
 */
class ProviderRecordResource extends InvestigationResource
{
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return $this->withCommon([
            'id'                  => $r->uuid,
            'provider_id'         => OpaqueId::encode('provider', $r->provider_id),
            'provider_execution_id' => OpaqueId::encode('provider_execution', $r->provider_execution_id),
            'order_id'            => $r->order_uuid,
            'direction'           => $r->direction,
            'operation'           => $r->operation,
            'http_method'         => $r->http_method,
            'endpoint'            => Fmt::endpoint($r->endpoint_url),
            'http_status'         => Fmt::int($r->http_status),
            'latency_ms'          => Fmt::int($r->latency_ms),
            'is_error'            => Fmt::bool($r->is_error),
            'error_class'         => $r->error_class,
            'request_body_hash'   => $r->request_body_hash,
            'response_body_hash'  => $r->response_body_hash,
            'recorded_at'         => Fmt::ts($r->recorded_at),
        ], null);
    }
}
