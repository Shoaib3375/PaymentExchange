<?php

declare(strict_types=1);

namespace Tests\Feature\GuestExchange;

use App\Models\JurisdictionRule;
use App\Models\LiquidityProvider;
use App\Services\GuestLimitService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Unit\Architecture\GuestFilesDoNotReferenceGovernanceTest;

/**
 * Requirement 5/7: CHARACTERIZATION of the controls that run for guest transactions today. These
 * tests record current behavior so that any future removal or addition is detected by a failing test.
 * They are not policy and assert nothing about AML, sanctions or regulatory compliance. Which
 * controls SHOULD apply is an owner/compliance decision (GUEST_EXCHANGE_PRODUCT_REQUIREMENT.md).
 */
#[Group('guest-exchange-regression')]
class GuestControlsBaselineTest extends TestCase
{
    use GuestFlowHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestFlow();
    }

    public function test_current_guest_limit_controls_are_unchanged(): void
    {
        $svc = app(GuestLimitService::class);

        config(['exchange.guest_max_order_usd' => '5000']);
        $this->assertSame('5000.00', $svc->limitUsd(null), 'platform cap only, no provider');

        $provider = new LiquidityProvider(['no_kyc_limit_usd' => '1200']);
        $this->assertSame('1200.00', $svc->limitUsd($provider), 'lower provider limit wins');

        $provider = new LiquidityProvider(['no_kyc_limit_usd' => '9000']);
        $this->assertSame('5000.00', $svc->limitUsd($provider), 'lower platform cap wins');

        config(['exchange.guest_max_order_usd' => 'not-a-number']);
        $this->assertSame('5000.00', $svc->limitUsd(null), 'invalid cap falls back to 5000');

        $pegged = (new \ReflectionClassConstant(GuestLimitService::class, 'USD_PEGGED'))->getValue();
        $this->assertSame(['USDT', 'USDC', 'DAI', 'BUSD', 'TUSD', 'FDUSD'], $pegged);
    }

    public function test_current_guest_limit_fails_closed_when_amount_cannot_be_valued(): void
    {
        $this->liveProviders();
        $this->mock(GuestLimitService::class, function ($m) {
            $m->shouldReceive('limitUsd')->andReturn('5000.00');
            $m->shouldReceive('amountUsd')->andReturn(null);
        });

        $q = $this->guestQuote();
        $this->guestCreate($q['quote_id'])->assertStatus(422)->assertJsonPath('code', 'GUEST_LIMIT_UNVERIFIABLE');
    }

    public function test_current_guest_rate_limit_controls_are_unchanged(): void
    {
        $expected = ['guest-order-create' => [10, 3600], 'guest-order-read' => [120, 60], 'guest-exchange' => [20, 3600], 'quotes' => [10, 60]];

        foreach ($expected as $name => [$attempts, $decay]) {
            $limit = Arr::wrap(RateLimiter::limiter($name)(Request::create('/', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7'])))[0];
            $this->assertSame($attempts, $limit->maxAttempts, "{$name} attempts");
            $this->assertSame($decay, $limit->decaySeconds, "{$name} window");
        }
    }

    public function test_current_guest_route_middleware_controls_are_unchanged(): void
    {
        $expected = [
            'POST api/v1/quotes' => ['jurisdiction', 'throttle:quotes'],
            'POST api/v1/guest/orders' => ['jurisdiction', 'throttle:guest-order-create'],
            'GET api/v1/guest/orders/{order}' => ['throttle:guest-order-read'],
            'POST api/v1/guest/orders/{order}/cancel' => ['throttle:guest-order-read'],
            'POST api/v1/guest/exchange' => ['throttle:guest-exchange'],
            'GET api/v1/guest/exchange/{reference}' => ['throttle:guest-exchange'],
            'POST api/v1/guest/exchange/{reference}/proof' => ['throttle:guest-exchange'],
        ];

        $found = [];
        foreach (app('router')->getRoutes() as $route) {
            $key = (in_array('POST', $route->methods(), true) ? 'POST ' : 'GET ').$route->uri();
            if (isset($expected[$key])) {
                $found[$key] = $route->gatherMiddleware();
            }
        }
        $this->assertSame(array_keys($expected), array_values(array_intersect(array_keys($expected), array_keys($found))));
        foreach ($expected as $key => $required) {
            foreach ($required as $mw) {
                $this->assertContains($mw, array_map('strval', $found[$key]), "{$key} lost {$mw}");
            }
        }
    }

    public function test_current_guest_jurisdiction_controls_are_unchanged(): void
    {
        // Defaults and keys (env may override the value, so assert the contract, not the env).
        $this->assertContains(config('exchange.guest_unknown_country_policy'), ['allow', 'deny']);
        $this->assertNotEmpty(config('exchange.guest_country_header'));
        $this->assertNotNull(config('exchange.trust_country_header'));

        // Untrusted header: no country check for the guest (country unknown, policy allow by default).
        $this->liveProviders();
        config(['exchange.trust_country_header' => false, 'exchange.guest_unknown_country_policy' => 'allow']);
        $this->guestQuote();

        // Trusted header + blocking rule: the guest is rejected (existing check still runs).
        JurisdictionRule::create([
            'country_code' => 'KP', 'customer_type' => '*', 'product' => '*', 'asset_code' => '*',
            'allowed' => false, 'kyc_level_required' => 0, 'active' => true, 'reason' => 'baseline',
        ]);
        Cache::flush();
        config(['exchange.trust_country_header' => true]);
        $this->flushHeaders();
        $this->withHeaders(['CF-IPCountry' => 'KP'])->postJson('/api/v1/quotes', [
            'sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100',
        ])->assertStatus(403)->assertJsonPath('code', 'JURISDICTION_BLOCKED');
    }

    /**
     * CHARACTERIZATION: no sanctions-screening, fraud-scoring or AML service class is referenced by the
     * guest-only files today. If one is added (or the existing guard changes) this test fails and the
     * owner must be told. This does not claim that such controls exist elsewhere or are sufficient.
     */
    public function test_current_guest_files_reference_no_sanctions_fraud_or_aml_services_characterization(): void
    {
        $pattern = '/\b(Sanction\w*|Fraud\w*|Aml\w*|AMLScreen\w*|RiskScor\w*|Chainalysis\w*|Ofac\w*)\b/';
        foreach (GuestFilesDoNotReferenceGovernanceTest::guestFiles() as $file) {
            $this->assertDoesNotMatchRegularExpression($pattern, (string) file_get_contents($file), $file);
        }
    }
}
