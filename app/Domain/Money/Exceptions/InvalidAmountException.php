<?php

namespace App\Domain\Money\Exceptions;

/**
 * Raised for a malformed, non-canonical or over-precise decimal string, and for
 * any non-string input (floats are never accepted).
 */
class InvalidAmountException extends MoneyException
{
}
