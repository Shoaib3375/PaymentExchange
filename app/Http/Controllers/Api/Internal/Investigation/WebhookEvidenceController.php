<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal\Investigation;

use App\Domain\Investigation\GuestExclusion;
use App\Http\Resources\Investigation\WebhookEvidenceResource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** FE-M11.1: GET webhook-evidence[/{uuid}] (webhook_events metadata only; no payload, no headers). Read-only. */
class WebhookEvidenceController extends InvestigationController
{
    protected function resourceClass(): string
    {
        return WebhookEvidenceResource::class;
    }

    protected function query(): Builder
    {
        $q = DB::table('webhook_events as w')
            ->leftJoin('orders as o', 'o.id', '=', 'w.order_id')
            ->select([
                'w.id', 'w.uuid', 'w.provider_id', 'w.provider_event_id', 'w.event_type', 'o.uuid as order_uuid',
                'w.status', 'w.processing_status', 'w.processing_attempts', 'w.attempt_count', 'w.source',
                'w.signature_algo', 'w.processed_at', 'w.created_at',
            ])
            ->selectRaw("(w.signature is not null and w.signature <> '') as signature_present")
            ->selectRaw('(w.last_error is not null) as has_error')
            ->selectRaw(self::sha('coalesce(w.raw_body, w.payload::text)') . ' as payload_hash')
            ->selectRaw('octet_length(coalesce(w.raw_body, w.payload::text)) as payload_bytes');

        return GuestExclusion::byOrderId($q, 'w.order_id');
    }

    protected function order(Builder $query): Builder
    {
        return $query->orderBy('w.id');
    }

    protected function dateColumn(): string
    {
        return 'w.created_at';
    }

    protected function filters(): array
    {
        return [
            'provider_id'       => $this->opaque('w.provider_id', 'provider'),
            'order_id'          => ['rules' => 'uuid', 'apply' => fn (Builder $q, string $v) => $q->where('o.uuid', $v)],
            'provider_event_id' => $this->eq('w.provider_event_id', 'string|max:191'),
            'event_type'        => $this->eq('w.event_type', 'string|max:100'),
            'status'            => $this->eq('w.status', 'string|max:32'),
            'processing_status' => $this->eq('w.processing_status', 'string|max:32'),
        ];
    }

    protected function find(string $id): ?object
    {
        return Str::isUuid($id) ? $this->query()->where('w.uuid', $id)->first() : null;
    }
}
