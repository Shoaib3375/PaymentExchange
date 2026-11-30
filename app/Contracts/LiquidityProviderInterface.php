<?php

namespace App\Contracts;

use App\DTOs\ProviderResponse;
use App\Models\Order;

/**
 * LiquidityProviderInterface
 *
 * Every external liquidity provider adapter must implement this interface.
 * This ensures the platform can swap providers without touching order logic.
 *
 * Defined by 04_system_architecture.md:
 *   getQuote()
 *   lockQuote()
 *   createExecution()
 *   getExecutionStatus()
 *   getDepositInstructions()
 *   getSettlementStatus()
 *   cancelExecution()
 *
 * All monetary values returned from providers are strings (never float).
 * Adapters are responsible for converting provider-specific numeric types
 * to string before returning.
 *
 * All methods must throw \App\Exceptions\ProviderException on recoverable
 * provider errors and \App\Exceptions\ProviderFatalException on errors that
 * mean the provider cannot process the order (e.g. unsupported pair).
 */
interface LiquidityProviderInterface
{
    /**
     * Return a unique identifier for this provider (matches the identifier
     * column in the liquidity_providers table).
     */
    public function identifier(): string;

    /**
     * Fetch the full list of currencies supported by this provider.
     *
     * Returns an array of normalized currency descriptors:
     * [
     *   [
     *     'ticker'   => 'btc',         // lowercase provider ticker
     *     'network'  => 'btc',         // lowercase network code
     *     'name'     => 'Bitcoin',
     *     'enabled'  => true,
     *   ],
     *   ...
     * ]
     *
     * @return array<int, array{ticker: string, network: string, name: string, enabled: bool}>
     *
     * @throws \App\Exceptions\ProviderException
     */
    public function getCurrencies(): array;

    /**
     * Fetch the list of supported trading pairs for this provider.
     *
     * Returns an array of normalized pair descriptors:
     * [
     *   [
     *     'from_ticker'   => 'btc',
     *     'from_network'  => 'btc',
     *     'to_ticker'     => 'usdt',
     *     'to_network'    => 'trx',
     *   ],
     *   ...
     * ]
     *
     * Providers that do not expose an explicit pairs API should derive
     * the list from getCurrencies() (all-to-all minus same-asset pairs).
     *
     * @return array<int, array{from_ticker: string, from_network: string, to_ticker: string, to_network: string}>
     *
     * @throws \App\Exceptions\ProviderException
     */
    public function getPairs(): array;

    /**
     * Fetch a live executable quote from the provider for the given pair/amount.
     *
     * @param  array{
     *   sell_asset: string,
     *   buy_asset: string,
     *   sell_amount: string,
     *   sell_network: string,
     *   buy_network: string,
     * }  $request
     *
     * @return array{
     *   provider_quote_id: string,
     *   sell_amount: string,
     *   buy_amount: string,
     *   provider_fee: string,
     *   network_cost: string,
     *   rate: string,
     *   expires_at: \DateTimeInterface,
     *   raw: array,
     * }
     *
     * @throws \App\Exceptions\ProviderException
     */
    public function getQuote(array $request): array;

    /**
     * Lock / reserve the provider quote so it is guaranteed for execution.
     * Not all providers support firm quotes — if the provider does not support
     * locking, the adapter should return the same quote_id with a refreshed TTL.
     *
     * @return array{provider_quote_id: string, locked_until: \DateTimeInterface}
     *
     * @throws \App\Exceptions\ProviderException
     */
    public function lockQuote(string $providerQuoteId): array;

    /**
     * Create an execution (order submission) at the provider.
     * This is the point of no return — only call when the platform has confirmed
     * the customer deposit.
     *
     * Returns a provider execution ID that can be used to poll status.
     *
     * @return array{
     *   provider_execution_id: string,
     *   status: string,
     *   raw: array,
     * }
     *
     * @throws \App\Exceptions\ProviderException
     */
    public function createExecution(Order $order): array;

    /**
     * Poll the current status of a provider execution.
     *
     * @return array{
     *   provider_execution_id: string,
     *   status: string,      // 'pending' | 'executed' | 'failed' | 'cancelled'
     *   raw: array,
     * }
     *
     * @throws \App\Exceptions\ProviderException
     */
    public function getExecutionStatus(string $providerExecutionId): array;

    /**
     * Get the deposit address / instructions the customer should send funds to.
     *
     * The address returned here is what gets shown to the customer as their
     * deposit target. It must NEVER be hard-coded — it comes from the provider.
     *
     * @return array{
     *   address: string,
     *   memo: string|null,
     *   asset: string,
     *   network: string,
     *   expires_at: \DateTimeInterface|null,
     *   raw: array,
     * }
     *
     * @throws \App\Exceptions\ProviderException
     */
    public function getDepositInstructions(Order $order): array;

    /**
     * Get the current settlement status for an executed order.
     *
     * @return array{
     *   settlement_txid: string|null,
     *   status: string,      // 'pending' | 'completed' | 'failed'
     *   raw: array,
     * }
     *
     * @throws \App\Exceptions\ProviderException
     */
    public function getSettlementStatus(string $providerExecutionId): array;

    /**
     * Attempt to cancel a provider execution.
     * Only possible before the provider has executed the trade.
     *
     * @return array{cancelled: bool, raw: array}
     *
     * @throws \App\Exceptions\ProviderException
     */
    public function cancelExecution(string $providerExecutionId): array;

    /**
     * Return true if this provider is currently available (circuit breaker check).
     */
    public function isAvailable(): bool;

    // ── FE-M06 additions ──────────────────────────────────────────────────────

    /**
     * Query the provider for an execution by our client_reference (UUID).
     * Used by ReconcileProviderExecution when execution state is 'unknown'.
     *
     * Return behaviour:
     *   - Found: ProviderResponse with data['status'] = 'found' and execution details.
     *   - Authoritatively NOT found: ProviderResponse with data['status'] = 'not_found'.
     *   - Not supported: throw ProviderLookupNotSupportedException.
     *
     * @throws \App\Exceptions\ProviderException on transient failures.
     * @throws \App\Exceptions\ProviderLookupNotSupportedException when the provider
     *         has no findByClientReference capability.
     */
    public function findExecutionByClientReference(string $clientReference): ProviderResponse;

    /**
     * Whether this provider supports findExecutionByClientReference().
     * Consulted by ReconcileProviderExecution before attempting a lookup.
     * Implementations that return false will trigger the human-resolution path.
     */
    public function supportsClientReferenceLookup(): bool;
}
