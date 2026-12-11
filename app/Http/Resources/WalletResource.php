<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\PresentsWalletBalances;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WalletResource extends JsonResource
{
    use PresentsWalletBalances;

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

        // Phase 2B-2 (O5): standardized total/reserved/available decimal strings on every wallet API.
        // Existing keys above keep their meaning and type. total is the operational wallets.balance;
        // reserved is zero (no query) while wallet holds are disabled, so available == balance then.
        return $data + $this->walletBalanceFields((int) $this->id, (int) $this->currency_id, (string) ($this->balance ?? '0'));
    }
}
