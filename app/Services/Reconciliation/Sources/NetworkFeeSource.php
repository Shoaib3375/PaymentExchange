<?php

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;

/**
 * FE-M08 — NetworkFeeSource (stub).
 *
 * Future: read network fees from blockchain_payouts (once a network_fee column
 * is added in M12 treasury) to reconcile on-chain gas/network fees against
 * fee_revenue and network_fee_expense ledger accounts.
 *
 * Blocked by: M12 treasury milestone (network_fee column on blockchain_payouts).
 *
 * @todo Implement when M12 treasury adds network_fee to blockchain_payouts.
 */
final class NetworkFeeSource implements ReconciliationSourceInterface
{
    private const SOURCE_NAME = 'network_fee';

    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    /**
     * @return ReconciliationRecord[]
     */
    public function fetch(DateRange $range, array $filters = []): array
    {
        // TODO: Implement when M12 treasury adds network_fee to blockchain_payouts.
        // Will query blockchain_payouts.network_fee for the date range,
        // mapping to ReconciliationRecord[] with direction DR (expense).
        return [];
    }
}
