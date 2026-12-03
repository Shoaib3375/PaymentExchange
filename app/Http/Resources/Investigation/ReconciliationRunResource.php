<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use Illuminate\Http\Request;

/** FE-M11.2: reconciliation run (schema reconciliation-run.v1.schema.json). Notes and error text are never exposed. */
class ReconciliationRunResource extends InvestigationResource
{
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return $this->withCommon([
            'id'                => $r->uuid,
            'type'              => $r->type,
            'scope'             => $r->scope,
            'status'            => $r->status,
            'is_dry_run'        => Fmt::bool($r->is_dry_run),
            'period_date'       => Fmt::date($r->period_date),
            'period_from'       => Fmt::ts($r->period_from),
            'period_to'         => Fmt::ts($r->period_to),
            'total_checked'     => Fmt::int($r->total_checked),
            'total_matched'     => Fmt::int($r->total_matched),
            'total_breaks'      => Fmt::int($r->total_breaks),
            'total_warnings'    => Fmt::int($r->total_warnings),
            'records_fetched'   => Fmt::int($r->records_fetched),
            'records_matched'   => Fmt::int($r->records_matched),
            'records_unmatched' => Fmt::int($r->records_unmatched),
            'records_disputed'  => Fmt::int($r->records_disputed),
            'started_at'        => Fmt::ts($r->started_at),
            'completed_at'      => Fmt::ts($r->completed_at),
            'created_at'        => Fmt::ts($r->created_at),
        ], null);
    }
}
