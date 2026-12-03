<?php

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;

/**
 * FE-M08 — BankSettlementSource (stub).
 *
 * Future: read imported bank statement lines from external_statement_lines
 * (source = 'bank') to reconcile bank settlements against internal treasury
 * records.
 *
 * Blocked by: M12 treasury milestone and external_statements import pipeline.
 *
 * @todo Implement when M12 treasury / external_statements import is delivered.
 */
final class BankSettlementSource implements ReconciliationSourceInterface
{
    private const SOURCE_NAME = 'bank_settlement';

    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    /**
     * @return ReconciliationRecord[]
     */
    public function fetch(DateRange $range, array $filters = []): array
    {
        // TODO: Implement when M12 treasury / external_statement_lines import is delivered.
        // Will query external_statement_lines where source = 'bank' and
        // transaction_date in range, mapping to ReconciliationRecord[].
        return [];
    }
}
