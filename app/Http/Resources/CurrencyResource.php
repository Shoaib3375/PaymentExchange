<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CurrencyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'symbol' => $this->symbol,
            'type' => $this->type,
            'rate_to_base' => $this->rate_to_base,
            'reserve' => $this->when($request->user()?->is_admin, $this->reserve),
            'min_buy' => $this->min_buy,
            'max_buy' => $this->max_buy,
            'min_sell' => $this->min_sell,
            'max_sell' => $this->max_sell,
            'buy_fee_type' => $this->buy_fee_type,
            'buy_fee_value' => $this->buy_fee_value,
            'sell_fee_type' => $this->sell_fee_type,
            'sell_fee_value' => $this->sell_fee_value,
            'requires_kyc' => $this->requires_kyc,
            'status' => $this->status,
            'flag_icon_path' => $this->flag_icon_path,
        ];
    }
}
