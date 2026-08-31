<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NetworkResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                     => $this->id,
            'name'                   => $this->name,
            'identifier'             => $this->identifier,
            'chain_id'               => $this->chain_id,
            'required_confirmations' => $this->required_confirmations,
            'deposit_enabled'        => $this->deposit_enabled,
            'withdrawal_enabled'     => $this->withdrawal_enabled,
            'active'                 => $this->active,
        ];
    }
}
