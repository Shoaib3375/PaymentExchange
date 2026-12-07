<?php

declare(strict_types=1);

namespace Tests\Feature\GuestExchange;

use App\Contracts\Blockchain\NormalizedTransaction;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\ReconciliationCase;
use App\Services\Blockchain\BlockchainScannerManager;
use App\Services\OrderManualReviewService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Part B: explicit pending-verification / manual-review state for guest orders with no deposit address.
 * Flag fintech.guest.manual_review.enabled (default false). OFF must behave exactly as before.
 * No payout, refund, KYC, document or account requirement is introduced by any of this.
 */
#[Group('guest-exchange-regression')]
class GuestManualReviewTest extends TestCase
{
    use GuestFlowHelpers;

    private const LATE_ADDR = 'TLateDepositAddr123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestFlow();
        config(['fintech.webhooks.replay_protection_enabled' => false]);
    }

    /** Provider selected on the quote becomes unroutable before the order: the "no address" case. */
    private function noAddressOrder(): array
    {
        $this->liveProviders();
        $q = $this->guestQuote('changenow');
        LiquidityProvider::where('identifier', 'changenow')->update(['active' => false]);

        return $this->guestCreate($q['quote_id'])->assertStatus(201)->json();
    }

    private function cancel(array $o)
    {
        return $this->postJson("/api/v1/guest/orders/{$o['order_id']}/cancel", [], ['X-Guest-Token' => $o['guest_token']]);
    }

    // ── Flag default and OFF characterization ────────────────────────────────

    public function test_flag_defaults_to_false(): void
    {
        $this->assertFalse(config('fintech.guest.manual_review.enabled'));
    }

    public function test_flag_off_no_address_order_is_exactly_as_before(): void
    {
        $o = $this->noAddressOrder();

        $this->assertSame('awaiting_deposit', $o['status']);
        $this->assertArrayNotHasKey('deposit_instructions', $o);
        foreach (['manual_review', 'manual_review_reason', 'manual_review_message_key'] as $k) {
            $this->assertArrayNotHasKey($k, $o);
        }
        $row = Order::where('uuid', $o['order_id'])->firstOrFail();
        $this->assertNull($row->manual_review_reason);
        $this->assertNull($row->manual_review_at);
        $this->assertSame(1, $row->events()->count(), 'only the creation event exists');
        $this->assertSame(0, ReconciliationCase::count());
    }

    public function test_flag_off_cancel_and_second_cancel_behave_as_before(): void
    {
        $o = $this->noAddressOrder();

        $this->cancel($o)->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonMissingPath('manual_review');
        $this->cancel($o)->assertStatus(422)->assertJsonPath('code', 'ORDER_NOT_CANCELLABLE');
        $this->assertSame(0, ReconciliationCase::count());
    }

    public function test_flag_off_normal_order_unchanged(): void
    {
        $this->liveProviders();
        $o = $this->guestOrder('changenow');

        $this->assertSame('TStubDepositchangenowAddr', $o['deposit_instructions']['address']);
        $this->assertArrayNotHasKey('manual_review', $o);
    }

    // ── Flag ON ──────────────────────────────────────────────────────────────

    public function test_flag_on_no_address_order_is_flagged_without_deposit_instructions(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $o = $this->noAddressOrder();

        $this->assertTrue($o['manual_review']);
        $this->assertSame('PROVIDER_UNAVAILABLE', $o['manual_review_reason']);
        $this->assertSame('guest_order.manual_review.provider_unavailable', $o['manual_review_message_key']);
        $this->assertNotEmpty($o['order_id']);
        $this->assertSame('awaiting_deposit', $o['status']);
        $this->assertArrayNotHasKey('deposit_instructions', $o);
        $this->assertStringNotContainsString('TStubDeposit', json_encode($o));

        $row = Order::where('uuid', $o['order_id'])->firstOrFail();
        $this->assertSame('PROVIDER_UNAVAILABLE', $row->manual_review_reason);
        $this->assertNotNull($row->manual_review_at);
        $audit = $row->events()->where('reason', 'Manual review: PROVIDER_UNAVAILABLE')->get();
        $this->assertCount(1, $audit);
        $this->assertSame(['manual_review_reason' => 'PROVIDER_UNAVAILABLE'], $audit->first()->metadata);

        // The same state is returned by the read endpoint.
        $this->getJson("/api/v1/guest/orders/{$o['order_id']}", ['X-Guest-Token' => $o['guest_token']])
            ->assertOk()->assertJsonPath('manual_review', true)->assertJsonMissingPath('deposit_instructions');
    }

    public function test_flag_on_never_exposes_an_address_even_if_one_is_set_while_in_review(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $o = $this->noAddressOrder();
        Order::where('uuid', $o['order_id'])->update(['deposit_address' => 'TShouldNotBeShown']);

        $this->getJson("/api/v1/guest/orders/{$o['order_id']}", ['X-Guest-Token' => $o['guest_token']])
            ->assertOk()->assertJsonPath('manual_review', true)->assertJsonMissingPath('deposit_instructions');
    }

    public function test_flag_on_cancel_works_and_is_idempotent_without_new_events_or_payouts(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $o = $this->noAddressOrder();

        $this->cancel($o)->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('manual_review', false);
        $events = Order::where('uuid', $o['order_id'])->firstOrFail()->events()->count();

        $this->cancel($o)->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame($events, Order::where('uuid', $o['order_id'])->firstOrFail()->events()->count());
        $this->assertSame(0, DB::table('blockchain_payouts')->count());
        $this->assertSame(0, ReconciliationCase::count(), 'no provider execution, so no operator case on cancel');
    }

    public function test_flag_on_cancel_with_provider_execution_opens_one_operator_case_and_no_payout(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $o = $this->noAddressOrder();
        Order::where('uuid', $o['order_id'])->update(['provider_execution_id' => 'EXEC-ORPHAN-1']);

        $this->cancel($o)->assertOk();
        $this->cancel($o)->assertOk();

        $cases = ReconciliationCase::where('case_type', 'refund_required')->get();
        $this->assertCount(1, $cases);
        $this->assertSame('medium', $cases->first()->severity);
        $this->assertSame(0, DB::table('blockchain_payouts')->count());
    }

    public function test_flag_on_late_deposit_after_cancel_opens_refund_review_case_and_no_payout(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $o = $this->noAddressOrder();
        $this->cancel($o)->assertOk();
        Order::where('uuid', $o['order_id'])->update(['deposit_address' => self::LATE_ADDR]);

        $this->lateDepositWebhook('0xlate1');

        $case = ReconciliationCase::where('case_type', 'refund_required')->firstOrFail();
        $this->assertSame('high', $case->severity);
        $this->assertSame($o['order_id'], $case->internal_ref);
        $this->assertSame('0xlate1', $case->external_ref);
        $this->assertSame('LATE_DEPOSIT_AFTER_CANCEL', $case->evidence['trigger']);
        $this->assertSame(1, DB::table('unmatched_deposits')->count(), 'existing unmatched-deposit record is still written');
        $this->assertSame(0, DB::table('blockchain_payouts')->count());
        $this->assertSame('cancelled', Order::where('uuid', $o['order_id'])->value('status'));

        // A second deposit does not create a duplicate open case.
        $this->lateDepositWebhook('0xlate2');
        $this->assertSame(1, ReconciliationCase::where('case_type', 'refund_required')->count());
    }

    public function test_flag_off_late_deposit_after_cancel_creates_no_case(): void
    {
        $o = $this->noAddressOrder();
        $this->cancel($o)->assertOk();
        Order::where('uuid', $o['order_id'])->update(['deposit_address' => self::LATE_ADDR]);

        $this->lateDepositWebhook('0xlate1');

        $this->assertSame(0, ReconciliationCase::count());
        $this->assertSame(1, DB::table('unmatched_deposits')->count());
    }

    public function test_flag_on_happy_path_is_unchanged(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $this->enableAllFintechFlags();
        $this->liveProviders();
        $o = $this->guestOrder('simpleswap');

        $this->assertSame('TStubDepositsimpleswapAddr', $o['deposit_instructions']['address']);
        $this->assertFalse($o['manual_review']);
        $this->assertNull($o['manual_review_reason']);
        $this->assertNull(Order::where('uuid', $o['order_id'])->value('manual_review_reason'));
        $this->assertSame(1, Order::where('uuid', $o['order_id'])->firstOrFail()->events()->count());
    }

    public function test_flag_on_requires_no_auth_kyc_or_documents(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $before = $this->countTables(['users', 'kyc_documents', 'approval_requests', 'wallet_holds']);
        $o = $this->noAddressOrder();
        $this->cancel($o)->assertOk();

        $this->assertGuest();
        $this->assertSame($before, $this->countTables(['users', 'kyc_documents', 'approval_requests', 'wallet_holds']));
    }

    public function test_admin_resource_shows_manual_review_fields_only_when_flag_on(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $o = $this->noAddressOrder();
        $order = Order::where('uuid', $o['order_id'])->firstOrFail();
        $this->flushHeaders();

        $this->actingAs($this->makeAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/orders/'.$order->getRouteKey())
            ->assertOk()
            ->assertJsonPath('data.manual_review', true)
            ->assertJsonPath('data.manual_review_reason', 'PROVIDER_UNAVAILABLE')
            ->assertJsonStructure(['data' => ['manual_review_at']]);
    }

    // ── Service and report command ───────────────────────────────────────────

    public function test_service_reason_codes_first_reason_wins_and_unknown_is_rejected(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $this->liveProviders();
        $o = $this->guestOrder('changenow');
        $order = Order::where('uuid', $o['order_id'])->firstOrFail();
        $order->update(['deposit_address' => null]);
        $svc = app(OrderManualReviewService::class);

        $this->assertFalse($svc->flag($order, 'MADE_UP'));
        $this->assertTrue($svc->flag($order, OrderManualReviewService::REASON_PROVIDER_VERIFICATION_REQUIRED));
        $this->assertFalse($svc->flag($order, OrderManualReviewService::REASON_NO_DEPOSIT_ADDRESS));
        $this->assertSame('PROVIDER_VERIFICATION_REQUIRED', $order->fresh()->manual_review_reason);
        $this->assertSame(
            ['NO_DEPOSIT_ADDRESS', 'PROVIDER_VERIFICATION_REQUIRED', 'PROVIDER_UNAVAILABLE'],
            OrderManualReviewService::REASONS,
        );
    }

    public function test_service_never_flags_orders_with_an_address_or_registered_users(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $this->liveProviders();
        $o = $this->guestOrder('changenow');
        $order = Order::where('uuid', $o['order_id'])->firstOrFail();

        $this->assertFalse(app(OrderManualReviewService::class)->flag($order, 'NO_DEPOSIT_ADDRESS'));

        $order->update(['deposit_address' => null, 'user_id' => $this->makeUser()->id]);
        $this->assertFalse(app(OrderManualReviewService::class)->flag($order, 'NO_DEPOSIT_ADDRESS'));
    }

    public function test_service_does_nothing_when_flag_off(): void
    {
        $this->liveProviders();
        $o = $this->guestOrder('changenow');
        $order = Order::where('uuid', $o['order_id'])->firstOrFail();
        $order->update(['deposit_address' => null]);

        $this->assertFalse(app(OrderManualReviewService::class)->flag($order, 'NO_DEPOSIT_ADDRESS'));
        $this->assertNull($order->fresh()->manual_review_reason);
    }

    public function test_report_command_lists_review_orders_read_only(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $o = $this->noAddressOrder();
        $before = $this->guestFingerprint();

        $this->assertSame(0, Artisan::call('fintech:guest-manual-review-report'));
        $out = Artisan::output();
        $this->assertStringContainsString($o['order_id'], $out);
        $this->assertStringContainsString('PROVIDER_UNAVAILABLE', $out);
        $this->assertStringContainsString('changenow', $out);
        $this->assertStringNotContainsString(self::GUEST_DEST, $out, 'no addresses or other PII in the report');
        $this->assertSame($before, $this->guestFingerprint());

        $this->cancel($o)->assertOk();
        Artisan::call('fintech:guest-manual-review-report');
        $this->assertStringContainsString('No guest orders in manual review.', Artisan::output());
        Artisan::call('fintech:guest-manual-review-report', ['--all' => true]);
        $this->assertStringContainsString($o['order_id'], Artisan::output());
    }

    public function test_migration_down_refuses_while_orders_are_flagged(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $this->noAddressOrder();
        $migration = require base_path('database/migrations/2027_02_01_000001_add_manual_review_columns_to_orders_table.php');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot roll back guest manual review columns');
        $migration->down();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function lateDepositWebhook(string $txHash): void
    {
        Queue::fake();
        LiquidityProvider::firstOrCreate(['identifier' => 'tatum'], [
            'legal_name' => 'Tatum Blockchain', 'status' => 'production', 'risk_rating' => 'low',
            'max_unsettled_exposure' => '0', 'max_daily_volume' => '0', 'active' => true,
            'circuit_open' => false, 'consecutive_failures' => 0, 'degraded' => false,
        ]);
        $tx = new NormalizedTransaction(
            network: 'TRON', txHash: $txHash, transferIndex: 0, fromAddress: 'TSender111', toAddress: self::LATE_ADDR,
            amount: '100.000000', assetSymbol: 'USDT', tokenContractOrMint: 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            tokenDecimals: 6, transactionType: 'token', isSuccessful: true, blockNumberOrSlot: 65000000,
            blockHash: 'blockhash123', confirmations: 5, timestamp: 1730000000, rawData: [],
        );
        $mock = $this->createMock(BlockchainScannerManager::class);
        $mock->method('normalizeWebhook')->willReturn($tx);
        $this->app->instance(BlockchainScannerManager::class, $mock);
        config(['tatum.webhook_secret' => '']);

        $this->postJson('/api/v1/webhooks/tatum/trc20', ['type' => 'INCOMING_FUNGIBLE_TX'])->assertOk();
    }
}
