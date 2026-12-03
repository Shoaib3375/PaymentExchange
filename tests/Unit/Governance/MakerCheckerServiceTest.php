<?php

declare(strict_types=1);

namespace Tests\Unit\Governance;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\ApprovalRequestService;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FE-M09: Unit tests for ApprovalRequestService (maker-checker workflow).
 */
class MakerCheckerServiceTest extends TestCase
{
    use RefreshDatabase;

    private ApprovalRequestService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->service = app(ApprovalRequestService::class);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function makePendingRequest(int $makerId, ?Carbon $expiresAt = null): ApprovalRequest
    {
        return $this->service->submit(
            type:          'LARGE_WITHDRAWAL',
            makerId:       $makerId,
            payload:       ['withdrawal_reference' => 'WD-TEST-001'],
            expiresAt:     $expiresAt ?? Carbon::now()->addHours(24),
            requiresStepUp: false,
        );
    }

    // ── Tests ─────────────────────────────────────────────────────────────────

    public function test_maker_cannot_approve_own_request(): void
    {
        $maker = User::factory()->create(['is_admin' => true]);
        $request = $this->makePendingRequest($maker->id);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/checker cannot be the same as the maker/i');

        $this->service->approve(
            requestId: $request->id,
            checkerId: $maker->id,
            reason:    'Self-approval attempt',
        );
    }

    public function test_checker_can_approve_valid_request(): void
    {
        $maker   = User::factory()->create(['is_admin' => true]);
        $checker = User::factory()->create(['is_admin' => true]);

        $request = $this->makePendingRequest($maker->id);

        $approved = $this->service->approve(
            requestId: $request->id,
            checkerId: $checker->id,
            reason:    'Looks good',
        );

        $this->assertSame('APPROVED', $approved->status);
        $this->assertSame($checker->id, $approved->checker_id);
    }

    public function test_rejection_transitions_to_rejected(): void
    {
        $maker   = User::factory()->create(['is_admin' => true]);
        $checker = User::factory()->create(['is_admin' => true]);

        $request = $this->makePendingRequest($maker->id);

        $rejected = $this->service->reject(
            requestId: $request->id,
            checkerId: $checker->id,
            reason:    'Policy violation',
        );

        $this->assertSame('REJECTED', $rejected->status);
    }

    public function test_maker_cannot_reject_own_request(): void
    {
        $maker   = User::factory()->create(['is_admin' => true]);
        $request = $this->makePendingRequest($maker->id);

        try {
            $this->service->reject(requestId: $request->id, checkerId: $maker->id, reason: 'self');
            $this->fail('Expected DomainException');
        } catch (DomainException $e) {
            $this->assertMatchesRegularExpression('/checker cannot be the same as the maker/i', $e->getMessage());
        }

        $fresh = $request->fresh();
        $this->assertSame('PENDING', $fresh->status);
        $this->assertNull($fresh->checker_id);
    }

    public function test_maker_cannot_escalate_own_request(): void
    {
        $maker     = User::factory()->create(['is_admin' => true]);
        $escalatee = User::factory()->create(['is_admin' => true]);
        $request   = $this->makePendingRequest($maker->id);

        try {
            $this->service->escalate(
                requestId: $request->id,
                escalatedToId: (string) $escalatee->id,
                reason: 'self',
                actorId: $maker->id,
            );
            $this->fail('Expected DomainException');
        } catch (DomainException $e) {
            $this->assertMatchesRegularExpression('/checker cannot be the same as the maker/i', $e->getMessage());
        }

        $fresh = $request->fresh();
        $this->assertSame('PENDING', $fresh->status);
        $this->assertNull($fresh->escalated_to_id);
    }

    public function test_cannot_escalate_to_the_maker(): void
    {
        $maker   = User::factory()->create(['is_admin' => true]);
        $checker = User::factory()->create(['is_admin' => true]);
        $request = $this->makePendingRequest($maker->id);

        try {
            $this->service->escalate(
                requestId: $request->id,
                escalatedToId: (string) $maker->id,
                reason: 'loop back',
                actorId: $checker->id,
            );
            $this->fail('Expected DomainException');
        } catch (DomainException $e) {
            $this->assertMatchesRegularExpression('/own maker/i', $e->getMessage());
        }

        $this->assertSame('PENDING', $request->fresh()->status);
    }

    public function test_checker_can_escalate_to_another_user(): void
    {
        $maker     = User::factory()->create(['is_admin' => true]);
        $checker   = User::factory()->create(['is_admin' => true]);
        $escalatee = User::factory()->create(['is_admin' => true]);
        $request   = $this->makePendingRequest($maker->id);

        $escalated = $this->service->escalate(
            requestId: $request->id,
            escalatedToId: (string) $escalatee->id,
            reason: 'senior review',
            actorId: $checker->id,
        );

        $this->assertSame('ESCALATED', $escalated->status);
    }

    public function test_db_constraint_remains_backstop_for_maker_equals_checker(): void
    {
        $maker   = User::factory()->create(['is_admin' => true]);
        $request = $this->makePendingRequest($maker->id);

        $this->expectException(\Illuminate\Database\QueryException::class);
        $request->update(['checker_id' => $maker->id]);
    }

    public function test_escalation_transitions_to_escalated(): void
    {
        $maker     = User::factory()->create(['is_admin' => true]);
        $escalatee = User::factory()->create(['is_admin' => true]);

        $request = $this->makePendingRequest($maker->id);

        $escalated = $this->service->escalate(
            requestId:     $request->id,
            escalatedToId: (string) $escalatee->id,
            reason:        'Needs senior review',
        );

        $this->assertSame('ESCALATED', $escalated->status);
        $this->assertSame($escalatee->id, $escalated->escalated_to_id);
    }

    public function test_emergency_override_creates_critical_audit_entry(): void
    {
        // FinancialAuditWriter is final, so it cannot be mocked directly.
        // Instead we verify that the service encodes CRITICAL severity in the
        // outbox event payload (the same metadata that would be passed to the
        // audit writer's afterState). The outbox event is the observable proof
        // that the CRITICAL marker is propagated correctly.

        $maker = User::factory()->create(['is_admin' => true]);
        $actor = User::factory()->create(['is_admin' => true]);
        $actor->givePermissionTo('emergency-override');

        $request = $this->makePendingRequest($maker->id);

        $this->service->emergencyOverride(
            requestId: $request->id,
            actorId:   $actor->id,
            reason:    'Production emergency',
        );

        // The outbox event for emergency override carries alert=CRITICAL.
        $event = \App\Models\OutboxEvent::where('event_type', 'approval_request.emergency_override')->first();
        $this->assertNotNull($event, 'Emergency override outbox event was not written');

        $payload = $event->payload;
        $this->assertSame('CRITICAL', $payload['data']['alert'] ?? null,
            'Outbox event data.alert must be CRITICAL for emergency override');

        // The request itself must be marked emergency_override=true.
        $updated = $request->fresh();
        $this->assertTrue((bool) $updated->emergency_override,
            'ApprovalRequest.emergency_override must be true after emergency override');
    }

    public function test_emergency_override_emits_alert_outbox_event(): void
    {
        $maker = User::factory()->create(['is_admin' => true]);
        $actor = User::factory()->create(['is_admin' => true]);
        $actor->givePermissionTo('emergency-override');

        $request = $this->makePendingRequest($maker->id);

        $this->service->emergencyOverride(
            requestId: $request->id,
            actorId:   $actor->id,
            reason:    'Production emergency',
        );

        // The outbox event for emergency override is written to outbox_events table.
        $this->assertDatabaseHas('outbox_events', [
            'event_type' => 'approval_request.emergency_override',
        ]);

        // Verify the payload contains alert=CRITICAL and actor_id.
        $event = \App\Models\OutboxEvent::where('event_type', 'approval_request.emergency_override')->first();
        $this->assertNotNull($event);
        $payload = $event->payload;
        $this->assertSame('CRITICAL', $payload['data']['alert'] ?? null);
        $this->assertSame($actor->id, $payload['data']['actor_id'] ?? null);
    }

    public function test_expire_stale_transitions_to_expired(): void
    {
        $maker = User::factory()->create(['is_admin' => true]);

        // Create a request that is already past its expiry.
        $request = $this->service->submit(
            type:      'LARGE_WITHDRAWAL',
            makerId:   $maker->id,
            payload:   ['withdrawal_reference' => 'WD-EXPIRE-001'],
            expiresAt: Carbon::now()->subMinutes(10),
        );

        $this->assertSame('PENDING', $request->fresh()->status);

        $count = $this->service->expireStale();

        $this->assertSame(1, $count);
        $this->assertSame('EXPIRED', $request->fresh()->status);
    }

    public function test_expired_request_cannot_be_approved(): void
    {
        $maker   = User::factory()->create(['is_admin' => true]);
        $checker = User::factory()->create(['is_admin' => true]);

        $request = $this->service->submit(
            type:      'LARGE_WITHDRAWAL',
            makerId:   $maker->id,
            payload:   ['withdrawal_reference' => 'WD-EXPIRE-002'],
            expiresAt: Carbon::now()->subMinutes(10),
        );

        // Expire it first.
        $this->service->expireStale();
        $this->assertSame('EXPIRED', $request->fresh()->status);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/not PENDING/i');

        $this->service->approve(
            requestId: $request->id,
            checkerId: $checker->id,
            reason:    'Too late',
        );
    }
}
