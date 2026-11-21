<?php

namespace App\Domain\Ledger\Exceptions;

/** No open accounting period contains the booking time (fail closed). */
class NoOpenPeriodException extends LedgerException
{
}
