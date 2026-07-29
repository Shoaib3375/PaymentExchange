<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExchangeRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'user' => new UserResource($this->whenLoaded('user')),
            'type' => $this->type,
            'from_currency' => new CurrencyResource($this->whenLoaded('fromCurrency')),
            'to_currency' => new CurrencyResource($this->whenLoaded('toCurrency')),
            'amount' => $this->amount,
            'rate' => $this->rate,
            'fee' => $this->fee,
            'receive_amount' => $this->receive_amount,
            'payment_method' => new PaymentMethodResource($this->whenLoaded('paymentMethod')),
            'proof_path' => $this->proof_path,
            'status' => $this->status,
            'admin_notes' => $this->when($request->user()?->is_admin, $this->admin_notes),
            'reviewed_at' => $this->reviewed_at,
            'completed_at' => $this->completed_at,
            'created_at' => $this->created_at,
        ];
    }
}
