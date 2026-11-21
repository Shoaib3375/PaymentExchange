<?php

namespace App\Domain\Ledger\Exceptions;

/** AGIO and AI actors are non-authoritative and may never post (INV-AGIO-1). */
class NonAuthoritativeActorException extends LedgerException
{
}
