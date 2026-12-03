<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal\Investigation;

use App\Domain\Investigation\GuestExclusion;
use App\Domain\Investigation\OpaqueId;
use App\Http\Resources\Investigation\OutboxEventResource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** FE-M11.1: GET outbox-events[/{event_id}] (metadata only, no payload). Read-only. */
class OutboxEventController extends InvestigationController
{
    protected function resourceClass(): string
    {
        return OutboxEventResource::class;
    }

    protected function query(): Builder
    {
        $q = DB::table('outbox_events as o')
            ->select([
                'o.id', 'o.event_id', 'o.event_type', 'o.aggregate_type', 'o.aggregate_id', 'o.schema_version',
                'o.correlation_id', 'o.causation_id', 'o.status', 'o.attempts', 'o.retry_count', 'o.max_retries',
                'o.replay_of', 'o.created_at', 'o.scheduled_at', 'o.published_at',
            ])
            ->selectRaw('(o.last_error is not null) as has_error')
            ->selectRaw(self::sha('o.payload::text') . ' as payload_hash')
            ->whereRaw("lower(o.event_type) not like '%guest%'");

        return GuestExclusion::byReference($q, 'o.aggregate_type', 'o.aggregate_id', true);
    }

    protected function order(Builder $query): Builder
    {
        return $query->orderBy('o.id');
    }

    protected function dateColumn(): string
    {
        return 'o.created_at';
    }

    protected function filters(): array
    {
        return [
            'correlation_id' => $this->correlation('o.correlation_id'),
            'event_type'     => $this->eq('o.event_type', 'string|max:100'),
            'aggregate_type' => $this->eq('o.aggregate_type', 'string|max:100'),
            'aggregate_id'   => [
                'rules' => ['string', 'max:64', fn (string $a, mixed $v, \Closure $fail) => request()->query('aggregate_type') === null ? $fail('aggregate_type is required with aggregate_id.') : null],
                'apply' => function (Builder $q, string $v): void {
                    $raw = OpaqueId::refIn((string) request()->query('aggregate_type', ''), $v);
                    $q->where('o.aggregate_id', $raw ?? '__invalid__');
                },
            ],
            'status'         => $this->eq('o.status', 'string|max:32'),
        ];
    }

    protected function find(string $id): ?object
    {
        return strlen($id) <= 64 ? $this->query()->where('o.event_id', $id)->first() : null;
    }
}
