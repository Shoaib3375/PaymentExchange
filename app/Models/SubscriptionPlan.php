<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionPlan extends Model
{
    protected $fillable = [
        'subscription_service_id', 'label', 'tier',
        'duration_months', 'price_usd', 'is_popular', 'status', 'sort_order',
    ];

    protected $casts = ['is_popular' => 'boolean'];

    public function service(): BelongsTo
    {
        return $this->belongsTo(SubscriptionService::class, 'subscription_service_id');
    }
}
