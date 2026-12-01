<?php

namespace Tests\Feature;

use App\Models\JurisdictionRule;
use Tests\TestCase;

/**
 * End-to-end API test: Quote request → Accept → Create Order → Cancel
 */
class QuoteOrderFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->allowAllJurisdictions();
        \Illuminate\Support\Facades\Cache::flush();
    }

    // ── Quote API ─────────────────────────────────────────────────────────────

    public function test_post_quotes_creates_quote(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ])
            ->assertStatus(201)
            ->assertJsonStructure([
                'quote_id', 'sell_asset', 'buy_asset',
                'sell_amount', 'receive_amount', 'fee',
                'rate', 'status', 'expires_at', 'seconds_until_expiry',
            ])
            ->assertJson(['status' => 'pending', 'sell_asset' => 'USDT', 'buy_asset' => 'USDC']);
    }

    public function test_post_quotes_validates_required_fields(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [])
            ->assertStatus(422);
    }

    public function test_get_quote_by_uuid(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $quoteRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '200',
            ])
            ->assertStatus(201)
            ->json();

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/quotes/{$quoteRes['quote_id']}")
            ->assertStatus(200)
            ->assertJson(['quote_id' => $quoteRes['quote_id']]);
    }

    public function test_cannot_view_another_users_quote(): void
    {
        $this->makeStablecoins();
        $user1 = $this->makeUser();
        $user2 = $this->makeUser(['email' => 'user2@test.com']);

        $quoteRes = $this->actingAs($user1, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ])
            ->json();

        $this->actingAs($user2, 'sanctum')
            ->getJson("/api/v1/quotes/{$quoteRes['quote_id']}")
            ->assertStatus(404);
    }

    public function test_accept_quote_transitions_to_accepted(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $quoteRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '150',
            ])
            ->json();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/quotes/{$quoteRes['quote_id']}/accept")
            ->assertStatus(200)
            ->assertJson(['status' => 'accepted']);
    }

    public function test_cannot_accept_expired_quote_via_api(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $quoteRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ])
            ->json();

        // Force expire
        \App\Models\Quote::where('uuid', $quoteRes['quote_id'])
            ->update(['expires_at' => now()->subMinute()]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/quotes/{$quoteRes['quote_id']}/accept")
            ->assertStatus(422)
            ->assertJson(['code' => 'QUOTE_EXPIRED']);
    }

    // ── Order API ─────────────────────────────────────────────────────────────

    public function test_post_orders_creates_order_from_accepted_quote(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $quoteRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ])
            ->json();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/quotes/{$quoteRes['quote_id']}/accept");

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/orders', [
                'quote_id'            => $quoteRes['quote_id'],
                'destination_address' => 'TDestinationAddress123456',
            ])
            ->assertStatus(201)
            ->assertJsonStructure([
                'order_id', 'sell_asset', 'buy_asset',
                'sell_amount', 'buy_amount', 'status', 'created_at',
            ])
            ->assertJson(['status' => 'awaiting_deposit']);
    }

    public function test_post_orders_requires_accepted_quote(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        // Create quote but do NOT accept it
        $quoteRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ])
            ->json();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/orders', [
                'quote_id'            => $quoteRes['quote_id'],
                'destination_address' => 'TDestAddr',
            ])
            ->assertStatus(422);
    }

    public function test_post_orders_requires_destination_address(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $quoteRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ])
            ->json();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/quotes/{$quoteRes['quote_id']}/accept");

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/orders', [
                'quote_id' => $quoteRes['quote_id'],
                // no destination_address
            ])
            ->assertStatus(422);
    }

    public function test_get_order_shows_details(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $quoteRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ])->json();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/quotes/{$quoteRes['quote_id']}/accept");

        $orderRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/orders', [
                'quote_id'            => $quoteRes['quote_id'],
                'destination_address' => 'TDest123',
            ])->json();

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/orders/{$orderRes['order_id']}")
            ->assertStatus(200)
            ->assertJsonStructure([
                'order_id', 'status', 'sell_amount', 'buy_amount', 'events',
            ]);
    }

    public function test_customer_can_cancel_awaiting_deposit_order(): void
    {
        $this->makeStablecoins();
        $user = $this->makeUser();

        $quoteRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ])->json();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/quotes/{$quoteRes['quote_id']}/accept");

        $orderRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/orders', [
                'quote_id'            => $quoteRes['quote_id'],
                'destination_address' => 'TDest',
            ])->json();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/orders/{$orderRes['order_id']}/cancel", [
                'reason' => 'Changed my mind',
            ])
            ->assertStatus(200)
            ->assertJson(['status' => 'cancelled']);
    }

    public function test_order_list_only_returns_own_orders(): void
    {
        $this->makeStablecoins();
        $user1 = $this->makeUser();
        $user2 = $this->makeUser(['email' => 'other@test.com']);

        // Create one order for user1
        $quoteRes = $this->actingAs($user1, 'sanctum')
            ->postJson('/api/v1/quotes', ['sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100'])->json();
        $this->actingAs($user1, 'sanctum')->postJson("/api/v1/quotes/{$quoteRes['quote_id']}/accept");
        $this->actingAs($user1, 'sanctum')->postJson('/api/v1/orders', ['quote_id' => $quoteRes['quote_id'], 'destination_address' => 'TD']);

        // User2 should see empty list
        $this->actingAs($user2, 'sanctum')
            ->getJson('/api/v1/orders')
            ->assertStatus(200)
            ->assertJson(['meta' => ['total' => 0]]);
    }

    // ── Jurisdiction blocking ─────────────────────────────────────────────────

    public function test_quote_blocked_for_restricted_jurisdiction(): void
    {
        $this->makeStablecoins();

        // Override: block all, no allow rule
        JurisdictionRule::create([
            'country_code'       => 'KP',
            'customer_type'      => '*',
            'product'            => '*',
            'asset_code'         => '*',
            'allowed'            => false,
            'kyc_level_required' => 0,
            'active'             => true,
        ]);

        \Illuminate\Support\Facades\Cache::flush();

        $user = $this->makeUser(['country' => 'KP']);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '100',
            ])
            ->assertStatus(403)
            ->assertJson(['code' => 'JURISDICTION_BLOCKED']);
    }

    // ── Admin endpoints ───────────────────────────────────────────────────────

    public function test_admin_can_view_all_quotes(): void
    {
        $this->makeStablecoins();
        $user  = $this->makeUser();
        $admin = $this->makeAdmin();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/quotes', ['sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/quotes')
            ->assertStatus(200);
    }

    public function test_admin_can_view_all_orders(): void
    {
        $this->makeStablecoins();
        $admin = $this->makeAdmin();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/orders')
            ->assertStatus(200);
    }

    // ── Guest / bearer quotes + provider comparison ───────────────────────────

    public function test_guest_quote_has_public_provider_quotes_but_no_snapshot(): void
    {
        $this->makeStablecoins();

        $this->postJson('/api/v1/quotes', [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
        ])
            ->assertStatus(201)
            ->assertJsonPath('provider_quotes', [])
            ->assertJsonMissingPath('provider_quotes_snapshot');

        $this->assertDatabaseHas('quotes', ['user_id' => null, 'status' => 'pending']);
    }

    public function test_bearer_token_quote_stores_user_and_can_be_accepted(): void
    {
        $this->makeStablecoins();
        $user  = $this->makeUser();
        $token = $user->createToken('test')->plainTextToken;

        $quoteRes = $this->withToken($token)
            ->postJson('/api/v1/quotes', [
                'sell_asset'  => 'USDT',
                'buy_asset'   => 'USDC',
                'sell_amount' => '150',
            ])
            ->assertStatus(201)
            ->assertJsonPath('provider_quotes_snapshot', [])
            ->json();

        $this->assertDatabaseHas('quotes', ['uuid' => $quoteRes['quote_id'], 'user_id' => $user->id]);

        $this->withToken($token)
            ->postJson("/api/v1/quotes/{$quoteRes['quote_id']}/accept")
            ->assertStatus(200)
            ->assertJson(['status' => 'accepted']);
    }

    public function test_provider_quotes_are_sanitized_sorted_and_flag_selected_and_best(): void
    {
        $this->makeStablecoins();
        $user  = $this->makeUser();
        $token = $user->createToken('test')->plainTextToken;

        $quoteId = $this->withToken($token)
            ->postJson('/api/v1/quotes', ['sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100'])
            ->json('quote_id');

        \App\Models\Quote::where('uuid', $quoteId)->update([
            'selected_provider_identifier' => 'changenow',
            'provider_quotes_snapshot'     => json_encode([
                'changenow'  => ['provider_id' => 1, 'buy_amount' => '98.0', 'provider_fee' => '0', 'network_cost' => '0',
                                 'rate' => '0.98', 'provider_quote_id' => 'SECRET-1', 'name' => 'ChangeNOW',
                                 'customer_output' => '98.00000000', 'rate_type' => 'floating', 'eta_minutes' => 12],
                'simpleswap' => ['provider_id' => 2, 'buy_amount' => '99.5', 'provider_fee' => '0', 'network_cost' => '0',
                                 'rate' => '0.995', 'provider_quote_id' => 'SECRET-2', 'name' => 'SimpleSwap',
                                 'customer_output' => '99.50000000', 'rate_type' => 'fixed', 'eta_minutes' => 15],
            ]),
        ]);

        $res = $this->withToken($token)->getJson("/api/v1/quotes/{$quoteId}")->assertStatus(200);

        $res->assertJsonPath('provider_quotes.0.provider', 'simpleswap')
            ->assertJsonPath('provider_quotes.0.is_best', true)
            ->assertJsonPath('provider_quotes.0.is_selected', false)
            ->assertJsonPath('provider_quotes.0.rate', '0.99500000')
            ->assertJsonPath('provider_quotes.1.provider', 'changenow')
            ->assertJsonPath('provider_quotes.1.is_selected', true)
            ->assertJsonPath('provider_quotes.1.eta_minutes', 12)
            ->assertJsonPath('provider_quotes.1.status', 'ok');

        $this->assertStringNotContainsString('SECRET-', json_encode($res->json('provider_quotes')));
    }

    public function test_invalid_provider_param_is_rejected(): void
    {
        $this->makeStablecoins();

        $this->postJson('/api/v1/quotes', [
            'sell_asset'  => 'USDT',
            'buy_asset'   => 'USDC',
            'sell_amount' => '100',
            'provider'    => 'x y',
        ])->assertStatus(422)->assertJsonValidationErrors('provider');
    }

    // ── Live pairs with stubbed adapters ──────────────────────────────────────

    /** Make USDT/USDC live, create routable providers and bind a factory returning stub adapters. */
    private function setUpLivePairWithProviders(array $amountsByProvider): void
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $usdt->update(['source' => 'live']);
        $usdc->update(['source' => 'live']);

        $adapters = [];
        foreach ($amountsByProvider as $identifier => $amount) {
            \App\Models\LiquidityProvider::create([
                'identifier'             => $identifier,
                'legal_name'             => ucfirst($identifier) . ' Ltd',
                'status'                 => 'production',
                'risk_rating'            => 'low',
                'max_unsettled_exposure' => '100000',
                'max_daily_volume'       => '500000',
                'circuit_open'           => false,
                'consecutive_failures'   => 0,
                'active'                 => true,
            ]);
            $adapters[$identifier] = new class($identifier, $amount) implements \App\Contracts\LiquidityProviderInterface {
                public function __construct(private string $id, private string $amount) {}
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
                public function createExecution(\App\Models\Order $o): array { return []; }
                public function getDepositInstructions(\App\Models\Order $o): array { return []; }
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

        $factory = $this->createMock(\App\Exchange\ProviderAdapterFactory::class);
        $factory->method('registeredIdentifiers')->willReturn(array_keys($amountsByProvider));
        $factory->method('makeForProvider')->willReturnCallback(
            fn (\App\Models\LiquidityProvider $p) => $adapters[$p->identifier]
        );
        $this->app->instance(\App\Exchange\ProviderAdapterFactory::class, $factory);
    }

    public function test_guest_sees_populated_sanitized_provider_quotes_without_snapshot(): void
    {
        $this->setUpLivePairWithProviders(['changenow' => '98.00', 'simpleswap' => '99.50']);

        $res = $this->postJson('/api/v1/quotes', [
            'sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100',
        ])->assertStatus(201)->assertJsonMissingPath('provider_quotes_snapshot');

        $this->assertCount(2, $res->json('provider_quotes'));
        $this->assertSame('simpleswap', $res->json('provider_quotes.0.provider'));
        $this->assertStringNotContainsString('SECRET-', json_encode($res->json()));
        $this->assertDatabaseHas('quotes', ['uuid' => $res->json('quote_id'), 'user_id' => null]);
    }

    public function test_unroutable_provider_is_rejected_without_creating_a_quote(): void
    {
        $this->setUpLivePairWithProviders(['changenow' => '98.00', 'simpleswap' => '99.50']);
        $before = \App\Models\Quote::count();

        $this->postJson('/api/v1/quotes', [
            'sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100', 'provider' => 'godex',
        ])->assertStatus(422)->assertJson(['code' => 'QUOTE_INVALID']);

        $this->assertSame($before, \App\Models\Quote::count());
    }

    public function test_chosen_provider_is_selected_and_quote_can_be_accepted(): void
    {
        $this->setUpLivePairWithProviders(['changenow' => '98.00', 'simpleswap' => '99.50']);
        $user  = $this->makeUser();
        $token = $user->createToken('test')->plainTextToken;

        $res = $this->withToken($token)->postJson('/api/v1/quotes', [
            'sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100', 'provider' => 'changenow',
        ])->assertStatus(201)->assertJsonPath('selected_provider_identifier', 'changenow');

        $selected = collect($res->json('provider_quotes'))->where('is_selected', true);
        $this->assertCount(1, $selected);
        $this->assertSame('changenow', $selected->first()['provider']);

        $this->withToken($token)
            ->postJson("/api/v1/quotes/{$res->json('quote_id')}/accept")
            ->assertStatus(200)
            ->assertJson(['status' => 'accepted']);
    }

    // ── Jurisdiction with bearer token ────────────────────────────────────────

    public function test_bearer_token_user_from_blocked_country_gets_403_on_quotes(): void
    {
        $this->makeStablecoins();

        JurisdictionRule::create([
            'country_code' => 'KP', 'customer_type' => '*', 'product' => '*', 'asset_code' => '*',
            'allowed' => false, 'kyc_level_required' => 0, 'active' => true,
        ]);
        \Illuminate\Support\Facades\Cache::flush();

        $token = $this->makeUser(['country' => 'KP'])->createToken('test')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/quotes', ['sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => '100'])
            ->assertStatus(403)
            ->assertJson(['code' => 'JURISDICTION_BLOCKED']);
    }

    public function test_currencies_expose_native_display_code_and_network_label(): void
    {
        foreach (['ETH-ERC20' => 'Ethereum', 'ETH-ARB' => 'Ethereum (Arbitrum)', 'USDT-ERC20' => 'Tether'] as $code => $name) {
            \App\Models\Currency::factory()->create(['code' => $code, 'name' => $name, 'status' => 'active', 'source' => 'live']);
        }

        $items = collect($this->getJson('/api/v1/currencies')->assertStatus(200)->json('data'))->keyBy('code');

        $this->assertSame('ETH', $items['ETH-ERC20']['display_code']);
        $this->assertSame('Ethereum', $items['ETH-ERC20']['network_label']);
        $this->assertSame('ETH-ARB', $items['ETH-ARB']['display_code']);
        $this->assertNull($items['ETH-ARB']['network_label']);
        $this->assertSame('USDT-ERC20', $items['USDT-ERC20']['display_code']);
    }
}
