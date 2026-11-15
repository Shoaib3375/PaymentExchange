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
        'degraded',
        'consecutive_failures',
        'active',
        'notes',
        'logo_url',
        'logo_svg',
        'website_url',
        'sort_order',
        'is_partner_featured',
        'founded_year',
        'headquarters',
        'avg_speed_minutes',
        'on_time_rate',
        'kyc_policy_summary',
        'no_kyc_limit_usd',
        'restricted_countries',
        'supported_rate_types',
    ];

    protected function casts(): array
    {
        return [
            'max_unsettled_exposure' => 'decimal:2',
            'max_daily_volume'       => 'decimal:2',
            'circuit_open'           => 'boolean',
            'circuit_open_until'     => 'datetime',
            'degraded'               => 'boolean',
            'consecutive_failures'   => 'integer',
            'active'                 => 'boolean',
            'sort_order'             => 'integer',
            'is_partner_featured'    => 'boolean',
            'founded_year'           => 'integer',
            'avg_speed_minutes'      => 'integer',
            'on_time_rate'           => 'decimal:2',
            'no_kyc_limit_usd'       => 'decimal:2',
            'restricted_countries'   => 'array',
            'supported_rate_types'   => 'array',
        ];
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function reviews(): HasMany
    {
        return $this->hasMany(ProviderReview::class, 'liquidity_provider_id');
    }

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
     * True when the provider has degraded performance but is still routing.
     * Failures >= floor(threshold/2) but < threshold.
     */
    public function isDegraded(): bool
    {
        return (bool) $this->degraded;
    }

    /**
     * True when the provider should be polled for EXISTING transaction status.
     * Degraded AND circuit-open providers must still be monitored —
     * customer funds are in flight and we must track them.
     *
     * This is the M15 spec requirement: "circuit breaker must not stop
     * monitoring existing customer transactions."
     */
    public function isMonitorable(): bool
    {
        return $this->active && $this->isApproved();
        // Note: deliberately does NOT check circuit_open or degraded.
        // Monitoring continues regardless of circuit state.
    }

    /**
     * Returns true when the provider is active, approved/production, and
     * the circuit breaker is not open.
     * Degraded providers ARE routable (with lower priority).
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
                    'degraded'             => false,
                    'consecutive_failures' => 0,
                ]);

                return true;
            }

            return false;
        }

        return true;
    }

    /**
     * Record a provider failure.
     * - At floor(threshold/2) failures: mark degraded (half-open).
     * - At threshold failures: trip the circuit open.
     */
    public function recordFailure(): void
    {
        $threshold    = (int) config('providers.circuit_breaker.failure_threshold', 5);
        $openSeconds  = (int) config('providers.circuit_breaker.open_seconds', 60);
        $newCount     = $this->consecutive_failures + 1;
        $halfThreshold = (int) floor($threshold / 2);

        $update = ['consecutive_failures' => $newCount];

        // Half-threshold: enter degraded state
        if ($newCount >= $halfThreshold && ! $this->degraded) {
            $update['degraded'] = true;
        }

        // Full threshold: open the circuit
        if ($newCount >= $threshold) {
            $update['circuit_open']       = true;
            $update['circuit_open_until'] = now()->addSeconds($openSeconds);

            // Fire operator alert — this is a service-impacting event
            \Illuminate\Support\Facades\Log::critical('provider.circuit_opened', [
                'provider'      => $this->identifier,
                'failure_count' => $newCount,
                'open_until'    => now()->addSeconds($openSeconds)->toIso8601String(),
            ]);

            // Also alert via OperatorAlert (Slack + Sentry) if bound
            if (app()->bound(\App\Services\OperatorAlert::class)) {
                app(\App\Services\OperatorAlert::class)->critical('provider.circuit_opened', [
                    'provider'      => $this->identifier,
                    'failure_count' => $newCount,
                    'open_seconds'  => $openSeconds,
                    'fingerprint'   => "circuit_opened:{$this->identifier}",
                ]);
            }
        }

        $this->update($update);
    }

    /**
     * Record a provider success — resets the failure counter and clears degraded.
     */
    public function recordSuccess(): void
    {
        if ($this->consecutive_failures > 0 || $this->circuit_open || $this->degraded) {
            $wasOpen = $this->circuit_open;

            $this->update([
                'consecutive_failures' => 0,
                'circuit_open'         => false,
                'circuit_open_until'   => null,
                'degraded'             => false,
            ]);

            // Alert when recovering from a full circuit-open (not just degraded)
            if ($wasOpen && app()->bound(\App\Services\OperatorAlert::class)) {
                app(\App\Services\OperatorAlert::class)->resolved('provider.circuit_recovered', [
                    'provider'    => $this->identifier,
                    'fingerprint' => "circuit_opened:{$this->identifier}",
                ]);
            }
        }
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopeRoutable($query)
    {
        // Auto-reset any providers whose circuit window has expired before
        // running the query, so stale circuit_open=true rows don't block routing.
        static::where('circuit_open', true)
            ->where('circuit_open_until', '<=', now())
            ->update([
                'circuit_open'         => false,
                'circuit_open_until'   => null,
                'degraded'             => false,
                'consecutive_failures' => 0,
            ]);

        return $query->where('active', true)
            ->whereIn('status', ['approved', 'production'])
            ->where('circuit_open', false);
    }
}
