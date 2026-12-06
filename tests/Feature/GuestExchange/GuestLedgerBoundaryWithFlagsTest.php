<?php

declare(strict_types=1);

namespace Tests\Feature\GuestExchange;

use App\Domain\Ledger\Exceptions\GuestFlowNotPostableException;
use App\Domain\Ledger\Exceptions\InvalidReferenceException;
use App\Models\JournalEntry;
use App\Models\LedgerPosting;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Ledger\LedgerTestCase;

/**
 * Requirement 7 (ledger part), with fintech.ledger.enabled=true and every other fintech flag on:
 * the v2 posting service still rejects guest references, and a real guest order (created and
 * deposit-confirmed) posts nothing to the ledger.
 */
#[Group('guest-exchange-regression')]
class GuestLedgerBoundaryWithFlagsTest extends LedgerTestCase
{
    use GuestFlowHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        $this->allowAllJurisdictions();
        $this->enableAllFintechFlags();
        // LedgerTestCase settings must survive enableAllFintechFlags().
        config(['fintech.ledger.authoritative' => false]);
    }

    public function test_posting_service_still_rejects_guest_reference_types(): void
    {
        $customer = $this->customer($this->bdt);
        $custody  = $this->custody($this->bdt);

        foreach (['guest_order', 'guest_deposit', 'guest_exchange'] as $type) {
            $this->assertRejected(
                fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, ['referenceType' => $type])),
                GuestFlowNotPostableException::class,
            );
        }
        // An order reference with no user (a guest order id of 0) is also refused.
        $this->assertRejected(
            fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, ['referenceType' => 'order', 'referenceId' => 0])),
            InvalidReferenceException::class,
        );
    }

    public function test_posting_service_rejects_a_real_guest_order_reference(): void
    {
        $this->liveProviders();
        $guest = $this->guestOrder('changenow', '100');
        $order = Order::where('uuid', $guest['order_id'])->firstOrFail();
        $this->assertNull($order->user_id);

        $customer = $this->customer($this->bdt);
        $custody  = $this->custody($this->bdt);
        $before   = [JournalEntry::where('engine', 'v2')->count(), LedgerPosting::count()];

        $this->assertRejected(
            fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, ['referenceType' => 'order', 'referenceId' => $order->id])),
        );

        $this->assertSame($before, [JournalEntry::where('engine', 'v2')->count(), LedgerPosting::count()]);
    }

    public function test_guest_order_lifecycle_posts_nothing_to_the_ledger_with_ledger_enabled(): void
    {
        $this->liveProviders();
        $before = [JournalEntry::count(), LedgerPosting::count()];

        $guest = $this->guestOrder('changenow', '100');
        Queue::fake();
        $svc   = app(OrderService::class);
        $order = Order::where('uuid', $guest['order_id'])->firstOrFail();
        $order = $svc->markDepositConfirmed($svc->markDepositDetected($order, 'txid-ledger-1'), 3);

        $this->assertSame('deposit_confirmed', $order->status);
        $this->assertSame($before, [JournalEntry::count(), LedgerPosting::count()]);
    }
}
