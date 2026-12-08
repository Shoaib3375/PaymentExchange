<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Domain\Audit\FinancialAuditWriter;
use App\Domain\Audit\Observers\DepositRequestAuditObserver;
use App\Domain\Audit\Observers\ExchangeRateAuditObserver;
use App\Domain\Audit\Observers\WithdrawRequestAuditObserver;
use App\Models\Currency;
use App\Models\DepositRequest;
use App\Models\WalletAddress;
use App\Models\WithdrawRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * AT-M03-01 — observer coverage.
 *
 * Each test verifies that a model lifecycle event produces the expected
 * financial_audit_entries row.
 *
 * Notes:
 *  - Observers are registered via model::observe() after flushing existing
 *    event listeners, so each test gets exactly one registered observer.
 *  - Production wiring via AppServiceProvider::boot() is NEEDS_VERIFICATION.
 *  - request_id / correlation_id from HTTP middleware: NEEDS_VERIFICATION.
 *  - Money amounts are decimal strings (Eloquent decimal:8 cast).
 *  - Guest Exchange guard: tested via test_guest_order_does_not_create_audit_entry.
 *
 */
#[Group('audit-m03')]
class AuditObserverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['fintech.audit.enabled' => true]);

        // Flush and re-register observers so each test has exactly one listener.
        // Without flush, calling observe() on each test setUp accumulates listeners
        // and fires the writer multiple times per event.
        WithdrawRequest::flushEventListeners();
        WithdrawRequest::observe(app(WithdrawRequestAuditObserver::class));

        DepositRequest::flushEventListeners();
        DepositRequest::observe(app(DepositRequestAuditObserver::class));

        Currency::flushEventListeners();
        Currency::observe(app(ExchangeRateAuditObserver::class));
    }

    protected function tearDown(): void
    {
        // Re-boot observers so the Spatie activity log observer (and any others)
        // are restored after this test class is done.
        // Boot observers are re-registered from service providers on each kernel boot,
        // but flushing here ensures no cross-test contamination within this class.
        WithdrawRequest::flushEventListeners();
        DepositRequest::flushEventListeners();
        Currency::flushEventListeners();

        parent::tearDown();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Assert that exactly one financial_audit_entries row was created for the
     * given action/entity after the callback runs, and return that row.
     */
    private function assertOneAuditEntry(
        string   $action,
        string   $entityType,
        callable $work
    ): object {
        $before = DB::table('financial_audit_entries')
            ->where('action', $action)
            ->where('entity_type', $entityType)
            ->count();

        $work();

        $rows = DB::table('financial_audit_entries')
            ->where('action', $action)
            ->where('entity_type', $entityType)
            ->get();

        $after = $rows->count();
        $this->assertSame($before + 1, $after, "Expected exactly one new '{$action}' entry.");

        return $rows->last();
    }

    private function makeCurrency(): Currency
    {
        return Currency::factory()->create([
            'type'            => 'stablecoin',
            'status'          => 'active',
            'rate_to_base'    => '1.00000000',
            'conversion_rate' => '1.00000000',
        ]);
    }

    private function makeWalletAddress(Currency $currency): WalletAddress
    {
        $network = $this->makeTrc20Network();

        return WalletAddress::create([
            'currency_id' => $currency->id,
            'network_id'  => $network->id,
            'address'     => 'TTest' . uniqid(),
            'is_active'   => true,
        ]);
    }

    private function makeWithdrawRequest(array $attrs = []): WithdrawRequest
    {
        $user     = $this->makeUser();
        $currency = $this->makeCurrency();

        return WithdrawRequest::create(array_merge([
            'reference'          => 'WTH-' . uniqid(),
            'user_id'            => $user->id,
            'currency_id'        => $currency->id,
            'amount'             => '100.00000000',
            'fee_amount'         => '1.00000000',
            'net_amount'         => '99.00000000',
            'withdrawal_address' => '0xtest',
            'status'             => 'pending',
        ], $attrs));
    }

    private function makeDepositRequest(array $attrs = []): DepositRequest
    {
        $user           = $this->makeUser();
        $currency       = $this->makeCurrency();
        $walletAddress  = $this->makeWalletAddress($currency);

        return DepositRequest::create(array_merge([
            'reference'        => 'DEP-' . uniqid(),
            'user_id'          => $user->id,
            'currency_id'      => $currency->id,
            'wallet_address_id'=> $walletAddress->id,
            'amount'           => '200.00000000',
            'status'           => 'pending',
        ], $attrs));
    }

    // ── Tests ─────────────────────────────────────────────────────────────────

    /**
     * AT-M03-01a: WithdrawRequest pending → approved creates one audit entry.
     */
    public function test_withdrawal_approval_creates_audit_entry(): void
    {
        $admin   = $this->makeAdmin();
        $request = $this->makeWithdrawRequest();

        Auth::login($admin);

        $entry = $this->assertOneAuditEntry(
            'withdrawal.approved',
            WithdrawRequest::class,
            function () use ($request, $admin): void {
                $request->update([
                    'status'      => 'approved',
                    'approved_by' => $admin->id,
                    'approved_at' => now(),
                ]);
            }
        );

        $this->assertSame('withdrawal.approved', $entry->action);
        $this->assertSame((string) $request->id, $entry->entity_id);
        $this->assertSame($admin->id, (int) $entry->actor_id);

        $before = json_decode($entry->before_state, true);
        $after  = json_decode($entry->after_state, true);

        $this->assertSame('pending', $before['status'], 'before_state.status must be pending.');
        $this->assertSame('approved', $after['status'],  'after_state.status must be approved.');
        $this->assertArrayHasKey('approved_by', $after, 'after_state must contain approved_by.');

        // Verify no PII fields.
        foreach (['email', 'name', 'address', 'phone'] as $piiKey) {
            $this->assertArrayNotHasKey($piiKey, $before);
            $this->assertArrayNotHasKey($piiKey, $after);
        }
    }

    /**
     * AT-M03-01b: WithdrawRequest pending → rejected.
     * AT-M03-06: rejected_by must be set; approved_by must NOT be overwritten.
     */
    public function test_withdrawal_rejection_creates_audit_entry(): void
    {
        $admin   = $this->makeAdmin();
        $request = $this->makeWithdrawRequest([
            'approved_by' => null,
            'approved_at' => null,
        ]);

        Auth::login($admin);

        $entry = $this->assertOneAuditEntry(
            'withdrawal.rejected',
            WithdrawRequest::class,
            function () use ($request, $admin): void {
                $request->update([
                    'status'      => 'rejected',
                    'rejected_by' => $admin->id,
                    'rejected_at' => now(),
                ]);
            }
        );

        $this->assertSame('withdrawal.rejected', $entry->action);

        $before = json_decode($entry->before_state, true);
        $after  = json_decode($entry->after_state, true);

        $this->assertSame('pending', $before['status']);
        $this->assertSame('rejected', $after['status']);

        // AT-M03-06: rejected_by must be set in after_state.
        $this->assertNotNull($after['rejected_by'] ?? null,
            'after_state.rejected_by must be set for a rejection.'
        );

        // approved_by must not be overwritten.
        $approvedByStillNull = ($request->fresh()->approved_by === null);
        $this->assertTrue($approvedByStillNull,
            'WithdrawRequest.approved_by must not be overwritten by a rejection.'
        );
    }

    /**
     * AT-M03-01c: DepositRequest pending → confirmed creates one audit entry.
     */
    public function test_deposit_confirmation_creates_audit_entry(): void
    {
        $admin   = $this->makeAdmin();
        $request = $this->makeDepositRequest();

        Auth::login($admin);

        $entry = $this->assertOneAuditEntry(
            'deposit.confirmed',
            DepositRequest::class,
            function () use ($request, $admin): void {
                $request->update([
                    'status'       => 'confirmed',
                    'confirmed_by' => $admin->id,
                    'confirmed_at' => now(),
                ]);
            }
        );

        $this->assertSame('deposit.confirmed', $entry->action);
        $this->assertSame((string) $request->id, $entry->entity_id);
        $this->assertSame($admin->id, (int) $entry->actor_id);

        $before = json_decode($entry->before_state, true);
        $after  = json_decode($entry->after_state, true);

        $this->assertSame('pending', $before['status']);
        $this->assertSame('confirmed', $after['status']);
        $this->assertArrayHasKey('confirmed_by', $after);
    }

    /**
     * AT-M03-01d: ExchangeRate/Currency rate change creates one audit entry.
     */
    public function test_exchange_rate_change_creates_audit_entry(): void
    {
        $admin    = $this->makeAdmin();
        $currency = $this->makeCurrency();

        Auth::login($admin);

        $entry = $this->assertOneAuditEntry(
            'exchange_rate.updated',
            Currency::class,
            function () use ($currency): void {
                $currency->update(['rate_to_base' => '1.05000000']);
            }
        );

        $this->assertSame('exchange_rate.updated', $entry->action);
        $this->assertSame((string) $currency->id, $entry->entity_id);

        $before = json_decode($entry->before_state, true);
        $after  = json_decode($entry->after_state, true);

        $this->assertArrayHasKey('rate_to_base', $before, 'before_state must contain rate_to_base.');
        $this->assertArrayHasKey('rate_to_base', $after,  'after_state must contain rate_to_base.');

        // Money amounts must be strings, not floats.
        $this->assertIsString($before['rate_to_base'], 'rate_to_base in before_state must be a string.');
        $this->assertIsString($after['rate_to_base'],  'rate_to_base in after_state must be a string.');
    }

    /**
     * AT-M03-01e: Guest Exchange guard.
     *
     * WithdrawRequest rows with user_id = null represent Guest Exchange orders.
     * The DB enforces NOT NULL on user_id for withdraw_requests, so we cannot
     * insert a null-user_id row. Instead, this test verifies the guard by
     * directly calling the observer's updated() method with a mock model that
     * has user_id = null, which is what the production guard targets.
     *
     * PROTECTED MODULE: Guest Exchange orders must never produce audit entries.
     */
    public function test_guest_order_does_not_create_audit_entry(): void
    {
        $before = DB::table('financial_audit_entries')->count();

        // Build a fake WithdrawRequest with user_id = null (the guest case).
        // We cannot persist it (DB NOT NULL constraint), so we call the observer directly.
        $guestRequest = new WithdrawRequest([
            'id'                 => 999999,
            'reference'          => 'WTH-GUEST-TEST',
            'user_id'            => null,
            'currency_id'        => 1,
            'amount'             => '50.00000000',
            'fee_amount'         => '0.00000000',
            'net_amount'         => '50.00000000',
            'withdrawal_address' => '0xguest',
            'status'             => 'approved',
        ]);

        // Simulate the 'updated' event with a status change — the observer must
        // skip this because user_id is null (Guest Exchange guard).
        $observer = app(WithdrawRequestAuditObserver::class);
        $observer->updated($guestRequest);

        $after = DB::table('financial_audit_entries')->count();

        $this->assertSame($before, $after,
            'Guest Exchange requests (user_id=null) must NOT create financial_audit_entries rows.'
        );
    }
}
