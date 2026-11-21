<?php

namespace App\Domain\Ledger\Exceptions;

/** The posting would drive a non-negative account below zero. */
class InsufficientBalanceException extends LedgerException
{
}
