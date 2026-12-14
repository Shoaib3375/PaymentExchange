<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Exceptions;

final class QuoteAlreadyUsedException extends PrivateSendException
{
    public function __construct(string $message = 'This quote has already been used.')
    {
        parent::__construct('PRIVATE_SEND_QUOTE_ALREADY_USED', $message, 409);
    }
}
