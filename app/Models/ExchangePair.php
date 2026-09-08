<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int         $id
 * @property int         $sell_currency_id
 * @property int         $buy_currency_id
 * @property array       $providers_supporting
 * @property string|null $estimated_rate
 * @property bool        $is_available
 * @property bool        $is_featured
 * @property bool        $is_manual        Admin-created pair (not discovered by sync job)
 * @property bool        $admin_override   When true, sync job skips is_available updates
 * @property string|null $notes            Admin-only note (override reason, etc.)
 * @property int         $popularity_score
 * @property \Carbon\Carbon|null $last_checked_at
 * @property \Carbon\Carbon|null $last_available_at
 * @property \Carbon\Carbon      $created_at
 * @property \Carbon\Carbon      $updated_at
 *
 * @property-read Currency $sellCurrency
 * @property-read Currency $buyCurrency
 */
class ExchangePair extends Model
{
    protected $fillable = [
        'sell_currency_id',
        'buy_currency_id',
        'providers_supporting',
        'estimated_rate',
        'is_available',
        'is_featured',
        'is_manual',
        'admin_override',
        'notes',
        'popularity_score',
        'last_checked_at',
        'last_available_at',
    ];

    protected $casts = [
        'providers_supporting' => 'array',
        'estimated_rate'       => 'decimal:8',
        'is_available'         => 'boolean',
        'is_featured'          => 'boolean',
        'is_manual'            => 'boolean',
        'admin_override'       => 'boolean',
        'popularity_score'     => 'integer',
        'last_checked_at'      => 'datetime',
        'last_available_at'    => 'datetime',
    ];

    // ── Relations ─────────────────────────────────────────────────────────────

    public function sellCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'sell_currency_id');
    }

    public function buyCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'buy_currency_id');
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopeAvailable($query)
    {
        return $query->where('is_available', true);
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    public function scopeManual($query)
    {
        return $query->where('is_manual', true);
    }

    public function scopeOverridden($query)
    {
        return $query->where('admin_override', true);
    }

    public function scopePopular($query, int $limit = 20)
    {
        return $query->available()
            ->orderByDesc('is_featured')
            ->orderByDesc('popularity_score')
            ->limit($limit);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    public function incrementPopularity(): void
    {
        $this->increment('popularity_score');
    }

    /**
     * Returns true when the sync job should NOT overwrite is_available on this pair.
     * True for all admin-override pairs AND all manually-created pairs.
     */
    public function isProtectedFromSync(): bool
    {
        return $this->admin_override || $this->is_manual;
    }
}
