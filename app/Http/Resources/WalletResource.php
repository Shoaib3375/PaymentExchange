<?php

namespace App\Http\Resources;

use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WalletResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'currency' => $this->currency?->code,
            'currency_id' => $this->currency_id,
            'balance' => $this->balance,
            'frozen_balance' => $this->frozen_balance,
            'pending_balance' => $this->pending_balance,
            'status' => $this->status,
        ];

        // Additive (Phase 2): only while wallet holds are enabled. Decimal strings, never floats.
        // Not to be confused with the legacy 'available_balance' field of the withdrawal currencies
        // endpoint, which is the raw wallet balance and is intentionally left unchanged.
        if (config('fintech.wallet.holds_enabled', false)) {
            $b = app(WalletBalanceReader::class)->getBalance((int) $this->id, (int) $this->currency_id);
            $data['available_balance'] = bcadd($b['available'], '0', 8);
            $data['reserved_balance'] = bcadd($b['reserved'], '0', 8);
        }

        return $data;
    }
}
