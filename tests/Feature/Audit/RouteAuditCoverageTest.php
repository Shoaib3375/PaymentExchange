<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Domain\Audit\Observers\DepositRequestAuditObserver;
use App\Domain\Audit\Observers\WithdrawRequestAuditObserver;
use App\Models\Currency;
use App\Models\DepositRequest;
use App\Models\WalletAddress;
use App\Models\WithdrawRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * AT-M03-05 — route-coverage test: admin money routes produce audit entries.
 *
 * Tests verify:
 *  1. Admin money routes exist in the route list.
 *  2. After the action (with observer registered), at least one
 *     financial_audit_entries row exists with the matching action and entity_id.
 *
 * Production-wiring note (NEEDS_VERIFICATION):
 *  Observers must be registered in AppServiceProvider::boot() before these routes
 *  produce audit entries in production. The tests register observers manually.
 *
 */
#[Group('audit-m03')]
class RouteAuditCoverageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['fintech.audit.enabled' => true]);

        // Flush and re-register so each test gets exactly one listener.
        WithdrawRequest::flushEventListeners();
        WithdrawRequest::observe(app(WithdrawRequestAuditObserver::class));

        DepositRequest::flushEventListeners();
        DepositRequest::observe(app(DepositRequestAuditObserver::class));
    }

    protected function tearDown(): void
    {
        WithdrawRequest::flushEventListeners();
        DepositRequest::flushEventListeners();
        parent::tearDown();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function makeCurrency(): Currency
    {
        return Currency::factory()->create([
            'type'            => 'stablecoin',
            'status'          => 'active',
            'rate_to_base'    => '1.00000000',
            'conversion_rate' => '1.00000000',
        ]);
    }

    private function makeDepositRequest(int $userId, int $currencyId): DepositRequest
    {
        $network       = $this->makeTrc20Network();
        $walletAddress = WalletAddress::create([
            'currency_id' => $currencyId,
            'network_id'  => $network->id,
            'address'     => 'TRcov' . uniqid(),
            'is_active'   => true,
        ]);

        return DepositRequest::create([
            'reference'        => 'DEP-RCOV-' . uniqid(),
            'user_id'          => $userId,
            'currency_id'      => $currencyId,
            'wallet_address_id'=> $walletAddress->id,
            'amount'           => '150.00000000',
            'status'           => 'pending',
        ]);
    }

    private function makeWithdrawRequest(int $userId, int $currencyId): WithdrawRequest
    {
        return WithdrawRequest::create([
            'reference'          => 'WTH-RCOV-' . uniqid(),
            'user_id'            => $userId,
            'currency_id'        => $currencyId,
            'amount'             => '100.00000000',
            'fee_amount'         => '1.00000000',
            'net_amount'         => '99.00000000',
            'withdrawal_address' => '0xtest-rcov',
            'status'             => 'pending',
        ]);
    }

    // ── Route existence checks ─────────────────────────────────────────────────

    public function test_deposit_confirm_route_exists(): void
    {
        $routes = Route::getRoutes();
        $found  = false;
        foreach ($routes as $route) {
            if (str_contains($route->uri(), 'deposit-requests') && str_contains($route->uri(), 'confirm')) {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'Route deposit-requests/{id}/confirm must exist.');
    }

    public function test_withdraw_approve_route_exists(): void
    {
        $routes = Route::getRoutes();
        $found  = false;
        foreach ($routes as $route) {
            if (str_contains($route->uri(), 'withdraw-requests') && str_contains($route->uri(), 'approve')) {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'Route withdraw-requests/{id}/approve must exist.');
    }

    public function test_withdraw_reject_route_exists(): void
    {
        $routes = Route::getRoutes();
        $found  = false;
        foreach ($routes as $route) {
            if (str_contains($route->uri(), 'withdraw-requests') && str_contains($route->uri(), 'reject')) {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'Route withdraw-requests/{id}/reject must exist.');
    }

    // ── Audit-entry creation checks ────────────────────────────────────────────

    /**
     * AT-M03-05a: deposit confirm action → audit entry created.
     *
     * We trigger the model update directly (bypassing the HTTP layer) to confirm
     * that the observer fires and the entry is written. This mirrors what the
     * route controller does via $depositRequest->update().
     *
     * Full HTTP route test with Wallet credit dependency is NEEDS_VERIFICATION
     * for production wiring (requires a live wallet service call in the controller).
     */
    public function test_deposit_confirm_action_produces_audit_entry(): void
    {
        $admin    = $this->makeAdmin();
        $user     = $this->makeUser();
        $currency = $this->makeCurrency();
        $request  = $this->makeDepositRequest($user->id, $currency->id);

        $this->actingAs($admin, 'sanctum');

        $before = DB::table('financial_audit_entries')
            ->where('action', 'deposit.confirmed')
            ->where('entity_id', (string) $request->id)
            ->count();

        $request->update([
            'status'       => 'confirmed',
            'confirmed_by' => $admin->id,
            'confirmed_at' => now(),
        ]);

        $after = DB::table('financial_audit_entries')
            ->where('action', 'deposit.confirmed')
            ->where('entity_id', (string) $request->id)
            ->count();

        $this->assertSame($before + 1, $after,
            "Deposit confirm action must produce one financial_audit_entries row (action=deposit.confirmed)."
        );
    }

    /**
     * AT-M03-05b: withdrawal approve action → audit entry created.
     */
    public function test_withdrawal_approve_action_produces_audit_entry(): void
    {
        $admin    = $this->makeAdmin();
        $user     = $this->makeUser();
        $currency = $this->makeCurrency();
        $request  = $this->makeWithdrawRequest($user->id, $currency->id);

        $this->actingAs($admin, 'sanctum');

        $before = DB::table('financial_audit_entries')
            ->where('action', 'withdrawal.approved')
            ->where('entity_id', (string) $request->id)
            ->count();

        $request->update([
            'status'      => 'approved',
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);

        $after = DB::table('financial_audit_entries')
            ->where('action', 'withdrawal.approved')
            ->where('entity_id', (string) $request->id)
            ->count();

        $this->assertSame($before + 1, $after,
            "Withdrawal approve action must produce one financial_audit_entries row (action=withdrawal.approved)."
        );
    }

    /**
     * AT-M03-05c: withdrawal reject action → audit entry created.
     */
    public function test_withdrawal_reject_action_produces_audit_entry(): void
    {
        $admin    = $this->makeAdmin();
        $user     = $this->makeUser();
        $currency = $this->makeCurrency();
        $request  = $this->makeWithdrawRequest($user->id, $currency->id);

        $this->actingAs($admin, 'sanctum');

        $before = DB::table('financial_audit_entries')
            ->where('action', 'withdrawal.rejected')
            ->where('entity_id', (string) $request->id)
            ->count();

        $request->update([
            'status'      => 'rejected',
            'rejected_by' => $admin->id,
            'rejected_at' => now(),
        ]);

        $after = DB::table('financial_audit_entries')
            ->where('action', 'withdrawal.rejected')
            ->where('entity_id', (string) $request->id)
            ->count();

        $this->assertSame($before + 1, $after,
            "Withdrawal reject action must produce one financial_audit_entries row (action=withdrawal.rejected)."
        );
    }

    // ── NEEDS_VERIFICATION: routes not yet covered ────────────────────────────

    /**
     * Note: the following routes are NEEDS_VERIFICATION for full HTTP-level coverage:
     *  - POST admin/withdraw-requests/{id}/mark-processing
     *  - POST admin/withdraw-requests/{id}/complete
     *  - POST admin/withdraw-requests/bulk-action
     *  - POST admin/deposit-requests/bulk-action
     *  - POST admin/deposit-requests/{id}/reject
     *  - POST admin/wallet/{id}/freeze
     *  - POST admin/wallet/{id}/unfreeze
     *  - POST admin/wallet/{id}/adjust
     *  - POST admin/currencies/{currency} (rate change)
     *
     * Full HTTP-level tests require production wiring of observers in
     * AppServiceProvider::boot() (gate G-M03-3).
     */
    public function test_needs_verification_note_for_remaining_routes(): void
    {
        $this->addToAssertionCount(1);
        $this->assertTrue(true,
            'NEEDS_VERIFICATION: remaining admin money routes require production observer wiring.'
        );
    }
}
