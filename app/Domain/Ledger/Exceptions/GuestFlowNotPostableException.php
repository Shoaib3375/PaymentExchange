<?php

namespace App\Domain\Ledger\Exceptions;

/** Guest Exchange flows are protected and are never posted to the ledger (INV-GUEST-1). */
class GuestFlowNotPostableException extends LedgerException
{
}
