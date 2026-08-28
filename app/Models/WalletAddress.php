<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WalletAddress extends Model
{
    protected $fillable = [
        'currency_id',
        'address', 
        'label',
        'extra_fields',
        'qr_code',
        'is_active'
    ];

    protected function casts(): array
    {
        return [
            'extra_fields' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function depositRequests(): HasMany
    {
        return $this->hasMany(DepositRequest::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
