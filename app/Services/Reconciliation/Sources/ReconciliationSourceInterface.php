<?php

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;

/**
 * FE-M08 — ReconciliationSourceInterface.
 *
 * All reconciliation data sources implement this interface. Each source
 * maps one database table (or external API) to an array of normalized
 * ReconciliationRecord objects for a given time range.
 *
 * Contract:
 *   - fetch() MUST return an array of ReconciliationRecord.
 *   - On any error (DB exception, timeout, etc.) the implementation MUST
 *     log the error and return [] — it must never propagate exceptions.
 *   - No PII in returned records (no email, name, phone, raw payloads).
 *   - No secrets in returned records.
 *   - All amounts MUST be decimal strings — no floats.
 */
interface ReconciliationSourceInterface
{
    /**
     * Return the unique name of this source.
     *
     * Used as the 'source' field in ReconciliationRecord and as the
     * key in SourceRegistry.
     */
    public function getName(): string;

    /**
     * Fetch reconciliation records for the given time range.
     *
     * @param  DateRange  $range    Half-open interval [from, to)
     * @param  array      $filters  Optional filters:
     *                              'asset_code'   => string
     *                              'currency_id'  => int
     *                              'limit'        => int
     * @return ReconciliationRecord[]
     */
    public function fetch(DateRange $range, array $filters = []): array;
}
