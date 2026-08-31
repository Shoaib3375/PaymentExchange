<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WalletAddress extends Model
{
    protected $fillable = [
        'currency_id',
        'network_id',
        'address',
        'label',
        'extra_fields',
        'qr_code',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'extra_fields' => 'array',
            'is_active'    => 'boolean',
        ];
    }

    // ── Relationships ────────────────────────────────────────────────────────

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    /**
     * The network this address belongs to.
     * Every new address must be assigned a network.
     */
    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }

    public function depositRequests(): HasMany
    {
        return $this->hasMany(DepositRequest::class);
    }

    // ── Scopes ───────────────────────────────────────────────────────────────

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Filter by network identifier (e.g. "TRC20", "ERC20").
     */
    public function scopeForNetwork($query, string $identifier)
    {
        return $query->whereHas('network', fn ($q) => $q->where('identifier', $identifier));
    }
}
