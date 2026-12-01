<?php

namespace App\Domain\Ledger\Exceptions;

/** The ledger is disabled (fintech.ledger.enabled is false). */
class LedgerDisabledException extends LedgerException
{
}
