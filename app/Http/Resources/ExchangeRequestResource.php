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
            'user' => $this->when($this->user_id && $this->relationLoaded('user'), fn() => new UserResource($this->user)),
            'type' => $this->type,
            'from_currency' => new CurrencyResource($this->whenLoaded('fromCurrency')),
            'to_currency' => new CurrencyResource($this->whenLoaded('toCurrency')),
            'amount' => $this->amount,
            'rate' => $this->rate,
            'fee' => $this->fee,
            'receive_amount' => $this->receive_amount,
            'payment_method' => $this->when($this->payment_method_id && $this->relationLoaded('paymentMethod'), fn() => new PaymentMethodResource($this->paymentMethod)),
            'proof_path' => $this->proof_path,
            'proof_url' => $this->proof_path
                ? url('/api/v1/admin/files/local/'.base64_encode($this->proof_path))
                : null,
            'status' => $this->status,
            'admin_notes' => $this->when($request->user()?->is_admin, $this->admin_notes),
            'reviewed_at' => $this->reviewed_at,
            'completed_at' => $this->completed_at,
            'created_at' => $this->created_at,
            'guest_exchange' => $this->when(
                $this->guest_exchange_id && $this->relationLoaded('guestExchange') && $this->guestExchange,
                function () {
                    $g = $this->guestExchange;
                    return [
                        'full_name' => $g->full_name,
                        'email' => $g->email,
                        'receiving_address' => $g->receiving_address,
                        'receiving_account_name' => $g->receiving_account_name,
                        'wants_account' => $g->wants_account,
                        'status' => $g->status,
                        'id_document_url' => $g->id_document_path
                            ? url('/api/v1/admin/files/local/'.base64_encode($g->id_document_path))
                            : null,
                        'payment_proof_url' => $g->payment_proof_path
                            ? url('/api/v1/admin/files/local/'.base64_encode($g->payment_proof_path))
                            : null,
                    ];
                }
            ),
        ];
    }
}
