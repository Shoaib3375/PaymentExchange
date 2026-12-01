<?php

namespace App\Services\Providers;

use App\Models\LiquidityProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ProviderHealthService — circuit-breaker state machine for provider health.
 *
 * FE-M06: Section 4 — Provider Health Service.
 *
 * State machine:
 *   HEALTHY → (failure × degraded_threshold) → DEGRADED
 *   DEGRADED → (failure × failure_threshold) → CIRCUIT-OPEN
 *   CIRCUIT-OPEN → (after open_seconds) → HALF-OPEN (single probe)
 *   HALF-OPEN → probe success → HEALTHY
 *   HALF-OPEN → probe fail → CIRCUIT-OPEN
 *   Any success → HEALTHY (reset consecutive_failures to 0)
 *
 * Storage: liquidity_providers table (durable) + Redis cache (fast reads, 10s TTL).
 *
 * Business-error 4xx responses (ProviderFatalException for bad requests) are NOT
 * counted as health failures — they represent bad input, not provider degradation.
 *
 * Usage:
 *   $health = app(ProviderHealthService::class);
 *   $health->isHealthy('changenow');    // true when HEALTHY or DEGRADED
 *   $health->markFailure('changenow');  // increments consecutive_failures
 *   $health->markSuccess('changenow');  // resets to HEALTHY
 */
class ProviderHealthService
{
    private const CACHE_KEY_PREFIX  = 'provider_health:';
    private const CACHE_TTL_SECONDS = 10;

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Whether a provider is healthy enough to route new requests to.
     *
     * Returns false when circuit is OPEN (and the half-open probe window has not elapsed).
     * Returns true for HEALTHY, DEGRADED, and HALF-OPEN (probe allowed).
     *
     * @param  string  $providerIdentifier  Matches liquidity_providers.identifier
     */
    public function isHealthy(string $providerIdentifier): bool
    {
        $provider = $this->findProvider($providerIdentifier);

        if (! $provider) {
            return false;
        }

        return $provider->isRoutable();
    }

    /**
     * Record a provider failure.
     *
     * Atomically increments consecutive_failures using a PostgreSQL UPDATE with
     * arithmetic expression to prevent race conditions between concurrent workers.
     *
     * Business-error 4xx (ProviderFatalException) callers must NOT call this method.
     * Only network errors, 5xx responses, and timeouts count as health failures.
     *
     * @param  string  $providerIdentifier
     */
    public function markFailure(string $providerIdentifier): void
    {
        $provider = $this->findProvider($providerIdentifier);

        if (! $provider) {
            Log::warning("ProviderHealthService: provider '{$providerIdentifier}' not found in DB");
            return;
        }

        $threshold       = (int) config('providers.circuit_breaker.failure_threshold', 5);
        $degradedThreshold = (int) config('providers.circuit_breaker.degraded_threshold', 2);
        $openSeconds     = (int) config('providers.circuit_breaker.open_seconds', 60);

        // Atomic increment via raw DB expression (prevents read-modify-write race)
        DB::table('liquidity_providers')
            ->where('id', $provider->id)
            ->update([
                'consecutive_failures' => DB::raw('consecutive_failures + 1'),
                'updated_at'           => now(),
            ]);

        // Reload after atomic increment to get the current value
        $provider->refresh();
        $newCount = $provider->consecutive_failures;

        $update = [];

        if ($newCount >= $degradedThreshold && ! $provider->degraded) {
            $update['degraded'] = true;
        }

        if ($newCount >= $threshold && ! $provider->circuit_open) {
            $update['circuit_open']       = true;
            $update['circuit_open_until'] = now()->addSeconds($openSeconds);

            Log::critical('provider.circuit_opened', [
                'provider'      => $providerIdentifier,
                'failure_count' => $newCount,
                'open_until'    => now()->addSeconds($openSeconds)->toIso8601String(),
            ]);

            if (app()->bound(\App\Services\OperatorAlert::class)) {
                app(\App\Services\OperatorAlert::class)->critical('provider.circuit_opened', [
                    'provider'      => $providerIdentifier,
                    'failure_count' => $newCount,
                    'open_seconds'  => $openSeconds,
                    'fingerprint'   => "circuit_opened:{$providerIdentifier}",
                ]);
            }
        }

        if (! empty($update)) {
            $provider->update($update);
        }

        $this->invalidateCache($providerIdentifier);
    }

    /**
     * Record a provider success.
     *
     * Resets consecutive_failures to 0, clears circuit_open and degraded flags.
     *
     * @param  string  $providerIdentifier
     */
    public function markSuccess(string $providerIdentifier): void
    {
        $provider = $this->findProvider($providerIdentifier);

        if (! $provider) {
            return;
        }

        $hadOpenCircuit = $provider->circuit_open || $provider->degraded || $provider->consecutive_failures > 0;

        if (! $hadOpenCircuit) {
            return; // No state change needed
        }

        $wasOpen = $provider->circuit_open;

        $provider->update([
            'consecutive_failures' => 0,
            'circuit_open'         => false,
            'circuit_open_until'   => null,
            'degraded'             => false,
        ]);

        if ($wasOpen && app()->bound(\App\Services\OperatorAlert::class)) {
            app(\App\Services\OperatorAlert::class)->resolved('provider.circuit_recovered', [
                'provider'    => $providerIdentifier,
                'fingerprint' => "circuit_opened:{$providerIdentifier}",
            ]);
        }

        $this->invalidateCache($providerIdentifier);
    }

    /**
     * Get the current health state string for a provider.
     *
     * @return string  'healthy' | 'degraded' | 'circuit_open' | 'half_open' | 'unknown'
     */
    public function getState(string $providerIdentifier): string
    {
        $provider = $this->findProvider($providerIdentifier);

        if (! $provider) {
            return 'unknown';
        }

        if ($provider->circuit_open) {
            // Check if we are past the open window (half-open)
            if ($provider->circuit_open_until && now()->isAfter($provider->circuit_open_until)) {
                return 'half_open';
            }
            return 'circuit_open';
        }

        if ($provider->degraded) {
            return 'degraded';
        }

        return 'healthy';
    }

    /**
     * Sweep expired circuit-open providers to half-open state.
     *
     * Called by SyncProviderStatuses scheduled job to advance state machines
     * without waiting for an incoming request.
     */
    public function sweep(): void
    {
        $expired = LiquidityProvider::where('circuit_open', true)
            ->where('circuit_open_until', '<=', now())
            ->get();

        foreach ($expired as $provider) {
            Log::info('ProviderHealthService: circuit expired — moving to half-open', [
                'provider' => $provider->identifier,
            ]);

            $this->invalidateCache($provider->identifier);
        }
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Find a provider record, using a short Redis cache to avoid a DB hit on
     * every request (critical path: called on every quote and execution).
     */
    private function findProvider(string $identifier): ?LiquidityProvider
    {
        $cacheKey = self::CACHE_KEY_PREFIX . $identifier;

        $cached = Cache::get($cacheKey);

        if ($cached !== null) {
            // Reconstruct a persistent model from cached attributes.
            // Set exists = true so update()/refresh() work correctly.
            $model = new LiquidityProvider();
            $model->exists = true;
            $model->forceFill($cached);
            return $model;
        }

        $provider = LiquidityProvider::where('identifier', $identifier)->first();

        if ($provider) {
            Cache::put($cacheKey, $provider->toArray(), self::CACHE_TTL_SECONDS);
        }

        return $provider;
    }

    /**
     * Invalidate the health cache for a provider after a state change.
     */
    private function invalidateCache(string $identifier): void
    {
        Cache::forget(self::CACHE_KEY_PREFIX . $identifier);
    }
}
