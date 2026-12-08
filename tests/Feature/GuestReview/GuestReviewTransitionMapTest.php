<?php

declare(strict_types=1);

namespace Tests\Feature\GuestReview;

use App\Domain\GuestReview\GuestReviewTransitionMap;
use App\Domain\GuestReview\Models\GuestReviewCase;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('guest-manual-review-ops')]
class GuestReviewTransitionMapTest extends TestCase
{
    use GuestReviewOpsFixtures;

    private User $ops;

    private User $fin;

    private User $fin2;

    private User $co;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOps();
        $this->ops = $this->staff('operations_reviewer');
        $this->fin = $this->staff('finance_approver');
        $this->fin2 = $this->staff('finance_approver');
        $this->co = $this->staff('compliance_officer');
    }

    /** Drives a fresh case to $state through the API. */
    private function reach(string $state): GuestReviewCase
    {
        [$order, $case] = $this->newCase();
        $u = $case->uuid;
        $decide = fn (string $d) => $this->act($this->co, 'compliance-decision', $u, ['decision' => $d, 'reason_code' => 'DECIDED'])->assertOk();
        $esc = function () use ($u) {
            $this->act($this->ops, 'review', $u)->assertOk();
            $this->act($this->ops, 'escalate', $u, ['reason_code' => 'NEEDS_COMPLIANCE'])->assertOk();
        };
        $rec = function () use ($u) {
            $this->act($this->ops, 'review', $u)->assertOk();
            $this->act($this->ops, 'recommend-refund', $u, self::REFUND)->assertOk();
        };

        match ($state) {
            'pending_review' => null,
            'in_review' => $this->act($this->ops, 'review', $u)->assertOk(),
            'escalated_compliance' => $esc(),
            'cleared' => [$esc(), $decide('clear')],
            'compliance_hold' => [$esc(), $decide('hold')],
            'external_report_pending' => [$esc(), $decide('report_escalate')],
            'refund_recommended' => $rec(),
            'refund_approved' => [$rec(), $this->act($this->fin, 'approve-refund', $u, ['reason_code' => 'APPROVED_OK'])->assertOk()],
            'refund_rejected' => [$rec(), $this->act($this->fin, 'reject-refund', $u, ['reason_code' => 'REJECTED_NO'])->assertOk()],
            'cancel_requested' => [
                $this->act($this->ops, 'review', $u)->assertOk(),
                DB::table('guest_review_cases')->where('id', $case->id)->update(['state' => 'cancel_requested']),
            ],
        };
        // Resolve needs a deposit address that already exists (checked read-only).
        DB::table('orders')->where('id', $order->id)->update(['deposit_address' => 'TProvisionedAddr1234567890']);

        return $case->fresh();
    }

    private function stateOf(GuestReviewCase $c): string
    {
        return (string) $this->caseRow($c)->state;
    }

    public function test_map_is_complete_every_state_has_a_self_edge_and_terminals_only_that(): void
    {
        $this->assertEqualsCanonicalizing(GuestReviewCase::STATES, array_keys(GuestReviewTransitionMap::TRANSITIONS));
        foreach (GuestReviewTransitionMap::TRANSITIONS as $from => $targets) {
            $this->assertContains($from, $targets, "{$from} needs a self-edge");
            foreach ($targets as $t) {
                $this->assertContains($t, GuestReviewCase::STATES);
            }
        }
        foreach (GuestReviewTransitionMap::TERMINAL as $t) {
            $this->assertSame([$t], GuestReviewTransitionMap::TRANSITIONS[$t]);
        }
        $this->assertSame(['resolved_release', 'cancelled', 'refund_recorded'], GuestReviewTransitionMap::TERMINAL);
    }

    public function test_every_allowed_edge_works_through_the_api(): void
    {
        $edges = [
            // [from, action slug, body, expected to-state]
            ['pending_review', 'review', [], 'in_review'],
            ['in_review', 'resolve', [], 'resolved_release'],
            ['in_review', 'cancel', [], 'cancelled'],               // in_review -> cancel_requested -> cancelled
            ['in_review', 'escalate', ['reason_code' => 'NEEDS_COMPLIANCE'], 'escalated_compliance'],
            ['in_review', 'recommend-refund', self::REFUND, 'refund_recommended'],
            ['escalated_compliance', 'compliance-decision', ['decision' => 'clear', 'reason_code' => 'DECIDED'], 'cleared'],
            ['escalated_compliance', 'compliance-decision', ['decision' => 'hold', 'reason_code' => 'DECIDED'], 'compliance_hold'],
            ['escalated_compliance', 'compliance-decision', ['decision' => 'report_escalate', 'reason_code' => 'DECIDED'], 'external_report_pending'],
            ['compliance_hold', 'compliance-decision', ['decision' => 'clear', 'reason_code' => 'DECIDED'], 'cleared'],
            ['compliance_hold', 'compliance-decision', ['decision' => 'report_escalate', 'reason_code' => 'DECIDED'], 'external_report_pending'],
            ['external_report_pending', 'compliance-decision', ['decision' => 'clear', 'reason_code' => 'DECIDED'], 'cleared'],
            ['external_report_pending', 'compliance-decision', ['decision' => 'hold', 'reason_code' => 'DECIDED'], 'compliance_hold'],
            ['cleared', 'review', [], 'in_review'],
            ['cleared', 'resolve', [], 'resolved_release'],
            ['refund_recommended', 'approve-refund', ['reason_code' => 'APPROVED_OK'], 'refund_approved'],
            ['refund_recommended', 'reject-refund', ['reason_code' => 'REJECTED_NO'], 'refund_rejected'],
            ['refund_approved', 'record-refund', ['tx_ref' => 'TX-EDGE-0001', 'executed_amount' => '10.5'], 'refund_recorded'],
            ['refund_approved', 'reject-refund', ['reason_code' => 'REVOKED_OK'], 'refund_rejected'],
            ['refund_rejected', 'review', [], 'in_review'],
            ['cancel_requested', 'cancel', [], 'cancelled'],
        ];
        $actor = fn (string $slug): User => match ($slug) {
            'approve-refund', 'reject-refund' => $this->fin,
            'record-refund' => $this->fin2,
            'compliance-decision' => $this->co,
            default => $this->ops,
        };

        foreach ($edges as [$from, $slug, $body, $to]) {
            $case = $this->reach($from);
            $this->act($actor($slug), $slug, $case->uuid, $body)->assertOk()->assertJsonPath('unchanged', false)->assertJsonPath('case.state', $to);
            $this->assertSame($to, $this->stateOf($case), "{$from} --{$slug}--> {$to}");
            $last = DB::table('guest_review_transitions')->where('case_id', $case->id)->orderByDesc('id')->first();
            $this->assertSame($to, $last->to_state);
            $this->assertNotNull($last->actor_id);
            $this->assertNotNull($last->actor_role);
            $this->assertNotNull($last->reason_code);
        }
    }

    public function test_invalid_edges_are_422_with_the_allowed_set_and_change_nothing(): void
    {
        $cases = [
            ['pending_review', 'escalate', ['reason_code' => 'NEEDS_COMPLIANCE'], $this->ops],
            ['pending_review', 'recommend-refund', self::REFUND, $this->ops],
            ['pending_review', 'cancel', [], $this->ops],
            ['in_review', 'approve-refund', ['reason_code' => 'APPROVED_OK'], $this->fin],
            ['in_review', 'compliance-decision', ['decision' => 'clear', 'reason_code' => 'DECIDED'], $this->co],
            ['escalated_compliance', 'review', [], $this->ops],
            ['escalated_compliance', 'resolve', [], $this->ops],
            ['compliance_hold', 'resolve', [], $this->ops],
            ['refund_recommended', 'record-refund', ['tx_ref' => 'TX-BAD-0001', 'executed_amount' => '10.5'], $this->fin2],
            ['refund_recommended', 'cancel', [], $this->ops],
            ['refund_approved', 'approve-refund', ['reason_code' => 'APPROVED_OK'], $this->fin2],
        ];
        // refund_approved + approve again is a self-edge: it must be unchanged, not invalid.
        array_pop($cases);

        foreach ($cases as [$from, $slug, $body, $who]) {
            $case = $this->reach($from);
            $before = $this->snapshot($case);
            $res = $this->act($who, $slug, $case->uuid, $body)->assertStatus(422)->assertJsonPath('code', 'GUEST_REVIEW_INVALID_TRANSITION');
            $this->assertSame($from, $res->json('current_state'));
            $this->assertSame(GuestReviewTransitionMap::TRANSITIONS[$from], $res->json('allowed'));
            $this->assertSame($before, $this->snapshot($case), "{$from} + {$slug} must not change anything");
        }
    }

    public function test_terminal_states_refuse_every_other_action(): void
    {
        $case = $this->reach('in_review');
        $this->act($this->ops, 'resolve', $case->uuid)->assertOk();
        $before = $this->snapshot($case);

        foreach ([
            [$this->ops, 'review', []], [$this->ops, 'escalate', ['reason_code' => 'NEEDS_COMPLIANCE']], [$this->ops, 'cancel', []],
            [$this->ops, 'recommend-refund', self::REFUND], [$this->fin, 'approve-refund', ['reason_code' => 'APPROVED_OK']],
        ] as [$u, $slug, $body]) {
            $this->act($u, $slug, $case->uuid, $body)->assertStatus(422)->assertJsonPath('allowed', ['resolved_release']);
        }
        $this->assertSame($before, $this->snapshot($case));
    }

    public function test_idempotent_self_edges_return_unchanged_without_new_rows_events_or_audit(): void
    {
        $repeat = function (string $from, User $u, string $slug, array $body = []) {
            $case = $this->reach($from);
            // The first call (or the state it already is in) gets the case to the target state.
            $first = $this->act($u, $slug, $case->uuid, $body)->assertOk();
            $this->assertFalse($first->json('unchanged'));
            $snap = $this->snapshot($case);
            $outbox = DB::table('outbox_events')->count();
            $orderEvents = DB::table('order_events')->count();

            $this->act($u, $slug, $case->uuid, $body)->assertOk()->assertJsonPath('unchanged', true)->assertJsonPath('case.state', $snap['state']);

            $this->assertSame($snap, $this->snapshot($case), "{$slug}: no duplicate transition or audit");
            $this->assertSame($outbox, DB::table('outbox_events')->count(), "{$slug}: no outbox event");
            $this->assertSame($orderEvents, DB::table('order_events')->count(), "{$slug}: no order event");
        };

        $repeat('pending_review', $this->ops, 'review');
        $repeat('in_review', $this->ops, 'escalate', ['reason_code' => 'NEEDS_COMPLIANCE']);
        $repeat('escalated_compliance', $this->co, 'compliance-decision', ['decision' => 'hold', 'reason_code' => 'DECIDED']);
        $repeat('in_review', $this->ops, 'recommend-refund', self::REFUND);
        $repeat('refund_recommended', $this->fin, 'approve-refund', ['reason_code' => 'APPROVED_OK']);
        $repeat('refund_recommended', $this->fin, 'reject-refund', ['reason_code' => 'REJECTED_NO']);
        $repeat('refund_approved', $this->fin2, 'record-refund', ['tx_ref' => 'TX-IDEM-0001', 'executed_amount' => '10.5']);
        $repeat('in_review', $this->ops, 'cancel');
        $repeat('in_review', $this->ops, 'resolve');
        $repeat('pending_review', $this->ops, 'assign');
    }

    public function test_recording_different_evidence_after_the_refund_was_recorded_is_refused(): void
    {
        $case = $this->reach('refund_approved');
        $this->act($this->fin2, 'record-refund', $case->uuid, ['tx_ref' => 'TX-ONE-000001', 'executed_amount' => '10.5'])->assertOk();

        $this->act($this->fin2, 'record-refund', $case->uuid, ['tx_ref' => 'TX-TWO-000002', 'executed_amount' => '10.5'])
            ->assertStatus(422)->assertJsonPath('code', 'GUEST_REVIEW_ALREADY_RECORDED_DIFFERENTLY');
        $this->assertSame('TX-ONE-000001', $this->caseRow($case)->refund_external_tx_ref);
    }

    public function test_note_is_validated_stripped_and_stored_only_on_the_transition(): void
    {
        $case = $this->reach('pending_review');
        $this->act($this->ops, 'review', $case->uuid, ['note' => "checked\x00\x07 provider status\r\n ok"])->assertOk();
        $t = DB::table('guest_review_transitions')->where('case_id', $case->id)->orderByDesc('id')->first();
        $this->assertSame('checked provider status ok', $t->note);

        $audit = DB::table('guest_review_audit_entries')->where('case_id', $case->id)->where('action', 'case.review')->first();
        $this->assertStringNotContainsString('checked', (string) $audit->metadata, 'audit keeps the note length only');

        $other = $this->reach('pending_review');
        foreach (['mail me at someone@example.com', 'call +1 415 555 0100 now', 'wallet TGuestDestinationAddress1234567890', str_repeat('a ', 300)] as $bad) {
            $this->act($this->ops, 'review', $other->uuid, ['note' => $bad])->assertStatus(422);
        }
        $this->assertSame('pending_review', $this->stateOf($other));
        $this->act($this->ops, 'review', $other->uuid, ['note' => 'x', 'reason_code' => 'lowercase'])->assertStatus(422)->assertJsonPath('code', 'GUEST_REVIEW_INVALID_INPUT');
    }
}
