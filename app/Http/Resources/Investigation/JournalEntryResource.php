<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use App\Domain\Investigation\OpaqueId;
use Illuminate\Http\Request;

/** FE-M11.2: ledger posting line (schema ledger-entry.v1.schema.json). */
class JournalEntryResource extends InvestigationResource
{
    public function toArray(Request $request): array
    {
        $e = $this->resource;

        return [
            'id'           => OpaqueId::encode('ledger_posting', $e->id),
            'line_no'      => Fmt::int($e->line_no),
            'account'      => [
                'id'               => OpaqueId::encode('ledger_account', $e->account_id),
                'account_type'     => $e->account_type_code,
                'account_class'    => $e->account_class,
                'purpose'          => $e->purpose,
                'owner'            => Fmt::party($e->owner_type, $e->owner_id),
            ],
            'currency'     => $e->currency_code,
            'debit'        => Fmt::dec($e->debit),
            'credit'       => Fmt::dec($e->credit),
            'dimensions'   => [
                'user_id'     => OpaqueId::encode('user', $e->dim_user_id),
                'wallet_id'   => OpaqueId::encode('wallet', $e->dim_wallet_id),
                'provider_id' => OpaqueId::encode('provider', $e->dim_provider_id),
            ],
        ];
    }
}