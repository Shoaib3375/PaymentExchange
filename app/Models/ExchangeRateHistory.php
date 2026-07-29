<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExchangeRateHistory extends Model
{
    public $timestamps = false;

    protected $table = 'exchange_rate_history';

    protected $fillable = ['currency_id', 'rate', 'recorded_at'];

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:8',
            'recorded_at' => 'datetime',
        ];
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }
}
