<?php

namespace App\Exceptions\Fintech;

/**
 * Thrown when a hold operation targets a Guest Exchange reference.
 *
 * Guest Exchange is a PROTECTED MODULE. Its limitations are intentionally
 * determined by provider capabilities. The hold system must never intercept,
 * modify, or add encumbrances to Guest Exchange operations.
 *
 * Any code path that would create a hold for reference_type = 'guest_exchange'
 * must throw this exception instead of proceeding.
 *
 * See: FINTECH_ARCHITECTURE.md §PROTECTED MODULE: GUEST EXCHANGE
 */
class GuestExchangeHoldException extends \LogicException
{
    public function __construct(
        string $message = 'Wallet holds must not be applied to Guest Exchange operations. Guest Exchange is a protected module.',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
