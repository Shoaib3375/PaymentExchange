<?php

namespace App\Exchange\Providers;

use App\Contracts\LiquidityProviderInterface;
use App\DTOs\ProviderResponse;
use App\Exceptions\ProviderException;
use App\Models\Order;
use Illuminate\Support\Str;

/**
 * SandboxProvider — deterministic, no-network adapter for development and testing.
 *
 * Rules (08_liquidity_provider.md):
 *   - Separate sandbox/production credentials (config key: providers.sandbox).
 *   - No real network calls.
 *   - All amounts are bcmath strings; no floats.
 *
 * Behaviour:
 *   - getQuote: returns a 1:1 rate (stablecoin ↔ stablecoin) minus a
 *     configured sandbox spread so real fee/margin math is exercised.
 *   - createExecution: generates a fake provider_execution_id (uuid).
 *   - getDepositInstructions: returns a configured sandbox deposit address.
 *   - getExecutionStatus / getSettlementStatus: always return 'executed' /
 *     'completed' so end-to-end flows can be completed in development.
 *   - cancelExecution: always succeeds.
 *
 * To use:
 *   Set PROVIDER_SANDBOX_ENABLED=true in .env
 *   Set PROVIDER_SANDBOX_DEPOSIT_ADDRESS=<your-test-address>
 */
class SandboxProvider implements LiquidityProviderInterface
{
    public const IDENTIFIER = 'sandbox';

    // Simulated spread: provider keeps 0.10 %
    private const PROVIDER_SPREAD_PERCENT = '0.10';

    // Simulated network fee (in sell asset units)
    private const NETWORK_COST = '1.00000000';

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    // ── Interface implementation ──────────────────────────────────────────────

    public function getQuote(array $request): array
    {
        $this->assertEnabled();

        $sellAmount = (string) $request['sell_amount'];

        // Stablecoin sandbox: rate is always 1.0 minus the provider spread
        $spread     = bcdiv(self::PROVIDER_SPREAD_PERCENT, '100', 8);
        $rate       = bcsub('1.00000000', $spread, 8);
        $providerFee = bcmul($sellAmount, $spread, 8);
        $networkCost = self::NETWORK_COST;
        $grossOutput = bcmul($sellAmount, $rate, 8);
        $netOutput   = bcsub(bcsub($grossOutput, $providerFee, 8), $networkCost, 8);

        $providerQuoteId = 'SBX-QT-' . strtoupper(Str::random(10));

        return [
            'provider_quote_id' => $providerQuoteId,
            'sell_amount'       => $sellAmount,
            'buy_amount'        => $netOutput,
            'provider_fee'      => $providerFee,
            'network_cost'      => $networkCost,
            'rate'              => $rate,
            'expires_at'        => now()->addSeconds(60),
            'raw'               => [
                'sandbox'  => true,
                'quote_id' => $providerQuoteId,
            ],
        ];
    }

    public function lockQuote(string $providerQuoteId): array
    {
        $this->assertEnabled();

        // Sandbox: locking always succeeds; refresh the TTL
        return [
            'provider_quote_id' => $providerQuoteId,
            'locked_until'      => now()->addSeconds(30),
        ];
    }

    public function createExecution(Order $order): array
    {
        $this->assertEnabled();

        $executionId = 'SBX-EX-' . strtoupper(Str::uuid());

        return [
            'provider_execution_id' => $executionId,
            'status'                => 'pending',
            'raw'                   => [
                'sandbox'      => true,
                'execution_id' => $executionId,
                'order_uuid'   => $order->uuid,
            ],
        ];
    }

    public function getExecutionStatus(string $providerExecutionId): array
    {
        $this->assertEnabled();

        // Sandbox always reports executed
        return [
            'provider_execution_id' => $providerExecutionId,
            'status'                => 'executed',
            'raw'                   => ['sandbox' => true],
        ];
    }

    public function getDepositInstructions(Order $order): array
    {
        $this->assertEnabled();

        $address = config('providers.sandbox.deposit_address', 'SANDBOX_DEPOSIT_ADDRESS_NOT_CONFIGURED');

        return [
            'address'    => $address,
            'memo'       => null,
            'asset'      => $order->sellCurrency?->code,
            'network'    => $order->sellNetwork?->identifier,
            'expires_at' => null,  // sandbox addresses don't expire
            'raw'        => ['sandbox' => true],
        ];
    }

    public function getSettlementStatus(string $providerExecutionId): array
    {
        $this->assertEnabled();

        // Sandbox always reports completed
        $fakeTxid = 'SBX-TX-' . strtoupper(Str::random(64));

        return [
            'settlement_txid' => $fakeTxid,
            'status'          => 'completed',
            'raw'             => ['sandbox' => true, 'txid' => $fakeTxid],
        ];
    }

    public function cancelExecution(string $providerExecutionId): array
    {
        $this->assertEnabled();

        return [
            'cancelled' => true,
            'raw'       => ['sandbox' => true],
        ];
    }

    public function isAvailable(): bool
    {
        return (bool) config('providers.sandbox.enabled', false);
    }

    /**
     * Sandbox returns a minimal hardcoded currency list.
     * Sufficient for end-to-end testing without a real API call.
     */
    public function getCurrencies(): array
    {
        $this->assertEnabled();

        return [
            ['ticker' => 'btc',  'network' => 'btc',  'name' => 'Bitcoin',         'enabled' => true],
            ['ticker' => 'eth',  'network' => 'eth',  'name' => 'Ethereum',         'enabled' => true],
            ['ticker' => 'usdt', 'network' => 'trx',  'name' => 'Tether (TRC-20)',  'enabled' => true],
            ['ticker' => 'usdt', 'network' => 'eth',  'name' => 'Tether (ERC-20)',  'enabled' => true],
            ['ticker' => 'usdc', 'network' => 'eth',  'name' => 'USD Coin (ERC-20)','enabled' => true],
        ];
    }

    /**
     * Sandbox returns a minimal hardcoded pair list.
     */
    public function getPairs(): array
    {
        $this->assertEnabled();

        return [
            ['from_ticker' => 'btc',  'from_network' => 'btc',  'to_ticker' => 'usdt', 'to_network' => 'trx'],
            ['from_ticker' => 'btc',  'from_network' => 'btc',  'to_ticker' => 'usdt', 'to_network' => 'eth'],
            ['from_ticker' => 'btc',  'from_network' => 'btc',  'to_ticker' => 'usdc', 'to_network' => 'eth'],
            ['from_ticker' => 'eth',  'from_network' => 'eth',  'to_ticker' => 'usdt', 'to_network' => 'trx'],
            ['from_ticker' => 'usdt', 'from_network' => 'trx',  'to_ticker' => 'btc',  'to_network' => 'btc'],
            ['from_ticker' => 'usdt', 'from_network' => 'eth',  'to_ticker' => 'btc',  'to_network' => 'btc'],
        ];
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function assertEnabled(): void
    {
        if (! $this->isAvailable()) {
            throw new ProviderException(
                'Sandbox provider is not enabled.',
                self::IDENTIFIER,
            );
        }
    }

    // ── FE-M06: client reference lookup ──────────────────────────────────────

    /**
     * Sandbox always supports client reference lookup (for test suite exercises).
     * Never makes network calls.
     */
    public function supportsClientReferenceLookup(): bool
    {
        return true;
    }

    /**
     * Return a deterministic ProviderResponse based on the client reference.
     *
     * References ending in '-NOT-FOUND' return not_found.
     * All others return 'found' with a fake execution id.
     *
     * Never makes network calls.
     */
    public function findExecutionByClientReference(string $clientReference): ProviderResponse
    {
        $this->assertEnabled();

        if (str_ends_with($clientReference, '-NOT-FOUND')) {
            return ProviderResponse::failure(
                provider:    self::IDENTIFIER,
                operation:   'findByClientReference',
                data:        ['status' => 'not_found'],
                rawResponse: ['sandbox' => true],
                httpStatus:  200,
                durationMs:  0,
            );
        }

        $fakeExecutionId = 'SBX-EX-' . strtoupper(substr($clientReference, 0, 8));

        return ProviderResponse::success(
            provider:    self::IDENTIFIER,
            operation:   'findByClientReference',
            data:        [
                'status'                => 'found',
                'provider_execution_id' => $fakeExecutionId,
                'normalized_status'     => 'pending',
                'raw_status'            => 'waiting',
                'client_reference'      => $clientReference,
            ],
            rawResponse: ['sandbox' => true, 'execution_id' => $fakeExecutionId],
            httpStatus:  200,
            durationMs:  0,
        );
    }
}
