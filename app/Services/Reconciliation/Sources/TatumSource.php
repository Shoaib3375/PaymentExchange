<?php

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;

/**
 * FE-M08 — TatumSource (stub).
 *
 * Future: query Tatum API for confirmed on-chain transactions to cross-check
 * blockchain_deposits and blockchain_payouts against an independent chain
 * query.
 *
 * Blocked by: Q8 (on-chain verification decision) and M06 on-chain verification
 * milestone. When unblocked, this source will call TatumBlockchainScanner and
 * normalise results to ReconciliationRecord[].
 *
 * @todo Implement when Q8 / M06 on-chain verification is resolved.
 */
final class TatumSource implements ReconciliationSourceInterface
{
    private const SOURCE_NAME = 'tatum';

    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    /**
     * @return ReconciliationRecord[]
     */
    public function fetch(DateRange $range, array $filters = []): array
    {
        // TODO: Implement when Q8 / M06 on-chain verification is resolved.
        // Will query TatumBlockchainScanner for confirmed transactions in the range.
        return [];
    }
}
