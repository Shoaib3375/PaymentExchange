<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeeTier extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'min_volume_usd', 'max_volume_usd', 'buy_fee_percent', 'sell_fee_percent',
    ];

    protected function casts(): array
    {
        return [
            'min_volume_usd' => 'decimal:2',
            'max_volume_usd' => 'decimal:2',
            'buy_fee_percent' => 'decimal:3',
            'sell_fee_percent' => 'decimal:3',
        ];
    }
}
