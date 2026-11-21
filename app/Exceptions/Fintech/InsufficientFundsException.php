<?php

namespace App\Exceptions\Fintech;

/**
 * Thrown when a hold reservation is requested for more than the
 * wallet's available (unreserved) balance.
 *
 * Available = Total − Reserved
 * Reserved  = SUM of active hold amounts for the wallet+asset pair.
 *
 * This exception is non-retryable: the caller must either reduce the
 * requested amount or wait for existing holds to be settled/released.
 */
class InsufficientFundsException extends \RuntimeException
{
    public function __construct(
        string $message = 'Insufficient available funds. The requested amount exceeds the unreserved wallet balance.',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
