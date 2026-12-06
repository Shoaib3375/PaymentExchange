<?php

declare(strict_types=1);

namespace Tests\Feature\GuestExchange;

use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Services\Fintech\HoldService;
use App\Services\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Investigation\InvestigationFixtures;
use Tests\TestCase;

/**
 * Requirement 7 (wallet part): wallet holds, ledger v2, audit, reconciliation and the investigation
 * API must not capture or change guest flows. Guest orders never touch wallets, wallet transactions,
 * holds or HoldService, and guest rows never appear in the investigation API.
 */
#[Group('guest-exchange-regression')]
class GuestWalletHardeningIsolationTest extends TestCase
{
    use GuestFlowHelpers;
    use InvestigationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestFlow();
    }

    public function test_guest_flow_creates_no_wallet_rows_and_never_calls_hold_service_with_holds_enabled(): void
    {
        $this->liveProviders();
        $this->enableAllFintechFlags(); // fintech.wallet.holds_enabled=true
        // HoldService is final (cannot be mocked). Fail if anything in the guest flow resolves it from the container.
        $resolved = false;
        $this->app->resolving(HoldService::class, function () use (&$resolved) {
            $resolved = true;
        });

        $before = $this->countTables(['wallets', 'wallet_transactions', 'wallet_holds', 'financial_workflows']);

        $o = $this->guestOrder('changenow', '100');
        Queue::fake();
        $svc   = app(OrderService::class);
        $order = Order::where('uuid', $o['order_id'])->firstOrFail();
        $svc->markDepositConfirmed($svc->markDepositDetected($order, 'txid-wallet-1'), 3);

        $other = $this->guestOrder('simpleswap', '100');
        $this->postJson("/api/v1/guest/orders/{$other['order_id']}/cancel", [], ['X-Guest-Token' => $other['guest_token']])->assertOk();

        $this->assertSame($before, $this->countTables(['wallets', 'wallet_transactions', 'wallet_holds', 'financial_workflows']));
        $this->assertFalse($resolved, 'The guest flow must not resolve HoldService.');
    }

    public function test_guest_flow_behaves_identically_with_holds_on_and_off(): void
    {
        $this->liveProviders();

        $shape = function () {
            $o = $this->guestOrder('changenow', '100');
            $row = $this->getJson("/api/v1/guest/orders/{$o['order_id']}", ['X-Guest-Token' => $o['guest_token']])->assertOk()->json();

            return [$o['status'], $row['status'], $row['provider'], $row['is_guest'], $row['deposit_instructions']['address']];
        };

        config(['fintech.wallet.holds_enabled' => false]);
        $off = $shape();
        $this->enableAllFintechFlags();
        $on = $shape();

        $this->assertSame($off, $on);
        $this->assertSame(0, DB::table('wallet_holds')->count());
    }

    public function test_guest_flow_succeeds_with_each_fintech_flag_on_individually(): void
    {
        $this->liveProviders();

        foreach (['fintech.ledger.enabled', 'fintech.audit.enabled', 'fintech.reconciliation.enabled', 'fintech.investigation.enabled'] as $flag) {
            config([$flag => true]);
            $this->guestOrder('changenow', '100');
            config([$flag => false]);
        }
        $this->assertSame(4, Order::whereNull('user_id')->count());
    }

    public function test_guest_records_never_appear_in_the_investigation_api(): void
    {
        $this->liveProviders();
        $this->bootInvestigation();            // seeds roles, investigation.enabled=true
        $this->enableAllFintechFlags();
        $guest = $this->guestOrder('changenow', '100');
        $order = Order::where('uuid', $guest['order_id'])->firstOrFail();

        // Plant evidence rows that point at the real guest order.
        $provider = LiquidityProvider::where('identifier', 'changenow')->firstOrFail();
        DB::table('webhook_events')->insert([
            'uuid' => (string) Str::uuid(), 'provider_id' => $provider->id, 'provider_event_id' => 'evt-guest-reg', 'event_type' => 'payment.done',
            'payload' => '{}', 'raw_body' => '{}', 'order_id' => $order->id, 'status' => 'processed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('provider_responses')->insert([
            'uuid' => (string) Str::uuid(), 'provider_id' => $provider->id, 'order_id' => $order->id, 'direction' => 'outbound',
            'http_method' => 'POST', 'endpoint_url' => 'https://api.provider.test/v1/guest', 'http_status' => 200, 'operation' => 'create_order',
            'is_error' => false, 'recorded_at' => now(),
        ]);
        DB::table('reconciliation_cases')->insert([
            'uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'case_type' => 'MISSING_INTERNAL', 'severity' => 'low',
            'status' => 'open', 'description' => 'guest', 'created_at' => now(), 'updated_at' => now(),
        ]);

        config(['fintech.audit.enabled' => false]); // keep the investigation requests themselves out of the audit stream
        $h = $this->bearer($this->investigationToken());

        foreach ($this->listPaths() as $path) {
            $res  = $this->getJson($this->base() . $path, $h)->assertOk();
            $body = $res->getContent();
            $this->assertStringNotContainsString($guest['order_id'], $body, "{$path} leaked the guest order uuid");
            $this->assertStringNotContainsString($guest['guest_token'], $body, "{$path} leaked the guest token");
            $this->assertStringNotContainsString(hash('sha256', $guest['guest_token']), $body, "{$path} leaked the guest token hash");
        }

        foreach (['webhook-evidence', 'provider-records', 'reconciliation/cases', 'workflows'] as $path) {
            $this->getJson($this->base() . $path . '?order_id=' . $guest['order_id'], $h)->assertOk()->assertJsonCount(0, 'data');
        }
    }
}
