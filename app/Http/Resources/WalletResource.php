<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WalletResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'currency' => new CurrencyResource($this->whenLoaded('currency')),
            'currency_id' => $this->currency_id,
            'balance' => $this->balance,
            'frozen_balance' => $this->frozen_balance,
            'pending_balance' => $this->pending_balance,
            'status' => $this->status,
        ];
    }
}
