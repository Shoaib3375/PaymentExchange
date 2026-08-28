<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DepositRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'reference'        => $this->reference,
            'amount'           => $this->amount,
            'status'           => $this->status,
            'transaction_hash' => $this->transaction_hash,
            'proof_document'   => $this->proof_document,
            'note'             => $this->note,
            'admin_notes'      => $this->admin_notes,
            'confirmed_at'     => $this->confirmed_at,
            'created_at'       => $this->created_at,

            // Relations (only when loaded)
            'currency'         => $this->whenLoaded('currency', fn () => [
                'id'     => $this->currency->id,
                'code'   => $this->currency->code,
                'name'   => $this->currency->name,
                'symbol' => $this->currency->symbol,
            ]),
            'wallet_address'   => $this->whenLoaded('walletAddress', fn () => [
                'id'           => $this->walletAddress->id,
                'address'      => $this->walletAddress->address,
                'label'        => $this->walletAddress->label,
                'extra_fields' => $this->walletAddress->extra_fields,
                'qr_code'      => $this->walletAddress->qr_code,
            ]),
            'user'             => $this->whenLoaded('user', fn () => [
                'id'    => $this->user->id,
                'name'  => $this->user->name,
                'email' => $this->user->email,
            ]),
            'confirmed_by'     => $this->whenLoaded('confirmedBy', fn () => [
                'id'   => $this->confirmedBy->id,
                'name' => $this->confirmedBy->name,
            ]),
        ];
    }
}
