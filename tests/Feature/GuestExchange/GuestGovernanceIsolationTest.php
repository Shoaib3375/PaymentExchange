<?php

declare(strict_types=1);

namespace Tests\Feature\GuestExchange;

use App\Models\ApprovalRequest;
use App\Models\Currency;
use App\Models\Order;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawRequest;
use App\Services\OrderService;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Requirement 7 (governance part): maker-checker, step-up auth and approval requests govern ADMIN
 * financial operations. They must not gate guest order creation, guest deposit detection or guest
 * status reads.
 *
 * Out of scope (documented): admin-only actions that act on guest orders, for example
 * GET admin/orders listing and admin order operations. Those are admin routes behind admin auth,
 * not guest flows; they are covered by existing admin tests.
 */
#[Group('guest-exchange-regression')]
class GuestGovernanceIsolationTest extends TestCase
{
    use GuestFlowHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestFlow();
    }

    public function test_guest_flow_needs_no_approval_request_step_up_token_or_permission_when_governance_is_strict(): void
    {
        $this->liveProviders();
        $this->enableAllFintechFlags(); // enforce=true, step_up.enabled=true, large_withdrawal_threshold=1
        $before = $this->countTables(['approval_requests', 'permission_changes', 'personal_access_tokens']);

        $created = $this->guestOrder('changenow', '100');
        $this->assertTrue($created['is_guest']);

        // status endpoint
        $this->getJson("/api/v1/guest/orders/{$created['order_id']}", ['X-Guest-Token' => $created['guest_token']])
            ->assertOk()->assertJsonPath('status', 'awaiting_deposit');

        // deposit detection and confirmation (the same service the webhook path uses)
        Queue::fake();
        $svc   = app(OrderService::class);
        $order = Order::where('uuid', $created['order_id'])->firstOrFail();
        $order = $svc->markDepositDetected($order, 'txid-gov-1');
        $order = $svc->markDepositConfirmed($order, 3);
        $this->assertSame('deposit_confirmed', $order->status);

        // a second guest can cancel too
        $other = $this->guestOrder('simpleswap', '100');
        $this->postJson("/api/v1/guest/orders/{$other['order_id']}/cancel", [], ['X-Guest-Token' => $other['guest_token']])
            ->assertOk()->assertJsonPath('status', 'cancelled');

        $this->assertSame($before, $this->countTables(['approval_requests', 'permission_changes', 'personal_access_tokens']),
            'Guest flows must not create approval requests, permission history or tokens.');
        $this->assertSame(0, ApprovalRequest::count());
    }

    public function test_guest_amount_far_above_the_large_withdrawal_threshold_still_needs_no_approval(): void
    {
        $this->liveProviders(['changenow' => '4900.00']);
        $this->enableAllFintechFlags(); // threshold = 1 (USD)

        $q = $this->guestQuote('changenow', '4999');
        $this->guestCreate($q['quote_id'])->assertStatus(201);
        $this->assertSame(0, ApprovalRequest::count());
    }

    public function test_guest_routes_are_not_behind_governance_or_step_up_middleware(): void
    {
        $guestRoutes = ['POST api/v1/guest/orders', 'GET api/v1/guest/orders/{order}', 'POST api/v1/guest/orders/{order}/cancel',
            'POST api/v1/guest/exchange', 'GET api/v1/guest/exchange/{reference}', 'POST api/v1/guest/exchange/{reference}/proof',
            'POST api/v1/quotes'];

        $seen = 0;
        foreach (app('router')->getRoutes() as $route) {
            $key = in_array('POST', $route->methods(), true) ? 'POST ' . $route->uri() : 'GET ' . $route->uri();
            if (! in_array($key, $guestRoutes, true)) {
                continue;
            }
            $seen++;
            $middleware = implode(',', array_map('strval', $route->gatherMiddleware()));
            $this->assertDoesNotMatchRegularExpression('/step[-_]?up|approval|maker|governance|permission:|role:|auth:sanctum|\bauth\b/i', $middleware,
                "{$route->uri()} must stay ungated: {$middleware}");
        }
        $this->assertSame(count($guestRoutes), $seen);
    }

    // ── 5. withdrawal approve lock/idempotency changes do not touch guest tables ─────────────

    public function test_admin_withdrawal_approval_gate_and_idempotency_leave_guest_orders_untouched(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->liveProviders();
        $this->guestOrder('changenow', '100');
        $this->guestOrder('simpleswap', '100');
        $baseline = $this->guestFingerprint();
        $this->assertNotSame('', $baseline);

        config(['fintech.governance.large_withdrawal_threshold' => 1000, 'fintech.governance.enforce' => true]);
        $user     = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved', 'country' => 'US']);
        $currency = Currency::factory()->create(['code' => 'USDT_GG', 'type' => 'stablecoin', 'status' => 'active']);
        Wallet::create(['user_id' => $user->id, 'currency_id' => $currency->id, 'balance' => '50000.00000000', 'status' => 'active']);
        $w = WithdrawRequest::create([
            'reference' => 'WD-GUEST-ISO', 'user_id' => $user->id, 'currency_id' => $currency->id, 'amount' => '5000.00000000',
            'fee_amount' => '0', 'net_amount' => '5000.00000000', 'withdrawal_address' => 'TGuestIsoAddress000000000000000001', 'status' => 'pending',
        ]);
        $this->actingAs($this->makeAdmin(), 'sanctum');

        // 1) governance denies (no approval request): 403, withdrawal still pending
        $this->postJson("/api/v1/admin/withdraw-requests/{$w->id}/approve", ['admin_notes' => 'x'])->assertForbidden();
        $this->assertSame($baseline, $this->guestFingerprint());

        // 2) pre-approved, matching request: 200
        ApprovalRequest::create([
            'id' => (string) Str::uuid(), 'operation_type' => 'LARGE_WITHDRAWAL', 'status' => 'APPROVED',
            'maker_id' => User::factory()->create(['is_admin' => true])->id,
            'payload' => ['withdrawal_id' => $w->id, 'user_id' => $user->id, 'amount' => '5000.00000000'],
            'requires_step_up' => false, 'expires_at' => Carbon::now()->addDay(),
        ]);
        $this->postJson("/api/v1/admin/withdraw-requests/{$w->id}/approve", ['admin_notes' => 'x'])->assertOk();
        $this->assertSame($baseline, $this->guestFingerprint());

        // 3) idempotent repeat: still 200, no second debit, guest rows still untouched
        $this->postJson("/api/v1/admin/withdraw-requests/{$w->id}/approve", ['admin_notes' => 'x'])
            ->assertOk()->assertJsonPath('already_approved', true);
        $this->assertSame($baseline, $this->guestFingerprint());
        $this->assertSame(1, DB::table('wallet_transactions')->where('reference_type', 'withdraw_request')->where('reference_id', $w->id)->count());
    }
}
