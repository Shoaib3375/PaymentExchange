<?php

declare(strict_types=1);

namespace Tests\Feature\GuestReview;

use App\Models\Order;
use App\Models\ReconciliationCase;
use App\Models\User;
use App\Services\OrderManualReviewService;
use App\Services\OrderService;
use App\Services\QuoteRevalidationService;
use App\Services\QuoteService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Refund handling is record-only: no wallet, ledger, hold, payout or provider call, ever.
 * Cancellation reuses OrderService::cancel. Resolve clears the guest-visible state only when an address exists.
 */
#[Group('guest-manual-review-ops')]
class GuestReviewRefundCancelResolveTest extends TestCase
{
    use GuestReviewOpsFixtures;

    private User $ops;

    private User $fin;

    private User $fin2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOps();
        Http::preventStrayRequests();
        $this->ops = $this->staff('operations_reviewer');
        $this->fin = $this->staff('finance_approver');
        $this->fin2 = $this->staff('finance_approver');
    }

    /** Row counts and balance sum of every table money could move through. */
    private function moneyFingerprint(): array
    {
        $tables = ['wallets', 'wallet_transactions', 'wallet_holds', 'journal_entries', 'ledger_postings', 'blockchain_payouts',
            'financial_workflows', 'approval_requests', 'withdraw_requests', 'financial_audit_entries'];
        $out = [];
        foreach ($tables as $t) {
            $out[$t] = DB::table($t)->count();
        }
        $out['balance_sum'] = (string) DB::table('wallets')->sum('balance');
        $out['money_outbox'] = DB::table('outbox_events')->where(fn ($q) => $q
            ->where('event_type', 'like', '%payout%')->orWhere('event_type', 'like', '%withdraw%')
            ->orWhere('event_type', 'like', '%ledger%')->orWhere('event_type', 'like', '%hold%')->orWhere('event_type', 'like', '%refund%'))->count();

        return $out;
    }

    private function toApproved(?string $amount = null): array
    {
        [$order, $case] = $this->newCase();
        $this->act($this->ops, 'review', $case->uuid)->assertOk();
        $this->act($this->ops, 'recommend-refund', $case->uuid, ($amount ? ['amount' => $amount] : []) + self::REFUND)->assertOk();
        $this->act($this->fin, 'approve-refund', $case->uuid, ['reason_code' => 'APPROVED_OK'])->assertOk();

        return [$order, $case];
    }

    // ── refund: record-only ──────────────────────────────────────────────────

    public function test_recommendation_stores_hash_and_last4_never_the_destination_and_validates_amounts(): void
    {
        [, $case] = $this->newCase();
        $this->act($this->ops, 'review', $case->uuid)->assertOk();

        foreach (['abc', '-1', '0', '0.0', '1e3', '10.5.1', '1.1234567890123456789'] as $bad) {
            $this->act($this->ops, 'recommend-refund', $case->uuid, ['amount' => $bad] + self::REFUND)->assertStatus(422)->assertJsonPath('field', 'amount');
        }
        $this->act($this->ops, 'recommend-refund', $case->uuid, ['amount' => 10.5] + self::REFUND)->assertStatus(422); // JSON numbers (floats) are refused
        $this->act($this->ops, 'recommend-refund', $case->uuid, ['reason_code' => 'NOT_A_REASON'] + self::REFUND)->assertStatus(422)->assertJsonPath('field', 'reason_code');
        $this->act($this->ops, 'recommend-refund', $case->uuid, ['destination' => ''] + self::REFUND)->assertStatus(422)->assertJsonPath('field', 'destination');

        $res = $this->act($this->ops, 'recommend-refund', $case->uuid, self::REFUND)->assertOk();
        $this->assertSame('10.5', $res->json('case.refund.amount'));
        $this->assertSame('USDT', $res->json('case.refund.asset'));

        $row = $this->caseRow($case);
        $this->assertSame('2345', $row->refund_destination_last4);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', trim($row->refund_destination_hash));
        $this->assertNotSame(self::REFUND['destination'], $row->refund_destination_hash);

        $everything = json_encode([
            DB::table('guest_review_cases')->get(), DB::table('guest_review_transitions')->get(), DB::table('guest_review_audit_entries')->get(),
        ]);
        $this->assertStringNotContainsString(self::REFUND['destination'], (string) $everything, 'the full destination is never stored');
        $this->assertStringNotContainsString(self::PII_EMAIL, (string) $everything);
    }

    public function test_refund_full_path_records_evidence_closes_the_reconciliation_case_and_moves_no_money(): void
    {
        $money = $this->moneyFingerprint();
        [$order, $case] = $this->toApproved();

        $recon = ReconciliationCase::where('order_id', $order->id)->where('case_type', 'refund_required')->firstOrFail();
        $this->assertSame($recon->uuid, $this->caseRow($case)->reconciliation_case_uuid, 'linked to the existing refund_required case');
        $this->assertTrue($recon->isOpen());

        $res = $this->act($this->fin2, 'record-refund', $case->uuid, ['tx_ref' => 'TX-REFUND-0001', 'executed_amount' => '10.500000'])->assertOk();
        $this->assertSame('refund_recorded', $res->json('case.state'));
        $this->assertSame('10.5', $res->json('case.refund.executed_amount'));
        $this->assertSame('TX-REFUND-0001', $res->json('case.refund.external_tx_ref'));

        $recon->refresh();
        $this->assertSame('resolved', $recon->status, 'closed through the existing status transition map');
        $this->assertSame($this->fin2->id, (int) $recon->resolved_by);
        $this->assertNotNull($recon->resolved_at);
        $this->assertSame('awaiting_deposit', $order->fresh()->status, 'the order itself is not touched by recording a refund');

        // Repeating the same evidence changes nothing, including the already-closed reconciliation case.
        $this->act($this->fin2, 'record-refund', $case->uuid, ['tx_ref' => 'TX-REFUND-0001', 'executed_amount' => '10.5'])->assertOk()->assertJsonPath('unchanged', true);

        $this->assertSame($money, $this->moneyFingerprint(), 'no wallet, ledger, hold, payout or workflow row changed; no money-related outbox event');
        Http::assertNothingSent();
    }

    public function test_executed_amount_must_equal_the_approved_amount_under_bccomp_scale_8(): void
    {
        [, $case] = $this->toApproved('10.5');

        foreach (['10.51', '10.49999999', '10.50000001', '1.05', '100'] as $wrong) {
            $before = $this->snapshot($case);
            $this->act($this->fin2, 'record-refund', $case->uuid, ['tx_ref' => 'TX-MISMATCH-01', 'executed_amount' => $wrong])
                ->assertStatus(422)->assertJsonPath('code', 'GUEST_REVIEW_REFUND_AMOUNT_MISMATCH')->assertJsonPath('approved_amount', '10.5');
            $after = $this->snapshot($case);
            $this->assertSame($before['state'], $after['state']);
            $this->assertSame('refund_approved', $after['state']);
            $this->assertSame($before['transitions'], $after['transitions']);
            $this->assertSame($before['audit'] + 1, $after['audit'], 'the mismatch attempt is audited');
            $this->assertNull($this->caseRow($case)->refund_external_tx_ref);
        }
        $this->assertSame(5, DB::table('guest_review_audit_entries')->where('case_id', $case->id)->where('action', 'refund.record_amount_mismatch')->count());

        // Numerically equal under bccomp scale 8 (digits beyond the 8th are not compared), different text: accepted.
        $this->act($this->fin2, 'record-refund', $case->uuid, ['tx_ref' => 'TX-MISMATCH-01', 'executed_amount' => '10.500000009'])->assertOk();
    }

    public function test_after_a_mismatch_a_new_approval_is_required(): void
    {
        [, $case] = $this->toApproved('10.5');
        $this->act($this->fin2, 'record-refund', $case->uuid, ['tx_ref' => 'TX-MISMATCH-02', 'executed_amount' => '9'])->assertStatus(422);

        $this->act($this->fin, 'reject-refund', $case->uuid, ['reason_code' => 'AMOUNT_MISMATCH'])->assertOk()->assertJsonPath('case.state', 'refund_rejected');
        $this->act($this->ops, 'review', $case->uuid)->assertOk();
        $this->act($this->ops, 'recommend-refund', $case->uuid, ['amount' => '9'] + self::REFUND)->assertOk();
        $this->assertNull($this->caseRow($case)->refund_approver_id, 'a new recommendation clears the earlier decision');
        $this->act($this->fin2, 'approve-refund', $case->uuid, ['reason_code' => 'APPROVED_OK'])->assertOk();
        $this->act($this->staff('finance_approver'), 'record-refund', $case->uuid, ['tx_ref' => 'TX-MISMATCH-02', 'executed_amount' => '9'])->assertOk()->assertJsonPath('case.state', 'refund_recorded');
    }

    public function test_one_external_transaction_reference_cannot_close_two_cases(): void
    {
        [, $a] = $this->toApproved();
        [, $b] = $this->toApproved();
        $this->act($this->fin2, 'record-refund', $a->uuid, ['tx_ref' => 'TX-SHARED-0001', 'executed_amount' => '10.5'])->assertOk();
        $this->act($this->fin2, 'record-refund', $b->uuid, ['tx_ref' => 'TX-SHARED-0001', 'executed_amount' => '10.5'])
            ->assertStatus(422)->assertJsonPath('code', 'GUEST_REVIEW_TX_REF_DUPLICATE');
    }

    public function test_guest_review_code_has_no_hold_ledger_wallet_payout_or_provider_references(): void
    {
        $files = array_merge(
            glob(base_path('app/Domain/GuestReview/*.php')) ?: [],
            glob(base_path('app/Domain/GuestReview/Models/*.php')) ?: [],
            glob(base_path('app/Http/Controllers/Admin/GuestManualReview*.php')) ?: [],
            [base_path('app/Http/Middleware/EnsureGuestManualReviewEnabled.php')],
            glob(base_path('app/Console/Commands/Fintech/Guest*Review*.php')) ?: [],
        );
        $this->assertNotEmpty($files);

        $forbidden = '/\b(HoldService|WalletHold\w*|BalanceHold|WalletLedgerService|LedgerPostingService|JournalDraft|BlockchainPayout\w*|'
            .'ApprovalRequest\w*|StepUpAuth\w*|WithdrawRequest|LiquidityProviderInterface|cancelExecution|Wallet)\b/';
        foreach ($files as $file) {
            $code = '';
            foreach (token_get_all((string) file_get_contents($file)) as $t) {
                if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $code .= is_array($t) ? $t[1] : $t;
            }
            $this->assertSame(0, preg_match($forbidden, $code), basename($file).' must not reference wallet, hold, ledger, payout or provider code');
        }
    }

    // ── cancellation ─────────────────────────────────────────────────────────

    public function test_operator_cancel_reuses_order_service_cancel_and_is_idempotent(): void
    {
        $spy = new class(app(QuoteService::class), app(QuoteRevalidationService::class)) extends OrderService
        {
            public int $cancelCalls = 0;

            public function cancel(Order $order, string $actorType, ?int $actorId, ?string $reason = null): Order
            {
                $this->cancelCalls++;

                return parent::cancel($order, $actorType, $actorId, $reason);
            }
        };
        $this->app->instance(OrderService::class, $spy);

        [$order, $case] = $this->newCase();
        $this->act($this->ops, 'review', $case->uuid)->assertOk();
        $this->act($this->ops, 'cancel', $case->uuid, ['note' => 'verified with provider support'])->assertOk()->assertJsonPath('case.state', 'cancelled');

        $this->assertSame(1, $spy->cancelCalls);
        $this->assertSame('cancelled', $order->fresh()->status);
        $event = DB::table('order_events')->where('order_id', $order->id)->where('to_status', 'cancelled')->first();
        $this->assertSame('admin', $event->actor_type);
        $this->assertSame($this->ops->id, (int) $event->actor_id);
        $states = DB::table('guest_review_transitions')->where('case_id', $case->id)->orderBy('id')->pluck('to_state')->all();
        $this->assertSame(['pending_review', 'in_review', 'cancel_requested', 'cancelled'], $states);
        $this->assertNotNull($this->caseRow($case)->resolved_at);

        $snap = $this->snapshot($case);
        $events = DB::table('order_events')->where('order_id', $order->id)->count();
        $this->act($this->ops, 'cancel', $case->uuid)->assertOk()->assertJsonPath('unchanged', true);
        $this->assertSame(1, $spy->cancelCalls, 'the second call does not cancel again');
        $this->assertSame($snap, $this->snapshot($case));
        $this->assertSame($events, DB::table('order_events')->where('order_id', $order->id)->count());
        Http::assertNothingSent(); // no provider-side cancel is attempted
    }

    public function test_cancel_with_provider_execution_ensures_and_links_the_refund_review_case_once(): void
    {
        [$order, $case] = $this->newCase(['provider_execution_id' => 'EXEC-OPEN-1']);
        $this->act($this->ops, 'review', $case->uuid)->assertOk();
        $this->act($this->ops, 'cancel', $case->uuid)->assertOk();

        $cases = ReconciliationCase::where('order_id', $order->id)->where('case_type', 'refund_required')->get();
        $this->assertCount(1, $cases);
        $this->assertSame($cases->first()->uuid, $this->caseRow($case)->reconciliation_case_uuid);
    }

    public function test_cancel_without_possible_funds_opens_no_reconciliation_case(): void
    {
        [$order, $case] = $this->newCase();
        $this->act($this->ops, 'review', $case->uuid)->assertOk();
        $this->act($this->ops, 'cancel', $case->uuid)->assertOk();

        $this->assertSame(0, ReconciliationCase::where('order_id', $order->id)->count());
        $this->assertNull($this->caseRow($case)->reconciliation_case_uuid);
    }

    public function test_cancel_of_an_order_that_cannot_be_cancelled_is_422_and_rolls_everything_back(): void
    {
        [$order, $case] = $this->newCase();
        $this->act($this->ops, 'review', $case->uuid)->assertOk();
        DB::table('orders')->where('id', $order->id)->update(['status' => 'deposit_confirmed']);
        $before = $this->snapshot($case);

        $this->act($this->ops, 'cancel', $case->uuid)->assertStatus(422)->assertJsonPath('code', 'GUEST_REVIEW_ORDER_NOT_CANCELLABLE');

        $this->assertSame($before, $this->snapshot($case), 'cancel_requested is rolled back with the failed cancel');
        $this->assertSame('deposit_confirmed', $order->fresh()->status);
    }

    // ── resolve (the "review state never clears" fix) ────────────────────────

    public function test_resolve_is_refused_without_a_deposit_address_and_keeps_the_pending_state(): void
    {
        [$order, $case] = $this->newCase();
        $this->act($this->ops, 'review', $case->uuid)->assertOk();
        $before = $this->snapshot($case);

        $this->act($this->ops, 'resolve', $case->uuid)->assertStatus(422)->assertJsonPath('code', 'GUEST_REVIEW_NO_DEPOSIT_ADDRESS');

        $this->assertSame($before, $this->snapshot($case));
        $fresh = $order->fresh();
        $this->assertNull(DB::table('orders')->where('id', $order->id)->value('manual_review_resolved_at'));
        $this->assertTrue(OrderManualReviewService::isInReview($fresh));

        foreach (['', '   ', 'has space inside'] as $bad) {
            DB::table('orders')->where('id', $order->id)->update(['deposit_address' => $bad]);
            $this->act($this->ops, 'resolve', $case->uuid)->assertStatus(422)->assertJsonPath('code', 'GUEST_REVIEW_NO_DEPOSIT_ADDRESS');
        }
    }

    public function test_resolve_with_an_address_clears_the_guest_visible_state_and_never_touches_the_address(): void
    {
        [$order, $case] = $this->newCase();
        $this->act($this->ops, 'review', $case->uuid)->assertOk();
        DB::table('orders')->where('id', $order->id)->update(['deposit_address' => 'TProvisionedAddr1234567890']);
        $this->assertTrue(OrderManualReviewService::isInReview($order->fresh()));

        $this->act($this->ops, 'resolve', $case->uuid)->assertOk()->assertJsonPath('case.state', 'resolved_release');

        $fresh = $order->fresh();
        $this->assertFalse(OrderManualReviewService::isInReview($fresh));
        $this->assertNotNull(DB::table('orders')->where('id', $order->id)->value('manual_review_resolved_at'));
        $this->assertSame('TProvisionedAddr1234567890', $fresh->deposit_address, 'the address is only read');
        $this->assertSame('awaiting_deposit', $fresh->status);
        $this->assertNotNull($this->caseRow($case)->resolved_by_id);
    }

    public function test_resolve_is_not_possible_while_the_case_is_on_compliance_hold_or_escalated(): void
    {
        [$order, $case] = $this->newCase();
        DB::table('orders')->where('id', $order->id)->update(['deposit_address' => 'TProvisionedAddr1234567890']);
        $co = $this->staff('compliance_officer');
        $this->act($this->ops, 'review', $case->uuid)->assertOk();
        $this->act($this->ops, 'escalate', $case->uuid, ['reason_code' => 'NEEDS_COMPLIANCE'])->assertOk();
        $this->act($this->ops, 'resolve', $case->uuid)->assertStatus(422)->assertJsonPath('code', 'GUEST_REVIEW_INVALID_TRANSITION');
        $this->act($co, 'compliance-decision', $case->uuid, ['decision' => 'hold', 'reason_code' => 'DECIDED'])->assertOk();
        $this->act($this->ops, 'resolve', $case->uuid)->assertStatus(422);

        $this->assertTrue(OrderManualReviewService::isInReview($order->fresh()), 'the guest still sees the neutral pending state');
    }

    public function test_flag_off_the_resolved_marker_is_irrelevant_to_the_order_state_check(): void
    {
        [$order] = $this->newCase();
        config(['fintech.guest.manual_review.enabled' => false]);
        $this->assertFalse(OrderManualReviewService::isInReview($order->fresh()));
        DB::table('orders')->where('id', $order->id)->update(['manual_review_resolved_at' => now()]);
        $this->assertFalse(OrderManualReviewService::isInReview($order->fresh()));
    }
}
