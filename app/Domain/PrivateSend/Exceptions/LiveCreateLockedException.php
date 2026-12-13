<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Exceptions;

/** The live-create lock refused a create before any HTTP request was built. */
final class LiveCreateLockedException extends PrivateSendException
{
    /** @param list<string> $reasons stable keys of the failed conditions, safe to log */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct('PRIVATE_SEND_LIVE_CREATE_LOCKED', 'Live transfer creation is locked.', 503);
    }
}
