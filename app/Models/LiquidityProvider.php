<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * Represents a contracted external liquidity / settlement provider.
 *
 * Tiers (08_liquidity_provider.md):
 *   candidate → approved → production
 *   (any tier can be suspended)
 *
 * Circuit breaker state is stored here so it survives process restarts.
 *
 * @property int         $id
 * @property string      $identifier         Matches adapter class identifier
 * @property string      $legal_name
 * @property string|null $jurisdiction
 * @property string      $status             candidate|approved|production|suspended
 * @property string      $risk_rating        low|medium|high
 * @property string|null $contract_reference
 * @property string      $max_unsettled_exposure
 * @property string      $max_daily_volume
 * @property bool        $circuit_open
 * @property \Carbon\Carbon|null $circuit_open_until
 * @property int         $consecutive_failures
 * @property bool        $active
 */
class LiquidityProvider extends Model
{
    protected $fillable = [
        'identifier',
        'legal_name',
        'jurisdiction',
        'status',
        'risk_rating',
        'contract_reference',
        'max_unsettled_exposure',
        'max_daily_volume',
        'circuit_open',
        'circuit_open_until',
        'consecutive_failures',
        'active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'max_unsettled_exposure' => 'decimal:2',
            'max_daily_volume'       => 'decimal:2',
            'circuit_open'           => 'boolean',
            'circuit_open_until'     => 'datetime',
            'consecutive_failures'   => 'integer',
            'active'                 => 'boolean',
        ];
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function accounts(): HasMany
    {
        return $this->hasMany(ProviderAccount::class, 'provider_id');
    }

    public function providerQuotes(): HasMany
    {
        return $this->hasMany(ProviderQuote::class, 'provider_id');
    }

    public function providerExecutions(): HasMany
    {
        return $this->hasMany(ProviderExecution::class, 'provider_id');
    }

    // ── Status helpers ────────────────────────────────────────────────────────

    public function isProduction(): bool
    {
        return $this->status === 'production';
    }

    public function isApproved(): bool
    {
        return in_array($this->status, ['approved', 'production'], true);
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    /**
     * Returns true when the provider is active, approved/production, and
     * the circuit breaker is not open.
     */
    public function isRoutable(): bool
    {
        if (! $this->active || ! $this->isApproved()) {
            return false;
        }

        if ($this->circuit_open) {
            // Auto-reset if the open window has expired
            if ($this->circuit_open_until && now()->isAfter($this->circuit_open_until)) {
                $this->update([
                    'circuit_open'         => false,
                    'circuit_open_until'   => null,
                    'consecutive_failures' => 0,
                ]);

                return true;
            }

            return false;
        }

        return true;
    }

    /**
     * Record a provider failure. Trips the circuit breaker when the threshold
     * is exceeded.
     */
    public function recordFailure(): void
    {
        $threshold    = (int) config('providers.circuit_breaker.failure_threshold', 5);
        $openSeconds  = (int) config('providers.circuit_breaker.open_seconds', 60);
        $newCount     = $this->consecutive_failures + 1;

        $update = ['consecutive_failures' => $newCount];

        if ($newCount >= $threshold) {
            $update['circuit_open']       = true;
            $update['circuit_open_until'] = now()->addSeconds($openSeconds);
        }

        $this->update($update);
    }

    /**
     * Record a provider success — resets the failure counter.
     */
    public function recordSuccess(): void
    {
        if ($this->consecutive_failures > 0 || $this->circuit_open) {
            $this->update([
                'consecutive_failures' => 0,
                'circuit_open'         => false,
                'circuit_open_until'   => null,
            ]);
        }
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopeRoutable($query)
    {
        return $query->where('active', true)
            ->whereIn('status', ['approved', 'production'])
            ->where(function ($q) {
                $q->where('circuit_open', false)
                  ->orWhere(function ($q2) {
                      // Circuit was open but the window has expired — treat as closed
                      $q2->where('circuit_open', true)
                         ->where('circuit_open_until', '<=', now());
                  });
            });
    }
}
