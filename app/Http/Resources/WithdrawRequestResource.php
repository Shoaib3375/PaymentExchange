<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WithdrawRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                  => $this->id,
            'reference'           => $this->reference,
            'amount'              => $this->amount,
            'fee_amount'          => $this->fee_amount,
            'net_amount'          => $this->net_amount,
            'withdrawal_address'  => $this->withdrawal_address,
            'withdrawal_details'  => $this->withdrawal_details,
            'status'              => $this->status,
            'transaction_hash'    => $this->transaction_hash,
            'note'                => $this->note,
            'admin_notes'         => $this->admin_notes,
            'approved_at'         => $this->approved_at,
            'processed_at'        => $this->processed_at,
            'created_at'          => $this->created_at,

            // Relations (only when loaded)
            'currency'            => $this->whenLoaded('currency', fn () => [
                'id'     => $this->currency->id,
                'code'   => $this->currency->code,
                'name'   => $this->currency->name,
                'symbol' => $this->currency->symbol,
            ]),
            'user'                => $this->whenLoaded('user', fn () => [
                'id'    => $this->user->id,
                'name'  => $this->user->name,
                'email' => $this->user->email,
            ]),
            'approved_by'         => $this->whenLoaded('approvedBy', fn () => [
                'id'   => $this->approvedBy->id,
                'name' => $this->approvedBy->name,
            ]),
            'processed_by'        => $this->whenLoaded('processedBy', fn () => [
                'id'   => $this->processedBy->id,
                'name' => $this->processedBy->name,
            ]),
        ];
    }
}
