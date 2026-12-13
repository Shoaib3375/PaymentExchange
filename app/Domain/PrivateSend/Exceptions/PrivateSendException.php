<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Exceptions;

use RuntimeException;

/**
 * Base for every Private Send failure. $errorCode is a stable string for API clients.
 * Messages must be generic and scrubbed: never put an address, key or provider body in a message.
 */
class PrivateSendException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
    ) {
        parent::__construct($message);
    }
}
