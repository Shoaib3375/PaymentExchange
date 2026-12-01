<?php

namespace App\Exceptions\Fintech;

/**
 * Thrown when a hold operation is attempted while
 * config('fintech.wallet.holds_enabled') is false.
 *
 * This is a shadow-only guard (FE-M04). No hold is placed or modified
 * until the feature flag is explicitly enabled by the project owner.
 */
class HoldsDisabledException extends \RuntimeException
{
    public function __construct(
        string $message = 'Wallet holds are disabled. Enable fintech.wallet.holds_enabled to use this feature.',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
