<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use App\Domain\Investigation\OpaqueId;
use Illuminate\Http\Request;

/** FE-M11.2: wallet hold / fund reservation (schema reservation.v1.schema.json). Hold metadata is never exposed. */
class ReservationResource extends InvestigationResource
{
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return $this->withCommon([
            'id'              => OpaqueId::encode('wallet_hold', $r->id),
            'wallet_id'       => OpaqueId::encode('wallet', $r->wallet_id),
            'user_id'         => OpaqueId::encode('user', $r->user_id),
            'asset'           => $r->asset_code,
            'amount'          => Fmt::dec($r->amount),
            'settled_amount'  => Fmt::dec($r->settled_amount),
            'purpose'         => $r->purpose,
            'state'           => $r->state,
            'reference'       => Fmt::reference($r->reference_type, $r->reference_id, $r->reference_order_uuid),
            'released_reason' => $r->released_reason,
            'expires_at'      => Fmt::ts($r->expires_at),
            'settled_at'      => Fmt::ts($r->settled_at),
            'released_at'     => Fmt::ts($r->released_at),
            'created_at'      => Fmt::ts($r->created_at),
        ], null);
    }
}
