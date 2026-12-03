<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal\Investigation;

use App\Http\Resources\Investigation\ReconciliationRunResource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** FE-M11.1: GET reconciliation/runs[/{uuid}]. Read-only. */
class ReconciliationRunController extends InvestigationController
{
    protected function resourceClass(): string
    {
        return ReconciliationRunResource::class;
    }

    protected function query(): Builder
    {
        return DB::table('reconciliation_runs as r')->select([
            'r.id', 'r.uuid', 'r.type', 'r.scope', 'r.status', 'r.is_dry_run', 'r.period_date', 'r.period_from',
            'r.period_to', 'r.total_checked', 'r.total_matched', 'r.total_breaks', 'r.total_warnings',
            'r.records_fetched', 'r.records_matched', 'r.records_unmatched', 'r.records_disputed',
            'r.started_at', 'r.completed_at', 'r.created_at',
        ]);
    }

    protected function order(Builder $query): Builder
    {
        return $query->orderBy('r.id');
    }

    protected function dateColumn(): string
    {
        return 'r.created_at';
    }

    protected function filters(): array
    {
        return [
            'status'  => $this->eq('r.status', 'string|max:32'),
            'type'    => $this->eq('r.type', 'string|max:64'),
            'scope'   => $this->eq('r.scope', 'string|max:64'),
            'dry_run' => $this->eqBool('r.is_dry_run'),
        ];
    }

    protected function find(string $id): ?object
    {
        return Str::isUuid($id) ? $this->query()->where('r.uuid', $id)->first() : null;
    }
}
