<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionService extends Model
{
    protected $fillable = [
        'name', 'provider', 'category', 'badge', 'color',
        'image_path', 'description', 'status', 'sort_order',
    ];

    public function plans(): HasMany
    {
        return $this->hasMany(SubscriptionPlan::class)->orderBy('sort_order')->orderBy('price_usd');
    }

    public function activePlans(): HasMany
    {
        return $this->hasMany(SubscriptionPlan::class)->where('status', 'active')->orderBy('sort_order')->orderBy('price_usd');
    }
}
