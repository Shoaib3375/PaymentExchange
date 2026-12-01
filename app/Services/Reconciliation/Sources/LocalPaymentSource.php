<?php

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;

/**
 * FE-M08 — LocalPaymentSource (stub).
 *
 * Future: fetch BDT/MFS (bKash, Nagad) payment records from the M13 MFS
 * adapter to reconcile local payment rails against internal records.
 *
 * Blocked by: M13 MFS adapter milestone.
 *
 * @todo Implement when M13 MFS adapter is delivered.
 */
final class LocalPaymentSource implements ReconciliationSourceInterface
{
    private const SOURCE_NAME = 'local_payment';

    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    /**
     * @return ReconciliationRecord[]
     */
    public function fetch(DateRange $range, array $filters = []): array
    {
        // TODO: Implement when M13 MFS adapter is delivered.
        // Will query MFS payment records (bKash, Nagad) for the date range.
        return [];
    }
}
