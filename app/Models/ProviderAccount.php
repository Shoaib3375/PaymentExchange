<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Operational account / credential reference for a provider.
 *
 * Security rule: credentials_ref is a key name only.
 * The actual API key/secret is fetched from a secret manager at runtime.
 * NEVER store raw credentials here.
 *
 * @property int         $id
 * @property int         $provider_id
 * @property string|null $credentials_ref
 * @property string      $environment       sandbox|production
 * @property string      $status            active|suspended
 * @property string      $current_balance
 * @property string      $reserved_balance
 */
class ProviderAccount extends Model
{
    protected $fillable = [
        'provider_id',
        'credentials_ref',
        'environment',
        'status',
        'current_balance',
        'reserved_balance',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'current_balance'  => 'decimal:8',
            'reserved_balance' => 'decimal:8',
        ];
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function provider(): BelongsTo
    {
        return $this->belongsTo(LiquidityProvider::class, 'provider_id');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * Available balance = current_balance - reserved_balance.
     * Returns a bcmath string.
     */
    public function availableBalance(): string
    {
        return bcsub((string) $this->current_balance, (string) $this->reserved_balance, 8);
    }
}
