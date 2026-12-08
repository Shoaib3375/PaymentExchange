<?php

namespace Tests\Feature\Providers;

use App\DTOs\ProviderResponse;
use App\Exceptions\ProviderExecutionAmbiguousException;
use App\Exchange\ProviderAdapterFactory;
use App\Jobs\ReconcileProviderExecution;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\ProviderExecution;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M06: Reconciliation adoption tests.
 *
 * Tests that:
 *   1. ReconcileProviderExecution adopts an execution found at the original provider.
 *   2. LiquidityRouter::executeOrder() throws ProviderExecutionAmbiguousException when
 *      an existing execution has intent_state = 'unknown'.
 *   3. The router does not failover to another provider while unknown.
 *
 */
#[Group('m06')]
class ReconcileAdoptTest extends TestCase
{
    use DatabaseTransactions;

    private function makeProvider(string $identifier = 'test-reconcile', array $overrides = []): LiquidityProvider
    {
        return LiquidityProvider::create(array_merge([
            'identifier'             => $identifier,
            'legal_name'             => 'Reconcile Test Provider',
            'jurisdiction'           => 'US',
            'status'                 => 'approved',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '50000.00',
            'max_daily_volume'       => '100000.00',
            'circuit_open'           => false,
            'circuit_open_until'     => null,
            'consecutive_failures'   => 0,
            'degraded'               => false,
            'active'                 => true,
        ], $overrides));
    }

    private function makeOrder(): Order
    {
        $currencies = $this->makeStablecoins();
        $quote = \App\Models\Quote::factory()->create([
            'sell_currency_id' => $currencies[0]->id,
            'buy_currency_id'  => $currencies[1]->id,
            'status'           => 'accepted',
        ]);

        $orderId = \Illuminate\Support\Facades\DB::table('orders')->insertGetId([
            'uuid'             => (string) Str::uuid(),
            'quote_id'         => $quote->id,
            'sell_currency_id' => $currencies[0]->id,
            'buy_currency_id'  => $currencies[1]->id,
            'sell_amount'      => '100.00000000',
            'buy_amount'       => '99.00000000',
            'fee_amount'       => '1.00000000',
            'rate'             => '0.99000000',
            'status'           => 'provider_execution_pending',
            'risk_status'      => 'cleared',
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        return Order::find($orderId);
    }

    private function makeExecution(int $orderId, int $providerId, array $overrides = []): ProviderExecution
    {
        return ProviderExecution::create(array_merge([
            'order_id'              => $orderId,
            'provider_id'           => $providerId,
            'provider_execution_id' => 'TEST-' . strtoupper(Str::random(8)),
            'status'                => 'pending',
            'intent_state'          => null,
            'client_reference'      => (string) Str::uuid(),
            'attempt'               => 1,
        ], $overrides));
    }

    /**
     * @test
     * When a provider_execution has intent_state = 'unknown' and the provider
     * returns 'found' for the client reference, ReconcileProviderExecution
     * should update intent_state to 'submitted'.
     */
    public function test_reconcile_adopts_execution_found_at_original_provider(): void
    {
        // Use 'sandbox' as it IS a registered provider identifier
        $provider  = $this->makeProvider('sandbox');
        $order     = $this->makeOrder();
        $clientRef = (string) Str::uuid();

        $execution = $this->makeExecution($order->id, $provider->id, [
            'intent_state'          => 'unknown',
            'client_reference'      => $clientRef,
            'provider_execution_id' => 'SBX-EX-PENDING001', // placeholder until adopted
        ]);

        // Mock the adapter to return 'found'
        $mockAdapter = Mockery::mock(\App\Contracts\LiquidityProviderInterface::class);
        $mockAdapter->shouldReceive('supportsClientReferenceLookup')->andReturn(true);
        $mockAdapter->shouldReceive('findExecutionByClientReference')
            ->with($clientRef)
            ->andReturn(ProviderResponse::success(
                provider:    'sandbox',
                operation:   'findByClientReference',
                data: [
                    'status'                => 'found',
                    'provider_execution_id' => 'SBX-EX-ADOPTED001',
                    'normalized_status'     => 'pending',
                    'raw_status'            => 'waiting',
                    'client_reference'      => $clientRef,
                ],
                rawResponse: ['sandbox' => true],
                httpStatus:  200,
            ));

        $mockFactory = Mockery::mock(ProviderAdapterFactory::class);
        $mockFactory->shouldReceive('makeForProvider')
            ->with(Mockery::on(fn ($p) => $p->id === $provider->id))
            ->andReturn($mockAdapter);

        // Pass attempt = 2 to bypass the visibility-delay check on a fresh execution
        $job = new ReconcileProviderExecution($execution->id, 2);
        $job->handle($mockFactory);

        $execution->refresh();
        $this->assertEquals('submitted', $execution->intent_state);
        $this->assertEquals('SBX-EX-ADOPTED001', $execution->provider_execution_id);
    }

    /**
     * @test
     * LiquidityRouter::executeOrder() must throw ProviderExecutionAmbiguousException
     * when an existing execution row has intent_state = 'unknown'.
     */
    public function test_router_refuses_retry_while_unknown(): void
    {
        Queue::fake();

        $provider = $this->makeProvider('sandbox');
        $order    = $this->makeOrder();

        $this->makeExecution($order->id, $provider->id, [
            'intent_state'    => 'unknown',
            'client_reference' => (string) Str::uuid(),
        ]);

        $this->expectException(ProviderExecutionAmbiguousException::class);

        $router = app(\App\Exchange\LiquidityRouter::class);
        $router->executeOrder($order);
    }

    /**
     * @test
     * When intent_state = 'unknown', the router must not attempt to failover;
     * the ambiguous exception must be thrown with a reconcile message.
     */
    public function test_router_refuses_failover_while_unknown(): void
    {
        Queue::fake();

        $provider = $this->makeProvider('sandbox');
        $order    = $this->makeOrder();

        $this->makeExecution($order->id, $provider->id, [
            'intent_state'    => 'unknown',
            'client_reference' => (string) Str::uuid(),
        ]);

        $exceptionThrown  = false;
        $exceptionMessage = '';

        try {
            $router = app(\App\Exchange\LiquidityRouter::class);
            $router->executeOrder($order);
        } catch (ProviderExecutionAmbiguousException $e) {
            $exceptionThrown  = true;
            $exceptionMessage = $e->getMessage();
        }

        $this->assertTrue($exceptionThrown, 'ProviderExecutionAmbiguousException must be thrown');

        $this->assertStringContainsStringIgnoringCase(
            'reconcile',
            $exceptionMessage,
            'Exception message must mention reconciliation'
        );

        // ReconcileProviderExecution must have been dispatched
        Queue::assertPushed(ReconcileProviderExecution::class);
    }

    /**
     * @test
     * LiquidityRouter::executeOrder() must throw ProviderExecutionAmbiguousException
     * when an existing execution row has intent_state = 'case_open'.
     * ReconcileProviderExecution must NOT be dispatched for case_open (already in review).
     */
    public function test_router_refuses_retry_while_case_open(): void
    {
        Queue::fake();

        $provider = $this->makeProvider('sandbox');
        $order    = $this->makeOrder();

        $this->makeExecution($order->id, $provider->id, [
            'intent_state'    => 'case_open',
            'client_reference' => (string) Str::uuid(),
        ]);

        $this->expectException(ProviderExecutionAmbiguousException::class);

        $router = app(\App\Exchange\LiquidityRouter::class);
        $router->executeOrder($order);
    }

    /**
     * @test
     * When intent_state = 'case_open', ReconcileProviderExecution must NOT be
     * dispatched — the case is already under human review.
     */
    public function test_router_does_not_redispatch_reconcile_while_case_open(): void
    {
        Queue::fake();

        $provider = $this->makeProvider('sandbox');
        $order    = $this->makeOrder();

        $this->makeExecution($order->id, $provider->id, [
            'intent_state'    => 'case_open',
            'client_reference' => (string) Str::uuid(),
        ]);

        try {
            $router = app(\App\Exchange\LiquidityRouter::class);
            $router->executeOrder($order);
        } catch (ProviderExecutionAmbiguousException) {
            // expected
        }

        // For case_open, reconciliation must NOT be re-dispatched.
        Queue::assertNotPushed(ReconcileProviderExecution::class);
    }
}
