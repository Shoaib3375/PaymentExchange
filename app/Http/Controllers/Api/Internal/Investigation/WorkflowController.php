<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal\Investigation;

use App\Domain\Investigation\GuestExclusion;
use App\Http\Resources\Investigation\WorkflowResource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** FE-M11.1: GET workflows[/{uuid}] (financial_workflows, steps, events). Read-only. */
class WorkflowController extends InvestigationController
{
    protected function resourceClass(): string
    {
        return WorkflowResource::class;
    }

    protected function query(): Builder
    {
        $q = DB::table('financial_workflows as f')
            ->select([
                'f.id', 'f.type', 'f.reference_type', 'f.reference_id', 'f.state', 'f.current_step', 'f.actor_id',
                'f.retry_count', 'f.max_retries', 'f.expires_at', 'f.created_at', 'f.updated_at',
                'f.completed_at', 'f.failed_at', 'f.compensated_at',
            ])
            ->selectRaw('(f.failed_reason is not null) as has_failure')
            ->selectRaw("f.context->>'correlation_id' as correlation_id")
            ->whereRaw("lower(f.type) not like '%guest%'");

        $this->joinReferenceOrder($q, 'f.reference_type', 'f.reference_id');

        return GuestExclusion::byReference($q, 'f.reference_type', 'f.reference_id');
    }

    protected function order(Builder $query): Builder
    {
        return $query->orderBy('f.created_at')->orderBy('f.id');
    }

    protected function dateColumn(): string
    {
        return 'f.created_at';
    }

    protected function filters(): array
    {
        return [
            'correlation_id' => [
                'rules' => ['string', 'regex:/^[A-Za-z0-9._:-]{1,64}$/'],
                'apply' => fn (Builder $q, string $v) => $q->whereRaw("f.context->>'correlation_id' = ?", [$v]),
            ],
            'state'          => $this->eq('f.state', 'string|max:32'),
            'type'           => $this->eq('f.type', 'string|max:64'),
            'reference_type' => $this->eq('f.reference_type', 'string|max:64'),
            'order_id'       => ['rules' => 'uuid', 'apply' => fn (Builder $q, string $v) => $q->where('ro.uuid', $v)],
        ];
    }

    protected function find(string $id): ?object
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $wf = $this->query()->where('f.id', $id)->first();

        if ($wf === null) {
            return null;
        }

        $wf->steps = DB::table('workflow_steps as s')
            ->where('s.workflow_id', $id)->orderBy('s.id')
            ->select(['s.id', 's.step_name', 's.state', 's.attempt_count', 's.max_attempts', 's.started_at', 's.completed_at', 's.failed_at'])
            ->selectRaw('(s.failed_reason is not null) as has_failure')
            ->selectRaw(self::sha('s.output::text') . ' as output_hash')
            ->get()->all();

        $wf->events = DB::table('workflow_events as e')
            ->leftJoin('workflow_steps as es', 'es.id', '=', 'e.step_id')
            ->where('e.workflow_id', $id)->orderBy('e.id')
            ->select(['e.id', 'e.event_type', 'es.step_name', 'e.created_at'])
            ->selectRaw(self::sha('e.payload::text') . ' as payload_hash')
            ->get()->all();

        return $wf;
    }
}
