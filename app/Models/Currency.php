<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Currency extends Model
{
    use HasFactory;
    protected $fillable = [
        'code', 'name', 'symbol', 'type', 'source', 'rate_to_base', 'reserve', 'wallet_id', 'wallet_fields',
        'min_buy', 'max_buy', 'min_sell', 'max_sell',
        'available_for_sell', 'available_for_buy', 'show_rate', 'auto_rate_update',
        'percent_decrease_for_buy', 'percent_increase_for_sell', 'add_automatic_rate',
        'decimal_places', 'buy_fixed_charge', 'buy_percent_charge',
        'sell_fixed_charge', 'sell_percent_charge', 'instruction',
        'conversion_rate', 'buy_at', 'sell_at',
        'status', 'image_path', 'gateway',
    ];

    /** FE-M01 registry columns are internal: hidden to keep the serialised shape unchanged. */
    protected $hidden = ['asset_key', 'asset_type', 'underlying_currency_id', 'legacy_pooled', 'rate_updated_at'];

    /**
     * Stamp rate_updated_at only when a rate value actually changes (create with a rate,
     * or conversion_rate / rate_to_base dirty). Unrelated edits leave it alone, which is
     * why updated_at could not serve as the freshness signal.
     *
     * Raw writes (DB::table('currencies')->update(...), Model::query()->update(...),
     * upsert) bypass model events and will NOT move this column; rate writers must use
     * model save()/update(). ExchangeRateService does.
     */
    protected static function booted(): void
    {
        static::saving(function (Currency $currency): void {
            if ($currency->isDirty('rate_updated_at')) {
                return; // explicit value wins (tests, backfills)
            }
            if ($currency->isDirty(['conversion_rate', 'rate_to_base'])) {
                $currency->rate_updated_at = $currency->freshTimestamp();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'rate_updated_at' => 'datetime',
            'legacy_pooled' => 'boolean',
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
            'wallet_fields' => 'array',
        ];
    }

    public function wallets(): HasMany
    {
        return $this->hasMany(Wallet::class);
    }

    public function networks(): BelongsToMany
    {
        return $this->belongsToMany(Network::class, 'asset_networks')
            ->withPivot([
                'contract_address',
                'decimals',
                'min_deposit',
                'max_deposit',
                'min_withdrawal',
                'max_withdrawal',
                'withdrawal_fee',
                'deposit_enabled',
                'withdrawal_enabled',
            ])
            ->withTimestamps();
    }

    public function assetNetworks(): HasMany
    {
        return $this->hasMany(AssetNetwork::class);
    }

    public function walletAddresses(): HasMany
    {
        return $this->hasMany(WalletAddress::class);
    }

    public function depositRequests(): HasMany
    {
        return $this->hasMany(DepositRequest::class);
    }

    public function withdrawRequests(): HasMany
    {
        return $this->hasMany(WithdrawRequest::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeClassic($query)
    {
        return $query->where('source', 'classic');
    }

    public function scopeLive($query)
    {
        return $query->where('source', 'live');
    }

    /**
     * Suffixed code for a native-coin alias (ETH => ETH-ERC20), or null.
     */
    public static function nativeAliasTarget(string $code): ?string
    {
        return config('exchange.native_coin_aliases.' . strtoupper($code) . '.code');
    }

    /**
     * Display ticker and network label for a stored code.
     *
     * @return array{display_code: string, network_label: ?string}
     */
    public static function nativeDisplay(string $code): array
    {
        foreach ((array) config('exchange.native_coin_aliases', []) as $ticker => $info) {
            if (($info['code'] ?? null) === $code) {
                return ['display_code' => $ticker, 'network_label' => $info['network'] ?? null];
            }
        }

        return ['display_code' => $code, 'network_label' => null];
    }

    /**
     * Resolve an active currency by exact code, falling back to a native alias.
     */
    public static function resolveActiveByCode(string $code): ?self
    {
        $code     = strtoupper($code);
        $currency = static::where('code', $code)->where('status', 'active')->first();

        if (! $currency && ($target = static::nativeAliasTarget($code))) {
            $currency = static::where('code', $target)->where('status', 'active')->first();
        }

        return $currency;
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
     * Convert amount to BDT using currency rate
     * 
     * @param float $amount Amount in this currency
     * @return float Amount in BDT
     */
    public function convertToBdt(float $amount): float
    {
        if ($this->code === 'BDT') {
            return $amount;
        }

        // Use conversion rate if available, otherwise fallback to rate_to_base
        $rate = $this->conversion_rate ?? $this->rate_to_base;
        return $amount * (float) $rate;
    }

    /**
     * Convert from BDT to this currency
     * 
     * @param float $bdtAmount Amount in BDT
     * @return float Amount in this currency
     */
    public function convertFromBdt(float $bdtAmount): float
    {
        if ($this->code === 'BDT') {
            return $bdtAmount;
        }

        // Use conversion rate if available, otherwise fallback to rate_to_base
        $rate = $this->conversion_rate ?? $this->rate_to_base;
        return $bdtAmount / (float) $rate;
    }
}
