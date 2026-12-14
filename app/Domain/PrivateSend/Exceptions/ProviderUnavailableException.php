<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Exceptions;

final class ProviderUnavailableException extends PrivateSendException
{
    public function __construct(string $message = 'The provider is unavailable. Try again later.')
    {
        parent::__construct('PRIVATE_SEND_PROVIDER_UNAVAILABLE', $message, 503);
    }
}
