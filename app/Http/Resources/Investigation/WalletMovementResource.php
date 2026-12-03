<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use App\Domain\Investigation\OpaqueId;
use Illuminate\Http\Request;

/** FE-M11.2: wallet movement from wallet_transactions (schema wallet-movement.v1.schema.json). Free-text note is never exposed. */
class WalletMovementResource extends InvestigationResource
{
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return $this->withCommon([
            'id'            => OpaqueId::encode('wallet_transaction', $r->id),
            'wallet_id'     => OpaqueId::encode('wallet', $r->wallet_id),
            'user_id'       => OpaqueId::encode('user', $r->user_id),
            'currency'      => $r->currency_code,
            'type'          => $r->type,
            'amount'        => Fmt::dec($r->amount),
            'balance_after' => Fmt::dec($r->balance_after),
            'reference'     => Fmt::reference($r->reference_type, $r->reference_id, $r->reference_order_uuid),
            'created_by'    => OpaqueId::encode('user', $r->created_by),
            'created_at'    => Fmt::ts($r->created_at),
        ], null);
    }
}
