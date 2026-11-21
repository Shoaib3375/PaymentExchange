<?php

namespace App\Domain\Ledger\Exceptions;

/** Static journal validation failed (shape, kind, actor, approver, reason, value date). */
class InvalidJournalException extends LedgerException
{
}
