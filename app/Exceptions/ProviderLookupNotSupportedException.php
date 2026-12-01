<?php

namespace App\Exceptions;

/**
 * Thrown when a provider adapter does not support findExecutionByClientReference().
 *
 * Callers (ReconcileProviderExecution) catch this to trigger the
 * human-resolution path instead of an automatic lookup.
 */
class ProviderLookupNotSupportedException extends ProviderException
{
    public function __construct(string $providerIdentifier)
    {
        parent::__construct(
            "Provider '{$providerIdentifier}' does not support client reference lookup.",
            $providerIdentifier,
        );
    }
}
