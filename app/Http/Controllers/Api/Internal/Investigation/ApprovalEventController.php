<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal\Investigation;

use App\Http\Resources\Investigation\ApprovalEventResource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** FE-M11.1: GET approval-events[/{uuid}] (approval_requests, maker-checker). Read-only. */
class ApprovalEventController extends InvestigationController
{
    protected function resourceClass(): string
    {
        return ApprovalEventResource::class;
    }

    protected function query(): Builder
    {
        return DB::table('approval_requests as a')
            ->select([
                'a.id', 'a.operation_type', 'a.status', 'a.maker_id', 'a.checker_id', 'a.escalated_to_id',
                'a.requires_step_up', 'a.emergency_override', 'a.expires_at', 'a.decided_at', 'a.created_at', 'a.updated_at',
            ])
            ->selectRaw('(a.override_reason is not null) as has_override_reason')
            ->selectRaw('(a.decision_reason is not null) as has_decision_reason')
            ->selectRaw(self::sha('a.payload::text') . ' as payload_hash')
            ->whereRaw("lower(a.operation_type) not like '%guest%'");
    }

    protected function order(Builder $query): Builder
    {
        return $query->orderBy('a.created_at')->orderBy('a.id');
    }

    protected function dateColumn(): string
    {
        return 'a.created_at';
    }

    protected function filters(): array
    {
        return [
            'operation_type' => $this->eq('a.operation_type', 'string|max:64'),
            'status'         => $this->eq('a.status', 'string|max:32'),
            'maker_id'       => $this->opaque('a.maker_id', 'user'),
            'checker_id'     => $this->opaque('a.checker_id', 'user'),
        ];
    }

    protected function find(string $id): ?object
    {
        return Str::isUuid($id) ? $this->query()->where('a.id', $id)->first() : null;
    }
}
