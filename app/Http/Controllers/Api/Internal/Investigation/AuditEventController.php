<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal\Investigation;

use App\Domain\Investigation\GuestExclusion;
use App\Domain\Investigation\OpaqueId;
use App\Http\Resources\Investigation\AuditEventResource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** FE-M11.1: GET audit-events[/{id}] (financial_audit_entries, snapshots reduced to keys and hashes). Read-only. */
class AuditEventController extends InvestigationController
{
    protected function resourceClass(): string
    {
        return AuditEventResource::class;
    }

    protected function query(): Builder
    {
        $q = DB::table('financial_audit_entries as e')
            ->select([
                'e.id', 'e.stream_id', 'e.sequence', 'e.entry_hash', 'e.prev_hash', 'e.actor_id', 'e.actor_type',
                'e.action', 'e.entity_type', 'e.entity_id', 'e.before_state', 'e.after_state', 'e.request_id',
                'e.correlation_id', 'e.related_transaction_id', 'e.approval_reference', 'e.created_at',
            ])
            ->selectRaw('(e.reason is not null) as has_reason')
            ->whereRaw("lower(e.action) not like '%guest%'");

        return GuestExclusion::byReference($q, 'e.entity_type', 'e.entity_id');
    }

    protected function order(Builder $query): Builder
    {
        return $query->orderBy('e.id');
    }

    protected function dateColumn(): string
    {
        return 'e.created_at';
    }

    protected function filters(): array
    {
        return [
            'correlation_id'         => $this->correlation('e.correlation_id'),
            'entity_type'            => $this->eq('e.entity_type', 'string|max:128'),
            'entity_id'              => [
                'rules' => ['string', 'max:64', 'required_with:entity_type', fn (string $a, mixed $v, \Closure $fail) => request()->query('entity_type') === null ? $fail('entity_type is required with entity_id.') : null],
                'apply' => function (Builder $q, string $v): void {
                    $raw = OpaqueId::refIn((string) request()->query('entity_type', ''), $v);
                    $q->where('e.entity_id', $raw ?? '__invalid__');
                },
            ],
            'action'                 => $this->eq('e.action', 'string|max:128'),
            'stream_id'              => $this->eq('e.stream_id', 'string|max:64'),
            'actor_id'               => $this->opaque('e.actor_id', 'user'),
            'related_transaction_id' => $this->eq('e.related_transaction_id', 'string|max:64'),
        ];
    }

    protected function find(string $id): ?object
    {
        $pk = OpaqueId::decode('audit_entry', $id);

        return $pk === null ? null : $this->query()->where('e.id', $pk)->first();
    }
}
