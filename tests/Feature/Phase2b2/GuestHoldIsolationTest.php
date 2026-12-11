<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b2;

use App\Exceptions\Fintech\GuestExchangeHoldException;
use App\Models\ExchangeRequest;
use App\Models\GuestExchange;
use App\Models\Order;
use App\Services\Fintech\HoldService;
use App\Services\OrderService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\GuestExchange\GuestFlowHelpers;
use Tests\TestCase;

/**
 * Phase 2B-2 follow-up (b) (review-phase2b1.md issue 3, OD-3): guest data never reaches wallet-kind
 * balance_holds (the Phase 2B-1 storage) nor the frozen wallet_holds table, with EVERY hold flag on
 * (holds_enabled, withdrawal_holds.enabled, withdrawal_holds.repair_enabled) and every other fintech flag
 * on. New file; the existing guest guard tests are not edited. Test code only, no production change.
 *
 * AllowMockObjectsWithoutExpectations (follow-up (c)): the pre-existing StubsLiveProviders helper builds the
 * provider factory with createMock() and only stubs methods, which PHPUnit 12.5 reports as a notice. The
 * helper is guest test infrastructure and is not edited; this new file opts out instead of adding notices.
 */
#[Group('phase2b2')]
#[AllowMockObjectsWithoutExpectations]
class GuestHoldIsolationTest extends TestCase
{
    use GuestFlowHelpers;

    /** Reference types a guest record could plausibly be stored under. */
    private const GUEST_REFERENCE_TYPES = ['guest_exchange', 'guest_order', 'order', 'exchange_request', 'quote'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestFlow();
    }

    private function allHoldFlagsOn(): void
    {
        $this->enableAllFintechFlags();
        config([
            'fintech.wallet.holds_enabled' => true,
            'fintech.wallet.withdrawal_holds.enabled' => true,
            'fintech.wallet.withdrawal_holds.repair_enabled' => true,
        ]);
    }

    /** @return array{wallet_kind:int, wallet_holds:int, wallets:int, wallet_transactions:int} */
    private function holdCounts(): array
    {
        return [
            'wallet_kind' => DB::table('balance_holds')->where('hold_kind', 'wallet')->count(),
            'wallet_holds' => DB::table('wallet_holds')->count(),
            'wallets' => DB::table('wallets')->count(),
            'wallet_transactions' => DB::table('wallet_transactions')->count(),
        ];
    }

    /** @param list<string> $guestRefs ids, uuids and references of the guest records created in the test */
    private function assertNoGuestHoldRows(array $guestRefs, string $why): void
    {
        $guestRefs = array_values(array_unique(array_filter($guestRefs, fn ($r) => $r !== '')));
        $this->assertNotEmpty($guestRefs, "{$why}: the test must have created guest records");

        $this->assertSame(0, DB::table('balance_holds')->where('hold_kind', 'wallet')
            ->where(fn ($q) => $q->whereIn('reference_type', self::GUEST_REFERENCE_TYPES)->orWhereIn('reference_key', $guestRefs))
            ->count(), "{$why}: wallet-kind balance_holds rows for guest references");
        $this->assertSame(0, DB::table('wallet_holds')
            ->where(fn ($q) => $q->whereIn('reference_type', self::GUEST_REFERENCE_TYPES)->orWhereIn('reference_id', $guestRefs))
            ->count(), "{$why}: wallet_holds rows for guest references");
    }

    public function test_guest_orders_create_read_cancel_and_deposit_create_no_wallet_hold_rows_with_all_hold_flags_on(): void
    {
        $this->liveProviders();
        $this->allHoldFlagsOn();
        $before = $this->holdCounts();

        $a = $this->guestOrder('changenow', '100');
        $this->getJson("/api/v1/guest/orders/{$a['order_id']}", ['X-Guest-Token' => $a['guest_token']])->assertOk();
        Queue::fake();
        $svc = app(OrderService::class);
        $order = Order::where('uuid', $a['order_id'])->firstOrFail();
        $svc->markDepositConfirmed($svc->markDepositDetected($order, 'txid-p2b2-iso-1'), 3);

        $b = $this->guestOrder('simpleswap', '100');
        $this->postJson("/api/v1/guest/orders/{$b['order_id']}/cancel", [], ['X-Guest-Token' => $b['guest_token']])->assertOk();

        $this->assertSame($before, $this->holdCounts(), 'guest orders must not create holds, wallets or wallet transactions');
        $ids = Order::whereIn('uuid', [$a['order_id'], $b['order_id']])->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->assertNoGuestHoldRows(array_merge([$a['order_id'], $b['order_id']], $ids), 'guest orders');
    }

    public function test_legacy_guest_exchange_create_show_proof_and_admin_completion_create_no_wallet_hold_rows(): void
    {
        Storage::fake('local');
        $this->allHoldFlagsOn();
        config(['fintech.guest.legacy_exchange.enabled' => true]);
        [$give, $receive] = $this->makeStablecoins();
        $before = $this->holdCounts();

        $this->flushHeaders();
        $this->post('/api/v1/guest/exchange', [
            'give_currency_id' => $give->id,
            'receive_currency_id' => $receive->id,
            'amount' => '100',
            'receiving_address' => self::GUEST_DEST,
            'receiving_account_name' => 'Guest Receiver',
            'full_name' => 'Guest Person',
            'national_id_number' => 'ID-P2B2-ISO-1',
            'email' => 'guest-p2b2-iso@example.com',
            'wants_account' => false,
            'id_document' => UploadedFile::fake()->create('id.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(201);

        $guest = GuestExchange::query()->latest('id')->firstOrFail();
        $this->flushHeaders();
        $this->getJson("/api/v1/guest/exchange/{$guest->reference}")->assertOk();
        $this->post("/api/v1/guest/exchange/{$guest->reference}/proof", [
            'payment_proof' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk();

        // The admin path that completes a legacy guest exchange request (user_id NULL) skips every wallet
        // movement in ExchangeService; with all hold flags on it must still create no hold.
        $request = ExchangeRequest::where('guest_exchange_id', $guest->id)->firstOrFail();
        $this->assertNull($request->user_id);
        $this->actingAs($this->makeAdmin(), 'sanctum');
        $this->postJson("/api/v1/admin/exchange-requests/{$request->id}/approve", ['admin_notes' => 'p2b2 guest iso'])->assertOk();
        $this->postJson("/api/v1/admin/exchange-requests/{$request->id}/complete")->assertOk();
        $this->assertSame('completed', $request->fresh()->status);

        $this->assertSame($before, $this->holdCounts(), 'the legacy guest exchange must not create holds, wallets or wallet transactions');
        $this->assertNoGuestHoldRows([(string) $guest->id, (string) $guest->reference, (string) $request->id, (string) $request->reference], 'legacy guest exchange');
    }

    public function test_guest_reconciliation_with_all_hold_flags_on_creates_no_wallet_hold_rows(): void
    {
        $this->liveProviders();
        $this->allHoldFlagsOn();
        $o = $this->guestOrder('changenow', '100');
        $before = $this->holdCounts();

        Artisan::call('fintech:guest-reconcile');

        $this->assertSame($before, $this->holdCounts(), 'guest reconciliation must not create holds');
        $this->assertNoGuestHoldRows([$o['order_id'], (string) Order::where('uuid', $o['order_id'])->value('id')], 'guest reconciliation');
    }

    public function test_hold_service_refuses_the_guest_exchange_reference_type_and_writes_nothing(): void
    {
        $this->allHoldFlagsOn();
        $before = $this->holdCounts();

        try {
            // guest_exchange is the guest reference type HoldService knows; it is refused before any lookup.
            app(HoldService::class)->reserve(1, 1, 1, '10.00000000', 'WITHDRAWAL', 'guest_exchange', 'GX-1', null, 1);
            $this->fail('HoldService must refuse a guest_exchange reference');
        } catch (GuestExchangeHoldException) {
            // expected
        }

        $this->assertSame($before, $this->holdCounts());
    }
}
