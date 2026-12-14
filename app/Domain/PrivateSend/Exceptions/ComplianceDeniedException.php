<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Exceptions;

final class ComplianceDeniedException extends PrivateSendException
{
    public function __construct(string $message = 'This transfer cannot be processed right now.')
    {
        parent::__construct('PRIVATE_SEND_COMPLIANCE_HOLD', $message, 403);
    }
}
