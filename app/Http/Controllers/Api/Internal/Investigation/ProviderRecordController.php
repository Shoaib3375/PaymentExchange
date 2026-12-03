<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal\Investigation;

use App\Domain\Investigation\GuestExclusion;
use App\Http\Resources\Investigation\ProviderRecordResource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** FE-M11.1: GET provider-records[/{uuid}] (provider_responses, hashes of redacted bodies only). Read-only. */
class ProviderRecordController extends InvestigationController
{
    protected function resourceClass(): string
    {
        return ProviderRecordResource::class;
    }

    protected function query(): Builder
    {
        $q = DB::table('provider_responses as r')
            ->leftJoin('orders as o', 'o.id', '=', 'r.order_id')
            ->select([
                'r.id', 'r.uuid', 'r.provider_id', 'r.provider_execution_id', 'o.uuid as order_uuid', 'r.direction',
                'r.http_method', 'r.endpoint_url', 'r.http_status', 'r.latency_ms', 'r.operation', 'r.is_error',
                'r.error_class', 'r.recorded_at',
            ])
            ->selectRaw(self::sha('r.request_body_redacted::text') . ' as request_body_hash')
            ->selectRaw(self::sha('r.response_body_redacted::text') . ' as response_body_hash');

        return GuestExclusion::byOrderId($q, 'r.order_id');
    }

    protected function order(Builder $query): Builder
    {
        return $query->orderBy('r.id');
    }

    protected function dateColumn(): string
    {
        return 'r.recorded_at';
    }

    protected function filters(): array
    {
        return [
            'provider_id' => $this->opaque('r.provider_id', 'provider'),
            'order_id'    => ['rules' => 'uuid', 'apply' => fn (Builder $q, string $v) => $q->where('o.uuid', $v)],
            'operation'   => $this->eq('r.operation', 'string|max:64'),
            'direction'   => $this->eq('r.direction', 'string|max:16'),
            'is_error'    => $this->eqBool('r.is_error'),
            'http_status' => $this->eq('r.http_status', 'integer|min:100|max:599'),
        ];
    }

    protected function find(string $id): ?object
    {
        return Str::isUuid($id) ? $this->query()->where('r.uuid', $id)->first() : null;
    }
}
