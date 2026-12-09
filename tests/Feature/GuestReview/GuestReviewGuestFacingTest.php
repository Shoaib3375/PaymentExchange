<?php

declare(strict_types=1);

namespace Tests\Feature\GuestReview;

use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderManualReviewService;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\GuestExchange\GuestFlowHelpers;
use Tests\TestCase;

/**
 * Guest Exchange characterization with the operator workflow present: flag OFF is identical to before,
 * flag ON adds no guest step, and the guest never sees escalation, compliance or hold information.
 */
#[Group('guest-manual-review-ops')]
#[Group('guest-exchange-regression')]
class GuestReviewGuestFacingTest extends TestCase
{
    use GuestFlowHelpers;

    private const GUEST_ROUTES = [
        'GET|HEAD api/v1/guest/exchange/{reference}',
        'POST api/v1/guest/exchange',
        'POST api/v1/guest/exchange/{reference}/proof',
        'POST api/v1/guest/orders',
        'GET|HEAD api/v1/guest/orders/{order}',
        'POST api/v1/guest/orders/{order}/cancel',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestFlow();
        config(['fintech.webhooks.replay_protection_enabled' => false]);
    }

    private function noAddressOrder(): array
    {
        $this->liveProviders();
        $q = $this->guestQuote('changenow');
        LiquidityProvider::where('identifier', 'changenow')->update(['active' => false]);

        return $this->guestCreate($q['quote_id'])->assertStatus(201)->json();
    }

    private function read(array $o)
    {
        return $this->getJson("/api/v1/guest/orders/{$o['order_id']}", ['X-Guest-Token' => $o['guest_token']]);
    }

    private function caseCounts(): array
    {
        return [
            DB::table('guest_review_cases')->count(), DB::table('guest_review_transitions')->count(),
            DB::table('guest_review_audit_entries')->count(), DB::table('guest_review_sla_markers')->count(),
        ];
    }

    public function test_guest_routes_are_exactly_the_existing_ones(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/guest/'))
            ->map(fn ($r) => implode('|', $r->methods()).' '.$r->uri())->sort()->values()->all();
        $expected = self::GUEST_ROUTES;
        sort($expected);
        $this->assertSame($expected, $uris, 'the operator workflow adds no guest route or step');
    }

    public function test_flag_off_no_case_is_created_and_the_guest_responses_are_as_before(): void
    {
        $this->assertFalse((bool) config('fintech.guest.manual_review.enabled'));
        $before = $this->caseCounts();
        $o = $this->noAddressOrder();

        $this->assertSame('awaiting_deposit', $o['status']);
        foreach (['manual_review', 'manual_review_reason', 'manual_review_message_key', 'deposit_instructions'] as $k) {
            $this->assertArrayNotHasKey($k, $o);
        }
        $this->postJson("/api/v1/guest/orders/{$o['order_id']}/cancel", [], ['X-Guest-Token' => $o['guest_token']])
            ->assertOk()->assertJsonPath('status', 'cancelled');

        $this->assertSame($before, $this->caseCounts(), 'nothing is written to the operator tables while the flag is off');
    }

    public function test_flag_on_normal_order_creates_no_case_and_the_happy_path_is_unchanged(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $this->liveProviders();
        $before = $this->caseCounts();
        $o = $this->guestOrder('simpleswap');

        $this->assertSame('TStubDepositsimpleswapAddr', $o['deposit_instructions']['address']);
        $this->assertFalse($o['manual_review']);
        $this->assertSame($before, $this->caseCounts());
    }

    public function test_flag_on_no_address_order_opens_exactly_one_case_with_sla_targets_and_no_new_guest_field(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $o = $this->noAddressOrder();

        $this->assertTrue($o['manual_review']);
        $this->assertSame('guest_order.manual_review.provider_unavailable', $o['manual_review_message_key']);
        $this->assertArrayNotHasKey('deposit_instructions', $o);

        $cases = DB::table('guest_review_cases')->where('order_uuid', $o['order_id'])->get();
        $this->assertCount(1, $cases);
        $this->assertSame('pending_review', $cases[0]->state);
        $this->assertSame('PROVIDER_UNAVAILABLE', $cases[0]->reason_code);
        $this->assertSame(60, (int) Carbon::parse($cases[0]->opened_at)->diffInMinutes($cases[0]->initial_review_due_at, true));
        $this->assertSame(['case.created'], DB::table('guest_review_audit_entries')->where('order_uuid', $o['order_id'])->pluck('action')->all());

        // Flagging again (the existing idempotent call) does not duplicate the case.
        $order = Order::where('uuid', $o['order_id'])->firstOrFail();
        $this->assertFalse(app(OrderManualReviewService::class)->flag($order, 'NO_DEPOSIT_ADDRESS'));
        $this->assertSame(1, DB::table('guest_review_cases')->where('order_uuid', $o['order_id'])->count());

        // The guest response carries nothing about the case.
        $json = strtolower((string) json_encode($o));
        foreach (['case', 'compliance', 'suspicious', 'escalat', 'sla', 'reviewer'] as $word) {
            $this->assertStringNotContainsString($word, $json, "guest response must not mention {$word}");
        }
    }

    public function test_guest_cancel_with_flag_on_still_works_and_closes_the_operator_case(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $o = $this->noAddressOrder();
        Order::where('uuid', $o['order_id'])->update(['provider_execution_id' => 'EXEC-GUEST-1']);

        $this->postJson("/api/v1/guest/orders/{$o['order_id']}/cancel", [], ['X-Guest-Token' => $o['guest_token']])
            ->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('manual_review', false);
        $this->postJson("/api/v1/guest/orders/{$o['order_id']}/cancel", [], ['X-Guest-Token' => $o['guest_token']])
            ->assertOk()->assertJsonPath('status', 'cancelled');

        $case = DB::table('guest_review_cases')->where('order_uuid', $o['order_id'])->first();
        $this->assertSame('cancelled', $case->state);
        $recon = DB::table('reconciliation_cases')->where('internal_ref', $o['order_id'])->where('case_type', 'refund_required')->get();
        $this->assertCount(1, $recon);
        $this->assertSame($recon[0]->uuid, $case->reconciliation_case_uuid, 'the refund-review case is linked to the operator case');
        $this->assertSame(1, DB::table('guest_review_audit_entries')->where('case_id', $case->id)->where('action', 'case.guest_cancelled')->count());
        $this->assertSame(0, DB::table('blockchain_payouts')->count());
    }

    public function test_compliance_hold_keeps_the_neutral_message_and_the_guest_response_does_not_change(): void
    {
        config(['fintech.guest.manual_review.enabled' => true]);
        $this->seed(RolesAndPermissionsSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $o = $this->noAddressOrder();
        $normalise = function ($res) {
            $j = $res->assertOk()->json();
            unset($j['updated_at']);

            return $j;
        };
        $pending = $normalise($this->read($o));

        $case = DB::table('guest_review_cases')->where('order_uuid', $o['order_id'])->first();
        $staff = function (string $role): User {
            $u = User::factory()->create(['is_admin' => true, 'status' => 'active']);
            $u->assignRole($role);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            return $u->fresh();
        };
        $ops = $staff('operations_reviewer');
        $co = $staff('compliance_officer');
        $this->flushHeaders();
        $this->actingAs($ops, 'sanctum')->postJson("/api/v1/admin/guest-manual-review/cases/{$case->uuid}/review")->assertOk();
        $this->actingAs($ops, 'sanctum')->postJson("/api/v1/admin/guest-manual-review/cases/{$case->uuid}/escalate", ['reason_code' => 'SANCTIONS_SCREEN_HIT', 'note' => 'sensitive internal reason'])->assertOk();
        $this->actingAs($co, 'sanctum')->postJson("/api/v1/admin/guest-manual-review/cases/{$case->uuid}/compliance-decision", ['decision' => 'hold', 'reason_code' => 'SUSPICIOUS_PATTERN'])
            ->assertOk()->assertJsonPath('case.state', 'compliance_hold');
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        $held = $normalise($this->read($o));

        $this->assertSame($pending, $held, 'the guest response is byte-for-byte the same on compliance_hold');
        $this->assertTrue($held['manual_review']);
        $this->assertSame('guest_order.manual_review.provider_unavailable', $held['manual_review_message_key']);
        $this->assertArrayNotHasKey('deposit_instructions', $held);
        // Exactly the existing neutral manual-review fields, nothing added.
        $this->assertSame(
            ['manual_review', 'manual_review_message_key', 'manual_review_reason'],
            collect(array_keys($held))->filter(fn ($k) => str_starts_with($k, 'manual_review'))->sort()->values()->all(),
        );
        $text = strtolower((string) json_encode($held));
        foreach (['suspicious', 'sanction', 'compliance', 'escalat', 'hold', 'sensitive', 'report'] as $word) {
            $this->assertStringNotContainsString($word, $text);
        }
        // The guest can still cancel their own order while on hold.
        $this->postJson("/api/v1/guest/orders/{$o['order_id']}/cancel", [], ['X-Guest-Token' => $o['guest_token']])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame('compliance_hold', DB::table('guest_review_cases')->where('id', $case->id)->value('state'), 'compliance state is not closed by a guest action');
    }

    public function test_order_resource_and_guest_controller_do_not_reference_the_operator_workflow(): void
    {
        foreach (glob(base_path('app/Http/Controllers/Api/Guest/*.php')) as $f) {
            $this->assertStringNotContainsString('GuestReview', (string) file_get_contents($f), basename($f));
        }
        $this->assertStringNotContainsString('GuestReview', (string) file_get_contents(base_path('app/Http/Resources/OrderResource.php')));
    }
}
