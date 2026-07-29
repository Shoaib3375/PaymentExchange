<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GuestExchangeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'reference' => $this->reference,
            'give_currency' => new CurrencyResource($this->whenLoaded('giveCurrency')),
            'receive_currency' => new CurrencyResource($this->whenLoaded('receiveCurrency')),
            'amount' => $this->amount,
            'receiving_address' => $this->receiving_address,
            'receiving_account_name' => $this->receiving_account_name,
            'email' => $this->email,
            'wants_account' => $this->wants_account,
            'status' => $this->status,
            'account_activated_at' => $this->account_activated_at,
            'password_reset_deadline' => $this->when($this->wants_account, $this->password_reset_deadline),
            'created_at' => $this->created_at,
        ];
    }
}
