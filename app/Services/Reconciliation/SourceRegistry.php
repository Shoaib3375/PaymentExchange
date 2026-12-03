<?php

namespace App\Services\Reconciliation;

use App\Services\Reconciliation\Sources\ReconciliationSourceInterface;
use InvalidArgumentException;

/**
 * FE-M08 — SourceRegistry.
 *
 * Maps source names to ReconciliationSourceInterface implementations.
 * Also provides run-type → relevant sources mapping for the reconciliation
 * engine to know which sources to query for each run type.
 *
 * Run type → sources mapping:
 *   WALLET_BALANCE        → wallet, ledger
 *   BLOCKCHAIN_DEPOSIT    → blockchain_deposit, ledger
 *   BLOCKCHAIN_PAYOUT     → blockchain_payout, ledger
 *   PROVIDER_SETTLEMENT   → provider_api_log, liquidity_provider, bank_settlement
 *   FEE_RECONCILIATION    → provider_fee, network_fee, ledger
 *   LEDGER_INTEGRITY      → ledger, webhook_event
 */
final class SourceRegistry
{
    /** @var array<string, ReconciliationSourceInterface> */
    private array $sources = [];

    private const RUN_TYPE_SOURCES = [
        'WALLET_BALANCE' => [
            'wallet',
            'ledger',
        ],
        'BLOCKCHAIN_DEPOSIT' => [
            'blockchain_deposit',
            'ledger',
        ],
        'BLOCKCHAIN_PAYOUT' => [
            'blockchain_payout',
            'ledger',
        ],
        'PROVIDER_SETTLEMENT' => [
            'provider_api_log',
            'liquidity_provider',
            'bank_settlement',
        ],
        'FEE_RECONCILIATION' => [
            'provider_fee',
            'network_fee',
            'ledger',
        ],
        'LEDGER_INTEGRITY' => [
            'ledger',
            'webhook_event',
        ],
    ];

    /**
     * Register a source implementation.
     */
    public function register(ReconciliationSourceInterface $source): void
    {
        $this->sources[$source->getName()] = $source;
    }

    /**
     * Retrieve a source by name.
     *
     * @throws InvalidArgumentException if name is not registered
     */
    public function get(string $name): ReconciliationSourceInterface
    {
        if (! isset($this->sources[$name])) {
            throw new InvalidArgumentException(
                "No reconciliation source registered with name '{$name}'. " .
                'Registered sources: ' . implode(', ', array_keys($this->sources))
            );
        }

        return $this->sources[$name];
    }

    /**
     * Return true if a source with the given name is registered.
     */
    public function has(string $name): bool
    {
        return isset($this->sources[$name]);
    }

    /**
     * Return all sources relevant for a given run type.
     * Sources not yet registered (stubs) are silently skipped.
     *
     * @return ReconciliationSourceInterface[]
     */
    public function getForType(string $runType): array
    {
        $sourceNames = self::RUN_TYPE_SOURCES[$runType] ?? [];

        $result = [];
        foreach ($sourceNames as $name) {
            if ($this->has($name)) {
                $result[] = $this->sources[$name];
            }
        }

        return $result;
    }

    /**
     * Return all registered source names.
     *
     * @return string[]
     */
    public function registeredNames(): array
    {
        return array_keys($this->sources);
    }

    /**
     * Return all registered sources.
     *
     * @return ReconciliationSourceInterface[]
     */
    public function all(): array
    {
        return array_values($this->sources);
    }
}
