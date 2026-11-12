<?php

namespace App\Http\Resources\Internal;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InternalOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'transaction_id'          => $this->uuid,
            'user_id'                 => $this->user_id,
            'sell_amount'             => (string) $this->sell_amount,
            'buy_amount'              => (string) $this->buy_amount,
            'fee_amount'              => (string) $this->fee_amount,
            'rate'                    => (string) $this->rate,
            'sell_currency'           => $this->whenLoaded('sellCurrency', fn () => $this->sellCurrency?->code),
            'buy_currency'            => $this->whenLoaded('buyCurrency', fn () => $this->buyCurrency?->code),
            'status'                  => $this->status,
            'risk_status'             => $this->risk_status,
            'reconciliation_status'   => $this->reconciliation_status,
            'destination_address'     => $this->destination_address,
            'deposit_address'         => $this->deposit_address,
            'deposit_txid'            => $this->deposit_txid,
            'deposit_confirmations'   => $this->deposit_confirmations,
            'settlement_txid'         => $this->settlement_txid,
            'provider_id'             => $this->provider_id,
            'provider_execution_id'   => $this->provider_execution_id,
            'idempotency_key'         => $this->idempotency_key,
            'created_from_ip'         => $this->created_from_ip ?? null,
            'created_at'              => $this->created_at?->toIso8601ZuluString(),
            'completed_at'            => $this->completed_at?->toIso8601ZuluString(),
            'deposit_detected_at'     => $this->deposit_detected_at?->toIso8601ZuluString(),
            'deposit_confirmed_at'    => $this->deposit_confirmed_at?->toIso8601ZuluString(),
            'provider_executed_at'    => $this->provider_executed_at?->toIso8601ZuluString(),
        ];
    }
}
