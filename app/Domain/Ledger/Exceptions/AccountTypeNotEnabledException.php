<?php

namespace App\Domain\Ledger\Exceptions;

/** The account type is unknown, PROPOSED or disabled. Raised so PROPOSED defaults stay inert. */
class AccountTypeNotEnabledException extends LedgerException
{
}
