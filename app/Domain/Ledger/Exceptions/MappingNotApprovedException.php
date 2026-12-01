<?php

namespace App\Domain\Ledger\Exceptions;

/** No APPROVED and enabled posting-rule mapping exists for the event and leg role. */
class MappingNotApprovedException extends LedgerException
{
}
