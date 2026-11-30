<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by ProviderExecutionGuard when an execution's outcome is ambiguous
 * (intent_state = 'unknown') and auto-retry or failover would be unsafe.
 *
 * Catching this exception signals the caller to dispatch ReconcileProviderExecution
 * and halt further attempts on this order until reconciliation completes.
 */
class ProviderExecutionAmbiguousException extends RuntimeException
{
    public function __construct(
        private readonly string $providerIdentifier,
        private readonly string $clientReference,
        private readonly string $reason = 'unknown_outcome',
    ) {
        parent::__construct(
            "Provider '{$providerIdentifier}' execution for client reference '{$clientReference}' "
            . "has an ambiguous outcome ({$reason}). Reconcile before retrying.",
        );
    }

    public function getProviderIdentifier(): string
    {
        return $this->providerIdentifier;
    }

    public function getClientReference(): string
    {
        return $this->clientReference;
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
