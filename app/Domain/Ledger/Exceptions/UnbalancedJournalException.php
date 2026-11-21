<?php

namespace App\Domain\Ledger\Exceptions;

/** Debits differ from credits for at least one asset, or an asset group has no debit/credit. */
class UnbalancedJournalException extends LedgerException
{
}
