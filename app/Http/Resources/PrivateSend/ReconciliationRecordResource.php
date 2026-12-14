<?php

declare(strict_types=1);

namespace App\Http\Resources\PrivateSend;

use App\Domain\PrivateSend\Models\PrivateSendReconciliationRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Details were redacted when the record was written; they are still passed through the redactor key list here.
 *
 * @property PrivateSendReconciliationRecord $resource
 */
class ReconciliationRecordResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'id' => $r->uuid,
            'transfer_id' => $r->transfer?->uuid,
            'kind' => $r->kind,
            'severity' => $r->severity,
            'status' => $r->status,
            'details' => $r->details,
            'opened_at' => $r->opened_at?->toIso8601String(),
            'resolved_at' => $r->resolved_at?->toIso8601String(),
            'resolved_by' => $r->resolved_by,
            'resolution_code' => $r->resolution_code,
            'provider_transfer_id_found' => $r->provider_transfer_id_found,
        ];
    }
}
