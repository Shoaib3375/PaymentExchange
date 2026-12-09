<?php

declare(strict_types=1);

namespace Tests\Feature\Compliance;

use App\Domain\Compliance\OrderScreeningPause;
use App\Domain\Monitoring\Screening\NullSanctionsScreening;
use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Domain\Monitoring\Screening\ScreeningResult;
use App\Domain\Monitoring\Screening\ScreeningSubject;
use App\Jobs\ProvisionDepositAddress;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderManualReviewService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Feature\GuestExchange\GuestFlowHelpers;
use Tests\TestCase;

/**
 * The ScreeningGate wired into the existing ProvisionDepositAddress hook for guest orders.
 * Defaults change nothing. A pause reuses the existing manual-review state and is guest-neutral.
 */
#[Group('screening-gate')]
class ScreeningGateGuestPauseTest extends TestCase
{
    use GuestFlowHelpers;

    private object $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestFlow();
        config(['fintech.webhooks.replay_protection_enabled' => false, 'fintech.guest.manual_review.enabled' => true]);
        $this->liveProviders();
        $this->useDriver(fn ($d) => new ScreeningResult(ScreeningResult::CLEAR, $d));
    }

    private function useDriver(callable $fn): void
    {
        $this->driver = new class($fn) implements SanctionsScreeningInterface
        {
            public int $calls = 0;

            public function __construct(private $fn) {}

            public function screen(ScreeningSubject $subject): ScreeningResult
            {
                $this->calls++;

                return ($this->fn)('fake_vendor');
            }

            public function driver(): string
            {
                return 'fake_vendor';
            }
        };
        $this->app->instance(SanctionsScreeningInterface::class, $this->driver);
    }

    private function gateOn(): void
    {
        config(['fintech.compliance.fail_closed.enabled' => true, 'fintech.compliance.sanctions.required_products' => ['guest_order']]);
    }

    private function read(array $o)
    {
        return $this->getJson("/api/v1/guest/orders/{$o['order_id']}", ['X-Guest-Token' => $o['guest_token']]);
    }

    private function row(array $o): Order
    {
        return Order::where('uuid', $o['order_id'])->firstOrFail();
    }

    /** The existing neutral pending-verification output, produced without the gate. */
    private function neutralReference(): array
    {
        $q = $this->guestQuote('changenow');
        LiquidityProvider::where('identifier', 'changenow')->update(['active' => false]);
        $o = $this->guestCreate($q['quote_id'])->assertStatus(201)->json();
        DB::table('orders')->where('uuid', $o['order_id'])->update(['manual_review_reason' => 'PROVIDER_VERIFICATION_REQUIRED']);
        RateLimiter::clear('guest-order');

        return ['create' => $o, 'read' => $this->read($o)->assertOk()->json()];
    }

    private function pausedOrder(): array
    {
        return $this->guestOrder('simpleswap');
    }

    public function test_defaults_change_nothing_and_the_driver_is_never_called(): void
    {
        $this->assertFalse(config('fintech.compliance.fail_closed.enabled'));
        $o = $this->pausedOrder();
        $this->assertSame('TStubDepositsimpleswapAddr', $o['deposit_instructions']['address']);
        $this->assertFalse($o['manual_review']);
        $this->assertSame(0, $this->driver->calls);
    }

    public function test_gate_on_with_empty_required_list_changes_nothing(): void
    {
        config(['fintech.compliance.fail_closed.enabled' => true]);
        $o = $this->pausedOrder();
        $this->assertSame('TStubDepositsimpleswapAddr', $o['deposit_instructions']['address']);
        $this->assertFalse($o['manual_review']);
        $this->assertSame(0, $this->driver->calls);
    }

    public function test_required_and_clear_keeps_the_guest_happy_path(): void
    {
        $this->gateOn();
        $o = $this->pausedOrder();
        $this->assertSame('TStubDepositsimpleswapAddr', $o['deposit_instructions']['address']);
        $this->assertFalse($o['manual_review']);
        $this->assertSame(1, $this->driver->calls);
        $this->assertSame(0, DB::table('guest_review_cases')->count());
    }

    public function test_required_with_the_null_driver_pauses_and_the_guest_output_is_the_neutral_one(): void
    {
        $ref = $this->neutralReference();
        $this->app->forgetInstance(SanctionsScreeningInterface::class);
        $this->assertInstanceOf(NullSanctionsScreening::class, app(SanctionsScreeningInterface::class));
        $this->gateOn();

        $o = $this->pausedOrder();
        $read = $this->read($o)->assertOk()->json();

        foreach ([[$ref['create'], $o], [$ref['read'], $read]] as [$expected, $actual]) {
            $this->assertSame(array_keys($expected), array_keys($actual), 'exactly the same keys as the neutral pending-verification output');
            $this->assertSame($expected['manual_review'], $actual['manual_review']);
            $this->assertSame('PROVIDER_VERIFICATION_REQUIRED', $actual['manual_review_reason']);
            $this->assertSame('guest_order.manual_review.provider_verification_required', $actual['manual_review_message_key']);
            $this->assertSame('awaiting_deposit', $actual['status']);
            $this->assertArrayNotHasKey('deposit_instructions', $actual);
        }
        $json = strtolower(json_encode([$o, $read]));
        foreach (['screening', 'sanction', 'hit', 'compliance', 'aml', 'TStubDeposit'] as $word) {
            $this->assertStringNotContainsString(strtolower($word), $json);
        }

        $row = $this->row($o);
        $this->assertSame('SCREENING_UNAVAILABLE', $row->manual_review_reason, 'the real reason is kept internally');
        $this->assertNull($row->deposit_address);
        $this->assertNull($row->provider_execution_id);
        $this->assertSame('awaiting_deposit', $row->status);
        $this->assertSame(0, DB::table('provider_executions')->count(), 'no provider call was made');
        $this->assertSame(0, DB::table('reconciliation_cases')->count(), 'no refund or payout case');
        $this->assertSame(1, DB::table('guest_review_cases')->where('order_uuid', $o['order_id'])->where('reason_code', 'SCREENING_UNAVAILABLE')->count());
    }

    public function test_hit_pauses_with_the_internal_hit_reason_and_no_guest_leak(): void
    {
        $this->gateOn();
        $this->useDriver(fn ($d) => new ScreeningResult(ScreeningResult::HIT, $d));

        $o = $this->pausedOrder();
        $read = $this->read($o)->assertOk()->json();

        $this->assertTrue($o['manual_review']);
        $this->assertSame('PROVIDER_VERIFICATION_REQUIRED', $read['manual_review_reason']);
        $this->assertArrayNotHasKey('deposit_instructions', $read);
        $this->assertStringNotContainsStringIgnoringCase('hit', json_encode([$o, $read]));
        $this->assertSame('SCREENING_HIT', $this->row($o)->manual_review_reason);
        $this->assertSame(1, DB::table('guest_review_cases')->where('order_uuid', $o['order_id'])->where('reason_code', 'SCREENING_HIT')->count());
        $this->assertSame(0, DB::table('reconciliation_cases')->count());
        $this->assertSame(0, DB::table('provider_executions')->count());
    }

    public function test_driver_exception_pauses_the_order(): void
    {
        $this->gateOn();
        $this->useDriver(fn () => throw new RuntimeException('vendor down'));

        $o = $this->pausedOrder();

        $this->assertTrue($o['manual_review']);
        $this->assertArrayNotHasKey('deposit_instructions', $o);
        $this->assertSame('SCREENING_UNAVAILABLE', $this->row($o)->manual_review_reason);
    }

    public function test_pause_is_held_even_when_manual_review_is_disabled_and_nothing_is_provisioned(): void
    {
        config(['fintech.guest.manual_review.enabled' => false]);
        $this->gateOn();
        $this->useDriver(fn ($d) => new ScreeningResult(ScreeningResult::HIT, $d));

        $o = $this->pausedOrder();

        $this->assertArrayNotHasKey('deposit_instructions', $o);
        $row = $this->row($o);
        $this->assertNull($row->deposit_address);
        $this->assertNull($row->manual_review_reason);
        $this->assertSame('awaiting_deposit', $row->status);
        $this->assertSame(0, DB::table('provider_executions')->count());
    }

    public function test_pause_is_idempotent_no_duplicate_events_cases_or_driver_calls(): void
    {
        $this->gateOn();
        $this->useDriver(fn ($d) => new ScreeningResult(ScreeningResult::HIT, $d));
        $o = $this->pausedOrder();
        $row = $this->row($o);
        $events = $row->events()->count();

        ProvisionDepositAddress::dispatchSync($row->id);
        ProvisionDepositAddress::dispatchSync($row->id);

        $this->assertSame($events, $row->events()->count());
        $this->assertSame(1, DB::table('guest_review_cases')->where('order_uuid', $o['order_id'])->count());
        $this->assertSame(1, $this->driver->calls, 'a paused order is not re-screened on retry');
        $this->assertNull($this->row($o)->deposit_address);
    }

    public function test_audit_events_and_logs_carry_no_pii(): void
    {
        $this->gateOn();
        $this->useDriver(fn ($d) => new ScreeningResult(ScreeningResult::HIT, $d));
        $o = $this->pausedOrder();

        $dump = json_encode([
            DB::table('order_events')->where('order_id', $this->row($o)->id)->get(),
            DB::table('guest_review_audit_entries')->where('order_uuid', $o['order_id'])->get(),
            DB::table('guest_review_transitions')->get(),
        ]);
        $this->assertStringNotContainsString(self::GUEST_DEST, $dump);
        $this->assertStringContainsString('SCREENING_HIT', $dump, 'the internal audit keeps the real reason code');
        $event = $this->row($o)->events()->where('reason', 'like', 'Manual review:%')->first();
        $this->assertSame('Manual review: PROVIDER_VERIFICATION_REQUIRED', $event->reason, 'the guest-visible event reason is neutral');
    }

    public function test_a_human_resolve_releases_the_pause(): void
    {
        $this->gateOn();
        $this->useDriver(fn ($d) => new ScreeningResult(ScreeningResult::HIT, $d));
        $o = $this->pausedOrder();
        $pause = app(OrderScreeningPause::class);

        $this->assertTrue($pause->holds($this->row($o)));
        DB::table('orders')->where('uuid', $o['order_id'])->update(['manual_review_resolved_at' => now()]);
        $this->assertFalse($pause->holds($this->row($o)), 'the existing resolve action (manual_review_resolved_at) releases the hold');
    }

    public function test_registered_user_orders_are_never_touched_by_the_hook(): void
    {
        $this->gateOn();
        $o = $this->pausedOrder();
        DB::table('orders')->where('uuid', $o['order_id'])->update(['user_id' => User::factory()->create()->id]);

        $this->assertFalse(app(OrderScreeningPause::class)->holds($this->row($o)));
        $this->assertSame(1, $this->driver->calls, 'only the guest order creation screened; the registered order was not');
    }

    public function test_message_key_and_outward_reason_for_existing_codes_are_unchanged(): void
    {
        $m = OrderManualReviewService::class;
        $this->assertSame(['NO_DEPOSIT_ADDRESS', 'PROVIDER_VERIFICATION_REQUIRED', 'PROVIDER_UNAVAILABLE'], $m::REASONS);
        foreach ($m::REASONS as $r) {
            $this->assertSame($r, $m::outwardReason($r));
            $this->assertSame($m::MESSAGE_KEYS[$r], $m::messageKey($r));
        }
        $this->assertNull($m::messageKey(null));
        $this->assertSame($m::MESSAGE_KEYS['PROVIDER_VERIFICATION_REQUIRED'], $m::messageKey('SCREENING_HIT'));
    }
}
