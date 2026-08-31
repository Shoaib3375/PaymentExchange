<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a provider returns a recoverable error.
 * The operation may be retried (with idempotency key protection).
 */
class ProviderException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $providerIdentifier,
        private readonly ?array $providerResponse = null,
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getProviderIdentifier(): string
    {
        return $this->providerIdentifier;
    }

    public function getProviderResponse(): ?array
    {
        return $this->providerResponse;
    }
}
