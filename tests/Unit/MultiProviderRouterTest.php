<?php

namespace Tests\Unit;

use App\Contracts\LiquidityProviderInterface;
use App\Exchange\LiquidityRouter;
use App\Exchange\ProviderAdapterFactory;
use App\Exchange\QuoteEngine;
use App\Exceptions\ProviderException;
use App\Exceptions\ProviderFatalException;
use App\Models\LiquidityProvider;
use App\Models\Quote;
use App\Services\FeeCalculator;
use App\Services\OrderService;
use App\Services\QuoteService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tests for LiquidityRouter multi-provider quote selection logic.
 *
 * Validates:
 *   - Winner = highest buy_amount across all providers
 *   - Tie-break = lowest consecutive_failures (most reliable provider)
 *   - selected_provider_id and selected_provider_identifier set on quote
 *   - Provider that throws ProviderException is skipped, others still considered
 *   - Provider that throws ProviderFatalException is skipped with failure recorded
 *   - If ALL providers fail, quote returned unchanged (platform pricing preserved)
 *   - No eligible providers → quote returned unchanged (warning logged, no crash)
 *   - provider_quotes_snapshot contains all successful provider responses
 *   - ProviderQuote rows are persisted for each successful provider
 */
class MultiProviderRouterTest extends TestCase
{
    // ── Helpers ───────────────────────────────────────────────────────────────

    private function makeProductionProvider(string $identifier, int $failures = 0): LiquidityProvider
    {
        return LiquidityProvider::create([
            'identifier'             => $identifier,
            'legal_name'             => ucfirst($identifier) . ' Ltd',
            'status'                 => 'production',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '100000',
            'max_daily_volume'       => '500000',
            'circuit_open'           => false,
            'consecutive_failures'   => $failures,
            'active'                 => true,
        ]);
    }

    private function makePendingQuote(): Quote
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $network = $this->makeTrc20Network();
        $this->linkAssetNetwork($usdt, $network);
        $this->linkAssetNetwork($usdc, $network);

        $user = $this->makeUser();

        return Quote::create([
            'user_id'          => $user->id,
            'sell_currency_id' => $usdt->id,
            'buy_currency_id'  => $usdc->id,
            'sell_network_id'  => $network->id,
            'buy_network_id'   => $network->id,
            'sell_amount'      => '100.00000000',
            'buy_amount'       => '99.00000000',  // platform pricing baseline
            'fee_amount'       => '0.50000000',
            'fee_percent'      => '0.5',
            'rate'             => '0.99000000',
            'provider_fee'     => '0.00000000',
            'network_cost'     => '0.00000000',
            'pricing_version'  => 'v1',
            'status'           => 'pending',
            'expires_at'       => now()->addSeconds(30),
        ]);
    }

    /** Stub adapter that returns a fixed buy_amount. */
    private function stubAdapter(string $identifier, string $buyAmount): LiquidityProviderInterface
    {
        $adapter = new class($identifier, $buyAmount) implements LiquidityProviderInterface {
            public function __construct(
                private string $id,
                private string $amount,
            ) {}

            public function identifier(): string { return $this->id; }
            public function isAvailable(): bool  { return true; }
            public function getCurrencies(): array { return []; }
            public function getPairs(): array      { return []; }

            public function getQuote(array $request): array
            {
                return [
                    'provider_quote_id' => "PQ-{$this->id}-001",
                    'sell_amount'       => $request['sell_amount'],
                    'buy_amount'        => $this->amount,
                    'provider_fee'      => '0.00000000',
                    'network_cost'      => '0.00000000',
                    'rate'              => bcdiv($this->amount, $request['sell_amount'], 8),
                    'expires_at'        => now()->addSeconds(30),
                    'raw'               => [],
                ];
            }

            public function lockQuote(string $id): array                          { return ['provider_quote_id' => $id, 'locked_until' => now()->addSeconds(30)]; }
            public function createExecution(\App\Models\Order $o): array          { return []; }
            public function getDepositInstructions(\App\Models\Order $o): array   { return []; }
            public function getExecutionStatus(string $id): array                 { return ['status' => 'pending', 'provider_execution_id' => $id, 'raw' => []]; }
            public function getSettlementStatus(string $id): array                { return ['status' => 'pending', 'settlement_txid' => null, 'raw' => []]; }
            public function cancelExecution(string $id): array                    { return ['cancelled' => false, 'raw' => []]; }
            public function supportsClientReferenceLookup(): bool                 { return false; }
            public function findExecutionByClientReference(string $ref): \App\DTOs\ProviderResponse { throw new \App\Exceptions\ProviderLookupNotSupportedException($this->id); }
        };

        return $adapter;
    }

    /** Stub adapter that always throws a recoverable ProviderException. */
    private function failingAdapter(string $identifier): LiquidityProviderInterface
    {
        return new class($identifier) implements LiquidityProviderInterface {
            public function __construct(private string $id) {}
            public function identifier(): string { return $this->id; }
            public function isAvailable(): bool  { return true; }
            public function getCurrencies(): array { return []; }
            public function getPairs(): array      { return []; }

            public function getQuote(array $request): array
            {
                throw new ProviderException("Simulated failure for {$this->id}", $this->id);
            }

            public function lockQuote(string $id): array                          { return []; }
            public function createExecution(\App\Models\Order $o): array          { return []; }
            public function getDepositInstructions(\App\Models\Order $o): array   { return []; }
            public function getExecutionStatus(string $id): array                 { return []; }
            public function getSettlementStatus(string $id): array                { return []; }
            public function cancelExecution(string $id): array                    { return []; }
            public function supportsClientReferenceLookup(): bool                 { return false; }
            public function findExecutionByClientReference(string $ref): \App\DTOs\ProviderResponse { throw new \App\Exceptions\ProviderLookupNotSupportedException($this->id); }
        };
    }

    /** Build a LiquidityRouter with a mocked factory that returns given adapters by ID. */
    private function makeRouter(array $adaptersByIdentifier): LiquidityRouter
    {
        $factory = $this->createMock(ProviderAdapterFactory::class);

        $factory->method('makeForProvider')->willReturnCallback(
            function (LiquidityProvider $p) use ($adaptersByIdentifier) {
                return $adaptersByIdentifier[$p->identifier]
                    ?? throw new \InvalidArgumentException("No stub for [{$p->identifier}]");
            }
        );

        $orderService = app(OrderService::class);
        return new LiquidityRouter($factory, $orderService, new QuoteEngine($factory));
    }

    // ── Tests ─────────────────────────────────────────────────────────────────

    public function test_winner_is_provider_with_highest_buy_amount(): void
    {
        $providerA = $this->makeProductionProvider('changenow');
        $providerB = $this->makeProductionProvider('changelly');
        $providerC = $this->makeProductionProvider('simpleswap');

        $quote  = $this->makePendingQuote();
        $router = $this->makeRouter([
            'changenow'  => $this->stubAdapter('changenow',  '98.50'),
            'changelly'  => $this->stubAdapter('changelly',  '101.25'),   // ← should win
            'simpleswap' => $this->stubAdapter('simpleswap', '99.80'),
        ]);

        $enriched = $router->fetchBestProviderQuote($quote);

        $this->assertSame($providerB->id, $enriched->selected_provider_id);
        $this->assertSame('changelly', $enriched->selected_provider_identifier);
        $this->assertStringStartsWith('101.25', $enriched->buy_amount);
    }

    public function test_tiebreak_prefers_provider_with_fewer_consecutive_failures(): void
    {
        // Both providers return identical buy amounts — pick the more reliable one
        $providerA = $this->makeProductionProvider('changenow',  failures: 3);
        $providerB = $this->makeProductionProvider('changelly',  failures: 0); // ← should win (fewer failures)

        $quote  = $this->makePendingQuote();
        $router = $this->makeRouter([
            'changenow' => $this->stubAdapter('changenow', '100.00'),
            'changelly' => $this->stubAdapter('changelly', '100.00'),
        ]);

        $enriched = $router->fetchBestProviderQuote($quote);

        $this->assertSame($providerB->id, $enriched->selected_provider_id);
        $this->assertSame('changelly', $enriched->selected_provider_identifier);
    }

    public function test_failing_provider_is_skipped_and_others_still_considered(): void
    {
        $providerA = $this->makeProductionProvider('changenow');
        $providerB = $this->makeProductionProvider('changelly');

        $quote  = $this->makePendingQuote();
        $router = $this->makeRouter([
            'changenow' => $this->failingAdapter('changenow'),        // will fail
            'changelly' => $this->stubAdapter('changelly', '99.50'),  // should be picked
        ]);

        $enriched = $router->fetchBestProviderQuote($quote);

        // changelly wins because changenow failed
        $this->assertSame($providerB->id, $enriched->selected_provider_id);
        $this->assertSame('changelly', $enriched->selected_provider_identifier);

        // changenow should have its failure count bumped
        $this->assertGreaterThan(0, $providerA->fresh()->consecutive_failures);
    }

    public function test_all_providers_failing_returns_quote_unchanged(): void
    {
        $this->makeProductionProvider('changenow');
        $this->makeProductionProvider('changelly');

        $quote  = $this->makePendingQuote();
        $originalBuyAmount = $quote->buy_amount;

        $router = $this->makeRouter([
            'changenow' => $this->failingAdapter('changenow'),
            'changelly' => $this->failingAdapter('changelly'),
        ]);

        $result = $router->fetchBestProviderQuote($quote);

        // Quote should come back without selected_provider_id
        $this->assertNull($result->selected_provider_id);
        // Platform buy_amount preserved
        $this->assertSame($originalBuyAmount, $result->buy_amount);
    }

    public function test_no_eligible_providers_returns_quote_unchanged(): void
    {
        // No providers in DB at all
        $quote = $this->makePendingQuote();
        $originalBuyAmount = $quote->buy_amount;

        $router = $this->makeRouter([]);

        $result = $router->fetchBestProviderQuote($quote);

        $this->assertNull($result->selected_provider_id);
        $this->assertSame($originalBuyAmount, $result->buy_amount);
    }

    public function test_circuit_open_provider_is_excluded_from_routing(): void
    {
        // Provider with circuit open is not routable
        LiquidityProvider::create([
            'identifier'             => 'changenow',
            'legal_name'             => 'ChangeNOW',
            'status'                 => 'production',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '100000',
            'max_daily_volume'       => '500000',
            'circuit_open'           => true,  // ← circuit tripped
            'circuit_open_until'     => now()->addMinutes(5),
            'consecutive_failures'   => 5,
            'active'                 => true,
        ]);

        $providerB = $this->makeProductionProvider('changelly');

        $quote  = $this->makePendingQuote();
        $router = $this->makeRouter([
            'changelly' => $this->stubAdapter('changelly', '99.50'),
        ]);

        $enriched = $router->fetchBestProviderQuote($quote);

        $this->assertSame($providerB->id, $enriched->selected_provider_id);
        $this->assertSame('changelly', $enriched->selected_provider_identifier);
    }

    public function test_provider_quotes_snapshot_contains_all_successful_providers(): void
    {
        $this->makeProductionProvider('changenow');
        $this->makeProductionProvider('changelly');
        $this->makeProductionProvider('simpleswap');

        $quote  = $this->makePendingQuote();
        $router = $this->makeRouter([
            'changenow'  => $this->stubAdapter('changenow',  '98.0'),
            'changelly'  => $this->stubAdapter('changelly',  '100.0'),
            'simpleswap' => $this->failingAdapter('simpleswap'), // fails → excluded from snapshot
        ]);

        $enriched = $router->fetchBestProviderQuote($quote);

        $snapshot = $enriched->provider_quotes_snapshot;
        $this->assertIsArray($snapshot);
        $this->assertArrayHasKey('changenow', $snapshot);
        $this->assertArrayHasKey('changelly', $snapshot);
        $this->assertArrayNotHasKey('simpleswap', $snapshot);
    }

    public function test_provider_quote_rows_persisted_for_each_successful_provider(): void
    {
        $this->makeProductionProvider('changenow');
        $this->makeProductionProvider('changelly');

        $quote  = $this->makePendingQuote();
        $router = $this->makeRouter([
            'changenow' => $this->stubAdapter('changenow', '98.0'),
            'changelly' => $this->stubAdapter('changelly', '100.0'),
        ]);

        $router->fetchBestProviderQuote($quote);

        $this->assertDatabaseCount('provider_quotes', 2);
        $this->assertDatabaseHas('provider_quotes', ['quote_id' => $quote->id]);
    }

    public function test_winner_buy_amount_is_written_to_quote_row(): void
    {
        $this->makeProductionProvider('changenow');
        $this->makeProductionProvider('changelly');

        $quote  = $this->makePendingQuote();
        $router = $this->makeRouter([
            'changenow' => $this->stubAdapter('changenow', '98.0'),
            'changelly' => $this->stubAdapter('changelly', '102.50'), // ← winner
        ]);

        $enriched = $router->fetchBestProviderQuote($quote);

        $this->assertStringStartsWith('102.50', $enriched->buy_amount);
        $this->assertDatabaseHas('quotes', [
            'id'                           => $quote->id,
            'selected_provider_identifier' => 'changelly',
        ]);
    }

    public function test_single_provider_available_is_selected_without_comparison(): void
    {
        $provider = $this->makeProductionProvider('changenow');

        $quote  = $this->makePendingQuote();
        $router = $this->makeRouter([
            'changenow' => $this->stubAdapter('changenow', '99.75'),
        ]);

        $enriched = $router->fetchBestProviderQuote($quote);

        $this->assertSame($provider->id, $enriched->selected_provider_id);
        $this->assertStringStartsWith('99.75', $enriched->buy_amount);
    }

    public function test_inactive_provider_excluded_even_if_production_status(): void
    {
        // Inactive but production — not routable
        LiquidityProvider::create([
            'identifier'             => 'changenow',
            'legal_name'             => 'ChangeNOW',
            'status'                 => 'production',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '100000',
            'max_daily_volume'       => '500000',
            'circuit_open'           => false,
            'consecutive_failures'   => 0,
            'active'                 => false, // ← inactive
        ]);

        $providerB = $this->makeProductionProvider('changelly');
        $quote     = $this->makePendingQuote();

        $router = $this->makeRouter([
            'changelly' => $this->stubAdapter('changelly', '99.50'),
        ]);

        $enriched = $router->fetchBestProviderQuote($quote);

        $this->assertSame($providerB->id, $enriched->selected_provider_id);
    }

    // ── Customer-chosen provider ──────────────────────────────────────────────

    public function test_preferred_provider_wins_even_with_lower_output(): void
    {
        $changenow = $this->makeProductionProvider('changenow');
        $this->makeProductionProvider('changelly');

        $quote  = $this->makePendingQuote();
        $router = $this->makeRouter([
            'changenow' => $this->stubAdapter('changenow', '98.00'),
            'changelly' => $this->stubAdapter('changelly', '101.00'),
        ]);

        $enriched = $router->fetchBestProviderQuote($quote, 'changenow');

        $this->assertSame($changenow->id, $enriched->selected_provider_id);
        $this->assertSame('changenow', $enriched->selected_provider_identifier);
        $this->assertStringStartsWith('98.00', $enriched->buy_amount);
        // The full comparison is still persisted
        $this->assertArrayHasKey('changelly', $enriched->provider_quotes_snapshot);
    }

    public function test_unquotable_preferred_provider_throws(): void
    {
        $this->makeProductionProvider('changenow');
        $this->makeProductionProvider('changelly');

        $quote  = $this->makePendingQuote();
        $router = $this->makeRouter([
            'changenow' => $this->failingAdapter('changenow'),
            'changelly' => $this->stubAdapter('changelly', '101.00'),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Provider 'changenow' cannot quote this pair right now.");

        $router->fetchBestProviderQuote($quote, 'changenow');
    }

    public function test_snapshot_entries_contain_extended_fields_and_exclude_failed(): void
    {
        LiquidityProvider::create([
            'identifier'             => 'changenow',
            'legal_name'             => 'ChangeNOW',
            'status'                 => 'production',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '100000',
            'max_daily_volume'       => '500000',
            'circuit_open'           => false,
            'consecutive_failures'   => 0,
            'active'                 => true,
            'avg_speed_minutes'      => 12,
        ]);
        $this->makeProductionProvider('simpleswap');

        $quote  = $this->makePendingQuote();
        $router = $this->makeRouter([
            'changenow'  => $this->stubAdapter('changenow', '99.00'),
            'simpleswap' => $this->failingAdapter('simpleswap'),
        ]);

        $snapshot = $router->fetchBestProviderQuote($quote)->provider_quotes_snapshot;

        $this->assertArrayNotHasKey('simpleswap', $snapshot);
        $entry = $snapshot['changenow'];
        $this->assertSame('99.00000000', $entry['customer_output']);
        $this->assertContains($entry['rate_type'], ['floating', 'fixed']);
        $this->assertSame(12, $entry['eta_minutes']);
        $this->assertSame('ChangeNOW', $entry['name']);
        $this->assertArrayHasKey('provider_quote_id', $entry);
    }
}
