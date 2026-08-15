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
        'status', 'image_path', 'gateway',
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
        return 'id';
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
