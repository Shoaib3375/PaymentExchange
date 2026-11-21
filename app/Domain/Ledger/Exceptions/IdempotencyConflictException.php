<?php

namespace App\Domain\Ledger\Exceptions;

/** The idempotency key was already used with different journal content. */
class IdempotencyConflictException extends LedgerException
{
}
