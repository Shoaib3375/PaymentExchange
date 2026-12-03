<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal\Investigation;

use App\Domain\Investigation\GuestExclusion;
use App\Http\Resources\Investigation\ReconciliationCaseResource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** FE-M11.1: GET reconciliation/cases[/{uuid}]. Read-only. Free text, evidence and metadata are not exposed. */
class ReconciliationCaseController extends InvestigationController
{
    protected function resourceClass(): string
    {
        return ReconciliationCaseResource::class;
    }

    protected function query(): Builder
    {
        $q = DB::table('reconciliation_cases as c')
            ->leftJoin('reconciliation_runs as rr', 'rr.id', '=', 'c.reconciliation_run_id')
            ->leftJoin('orders as o', 'o.id', '=', 'c.order_id')
            ->select([
                'c.id', 'c.uuid', 'rr.uuid as run_uuid', 'o.uuid as order_uuid', 'c.case_type', 'c.severity', 'c.status',
                'c.provider_identifier', 'c.provider_transaction_id', 'c.internal_ref', 'c.external_ref', 'c.asset_code',
                'c.expected_state', 'c.actual_state', 'c.expected_amount', 'c.actual_amount', 'c.difference_amount',
                'c.source_a', 'c.source_b', 'c.amount_a', 'c.amount_b', 'c.correcting_journal_ref',
                'c.opened_at', 'c.escalated_at', 'c.sla_due_at', 'c.resolved_at', 'c.created_at',
            ])
            ->selectRaw("c.metadata->>'investigation_ref' as investigation_ref");

        return GuestExclusion::byOrderId($q, 'c.order_id');
    }

    protected function order(Builder $query): Builder
    {
        return $query->orderBy('c.id');
    }

    protected function dateColumn(): string
    {
        return 'c.created_at';
    }

    protected function filters(): array
    {
        return [
            'run_id'              => ['rules' => 'uuid', 'apply' => fn (Builder $q, string $v) => $q->where('rr.uuid', $v)],
            'order_id'            => ['rules' => 'uuid', 'apply' => fn (Builder $q, string $v) => $q->where('o.uuid', $v)],
            'status'              => $this->eq('c.status', 'string|max:32'),
            'severity'            => $this->eq('c.severity', 'string|max:32'),
            'case_type'           => $this->eq('c.case_type', 'string|max:64'),
            'provider_identifier' => $this->eq('c.provider_identifier', 'string|max:100'),
        ];
    }

    protected function find(string $id): ?object
    {
        return Str::isUuid($id) ? $this->query()->where('c.uuid', $id)->first() : null;
    }
}
