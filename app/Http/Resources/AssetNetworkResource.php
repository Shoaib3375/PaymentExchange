<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AssetNetworkResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isAdmin = $request->user()?->is_admin;

        return [
            'id'                 => $this->id,
            'currency_id'        => $this->currency_id,
            'network_id'         => $this->network_id,
            'network'            => new NetworkResource($this->whenLoaded('network')),
            'currency'           => new CurrencyResource($this->whenLoaded('currency')),
            // Contract address visible to admin only (security rule from 10_security.md)
            'contract_address'   => $this->when($isAdmin, $this->contract_address),
            'decimals'           => $this->decimals,
            'min_deposit'        => $this->min_deposit,
            'max_deposit'        => $this->max_deposit,
            'min_withdrawal'     => $this->min_withdrawal,
            'max_withdrawal'     => $this->max_withdrawal,
            'withdrawal_fee'     => $this->withdrawal_fee,
            'deposit_enabled'    => $this->deposit_enabled,
            'withdrawal_enabled' => $this->withdrawal_enabled,
        ];
    }
}
