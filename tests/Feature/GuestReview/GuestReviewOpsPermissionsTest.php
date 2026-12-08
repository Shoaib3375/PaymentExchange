<?php

declare(strict_types=1);

namespace Tests\Feature\GuestReview;

use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('guest-manual-review-ops')]
class GuestReviewOpsPermissionsTest extends TestCase
{
    use GuestReviewOpsFixtures;

    private const ACTION_SLUGS = [
        'assign', 'review', 'escalate', 'compliance-decision', 'recommend-refund',
        'approve-refund', 'reject-refund', 'record-refund', 'cancel', 'resolve',
    ];

    private const ALLOWED = [
        'auditor' => [],
        'operations_reviewer' => ['assign', 'review', 'escalate', 'recommend-refund', 'cancel', 'resolve'],
        'finance_approver' => ['approve-refund', 'reject-refund', 'record-refund'],
        'compliance_officer' => ['compliance-decision'],
    ];

    public function test_flag_off_every_admin_endpoint_answers_503_and_flag_defaults_false(): void
    {
        $this->bootOps(enabled: false);
        $this->assertFalse((bool) config('fintech.guest.manual_review.enabled'));
        $ops = $this->staff('operations_reviewer');
        $fake = (string) Str::uuid();

        foreach (['cases', "cases/{$fake}", 'dashboard'] as $path) {
            $this->actingAs($ops, 'sanctum')->getJson(self::BASE.'/'.$path)->assertStatus(503)->assertJsonPath('code', 'GUEST_MANUAL_REVIEW_DISABLED');
        }
        foreach (self::ACTION_SLUGS as $slug) {
            $this->act($ops, $slug, $fake)->assertStatus(503);
        }
    }

    public function test_unauthenticated_and_ordinary_users_are_refused(): void
    {
        $this->bootOps();
        $fake = (string) Str::uuid();

        $this->getJson(self::BASE.'/cases')->assertStatus(401);
        $this->postJson(self::BASE."/cases/{$fake}/review")->assertStatus(401);

        $customer = $this->makeUser();
        $this->actingAs($customer, 'sanctum')->getJson(self::BASE.'/cases')->assertStatus(403);
        $this->act($customer, 'review', $fake)->assertStatus(403);
    }

    public function test_role_permission_matrix(): void
    {
        $this->bootOps();
        $fake = (string) Str::uuid();

        foreach (self::ALLOWED as $role => $allowed) {
            $u = $this->staff($role);
            $this->actingAs($u, 'sanctum')->getJson(self::BASE.'/cases')->assertOk();
            $this->actingAs($u, 'sanctum')->getJson(self::BASE.'/dashboard')->assertOk();

            foreach (self::ACTION_SLUGS as $slug) {
                // A permitted action reaches the service and finds no such case (404). A forbidden one stops at 403.
                $this->act($u, $slug, $fake)->assertStatus(in_array($slug, $allowed, true) ? 404 : 403, "{$role} {$slug}");
            }
        }
    }

    public function test_the_specific_duty_boundaries_from_the_signoff(): void
    {
        $this->bootOps();
        [, $case] = $this->newCase();
        $ops = $this->staff('operations_reviewer');
        $fin = $this->staff('finance_approver');
        $co = $this->staff('compliance_officer');

        $this->act($ops, 'approve-refund', $case->uuid)->assertStatus(403);   // ops cannot approve refunds
        $this->act($fin, 'review', $case->uuid)->assertStatus(403);           // finance cannot triage
        $this->act($fin, 'compliance-decision', $case->uuid)->assertStatus(403); // finance cannot decide compliance
        $this->act($co, 'approve-refund', $case->uuid)->assertStatus(403);    // compliance cannot approve refunds
        $this->act($co, 'record-refund', $case->uuid)->assertStatus(403);
    }

    public function test_auditor_can_read_cases_but_not_act_and_reads_expose_no_destination(): void
    {
        $this->bootOps();
        [$order, $case] = $this->newCase();
        $ops = $this->staff('operations_reviewer');
        $this->act($ops, 'review', $case->uuid)->assertOk();
        $this->act($ops, 'recommend-refund', $case->uuid, self::REFUND)->assertOk();

        $aud = $this->staff('auditor');
        $res = $this->actingAs($aud, 'sanctum')->getJson(self::BASE."/cases/{$case->uuid}")->assertOk();
        $this->assertSame($order->uuid, $res->json('order_reference'));
        $this->assertSame('10.5', $res->json('refund.amount'));
        $this->assertSame('2345', $res->json('refund.destination_last4'));
        $this->assertStringNotContainsString('TRefundDestination12345', $res->getContent());
        $this->assertStringNotContainsString(self::PII_EMAIL, $res->getContent());
        $this->act($aud, 'review', $case->uuid)->assertStatus(403);
    }
}
