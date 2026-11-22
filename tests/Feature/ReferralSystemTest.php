<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRequest;
use App\Models\ReferralReward;
use App\Models\User;
use App\Services\ExchangeService;
use App\Services\ReferralService;
use App\Services\SettingService;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReferralSystemTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['mail.default' => 'array']);
    }

    public function test_user_registration_with_referral_code_sets_referrer(): void
    {
        $referrer = $this->makeUser([
            'username' => 'alice',
            'referral_code' => 'ALICE123',
        ]);

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Bob Test',
            'username' => 'bobtest',
            'email' => 'bob@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'country' => 'US',
            'referral_code' => 'ALICE123',
        ]);

        $response->assertStatus(201);
        $user = User::where('username', 'bobtest')->first();
        $this->assertNotNull($user);
        $this->assertEquals($referrer->id, $user->referred_by);
        $this->assertNotEmpty($user->referral_code);
    }

    public function test_user_registration_with_username_sets_referrer(): void
    {
        $referrer = $this->makeUser([
            'username' => 'charlie',
            'referral_code' => 'CHARLIE99',
        ]);

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Dave Test',
            'username' => 'davetest',
            'email' => 'dave@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'country' => 'US',
            'referral_code' => 'charlie',
        ]);

        $response->assertStatus(201);
        $user = User::where('username', 'davetest')->first();
        $this->assertNotNull($user);
        $this->assertEquals($referrer->id, $user->referred_by);
    }

    public function test_completed_exchange_awards_two_percent_commission_to_referrer(): void
    {
        $referrer = $this->makeUser(['username' => 'referrer_user']);
        $referred = $this->makeUser([
            'username' => 'referred_user',
            'referred_by' => $referrer->id,
        ]);
        $admin = $this->makeAdmin();

        $usd = Currency::factory()->create([
            'code' => 'USD',
            'name' => 'US Dollar',
            'symbol' => '$',
            'type' => 'fiat',
            'status' => 'active',
            'conversion_rate' => '1.00000000',
        ]);
        $bdt = Currency::factory()->create([
            'code' => 'BDT',
            'name' => 'Bangladeshi Taka',
            'symbol' => '৳',
            'type' => 'fiat',
            'status' => 'active',
            'conversion_rate' => '120.00000000',
        ]);

        $exchangeRequest = ExchangeRequest::create([
            'reference' => 'EX-REF-100',
            'user_id' => $referred->id,
            'type' => 'buy',
            'from_currency_id' => $usd->id,
            'to_currency_id' => $bdt->id,
            'amount' => '100.00000000',
            'rate' => '120.00000000',
            'fee' => '2.00000000',
            'receive_amount' => '11760.00000000',
            'status' => 'approved',
        ]);

        $referredWallet = \App\Models\Wallet::create([
            'user_id' => $referred->id,
            'currency_id' => $usd->id,
            'balance' => '500.00000000',
            'status' => 'active',
        ]);

        // Complete the exchange
        /** @var ExchangeService $exchangeService */
        $exchangeService = app(ExchangeService::class);
        $completed = $exchangeService->complete($exchangeRequest, $admin);

        $this->assertEquals('completed', $completed->status);

        // Verify referral reward is generated: 2% of 100 USD = 2.00000000 USD
        $reward = ReferralReward::where('exchange_request_id', $exchangeRequest->id)->first();
        $this->assertNotNull($reward);
        $this->assertEquals($referrer->id, $reward->referrer_id);
        $this->assertEquals($referred->id, $reward->referred_id);
        $this->assertEquals('2.00000000', (string) $reward->amount);
        $this->assertEquals('2.00', (string) $reward->commission_rate);
        $this->assertEquals('completed', $reward->status);

        // Verify wallet balance of referrer is credited with 2 USD
        $referrerWallet = $referrer->wallets()->where('currency_id', $usd->id)->first();
        $this->assertNotNull($referrerWallet);
        $this->assertEquals('2.00000000', (string) $referrerWallet->balance);
    }

    public function test_customer_can_fetch_referral_stats(): void
    {
        $user = $this->makeUser(['username' => 'vip_referrer']);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/me/referrals');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [
                'referral_code',
                'referral_link',
                'referrals_count',
                'active_referrals_count',
                'commission_rate',
                'earnings',
                'friends',
                'rewards',
            ],
        ]);
    }

    public function test_admin_can_view_stats_and_update_settings(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin);

        // Get admin stats
        $res = $this->getJson('/api/v1/admin/referrals/stats');
        $res->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'total_referrals',
                    'total_active_referrers',
                    'total_rewards_count',
                    'earnings_by_currency',
                    'top_referrers',
                    'settings',
                ],
            ]);

        // Update settings (e.g. change commission rate to 3%)
        $updateRes = $this->patchJson('/api/v1/admin/referrals/settings', [
            'referral_enabled' => true,
            'referral_commission_type' => 'percentage',
            'referral_calculation_basis' => 'amount_percentage',
            'referral_commission_percent' => 3.0,
            'referral_flat_reward_amount' => 5.0,
            'referral_min_trade_amount' => 0.0,
            'referral_reward_event' => 'every_exchange',
            'referral_auto_credit' => true,
        ]);

        $updateRes->assertStatus(200);
        $this->assertEquals(3.0, SettingService::get('referral_commission_percent'));
    }

    public function test_admin_can_manually_credit_referral_reward(): void
    {
        $admin = $this->makeAdmin();
        $referrer = $this->makeUser(['username' => 'bonus_user']);
        $usd = Currency::factory()->create([
            'code' => 'USDT',
            'name' => 'Tether',
            'symbol' => '₮',
            'type' => 'stablecoin',
            'status' => 'active',
            'conversion_rate' => '1.00000000',
        ]);

        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v1/admin/referrals/manual-reward', [
            'referrer_id' => $referrer->id,
            'currency_id' => $usd->id,
            'amount' => '15.50',
            'notes' => 'Bonus incentive',
        ]);

        $response->assertStatus(201);
        $wallet = $referrer->wallets()->where('currency_id', $usd->id)->first();
        $this->assertNotNull($wallet);
        $this->assertEquals('15.50000000', (string) $wallet->balance);
    }
}
