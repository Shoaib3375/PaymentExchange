<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

/**
 * Thrown when a LARGE_WITHDRAWAL approval request is submitted with missing or
 * inconsistent withdrawal binding fields (withdrawal_id, user_id, amount).
 */
final class ApprovalBindingException extends DomainException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
