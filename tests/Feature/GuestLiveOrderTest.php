<?php

namespace Tests\Feature;

use App\Models\JurisdictionRule;
use App\Models\LedgerPosting;
use App\Models\Order;
use App\Models\Quote;
use App\Services\GuestLimitService;
use App\Services\OrderService;
use App\Services\SettingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\StubsLiveProviders;
use Tests\TestCase;

/**
 * Guest (no account, no token, no KYC) LIVE orders.
 * Provider adapters are stubbed; no HTTP leaves the process.
 */
class GuestLiveOrderTest extends TestCase
{
    use StubsLiveProviders;

    private const DEST = 'TGuestDestinationAddress1234567890';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        RateLimiter::clear('guest-order');
        $this->allowAllJurisdictions();
    }

    private function live(array $providers = ['changenow' => '98.00', 'simpleswap' => '99.50'], array $limits = []): void
    {
        $this->setUpLivePairWithProviders($providers, $limits);
    }

    private function quote(string $provider = 'changenow', string $amount = '100', array $headers = []): array
    {
        $this->flushHeaders();

        return $this->withHeaders($headers)->postJson('/api/v1/quotes', [
            'sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => $amount, 'provider' => $provider,
        ])->assertStatus(201)->json();
    }

    private function createOrder(string $quoteId, array $extra = [], array $headers = [])
    {
        $this->flushHeaders();

        return $this->withHeaders($headers)->postJson('/api/v1/guest/orders', array_merge([
            'quote_id' => $quoteId, 'destination_address' => self::DEST,
        ], $extra));
    }

    private function guestOrder(string $provider = 'changenow', string $amount = '100'): array
    {
        $q   = $this->quote($provider, $amount);
        $res = $this->createOrder($q['quote_id'])->assertStatus(201);

        return $res->json();
    }

    // ── 1. create without token / KYC ────────────────────────────────────────

    public function test_guest_creates_order_with_chosen_provider_without_token_or_kyc(): void
    {
        $this->live();
        $q = $this->quote('changenow'); // changenow is NOT the best (simpleswap pays more)

        $res = $this->createOrder($q['quote_id'])->assertStatus(201)
            ->assertJsonPath('status', 'awaiting_deposit')
            ->assertJsonPath('provider', 'changenow')
            ->assertJsonPath('is_guest', true)
            ->assertJsonPath('deposit_instructions.address', 'TStubDepositchangenowAddr');

        $this->assertSame(40, strlen($res->json('guest_token')));
        $order = Order::where('uuid', $res->json('order_id'))->firstOrFail();
        $this->assertNull($order->user_id);
        $this->assertSame(hash('sha256', $res->json('guest_token')), $order->guest_token_hash);
        $this->assertSame(
            \App\Models\LiquidityProvider::where('identifier', 'changenow')->value('id'),
            $order->provider_id,
        );
        $this->assertSame('accepted', Quote::where('uuid', $q['quote_id'])->value('status'));
        $this->assertStringNotContainsString('guest_token_hash', json_encode($res->json()));
        $this->assertNull($res->json('idempotency_key'));
    }

    // ── 2. read access ────────────────────────────────────────────────────────

    public function test_guest_reads_own_order_and_bad_tokens_are_indistinguishable_404(): void
    {
        $this->live();
        $mine  = $this->guestOrder('changenow');
        $other = $this->guestOrder('simpleswap');

        $this->getJson("/api/v1/guest/orders/{$mine['order_id']}", ['X-Guest-Token' => $mine['guest_token']])
            ->assertStatus(200)
            ->assertJsonPath('order_id', $mine['order_id'])
            ->assertJsonMissingPath('guest_token');

        $bodies = [
            $this->getJson("/api/v1/guest/orders/{$mine['order_id']}"),
            $this->getJson("/api/v1/guest/orders/{$mine['order_id']}", ['X-Guest-Token' => 'wrong']),
            $this->getJson("/api/v1/guest/orders/{$mine['order_id']}", ['X-Guest-Token' => $other['guest_token']]),
            $this->getJson('/api/v1/guest/orders/00000000-0000-0000-0000-000000000000', ['X-Guest-Token' => $mine['guest_token']]),
            $this->getJson('/api/v1/guest/orders/not-a-uuid', ['X-Guest-Token' => $mine['guest_token']]),
        ];
        foreach ($bodies as $r) {
            $r->assertStatus(404)->assertExactJson(['message' => 'Not found.']);
        }
        $this->assertStringNotContainsString($mine['guest_token'], $bodies[0]->getContent());
    }

    // ── 3. quote ownership / reuse / expiry ───────────────────────────────────

    public function test_logged_in_users_quote_is_rejected_by_guest_endpoint(): void
    {
        $this->live();
        $token = $this->makeUser()->createToken('t')->plainTextToken;
        $q = $this->withToken($token)->postJson('/api/v1/quotes', [
            'sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100', 'provider' => 'changenow',
        ])->assertStatus(201)->json();

        $this->createOrder($q['quote_id'])->assertStatus(404);
        $this->assertSame(0, Order::count());
    }

    public function test_reused_quote_returns_409_and_expired_quote_422(): void
    {
        $this->live();
        $q = $this->quote();
        $this->createOrder($q['quote_id'])->assertStatus(201);
        $this->createOrder($q['quote_id'])->assertStatus(409)->assertJsonPath('code', 'ORDER_EXISTS');

        $q2 = $this->quote();
        Quote::where('uuid', $q2['quote_id'])->update(['expires_at' => now()->subMinute()]);
        $this->createOrder($q2['quote_id'])->assertStatus(422)->assertJsonPath('code', 'QUOTE_EXPIRED');
    }

    // ── 4. amount cap ─────────────────────────────────────────────────────────

    public function test_amount_above_provider_no_kyc_limit_is_rejected_and_at_limit_passes(): void
    {
        $this->live(['changenow' => '98.00'], ['changenow' => '100']);

        $over = $this->quote('changenow', '150');
        $this->createOrder($over['quote_id'])->assertStatus(422)
            ->assertJsonPath('code', 'GUEST_LIMIT_EXCEEDED')
            ->assertJsonPath('limit_usd', '100.00')
            ->assertJsonPath('message', 'Amounts above $100 need verification. Create an account or reduce the amount.');
        $this->assertSame('pending', Quote::where('uuid', $over['quote_id'])->value('status'), 'quote must not be consumed');

        // The quote itself advertises the cap so the UI can grey the provider out.
        $this->assertSame('100.00', $over['guest_limit_usd']);
        $this->assertSame('150.00', $over['amount_usd']);
        $this->assertSame('100.00', $over['provider_quotes'][0]['guest_limit_usd']);

        $at = $this->quote('changenow', '100');
        $this->createOrder($at['quote_id'])->assertStatus(201);
    }

    public function test_lower_platform_cap_wins_over_higher_provider_limit(): void
    {
        $this->live(['changenow' => '98.00'], ['changenow' => '3000']);
        config(['exchange.guest_max_order_usd' => '50']);

        $q = $this->quote('changenow', '100');
        $this->createOrder($q['quote_id'])->assertStatus(422)
            ->assertJsonPath('code', 'GUEST_LIMIT_EXCEEDED')
            ->assertJsonPath('limit_usd', '50.00');
    }

    public function test_unvaluable_amount_fails_closed(): void
    {
        $this->live();
        $q = $this->quote();

        $this->mock(GuestLimitService::class, function ($m) {
            $m->shouldReceive('limitUsd')->andReturn('5000.00');
            $m->shouldReceive('amountUsd')->andReturn(null);
        });

        $this->createOrder($q['quote_id'])->assertStatus(422)->assertJsonPath('code', 'GUEST_LIMIT_UNVERIFIABLE');
        $this->assertSame(0, Order::count());
    }

    // ── 5. jurisdiction still runs for guests ─────────────────────────────────

    public function test_blocked_country_header_is_rejected_on_quotes_and_guest_orders_when_trusted(): void
    {
        $this->live();
        JurisdictionRule::create([
            'country_code' => 'KP', 'customer_type' => '*', 'product' => '*', 'asset_code' => '*',
            'allowed' => false, 'kyc_level_required' => 0, 'active' => true, 'reason' => 'Sanctioned',
        ]);
        Cache::flush();
        config(['exchange.trust_country_header' => true]);
        $kp = ['CF-IPCountry' => 'KP'];

        $this->withHeaders($kp)->postJson('/api/v1/quotes', [
            'sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100',
        ])->assertStatus(403)->assertJsonPath('code', 'JURISDICTION_BLOCKED');

        $q = $this->quote(); // US-less (no header) guest quote is allowed under the default 'allow' policy
        $this->createOrder($q['quote_id'], [], $kp)->assertStatus(403)->assertJsonPath('code', 'JURISDICTION_BLOCKED');
        $this->assertSame(0, Order::count());

        // Allowed country passes and is recorded for audit.
        $res = $this->createOrder($q['quote_id'], [], ['CF-IPCountry' => 'DE'])->assertStatus(201);
        $this->assertSame('DE', Order::where('uuid', $res->json('order_id'))->value('created_from_country'));
    }

    public function test_country_header_is_ignored_when_not_trusted(): void
    {
        $this->live();
        JurisdictionRule::create([
            'country_code' => 'KP', 'customer_type' => '*', 'product' => '*', 'asset_code' => '*',
            'allowed' => false, 'kyc_level_required' => 0, 'active' => true,
        ]);
        Cache::flush();
        config(['exchange.trust_country_header' => false]);

        $this->quote('changenow', '100', ['CF-IPCountry' => 'KP']);
    }

    public function test_unknown_country_follows_policy(): void
    {
        $this->live();
        config(['exchange.trust_country_header' => true, 'exchange.guest_unknown_country_policy' => 'deny']);

        $this->postJson('/api/v1/quotes', [
            'sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100',
        ])->assertStatus(403)->assertJsonPath('code', 'JURISDICTION_BLOCKED');
        $this->withHeaders(['CF-IPCountry' => 'XX'])->postJson('/api/v1/quotes', [
            'sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100',
        ])->assertStatus(403);

        config(['exchange.guest_unknown_country_policy' => 'allow']);
        $this->quote();
    }

    // ── 6. logged-in rules unchanged ──────────────────────────────────────────

    public function test_logged_in_endpoints_still_require_auth_and_isolate_users(): void
    {
        $this->live();
        $this->postJson('/api/v1/orders', ['quote_id' => 'x', 'destination_address' => 'y'])->assertStatus(401);
        $this->postJson('/api/v1/quotes/abc/accept')->assertStatus(401);
        $this->getJson('/api/v1/orders/abc')->assertStatus(401);

        $guest = $this->guestOrder();

        $user  = $this->makeUser();
        $other = $this->makeUser(['email' => 'other@test.com']);
        $tUser = $user->createToken('t')->plainTextToken;

        // A logged-in user cannot read a guest order through the user endpoint.
        $this->withToken($tUser)->getJson("/api/v1/orders/{$guest['order_id']}")->assertStatus(404);
        $this->withToken($tUser)->postJson("/api/v1/orders/{$guest['order_id']}/cancel")->assertStatus(404);
        $this->assertSame(0, count($this->withToken($tUser)->getJson('/api/v1/orders')->assertStatus(200)->json('data')));

        // A guest cannot read a user's order via the guest endpoint, even with a guessed token.
        $q = $this->withToken($tUser)->postJson('/api/v1/quotes', [
            'sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100', 'provider' => 'changenow',
        ])->json();
        $this->withToken($tUser)->postJson("/api/v1/quotes/{$q['quote_id']}/accept")->assertStatus(200);
        $uo = $this->withToken($tUser)->postJson('/api/v1/orders', [
            'quote_id' => $q['quote_id'], 'destination_address' => self::DEST,
        ])->assertStatus(201)->json();
        $this->getJson("/api/v1/guest/orders/{$uo['order_id']}", ['X-Guest-Token' => $guest['guest_token']])->assertStatus(404);
        $this->getJson("/api/v1/guest/orders/{$uo['order_id']}")->assertStatus(404);

        // Other user still cannot read the first user's order.
        $this->actingAs($other, 'sanctum')->getJson("/api/v1/orders/{$uo['order_id']}")->assertStatus(404);
    }

    // ── 7. classic pair / kill switch ─────────────────────────────────────────

    public function test_classic_pair_is_not_available_to_guests(): void
    {
        $this->makeStablecoins(); // source stays 'classic'
        $q = $this->postJson('/api/v1/quotes', [
            'sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100',
        ])->assertStatus(201)->json();

        $this->createOrder($q['quote_id'])->assertStatus(422)->assertJsonPath('code', 'GUEST_NOT_AVAILABLE');
    }

    public function test_kill_switch_disables_guest_orders(): void
    {
        $this->live();
        $q = $this->quote();
        SettingService::update(['guest_exchange_enabled' => false]);
        Cache::flush();
        SettingService::update(['guest_exchange_enabled' => false]);

        $this->createOrder($q['quote_id'])->assertStatus(403);
    }

    // ── 8. cancel ─────────────────────────────────────────────────────────────

    public function test_guest_cancel_requires_token(): void
    {
        $this->live();
        $o = $this->guestOrder();

        $this->postJson("/api/v1/guest/orders/{$o['order_id']}/cancel")->assertStatus(404);
        $this->postJson("/api/v1/guest/orders/{$o['order_id']}/cancel", [], ['X-Guest-Token' => $o['guest_token']])
            ->assertStatus(200)->assertJsonPath('status', 'cancelled');
        $this->assertDatabaseHas('order_events', ['to_status' => 'cancelled', 'actor_type' => 'guest', 'actor_id' => null]);
    }

    // ── 9. throttle ───────────────────────────────────────────────────────────

    public function test_eleventh_create_from_one_ip_is_throttled(): void
    {
        $this->live();
        for ($i = 0; $i < 10; $i++) {
            $this->createOrder('00000000-0000-4000-8000-000000000000')->assertStatus(404);
        }
        $this->createOrder('00000000-0000-4000-8000-000000000000')->assertStatus(429);
    }

    // ── 10. ledger skipped for guest orders ──────────────────────────────────

    public function test_deposit_confirmation_on_guest_order_writes_no_ledger_rows(): void
    {
        $this->live();
        $o = $this->guestOrder();
        Queue::fake();

        $svc   = app(OrderService::class);
        $order = Order::where('uuid', $o['order_id'])->firstOrFail();
        $before = LedgerPosting::count();

        $order = $svc->markDepositDetected($order, 'txid-1');
        $order = $svc->markDepositConfirmed($order, 3);

        $this->assertSame('deposit_confirmed', $order->status);
        $this->assertSame($before, LedgerPosting::count());
        Queue::assertPushed(\App\Jobs\ExecuteProviderOrder::class);
    }

    // ── 11. admin listing ─────────────────────────────────────────────────────

    public function test_admin_order_list_includes_guest_order_without_user(): void
    {
        $this->live();
        $o = $this->guestOrder();

        $res = $this->actingAs($this->makeAdmin(), 'sanctum')->getJson('/api/v1/admin/orders')->assertStatus(200);
        $row = collect($res->json('data'))->firstWhere('order_id', $o['order_id']);
        $this->assertNotNull($row);
        $this->assertArrayNotHasKey('user', $row);
        $this->assertTrue($row['is_guest']);
    }

    // ── 12. email + refund address ────────────────────────────────────────────

    public function test_email_and_refund_address_are_persisted_and_reach_the_adapter(): void
    {
        $this->live();
        $q = $this->quote('simpleswap');

        $res = $this->createOrder($q['quote_id'], [
            'refund_address' => 'TRefundAddress1234567890abcdef',
            'email'          => 'guest@example.com',
        ])->assertStatus(201);

        $this->assertDatabaseHas('orders', [
            'uuid'           => $res->json('order_id'),
            'refund_address' => 'TRefundAddress1234567890abcdef',
            'guest_email'    => 'guest@example.com',
        ]);
        $this->assertSame('TRefundAddress1234567890abcdef', $this->executedOrders[0]['refund_address']);
        $this->assertSame('simpleswap', $this->executedOrders[0]['provider']);
        $this->assertStringNotContainsString('guest@example.com', json_encode($res->json()));
    }

    public function test_invalid_email_is_rejected(): void
    {
        $this->live();
        $q = $this->quote();
        $this->createOrder($q['quote_id'], ['email' => 'not-an-email'])->assertStatus(422);
    }
}
