<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Exceptions;

final class CreateOutcomeUnknownException extends PrivateSendException
{
    public function __construct(string $message = 'We could not confirm the transfer. Do not send funds.')
    {
        parent::__construct('PRIVATE_SEND_CREATE_UNKNOWN', $message, 202);
    }
}
