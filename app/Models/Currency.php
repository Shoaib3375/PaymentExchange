<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Currency extends Model
{
    protected $fillable = [
        'code', 'name', 'symbol', 'type', 'rate_to_base', 'reserve',
        'min_buy', 'max_buy', 'min_sell', 'max_sell',
        'gateway', 'available_for_sell', 'available_for_buy', 'show_rate', 'auto_rate_update',
        'percent_decrease_for_buy', 'percent_increase_for_sell', 'add_automatic_rate',
        'decimal_places', 'wallet_id', 'buy_fixed_charge', 'buy_percent_charge',
        'sell_fixed_charge', 'sell_percent_charge', 'instruction',
        'status', 'image_path',
    ];

    protected function casts(): array
    {
        return [
            'rate_to_base' => 'decimal:8',
            'reserve' => 'decimal:8',
            'min_buy' => 'decimal:8',
            'max_buy' => 'decimal:8',
            'min_sell' => 'decimal:8',
            'max_sell' => 'decimal:8',
            'available_for_sell' => 'boolean',
            'available_for_buy' => 'boolean',
            'show_rate' => 'boolean',
            'auto_rate_update' => 'boolean',
            'percent_decrease_for_buy' => 'decimal:2',
            'percent_increase_for_sell' => 'decimal:2',
            'add_automatic_rate' => 'decimal:2',
            'decimal_places' => 'integer',
            'buy_fixed_charge' => 'decimal:8',
            'buy_percent_charge' => 'decimal:2',
            'sell_fixed_charge' => 'decimal:8',
            'sell_percent_charge' => 'decimal:2',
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

    public function getRouteKeyName(): string
    {
        return 'code';
    }
}
