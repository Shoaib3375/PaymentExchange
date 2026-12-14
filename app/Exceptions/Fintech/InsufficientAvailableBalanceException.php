<?php

declare(strict_types=1);

namespace App\Exceptions\Fintech;

use InvalidArgumentException;

/**
 * Phase 2B-2 (O2): a wallet debit would spend funds reserved by active wallet holds.
 *
 * Extends InvalidArgumentException so every existing `catch (InvalidArgumentException)` around a
 * wallet debit keeps answering 422 with its current shape and rolls the transaction back.
 * Carries decimal strings only (no user data).
 */
final class InsufficientAvailableBalanceException extends InvalidArgumentException
{
    public const CODE = 'INSUFFICIENT_AVAILABLE_BALANCE';

    public const MESSAGE = 'Insufficient available balance: part of the balance is reserved by pending operations.';

    public function __construct(
        public readonly string $total,
        public readonly string $reserved,
        public readonly string $available,
        public readonly string $requested,
    ) {
        parent::__construct(self::MESSAGE);
    }
}
