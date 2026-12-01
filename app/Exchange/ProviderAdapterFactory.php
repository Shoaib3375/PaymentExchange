<?php

namespace App\Exchange;

use App\Contracts\LiquidityProviderInterface;
use App\Exchange\Providers\SandboxProvider;
use App\Models\LiquidityProvider;
use InvalidArgumentException;

/**
 * Resolves the correct LiquidityProviderInterface adapter for a given
 * LiquidityProvider model (or by identifier string).
 *
 * To register a new provider adapter:
 *   1. Create a class that implements LiquidityProviderInterface.
 *   2. Add its identifier → class mapping to ADAPTERS below.
 *   3. Add its config block to config/providers.php.
 *   4. Create a row in the liquidity_providers table.
 *
 * Rules (08_liquidity_provider.md):
 *   - Never add a provider to ADAPTERS that has not been onboarded
 *     (legal, contract, credentials, settlement test).
 *   - Never hard-code credentials here; they come from config/providers.php
 *     which reads from the .env / secret manager.
 */
class ProviderAdapterFactory
{
    /** Maps provider identifier → adapter class. */
    private const ADAPTERS = [
        SandboxProvider::IDENTIFIER                                      => SandboxProvider::class,
        \App\Exchange\Providers\ChangeNowProvider::IDENTIFIER            => \App\Exchange\Providers\ChangeNowProvider::class,
        \App\Exchange\Providers\ChangellyProvider::IDENTIFIER            => \App\Exchange\Providers\ChangellyProvider::class,
        \App\Exchange\Providers\SimpleSwapProvider::IDENTIFIER           => \App\Exchange\Providers\SimpleSwapProvider::class,
        \App\Exchange\Providers\FixedFloatProvider::IDENTIFIER           => \App\Exchange\Providers\FixedFloatProvider::class,
    ];

    /**
     * Resolve an adapter by identifier string.
     *
     * FE-M06: Refuse the sandbox adapter when APP_ENV is production.
     *
     * @throws InvalidArgumentException when identifier is unknown or sandbox in production.
     */
    public function make(string $identifier): LiquidityProviderInterface
    {
        if (! array_key_exists($identifier, self::ADAPTERS)) {
            throw new InvalidArgumentException(
                "No adapter registered for provider identifier '{$identifier}'."
            );
        }

        // FE-M06 safety gate: sandbox must never be used in production.
        if ($identifier === SandboxProvider::IDENTIFIER && app()->environment('production')) {
            throw new InvalidArgumentException(
                "SandboxProvider cannot be used in production. " .
                "Set PROVIDER_SANDBOX_ENABLED=false and remove the sandbox from routing."
            );
        }

        $class = self::ADAPTERS[$identifier];

        // Resolve from the container so adapters can declare constructor
        // dependencies (e.g. an HTTP client).
        return app($class);
    }

    /**
     * Resolve an adapter from a LiquidityProvider model.
     *
     * @throws InvalidArgumentException when the provider is not in production/approved status.
     */
    public function makeForProvider(LiquidityProvider $provider): LiquidityProviderInterface
    {
        if (! in_array($provider->status, ['approved', 'production'], true)) {
            throw new InvalidArgumentException(
                "Provider '{$provider->identifier}' is not in an approved status (current: {$provider->status})."
            );
        }

        return $this->make($provider->identifier);
    }

    /**
     * Return all adapter identifiers that are currently registered.
     *
     * @return string[]
     */
    public function registeredIdentifiers(): array
    {
        return array_keys(self::ADAPTERS);
    }
}
