<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentProvider extends Model
{
    protected $fillable = [
        'name', 'code', 'wallet_id', 'rate_to_bdt', 'instructions', 'status',
    ];

    protected $table = 'payment_providers';

    protected function casts(): array
    {
        return [
            'rate_to_bdt' => 'decimal:8',
            'status' => 'boolean',
        ];
    }

    public function scopeActive($query)
    {
        return $query->where('status', true);
    }

    public function convertToBdt(float $amount): float
    {
        return $amount * (float) $this->rate_to_bdt;
    }

    public function convertFromBdt(float $bdtAmount): float
    {
        return $bdtAmount / (float) $this->rate_to_bdt;
    }
}
