<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderReview extends Model
{
    protected $fillable = [
        'liquidity_provider_id',
        'user_id',
        'order_id',
        'rating',
        'speed_rating',
        'rate_accuracy_rating',
        'reliability_rating',
        'title',
        'review_text',
        'swap_pair',
        'swap_amount_usd',
        'is_verified_swap',
        'helpful_votes',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'rating'               => 'integer',
            'speed_rating'         => 'integer',
            'rate_accuracy_rating' => 'integer',
            'reliability_rating'   => 'integer',
            'swap_amount_usd'      => 'decimal:2',
            'is_verified_swap'     => 'boolean',
            'helpful_votes'        => 'integer',
        ];
    }

    public function liquidityProvider(): BelongsTo
    {
        return $this->belongsTo(LiquidityProvider::class, 'liquidity_provider_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id', 'id');
    }

    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }
}
