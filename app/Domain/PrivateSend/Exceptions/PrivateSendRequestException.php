<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Exceptions;

/**
 * A client-facing refusal with a stable code. $details is merged into the error body and must hold no address,
 * key or provider body (for example the fee block of PRIVATE_SEND_FEE_TOO_HIGH).
 */
final class PrivateSendRequestException extends PrivateSendException
{
    /** @param array<string, mixed> $details */
    public function __construct(string $errorCode, string $message, int $httpStatus = 422, public readonly array $details = [])
    {
        parent::__construct($errorCode, $message, $httpStatus);
    }
}
