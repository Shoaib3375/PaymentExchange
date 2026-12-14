<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Exceptions;

final class QuoteExpiredException extends PrivateSendException
{
    public function __construct(string $message = 'This quote has expired. Request a new quote.')
    {
        parent::__construct('PRIVATE_SEND_QUOTE_EXPIRED', $message, 410);
    }
}
