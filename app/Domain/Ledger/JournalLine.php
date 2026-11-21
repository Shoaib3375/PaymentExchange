<?php

namespace App\Domain\Ledger;

use App\Domain\Ledger\Exceptions\InvalidJournalException;
use App\Domain\Money\Money;

/** One debit or credit line of a journal draft. Immutable. */
final class JournalLine
{
    public readonly Dimensions $dimensions;

    public function __construct(
        public readonly int $accountId,
        public readonly Money $amount,
        public readonly string $side,
        ?Dimensions $dimensions = null,
        public readonly ?string $description = null,
    ) {
        if (! in_array($side, ['D', 'C'], true)) {
            throw new InvalidJournalException('Line side must be D or C.');
        }
        if ($accountId <= 0) {
            throw new InvalidJournalException('Line account id must be positive.');
        }
        $this->dimensions = $dimensions ?? new Dimensions();
    }
}