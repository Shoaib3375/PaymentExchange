<?php

declare(strict_types=1);

namespace Tests\Feature\GuestReview;

use App\Domain\GuestReview\GuestManualReviewWorkflowService;
use App\Domain\GuestReview\Models\GuestReviewCase;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\GuestExchange\GuestReconciliationFixtures;

/**
 * Test-only builders for the guest manual-review operator workflow suite (group guest-manual-review-ops).
 * Orders are inserted directly (no provider calls). Nothing here enables the flag outside a test's own config().
 */
trait GuestReviewOpsFixtures
{
    use GuestReconciliationFixtures;

    protected const BASE = '/api/v1/admin/guest-manual-review';

    protected const REFUND = [
        'asset' => 'USDT', 'network' => 'TRON', 'amount' => '10.5',
        'destination' => 'TRefundDestination12345', 'reason_code' => 'LATE_DEPOSIT',
    ];

    protected function bootOps(bool $enabled = true): void
    {
        $this->bootGuestReconciliation();
        config(['fintech.guest.manual_review.enabled' => $enabled]);
        $this->seed(RolesAndPermissionsSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function staff(string ...$roles): User
    {
        $u = User::factory()->create(['is_admin' => true, 'status' => 'active']);
        foreach ($roles as $r) {
            $u->assignRole($r);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $u->fresh();
    }

    /** @return array{0: Order, 1: GuestReviewCase} order in manual review (no address, no provider execution) and its case */
    protected function newCase(array $orderAttrs = []): array
    {
        $order = $this->makeGuestOrder('awaiting_deposit', $orderAttrs + ['deposit_address' => null, 'provider_execution_id' => null, 'minutes_old' => 5]);
        DB::table('orders')->where('id', $order->id)->update(['manual_review_reason' => 'NO_DEPOSIT_ADDRESS', 'manual_review_at' => now()]);
        $order = $order->fresh();

        return [$order, app(GuestManualReviewWorkflowService::class)->open($order, 'NO_DEPOSIT_ADDRESS')];
    }

    protected function act(User $u, string $slug, string $caseUuid, array $body = []): TestResponse
    {
        return $this->actingAs($u, 'sanctum')->postJson(self::BASE."/cases/{$caseUuid}/{$slug}", $body);
    }

    protected function caseRow(GuestReviewCase|string $case): object
    {
        return DB::table('guest_review_cases')->where('uuid', $case instanceof GuestReviewCase ? $case->uuid : $case)->first();
    }

    /** @return array{transitions: int, audit: int, state: string} */
    protected function snapshot(GuestReviewCase $case): array
    {
        return [
            'transitions' => DB::table('guest_review_transitions')->where('case_id', $case->id)->count(),
            'audit' => DB::table('guest_review_audit_entries')->where('case_id', $case->id)->count(),
            'state' => (string) $this->caseRow($case)->state,
        ];
    }

    /** Drives a case to $state using distinct actors (ops1 reviews/recommends, fin approves, fin2 records). */
    protected function drive(GuestReviewCase $case, string $state, array $actors): void
    {
        [$ops, $fin] = [$actors['ops'], $actors['fin']];
        $this->act($ops, 'review', $case->uuid)->assertOk();
        if ($state === 'in_review') {
            return;
        }
        $this->act($ops, 'recommend-refund', $case->uuid, self::REFUND)->assertOk();
        if ($state === 'refund_recommended') {
            return;
        }
        $this->act($fin, 'approve-refund', $case->uuid, ['reason_code' => 'APPROVED'])->assertOk();
    }
}
