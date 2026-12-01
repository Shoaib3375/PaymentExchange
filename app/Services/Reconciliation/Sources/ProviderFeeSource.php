<?php

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;

/**
 * FE-M08 — ProviderFeeSource (stub).
 *
 * Future: extract provider fee lines from provider_responses (or a future
 * dedicated fee table) to reconcile charged fees against expected fee schedules.
 *
 * Blocked by: M12 treasury milestone. The fee extraction logic requires a
 * structured fee parsing layer on top of provider_responses that M12 will add.
 *
 * @todo Implement when M12 treasury delivers fee-line extraction from provider_responses.
 */
final class ProviderFeeSource implements ReconciliationSourceInterface
{
    private const SOURCE_NAME = 'provider_fee';

    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    /**
     * @return ReconciliationRecord[]
     */
    public function fetch(DateRange $range, array $filters = []): array
    {
        // TODO: Implement when M12 treasury delivers fee-line extraction.
        // Will query provider_responses for fee-related operations and extract
        // fee amounts, mapping to ReconciliationRecord[] with direction DR.
        return [];
    }
}
