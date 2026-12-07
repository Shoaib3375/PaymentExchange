<?php

declare(strict_types=1);

namespace Tests\Feature\GuestExchange;

use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\Quote;
use App\Services\GuestLimitService;
use App\Services\SettingService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Requirement 6: provider-specific verification or limits apply to the single transaction, never as a
 * silent change to the global Guest Exchange policy.
 *
 * Paths that exist today (read from code, see guest-regression-inventory.md section 4):
 *  - GuestLimitService: per-provider `no_kyc_limit_usd` capped by the platform cap. Over the cap the
 *    ONE order is rejected with GUEST_LIMIT_EXCEEDED and the quote is left unconsumed.
 *  - A selected provider that is not routable at order time: the order is created without a deposit
 *    address and logged for manual review (ProvisionDepositAddress). This is the only provider
 *    failure path; there is no code path where a provider demands extra verification for one
 *    transaction (NEEDS_VERIFICATION in the provider adapters; recorded in guest-regression-gaps.md).
 */
#[Group('guest-exchange-regression')]
class GuestPerTransactionHandlingTest extends TestCase
{
    use GuestFlowHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestFlow();
    }

    public function test_over_limit_transaction_is_rejected_explicitly_and_the_next_guest_transaction_still_succeeds(): void
    {
        $this->liveProviders(['changenow' => '98.00', 'simpleswap' => '99.50'], ['changenow' => '100']);
        $this->enableAllFintechFlags();

        $over = $this->guestQuote('changenow', '150');
        $this->guestCreate($over['quote_id'])->assertStatus(422)
            ->assertJsonPath('code', 'GUEST_LIMIT_EXCEEDED')
            ->assertJsonPath('limit_usd', '100.00');
        $this->assertSame('pending', Quote::where('uuid', $over['quote_id'])->value('status'), 'The rejected quote is not consumed.');
        $this->assertSame(0, Order::count());

        // Unrelated guest transactions are unaffected: same provider within its limit, and another provider.
        $this->guestCreate($this->guestQuote('changenow', '100')['quote_id'])->assertStatus(201);
        $this->guestCreate($this->guestQuote('simpleswap', '150')['quote_id'])->assertStatus(201);
        $this->assertSame(2, Order::whereNull('user_id')->count());
    }

    public function test_a_per_transaction_rejection_does_not_change_the_global_guest_policy(): void
    {
        $this->liveProviders(['changenow' => '98.00'], ['changenow' => '100']);

        $platformCapBefore = config('exchange.guest_max_order_usd');
        $limits = app(GuestLimitService::class);
        $provider = LiquidityProvider::where('identifier', 'changenow')->firstOrFail();
        $providerLimitBefore = $limits->limitUsd($provider);
        $noProviderLimitBefore = $limits->limitUsd(null);

        $over = $this->guestQuote('changenow', '150');
        $this->guestCreate($over['quote_id'])->assertStatus(422)->assertJsonPath('code', 'GUEST_LIMIT_EXCEEDED');

        $this->assertTrue((bool) SettingService::get('guest_exchange_enabled', true), 'Guest Exchange stays enabled.');
        $this->assertSame($platformCapBefore, config('exchange.guest_max_order_usd'));
        $this->assertSame($providerLimitBefore, app(GuestLimitService::class)->limitUsd($provider->fresh()));
        $this->assertSame($noProviderLimitBefore, app(GuestLimitService::class)->limitUsd(null));
        $this->assertSame(0, DB::table('kyc_documents')->count());
    }

    /**
     * CHARACTERIZATION of provider unavailability for one transaction: the order is still created
     * (no silent provider switch, no global change) but has no deposit address; the next order on a
     * healthy provider is complete. If this changes, Guest Exchange behavior changed.
     */
    public function test_current_provider_unavailable_for_one_order_characterization(): void
    {
        $this->liveProviders(['changenow' => '98.00', 'simpleswap' => '99.50']);

        $q = $this->guestQuote('changenow', '100');
        LiquidityProvider::where('identifier', 'changenow')->update(['circuit_open' => true]);

        $res = $this->guestCreate($q['quote_id'])->assertStatus(201)
            ->assertJsonPath('status', 'awaiting_deposit')
            ->assertJsonPath('provider', 'changenow');
        $this->assertEmpty(data_get($res->json(), 'deposit_instructions.address'));

        // The next, unrelated guest order on another provider is fully provisioned.
        $this->flushHeaders();
        $this->guestCreate($this->guestQuote('simpleswap', '100')['quote_id'])->assertStatus(201)
            ->assertJsonPath('deposit_instructions.address', 'TStubDepositsimpleswapAddr');
        $this->assertTrue((bool) SettingService::get('guest_exchange_enabled', true));
    }
}
