<?php

namespace Tests\Concerns;

use App\Contracts\LiquidityProviderInterface;
use App\Exchange\ProviderAdapterFactory;
use App\Models\LiquidityProvider;
use App\Models\Order;

/**
 * Live USDT/USDC pair with stubbed provider adapters (no HTTP, no real provider).
 * Extracted from QuoteOrderFlowTest::setUpLivePairWithProviders, extended so
 * createExecution / getDepositInstructions return a deposit address.
 */
trait StubsLiveProviders
{
    /** @var \ArrayObject<int, Order> orders passed to the stub adapters' createExecution() */
    protected \ArrayObject $executedOrders;

    /**
     * @param  array<string,string>  $amountsByProvider  identifier => buy_amount returned for any quote
     * @param  array<string,string|null>  $noKycLimits   identifier => no_kyc_limit_usd
     */
    protected function setUpLivePairWithProviders(array $amountsByProvider, array $noKycLimits = []): void
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $usdt->update(['source' => 'live']);
        $usdc->update(['source' => 'live']);

        $this->executedOrders = new \ArrayObject();
        $executed = $this->executedOrders;

        $adapters = [];
        foreach ($amountsByProvider as $identifier => $amount) {
            LiquidityProvider::create([
                'identifier'             => $identifier,
                'legal_name'             => ucfirst($identifier) . ' Ltd',
                'status'                 => 'production',
                'risk_rating'            => 'low',
                'max_unsettled_exposure' => '100000',
                'max_daily_volume'       => '500000',
                'circuit_open'           => false,
                'consecutive_failures'   => 0,
                'active'                 => true,
                'no_kyc_limit_usd'       => $noKycLimits[$identifier] ?? null,
            ]);

            $adapters[$identifier] = new class($identifier, $amount, $executed) implements LiquidityProviderInterface {
                public function __construct(private string $id, private string $amount, private \ArrayObject $executed) {}
                public function identifier(): string { return $this->id; }
                public function isAvailable(): bool { return true; }
                public function getCurrencies(): array { return []; }
                public function getPairs(): array { return []; }
                public function getQuote(array $request): array
                {
                    return [
                        'provider_quote_id' => "SECRET-{$this->id}",
                        'sell_amount'       => $request['sell_amount'],
                        'buy_amount'        => $this->amount,
                        'provider_fee'      => '0.00000000',
                        'network_cost'      => '0.00000000',
                        'rate'              => bcdiv($this->amount, $request['sell_amount'], 8),
                        'expires_at'        => now()->addSeconds(30),
                        'raw'               => [],
                    ];
                }
                public function lockQuote(string $id): array { return ['provider_quote_id' => $id, 'locked_until' => now()->addSeconds(30)]; }
                public function createExecution(Order $o): array
                {
                    $this->executed[] = ['provider' => $this->id, 'refund_address' => $o->refund_address, 'order_uuid' => $o->uuid];

                    return ['provider_execution_id' => "EXEC-{$this->id}-{$o->id}", 'status' => 'pending'];
                }
                public function getDepositInstructions(Order $o): array { return ['address' => "TStubDeposit{$this->id}Addr"]; }
                public function getExecutionStatus(string $id): array { return []; }
                public function getSettlementStatus(string $id): array { return []; }
                public function cancelExecution(string $id): array { return []; }
                public function supportsClientReferenceLookup(): bool { return false; }
                public function findExecutionByClientReference(string $ref): \App\DTOs\ProviderResponse
                {
                    throw new \App\Exceptions\ProviderLookupNotSupportedException($this->id);
                }
            };
        }

        $factory = $this->createMock(ProviderAdapterFactory::class);
        $factory->method('registeredIdentifiers')->willReturn(array_keys($amountsByProvider));
        $factory->method('makeForProvider')->willReturnCallback(
            fn (LiquidityProvider $p) => $adapters[$p->identifier]
        );
        $this->app->instance(ProviderAdapterFactory::class, $factory);
    }
}
