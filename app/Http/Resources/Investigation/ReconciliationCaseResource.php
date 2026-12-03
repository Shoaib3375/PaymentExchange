<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use Illuminate\Http\Request;

/**
 * FE-M11.2: reconciliation case (schema reconciliation-case.v1.schema.json).
 * Description, resolution, root cause, evidence, metadata and operator identities are never exposed.
 * investigation_ref is the optional READ-ONLY linkage to an external investigation case. It is
 * only read from case metadata when a human or a separately authorized interface stored it.
 */
class ReconciliationCaseResource extends InvestigationResource
{
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return $this->withCommon([
            'id'                      => $r->uuid,
            'run_id'                  => $r->run_uuid,
            'order_id'                => $r->order_uuid,
            'case_type'               => $r->case_type,
            'severity'                => $r->severity,
            'status'                  => $r->status,
            'provider_identifier'     => $r->provider_identifier,
            'provider_transaction_id' => $r->provider_transaction_id,
            'internal_ref'            => $r->internal_ref,
            'external_ref'            => $r->external_ref,
            'asset_code'              => $r->asset_code,
            'expected_state'          => $r->expected_state,
            'actual_state'            => $r->actual_state,
            'expected_amount'         => Fmt::dec($r->expected_amount),
            'actual_amount'           => Fmt::dec($r->actual_amount),
            'difference_amount'       => Fmt::dec($r->difference_amount),
            'source_a'                => $r->source_a,
            'source_b'                => $r->source_b,
            'amount_a'                => Fmt::dec($r->amount_a),
            'amount_b'                => Fmt::dec($r->amount_b),
            'correcting_journal_ref'  => $r->correcting_journal_ref,
            'opened_at'               => Fmt::ts($r->opened_at),
            'escalated_at'            => Fmt::ts($r->escalated_at),
            'sla_due_at'              => Fmt::ts($r->sla_due_at),
            'resolved_at'             => Fmt::ts($r->resolved_at),
            'created_at'              => Fmt::ts($r->created_at),
        ], null, $r->investigation_ref);
    }
}
