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
            'wallet_id' => $this->wallet_id,
            'wallet_fields' => $this->wallet_fields,
            'reserve' => $this->when($request->user()?->is_admin, fn () => $this->reserve),
            'available_for_sell' => $this->available_for_sell,
            'available_for_buy' => $this->available_for_buy,
            'show_rate' => $this->show_rate,
            'auto_rate_update' => $this->auto_rate_update,
            'percent_decrease_for_buy' => $this->percent_decrease_for_buy,
            'percent_increase_for_sell' => $this->percent_increase_for_sell,
            'add_automatic_rate' => $this->add_automatic_rate,
            'decimal_places' => $this->decimal_places,
            'min_buy' => $this->min_buy,
            'max_buy' => $this->max_buy,
            'buy_fixed_charge' => $this->buy_fixed_charge,
            'buy_percent_charge' => $this->buy_percent_charge,
            'min_sell' => $this->min_sell,
            'max_sell' => $this->max_sell,
            'sell_fixed_charge' => $this->sell_fixed_charge,
            'sell_percent_charge' => $this->sell_percent_charge,
            'instruction' => $this->instruction,
            'status' => $this->status,
            'source' => $this->source ?? 'classic',
            'image_path' => $this->image_path,
            'gateway' => $this->gateway,
        ];
    }
}
