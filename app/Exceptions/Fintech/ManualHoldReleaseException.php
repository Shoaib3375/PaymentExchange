<?php

declare(strict_types=1);

namespace App\Exceptions\Fintech;

use DomainException;

/** A manual hold release request or execution was refused. Carries a stable error code. */
final class ManualHoldReleaseException extends DomainException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
