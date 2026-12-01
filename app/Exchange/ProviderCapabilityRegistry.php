<?php

namespace App\Exchange;

/**
 * ProviderCapabilityRegistry — FE-M06 capability flag reader.
 *
 * Reads provider capability flags from config/providers.php under a
 * 'capabilities' sub-key per provider. No new DB table; config is
 * code-deployed and version-controlled.
 *
 * All capabilities default to false (most restrictive). Environment
 * variables allow per-environment overrides once a provider's API
 * documentation confirms support.
 *
 * Usage:
 *   app(ProviderCapabilityRegistry::class)->supports('changenow', 'lookup_by_client_reference')
 */
class ProviderCapabilityRegistry
{
    /**
     * Check whether a provider supports a named capability.
     *
     * @param  string  $providerIdentifier  Matches liquidity_providers.identifier
     * @param  string  $capability          Capability key (e.g. 'lookup_by_client_reference')
     */
    public function supports(string $providerIdentifier, string $capability): bool
    {
        return (bool) config("providers.{$providerIdentifier}.capabilities.{$capability}", false);
    }

    /**
     * Check whether a provider supports client reference lookup.
     * Used by ReconcileProviderExecution before attempting a lookup.
     */
    public function supportsClientReferenceLookup(string $providerIdentifier): bool
    {
        return $this->supports($providerIdentifier, 'lookup_by_client_reference');
    }

    /**
     * Check whether webhooks are enabled for this provider.
     */
    public function webhooksEnabled(string $providerIdentifier): bool
    {
        return $this->supports($providerIdentifier, 'webhooks_enabled');
    }

    /**
     * Check whether the provider supports fixed-rate quotes.
     */
    public function supportsFixedRate(string $providerIdentifier): bool
    {
        return $this->supports($providerIdentifier, 'fixed_rate_supported');
    }

    /**
     * Return all capabilities for a provider as a boolean map.
     *
     * @return array<string, bool>
     */
    public function getAll(string $providerIdentifier): array
    {
        $capabilities = config("providers.{$providerIdentifier}.capabilities", []);

        return array_map(fn ($v) => (bool) $v, $capabilities);
    }
}
