<?php

namespace App\Domain\Ledger\Exceptions;

/** Invalid accounting period definition (range, overlap, duplicate code). */
class PeriodException extends LedgerException
{
}
