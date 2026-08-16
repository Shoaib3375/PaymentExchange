<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Currency extends Model
{
    protected $fillable = [
        'code', 'name', 'symbol', 'type', 'rate_to_base', 'reserve', 'wallet_id',
        'min_buy', 'max_buy', 'min_sell', 'max_sell',
        'available_for_sell', 'available_for_buy', 'show_rate', 'auto_rate_update',
        'percent_decrease_for_buy', 'percent_increase_for_sell', 'add_automatic_rate',
        'decimal_places', 'buy_fixed_charge', 'buy_percent_charge',
        'sell_fixed_charge', 'sell_percent_charge', 'instruction',
        'conversion_rate', 'buy_at', 'sell_at',
        'status', 'image_path', 'gateway',
    ];

    protected function casts(): array
    {
        return [
            'rate_to_base' => 'decimal:8',
            'conversion_rate' => 'decimal:8',
            'buy_at' => 'decimal:8',
            'sell_at' => 'decimal:8',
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
        return 'id';
    }

    /**
     * Calculate buy_at rate: conversion_rate × (1 - percent_decrease_for_buy/100)
     * This is what we pay user for their currency
     */
    public function calculateBuyAt(): string
    {
        if (!$this->conversion_rate || bccomp((string)$this->conversion_rate, '0', 8) === 0) {
            return (string) $this->rate_to_base;
        }

        $decrease = bcdiv((string)$this->percent_decrease_for_buy, '100', 8);
        $factor = bcsub('1', $decrease, 8);
        $buyAt = bcmul((string)$this->conversion_rate, $factor, 8);
        
        return $this->normalize($buyAt);
    }

    /**
     * Calculate sell_at rate: conversion_rate × (1 + percent_increase_for_sell/100)
     * This is what we receive when selling currency
     */
    public function calculateSellAt(): string
    {
        if (!$this->conversion_rate || bccomp((string)$this->conversion_rate, '0', 8) === 0) {
            return (string) $this->rate_to_base;
        }

        $increase = bcdiv((string)$this->percent_increase_for_sell, '100', 8);
        $factor = bcadd('1', $increase, 8);
        $sellAt = bcmul((string)$this->conversion_rate, $factor, 8);
        
        return $this->normalize($sellAt);
    }

    /**
     * Get buy_at value - either from database or calculated
     */
    public function getBuyAtAttribute()
    {
        // If buy_at is stored in database, use it
        if (isset($this->attributes['buy_at']) && $this->attributes['buy_at']) {
            return $this->attributes['buy_at'];
        }
        
        // Otherwise calculate it
        return $this->calculateBuyAt();
    }

    /**
     * Get sell_at value - either from database or calculated
     */
    public function getSellAtAttribute()
    {
        // If sell_at is stored in database, use it
        if (isset($this->attributes['sell_at']) && $this->attributes['sell_at']) {
            return $this->attributes['sell_at'];
        }
        
        // Otherwise calculate it
        return $this->calculateSellAt();
    }

    private function normalize(string $value): string
    {
        if (str_contains($value, '.')) {
            return rtrim(rtrim($value, '0'), '.') ?: '0';
        }
        return $value ?: '0';
    }

    /**
     * Get conversion amount for a specific provider
     * 
     * @param string $providerCode The payment provider code (e.g., 'paypal', 'volet')
     * @param float $amount Amount in this currency
     * @return float Amount in BDT
     */
    public function convertToBdt(float $amount, ?string $providerCode = null): float
    {
        if ($this->code === 'BDT') {
            return $amount;
        }

        if ($providerCode) {
            $provider = PaymentProvider::where('code', $providerCode)->first();
            if ($provider) {
                return $amount * (float) $provider->rate_to_base;
            }
        }

        // Fallback to default currency rate if provider not specified
        return $amount * (float) $this->rate_to_base;
    }

    /**
     * Convert from BDT to this currency
     * 
     * @param float $bdtAmount Amount in BDT
     * @param string $providerCode The payment provider code
     * @return float Amount in this currency
     */
    public function convertFromBdt(float $bdtAmount, ?string $providerCode = null): float
    {
        if ($this->code === 'BDT') {
            return $bdtAmount;
        }

        if ($providerCode) {
            $provider = PaymentProvider::where('code', $providerCode)->first();
            if ($provider) {
                return $bdtAmount / (float) $provider->rate_to_base;
            }
        }

        // Fallback to default currency rate
        return $bdtAmount / (float) $this->rate_to_base;
    }
}
