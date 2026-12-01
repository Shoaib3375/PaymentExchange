<?php

namespace App\Domain\Money\Exceptions;

/**
 * Raised when two amounts of different canonical assets are combined or compared
 * (INV-ASSET-2).
 */
class AssetMismatchException extends MoneyException
{
}
