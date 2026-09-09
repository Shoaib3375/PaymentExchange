<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExchangeEstimateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Cache::flush();
    }

    public function test_exchange_estimate_requires_valid_parameters(): void
    {
        $this->getJson('/api/v1/exchange/estimate')
            ->assertStatus(422)
            ->assertJson([
                'estimated_amount' => null,
                'rate'             => null,
            ]);
    }

    public function test_exchange_estimate_returns_live_provider_estimate(): void
    {
        config([
            'providers.changenow.enabled' => true,
            'providers.changenow.api_key' => 'test-key',
        ]);

        \App\Models\LiquidityProvider::create([
            'identifier'             => 'changenow',
            'legal_name'             => 'ChangeNOW',
            'status'                 => 'production',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '100000',
            'max_daily_volume'       => '500000',
            'circuit_open'           => false,
            'consecutive_failures'   => 0,
            'active'                 => true,
        ]);

        Http::fake([
            'api.changenow.io/v2/exchange/estimated-amount*' => Http::sequence()
                ->push(['toAmount' => '914.16860860', 'rateId' => 'RATE-123'], 200)
                ->push(['toAmount' => '0.4570843'], 200),
        ]);

        $response = $this->getJson('/api/v1/exchange/estimate?' . http_build_query([
            'sell_asset'   => '1INCH-BEP20',
            'buy_asset'    => '0G-BEP20',
            'sell_amount'  => '2000',
            'sell_network' => 'BEP20',
            'buy_network'  => 'BEP20',
        ]));

        $response->assertStatus(200);
        $this->assertSame('914.16860860', $response->json('estimated_amount'));
        $this->assertSame('1INCH-BEP20', $response->json('sell_asset'));
        $this->assertSame('0G-BEP20', $response->json('buy_asset'));
    }
}
