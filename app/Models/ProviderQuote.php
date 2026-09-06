<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Provider-side quote snapshot — the raw data returned by the provider
 * for a given platform Quote. Stored for full audit trail.
 *
 * @property int         $id
 * @property int         $quote_id
 * @property int         $provider_id
 * @property string      $provider_quote_id
 * @property string      $provider_buy_amount
 * @property string      $provider_fee
 * @property string      $network_cost
 * @property string      $rate
 * @property \Carbon\Carbon|null $provider_expires_at
 * @property array|null  $raw_response
 */
class ProviderQuote extends Model
{
    protected $fillable = [
        'quote_id',
        'provider_id',
        'provider_quote_id',
        'provider_buy_amount',
        'provider_fee',
        'network_cost',
        'rate',
        'provider_expires_at',
        'raw_response',
    ];

    protected function casts(): array
    {
        return [
            'provider_buy_amount' => 'decimal:8',
            'provider_fee'        => 'decimal:8',
            'network_cost'        => 'decimal:8',
            'rate'                => 'decimal:8',
            'provider_expires_at' => 'datetime',
            'raw_response'        => 'array',
        ];
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(LiquidityProvider::class, 'provider_id');
    }
}
