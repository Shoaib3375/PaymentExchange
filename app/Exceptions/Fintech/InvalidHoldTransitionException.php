<?php

namespace App\Exceptions\Fintech;

/**
 * Thrown when a hold state transition is not permitted by the
 * FE-M04 state machine.
 *
 * Valid transitions:
 *   PENDING / RESERVED         → PARTIALLY_SETTLED (partial settle)
 *   PENDING / RESERVED         → SETTLED           (full settle)
 *   PENDING / RESERVED         → RELEASED          (full release)
 *   PARTIALLY_SETTLED          → PARTIALLY_SETTLED (further partial settle)
 *   PARTIALLY_SETTLED          → SETTLED           (settle remainder)
 *   PARTIALLY_SETTLED          → RELEASED          (release remainder)
 *   PENDING / RESERVED         → EXPIRED            (expiry job)
 *   PARTIALLY_SETTLED          → EXPIRED            (expiry job)
 *
 * Terminal states (SETTLED, RELEASED, EXPIRED, DISPUTED) accept no further
 * transitions. Attempting to modify a terminal hold raises this exception.
 */
class InvalidHoldTransitionException extends \LogicException
{
    public function __construct(
        string $message = 'The requested hold state transition is not permitted.',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
