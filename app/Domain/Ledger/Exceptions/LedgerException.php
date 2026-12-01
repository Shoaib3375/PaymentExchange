<?php

namespace App\Domain\Ledger\Exceptions;

use RuntimeException;

/** Base class for every ledger rule violation. Subclasses name the rule, so tests assert rules. */
class LedgerException extends RuntimeException
{
}
