<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use App\Domain\Investigation\OpaqueId;
use Illuminate\Http\Request;

/**
 * FE-M11.2: ledger journal (schema ledger-journal.v1.schema.json).
 * Free-text description and reason are never exposed. entries is present on the detail view only.
 */
class JournalResource extends InvestigationResource
{
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        $data = [
            'id'                 => $r->uuid,
            'status'             => $r->status,
            'engine'             => $r->engine,
            'entry_kind'         => $r->entry_kind,
            'posting_reference'  => $r->posting_reference,
            'content_hash'       => $r->content_hash,
            'reference'          => Fmt::reference($r->reference_type, $r->reference_id, $r->reference_order_uuid),
            'reversal_of'        => $r->reversal_of_uuid,
            'reversed_by'        => $r->reversed_by_uuid,
            'actor'              => Fmt::party($r->actor_type, $r->actor_id),
            'approver'           => Fmt::party($r->approver_type, $r->approver_id),
            'workflow_id'        => $r->workflow_id,
            'source_event_id'    => $r->source_event_id,
            'entry_count'        => (int) $r->entry_count,
            'total_debit'        => Fmt::dec($r->total_debit),
            'total_credit'       => Fmt::dec($r->total_credit),
            'booked_at'          => Fmt::ts($r->booked_at),
            'value_date'         => Fmt::date($r->value_date),
            'posted_at'          => Fmt::ts($r->posted_at),
            'reversed_at'        => Fmt::ts($r->reversed_at),
            'created_at'         => Fmt::ts($r->created_at),
        ];

        if (isset($r->entries)) {
            $data['entries'] = array_map(fn ($e) => (new JournalEntryResource($e))->resolve($request), $r->entries);
        }

        return $this->withCommon($data, $r->correlation_id);
    }
}