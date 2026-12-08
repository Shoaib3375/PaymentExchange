<?php

declare(strict_types=1);

namespace Tests\Feature\GuestReview;

use App\Domain\GuestReview\Models\GuestReviewCase;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Every separation-of-duties rule: the stable code, the 403, an audit row for the attempt, and no state change.
 * Users that hold several roles are used on purpose: the check reads per-case actor history, not role names.
 */
#[Group('guest-manual-review-ops')]
class GuestReviewSeparationOfDutiesTest extends TestCase
{
    use GuestReviewOpsFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOps();
    }

    /** Asserts a refused action: 403, stable code, one attempt audit row, nothing else changed. */
    private function assertSodRefused(User $u, string $slug, GuestReviewCase $case, string $code, array $body = []): void
    {
        $before = $this->snapshot($case);
        $attempts = DB::table('guest_review_audit_entries')->where('case_id', $case->id)->where('action', 'sod.violation_attempt')->count();

        $res = $this->act($u, $slug, $case->uuid, $body);
        $this->assertSame(403, $res->status(), $res->getContent());
        $res->assertJsonPath('code', $code);

        $after = $this->snapshot($case);
        $this->assertSame($before['state'], $after['state'], 'state must not change');
        $this->assertSame($before['transitions'], $after['transitions'], 'no transition row');
        $this->assertSame($before['audit'] + 1, $after['audit'], 'exactly one audit row (the attempt)');
        $row = DB::table('guest_review_audit_entries')->where('case_id', $case->id)->where('action', 'sod.violation_attempt')->orderByDesc('id')->first();
        $this->assertSame($attempts + 1, DB::table('guest_review_audit_entries')->where('case_id', $case->id)->where('action', 'sod.violation_attempt')->count());
        $this->assertSame($code, $row->reason_code);
        $this->assertSame($u->id, (int) $row->actor_id);
        $this->assertSame(json_encode(['attempted_action' => str_replace('-', '_', $slug)]), json_encode(json_decode($row->metadata, true)));
    }

    public function test_recommender_cannot_approve_or_reject_the_refund_they_recommended(): void
    {
        config(['fintech.guest.manual_review.sod.strict' => false]); // the rule holds even when strict mode is off
        [, $case] = $this->newCase();
        $dual = $this->staff('operations_reviewer', 'finance_approver');
        $this->act($dual, 'review', $case->uuid)->assertOk();
        $this->act($dual, 'recommend-refund', $case->uuid, self::REFUND)->assertOk();

        $this->assertSodRefused($dual, 'approve-refund', $case, 'GUEST_REVIEW_SOD_RECOMMENDER_IS_APPROVER', ['reason_code' => 'APPROVED_OK']);
        $this->assertSodRefused($dual, 'reject-refund', $case, 'GUEST_REVIEW_SOD_RECOMMENDER_IS_APPROVER', ['reason_code' => 'REJECTED_NO']);

        // A different finance approver can decide.
        $this->act($this->staff('finance_approver'), 'approve-refund', $case->uuid, ['reason_code' => 'APPROVED_OK'])->assertOk();
    }

    public function test_approver_cannot_record_the_execution(): void
    {
        config(['fintech.guest.manual_review.sod.strict' => false]);
        [, $case] = $this->newCase();
        $ops = $this->staff('operations_reviewer');
        $this->act($ops, 'review', $case->uuid)->assertOk();
        $this->act($ops, 'recommend-refund', $case->uuid, self::REFUND)->assertOk();
        $fin = $this->staff('finance_approver');
        $this->act($fin, 'approve-refund', $case->uuid, ['reason_code' => 'APPROVED_OK'])->assertOk();

        $this->assertSodRefused($fin, 'record-refund', $case, 'GUEST_REVIEW_SOD_APPROVER_IS_RECORDER', ['tx_ref' => 'TX-REF-0001', 'executed_amount' => '10.5']);

        $this->act($this->staff('finance_approver'), 'record-refund', $case->uuid, ['tx_ref' => 'TX-REF-0001', 'executed_amount' => '10.5'])
            ->assertOk()->assertJsonPath('case.state', 'refund_recorded');
    }

    public function test_escalator_cannot_decide_the_compliance_case_they_escalated(): void
    {
        config(['fintech.guest.manual_review.sod.strict' => false]);
        [, $case] = $this->newCase();
        $dual = $this->staff('operations_reviewer', 'compliance_officer');
        $this->act($dual, 'review', $case->uuid)->assertOk();
        $this->act($dual, 'escalate', $case->uuid, ['reason_code' => 'NEEDS_COMPLIANCE'])->assertOk();

        $this->assertSodRefused($dual, 'compliance-decision', $case, 'GUEST_REVIEW_SOD_ESCALATOR_IS_COMPLIANCE_DECIDER', ['decision' => 'clear', 'reason_code' => 'CHECKED']);

        $this->act($this->staff('compliance_officer'), 'compliance-decision', $case->uuid, ['decision' => 'clear', 'reason_code' => 'CHECKED'])
            ->assertOk()->assertJsonPath('case.state', 'cleared');
    }

    public function test_compliance_decider_cannot_approve_the_refund_and_the_reverse(): void
    {
        config(['fintech.guest.manual_review.sod.strict' => false]);
        [, $case] = $this->newCase();
        $ops = $this->staff('operations_reviewer');
        $dual = $this->staff('compliance_officer', 'finance_approver');

        $this->act($ops, 'review', $case->uuid)->assertOk();
        $this->act($ops, 'escalate', $case->uuid, ['reason_code' => 'NEEDS_COMPLIANCE'])->assertOk();
        $this->act($dual, 'compliance-decision', $case->uuid, ['decision' => 'clear', 'reason_code' => 'CHECKED'])->assertOk();
        $this->act($ops, 'review', $case->uuid)->assertOk();   // cleared -> in_review
        $this->act($ops, 'recommend-refund', $case->uuid, self::REFUND)->assertOk();

        $this->assertSodRefused($dual, 'approve-refund', $case, 'GUEST_REVIEW_SOD_COMPLIANCE_DECIDER_IS_REFUND_APPROVER', ['reason_code' => 'APPROVED_OK']);

        // Reverse direction: a refund approver cannot then make a compliance decision on the same case.
        [, $case2] = $this->newCase();
        $dual2 = $this->staff('compliance_officer', 'finance_approver');
        $this->act($ops, 'review', $case2->uuid)->assertOk();
        $this->act($ops, 'recommend-refund', $case2->uuid, self::REFUND)->assertOk();
        $this->act($dual2, 'approve-refund', $case2->uuid, ['reason_code' => 'APPROVED_OK'])->assertOk();
        // refund_approved cannot escalate, so make the decision reachable by revoking the approval first.
        $this->act($dual2, 'reject-refund', $case2->uuid, ['reason_code' => 'REVOKED'])->assertOk();
        $this->act($ops, 'review', $case2->uuid)->assertOk();
        $this->act($ops, 'escalate', $case2->uuid, ['reason_code' => 'NEEDS_COMPLIANCE'])->assertOk();
        $this->assertSodRefused($dual2, 'compliance-decision', $case2, 'GUEST_REVIEW_SOD_COMPLIANCE_DECIDER_IS_REFUND_APPROVER', ['decision' => 'hold', 'reason_code' => 'X_HOLD']);
    }

    public function test_strict_mode_blocks_one_person_holding_operations_and_finance_authority_on_one_case(): void
    {
        config(['fintech.guest.manual_review.sod.strict' => true]);
        [, $case] = $this->newCase();
        $dual = $this->staff('operations_reviewer', 'finance_approver');
        $ops = $this->staff('operations_reviewer');

        $this->act($dual, 'review', $case->uuid)->assertOk();          // acts as operations on this case
        $this->act($ops, 'recommend-refund', $case->uuid, self::REFUND)->assertOk();

        // The dual-role user did not recommend, but already acted as operations on THIS case.
        $this->assertSodRefused($dual, 'approve-refund', $case, 'GUEST_REVIEW_SOD_CONFLICTING_CASE_ROLES', ['reason_code' => 'APPROVED_OK']);

        // The same user is fine on a different case where they only act as finance.
        [, $other] = $this->newCase();
        $this->act($ops, 'review', $other->uuid)->assertOk();
        $this->act($ops, 'recommend-refund', $other->uuid, self::REFUND)->assertOk();
        $this->act($dual, 'approve-refund', $other->uuid, ['reason_code' => 'APPROVED_OK'])->assertOk();
    }

    public function test_non_strict_mode_allows_the_per_case_role_overlap_that_strict_mode_blocks(): void
    {
        config(['fintech.guest.manual_review.sod.strict' => false]);
        [, $case] = $this->newCase();
        $dual = $this->staff('operations_reviewer', 'finance_approver');
        $ops = $this->staff('operations_reviewer');

        $this->act($dual, 'review', $case->uuid)->assertOk();
        $this->act($ops, 'recommend-refund', $case->uuid, self::REFUND)->assertOk();
        $this->act($dual, 'approve-refund', $case->uuid, ['reason_code' => 'APPROVED_OK'])->assertOk();
    }

    public function test_database_constraints_still_hold_if_the_service_were_bypassed(): void
    {
        [, $case] = $this->newCase();
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('chk_grc_sod_recommender_approver');
        DB::table('guest_review_cases')->where('id', $case->id)->update(['refund_recommended_by_id' => 5, 'refund_approver_id' => 5]);
    }

    public function test_break_glass_is_not_implemented_and_super_admin_is_subject_to_the_same_rules(): void
    {
        // Documented deferral: the existing emergency-override path is bound to approval_requests and does not fit this
        // workflow (see docs/fintech/GUEST_MANUAL_REVIEW_WORKFLOW.md). super_admin holds every permission, so the rules apply to it.
        config(['fintech.guest.manual_review.sod.strict' => true]);
        [, $case] = $this->newCase();
        $super = $this->staff('super_admin');
        $this->act($super, 'review', $case->uuid)->assertOk();
        $this->act($super, 'recommend-refund', $case->uuid, self::REFUND)->assertOk();

        $this->assertSodRefused($super, 'approve-refund', $case, 'GUEST_REVIEW_SOD_RECOMMENDER_IS_APPROVER', ['reason_code' => 'APPROVED_OK']);
    }
}
