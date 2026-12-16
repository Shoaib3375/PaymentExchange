<?php
namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRateHistory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class MarketTickerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // Roll-backed by DatabaseTransactions; clears any pre-existing codes the ticker reads.
        Currency::whereIn('code', ['BTC', 'ETH', 'ETH-ERC20', 'EUR', 'GBP', 'JPY', 'AED'])->delete();
    }

    private function cur(string $code, string $rate, string $status = 'active', string $type = 'fiat'): Currency
    {
        return Currency::factory()->create([
            'code' => $code, 'type' => $type, 'status' => $status,
            'rate_to_base' => $rate, 'conversion_rate' => $rate, 'rate_updated_at' => now(),
        ]);
    }

    private function history(Currency $c, string $rate, int $hoursAgo): void
    {
        ExchangeRateHistory::create([
            'currency_id' => $c->id, 'rate' => $rate, 'recorded_at' => now()->subHours($hoursAgo),
        ]);
    }

    private function pair(array $json, string $pair): ?array
    {
        foreach ($json['data'] as $row) {
            if ($row['pair'] === $pair) {
                return $row;
            }
        }
        return null;
    }

    public function test_guest_gets_rates_computed_from_rate_to_base(): void
    {
        $this->cur('EUR', '1.25000000');
        $this->cur('BTC', '64120.50000000', 'active', 'crypto');

        $res = $this->getJson('/api/v1/market/ticker')->assertOk()
            ->assertJsonStructure(['data', 'meta' => ['generated_at', 'ttl']])
            ->assertHeader('Cache-Control');

        $this->assertStringContainsString('public', $res->headers->get('Cache-Control'));
        $this->assertSame('0.80000000', $this->pair($res->json(), 'USD / EUR')['rate']);
        $this->assertSame('64120.50000000', $this->pair($res->json(), 'BTC / USD')['rate']);
    }

    public function test_eth_resolves_through_native_alias(): void
    {
        $this->cur('ETH-ERC20', '3000.00000000', 'active', 'crypto');

        $row = $this->pair($this->getJson('/api/v1/market/ticker')->assertOk()->json(), 'ETH / USD');
        $this->assertNotNull($row);
        $this->assertSame('3000.00000000', $row['rate']);
    }

    public function test_pairs_with_missing_inactive_or_zero_rate_currencies_are_skipped(): void
    {
        $this->cur('EUR', '1.25000000');
        $this->cur('GBP', '1.30000000', 'disabled');
        $this->cur('JPY', '0.00000000');
        // AED missing entirely

        $json = $this->getJson('/api/v1/market/ticker')->assertOk()->json();

        $this->assertNotNull($this->pair($json, 'USD / EUR'));
        $this->assertNull($this->pair($json, 'GBP / USD'));
        $this->assertNull($this->pair($json, 'EUR / GBP'));
        $this->assertNull($this->pair($json, 'USD / JPY'));
        $this->assertNull($this->pair($json, 'USD / AED'));
    }

    public function test_change_24h_uses_baseline_between_24_and_48_hours_old(): void
    {
        $btc = $this->cur('BTC', '55000.00000000', 'active', 'crypto');
        $this->history($btc, '50000.00000000', 30);
        $eur = $this->cur('EUR', '1.10000000');
        $gbp = $this->cur('GBP', '1.30000000');
        $this->history($eur, '1.00000000', 30);
        $this->history($gbp, '1.30000000', 30);

        $json = $this->getJson('/api/v1/market/ticker')->assertOk()->json();

        $this->assertEquals(10.0, $this->pair($json, 'BTC / USD')['change_24h']);
        // EUR/GBP: now 1.1/1.3, then 1.0/1.3 → +10%
        $this->assertEquals(10.0, $this->pair($json, 'EUR / GBP')['change_24h']);
        // USD/EUR falls by 1/1.1 → -9.09%
        $this->assertEquals(-9.09, $this->pair($json, 'USD / EUR')['change_24h']);
    }

    public function test_change_is_null_without_baseline_or_with_only_recent_history(): void
    {
        $this->cur('EUR', '1.10000000');
        $btc = $this->cur('BTC', '55000.00000000', 'active', 'crypto');
        $this->history($btc, '50000.00000000', 2);   // too recent to be a 24h baseline

        $json = $this->getJson('/api/v1/market/ticker')->assertOk()->json();

        $this->assertNull($this->pair($json, 'USD / EUR')['change_24h']);
        $this->assertNull($this->pair($json, 'BTC / USD')['change_24h']);
    }

    public function test_stale_or_never_refreshed_rates_are_skipped(): void
    {
        $this->cur('EUR', '1.25000000');
        $gbp = $this->cur('GBP', '1.00000000');
        $gbp->forceFill(['rate_updated_at' => now()->subHours(3)])->save();
        $jpy = $this->cur('JPY', '1.00000000');
        $jpy->forceFill(['rate_updated_at' => null])->save();

        $json = $this->getJson('/api/v1/market/ticker')->assertOk()->json();

        $this->assertNotNull($this->pair($json, 'USD / EUR'));
        $this->assertNull($this->pair($json, 'GBP / USD'));
        $this->assertNull($this->pair($json, 'USD / JPY'));
    }
    public function test_response_is_cached_for_the_ttl(): void
    {
        $eur = $this->cur('EUR', '1.25000000');
        $this->assertSame('0.80000000', $this->pair($this->getJson('/api/v1/market/ticker')->json(), 'USD / EUR')['rate']);

        $eur->update(['rate_to_base' => '2.00000000']);
        $this->assertSame('0.80000000', $this->pair($this->getJson('/api/v1/market/ticker')->json(), 'USD / EUR')['rate']);

        Cache::flush();
        $this->assertSame('0.50000000', $this->pair($this->getJson('/api/v1/market/ticker')->json(), 'USD / EUR')['rate']);
    }

    public function test_empty_result_is_returned_and_not_cached(): void
    {
        $this->getJson('/api/v1/market/ticker')->assertOk()->assertJson(['data' => []]);
        $this->assertFalse(Cache::has('market:ticker'));

        $this->cur('EUR', '1.25000000');
        $this->assertNotNull($this->pair($this->getJson('/api/v1/market/ticker')->json(), 'USD / EUR'));
    }

    public function test_route_is_public_and_uses_ref_data_throttle(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($r) => $r->uri() === 'api/v1/market/ticker');

        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertContains('throttle:ref-data', $middleware);
        $this->assertNotContains('auth:sanctum', $middleware);
    }
}
