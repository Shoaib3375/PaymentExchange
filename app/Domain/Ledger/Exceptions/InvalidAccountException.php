<?php

namespace App\Domain\Ledger\Exceptions;

/** An account request or a line/account dimension combination violates chart-of-accounts rules. */
class InvalidAccountException extends LedgerException
{
}
