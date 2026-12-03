<?php

namespace App\Services\Reconciliation\Sources;

use App\Services\Reconciliation\DateRange;
use App\Services\Reconciliation\ReconciliationRecord;

/**
 * FE-M08 — LiquidityProviderSource (stub).
 *
 * Future: fetch provider-reported balances via the liquidity provider adapter
 * interface to cross-check internal provider exposure records.
 *
 * Blocked by: Q3 (provider balance API decision) and M12 provider balance API
 * milestone. When unblocked, this source will call each registered
 * ProviderAdapterInterface::getBalance() and normalise to ReconciliationRecord[].
 *
 * @todo Implement when Q3 / M12 provider balance API is delivered.
 */
final class LiquidityProviderSource implements ReconciliationSourceInterface
{
    private const SOURCE_NAME = 'liquidity_provider';

    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    /**
     * @return ReconciliationRecord[]
     */
    public function fetch(DateRange $range, array $filters = []): array
    {
        // TODO: Implement when Q3 / M12 provider balance API is delivered.
        // Will call ProviderAdapterInterface::getBalance() for each active provider.
        return [];
    }
}
