<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Exceptions;

final class InvalidTransitionException extends PrivateSendException
{
    public function __construct(string $message = 'This state change is not allowed.')
    {
        parent::__construct('PRIVATE_SEND_INVALID_TRANSITION', $message, 409);
    }
}
