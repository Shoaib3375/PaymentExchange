<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * A time-limited, auditable pricing snapshot issued to a customer.
 *
 * Rules (from 07_quote_engine.md):
 *   - Never guarantee a quote after its expiry.
 *   - Store all cost components so the quote is fully auditable.
 *   - A quote can be accepted only once and only before expires_at.
 *   - Once accepted the quote must not be silently re-priced.
 *
 * @property int         $id
 * @property string      $uuid            Public-facing ID
 * @property int         $user_id
 * @property int         $sell_currency_id
 * @property int         $buy_currency_id
 * @property int|null    $sell_network_id
 * @property int|null    $buy_network_id
 * @property string      $sell_amount
 * @property string      $buy_amount
 * @property string      $fee_amount
 * @property string      $fee_percent
 * @property string      $rate
 * @property string      $provider_fee
 * @property string      $network_cost
 * @property int|null    $provider_id
 * @property string|null $provider_quote_id
 * @property string      $pricing_version
 * @property string      $status
 * @property \Carbon\Carbon $expires_at
 * @property \Carbon\Carbon|null $accepted_at
 */
class Quote extends Model
{
    use HasFactory;
    protected $fillable = [
        'uuid',
        'user_id',
        'sell_currency_id',
        'buy_currency_id',
        'sell_network_id',
        'buy_network_id',
        'sell_amount',
        'buy_amount',
        'fee_amount',
        'fee_percent',
        'rate',
        'provider_fee',
        'network_cost',
        'platform_fee',
        'customer_output',
        'provider_id',
        'provider_quote_id',
        'selected_provider_id',
        'selected_provider_identifier',
        'provider_quotes_snapshot',
        'providers_tried',
        'best_provider_raw_output',
        'quote_source',
        'pricing_version',
        'status',
        'expires_at',
        'accepted_at',
    ];

    protected function casts(): array
    {
        return [
            'sell_amount'              => 'decimal:8',
            'buy_amount'               => 'decimal:8',
            'fee_amount'               => 'decimal:8',
            'fee_percent'              => 'decimal:4',
            'rate'                     => 'decimal:8',
            'provider_fee'             => 'decimal:8',
            'network_cost'             => 'decimal:8',
            'platform_fee'             => 'decimal:8',
            'customer_output'          => 'decimal:8',
            'best_provider_raw_output' => 'decimal:8',
            'provider_quotes_snapshot' => 'array',
            'providers_tried'          => 'array',
            'expires_at'               => 'datetime',
            'accepted_at'              => 'datetime',
        ];
    }

    // ── Boot — auto-assign UUID ──────────────────────────────────────────────

    protected static function booted(): void
    {
        static::creating(function (Quote $quote) {
            if (empty($quote->uuid)) {
                $quote->uuid = (string) Str::uuid();
            }
        });
    }

    // ── Relationships ────────────────────────────────────────────────────────

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sellCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'sell_currency_id');
    }

    public function buyCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'buy_currency_id');
    }

    public function sellNetwork(): BelongsTo
    {
        return $this->belongsTo(Network::class, 'sell_network_id');
    }

    public function buyNetwork(): BelongsTo
    {
        return $this->belongsTo(Network::class, 'buy_network_id');
    }

    public function order(): HasOne
    {
        return $this->hasOne(Order::class);
    }

    // ── Status helpers ───────────────────────────────────────────────────────

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isAccepted(): bool
    {
        return $this->status === 'accepted';
    }

    public function isExpired(): bool
    {
        return $this->status === 'expired'
            || ($this->isPending() && now()->isAfter($this->expires_at));
    }

    /**
     * Returns true when the quote is still valid for acceptance.
     * A quote is valid when it is pending AND has not passed its TTL.
     */
    public function isValid(): bool
    {
        return $this->isPending() && now()->isBefore($this->expires_at);
    }

    /**
     * Seconds remaining until expiry (0 if already expired).
     */
    public function secondsUntilExpiry(): int
    {
        if (now()->isAfter($this->expires_at)) {
            return 0;
        }

        return (int) now()->diffInSeconds($this->expires_at);
    }

    // ── Scopes ───────────────────────────────────────────────────────────────

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeExpired($query)
    {
        return $query->where('status', 'pending')
            ->where('expires_at', '<', now());
    }

    // ── Route model binding ──────────────────────────────────────────────────

    /**
     * Resolve route model binding by uuid instead of integer PK.
     */
    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
