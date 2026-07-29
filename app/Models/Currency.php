<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Currency extends Model
{
    protected $fillable = [
        'code', 'name', 'symbol', 'type', 'rate_to_base', 'reserve', 'min_reserve',
        'min_buy', 'max_buy', 'min_sell', 'max_sell', 'daily_buy_limit', 'daily_sell_limit',
        'buy_fee_type', 'buy_fee_value', 'sell_fee_type', 'sell_fee_value',
        'requires_kyc', 'status', 'flag_icon_path',
    ];

    protected function casts(): array
    {
        return [
            'rate_to_base' => 'decimal:8',
            'reserve' => 'decimal:8',
            'min_reserve' => 'decimal:8',
            'min_buy' => 'decimal:8',
            'max_buy' => 'decimal:8',
            'min_sell' => 'decimal:8',
            'max_sell' => 'decimal:8',
            'daily_buy_limit' => 'decimal:8',
            'daily_sell_limit' => 'decimal:8',
            'buy_fee_value' => 'decimal:4',
            'sell_fee_value' => 'decimal:4',
            'requires_kyc' => 'boolean',
        ];
    }

    public function wallets(): HasMany
    {
        return $this->hasMany(Wallet::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }
}
