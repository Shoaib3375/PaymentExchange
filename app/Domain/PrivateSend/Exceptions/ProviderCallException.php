<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Exceptions;

use App\Domain\PrivateSend\Enums\ProviderErrorKind;

/**
 * A classified provider failure. The message is generic and scrubbed: never a raw provider body.
 */
final class ProviderCallException extends PrivateSendException
{
    public function __construct(
        public readonly ProviderErrorKind $kind,
        public readonly ?int $providerHttpStatus = null,
        public readonly ?int $retryAfterSeconds = null,
        string $message = 'The provider call failed.',
    ) {
        parent::__construct('PRIVATE_SEND_PROVIDER_ERROR', $message, 502);
    }
}
