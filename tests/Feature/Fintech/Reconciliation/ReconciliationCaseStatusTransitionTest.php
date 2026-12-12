<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech\Reconciliation;

use App\Models\ReconciliationCase;
use App\Models\ReconciliationRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Phase 1 decision 2: status transitions for PATCH reconciliation-engine/cases/{id}/status
 * and the extended reconciliation_cases_status_check.
 */
class ReconciliationCaseStatusTransitionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Admin Transition',
            'username' => 'admtr_'.uniqid(),
            'email' => 'admtr_'.uniqid().'@example.com',
            'password' => bcrypt('password'),
            'country' => 'US',
            'status' => 'active',
            'kyc_status' => 'approved',
            'is_admin' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $admin = User::find($id);
        Permission::firstOrCreate(['name' => 'view-reconciliation', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'resolve-reconciliation-case', 'guard_name' => 'web']);
        $admin->givePermissionTo(['view-reconciliation', 'resolve-reconciliation-case']);

        return $admin;
    }

    private function caseWithStatus(string $status): ReconciliationCase
    {
        $run = ReconciliationRun::factory()->create();

        return ReconciliationCase::factory()->create([
            'reconciliation_run_id' => $run->id,
            'case_type' => 'MISSING_INTERNAL',
            'status' => $status,
        ]);
    }

    private function patchStatus(ReconciliationCase $case, string $status)
    {
        Config::set('fintech.reconciliation.enabled', true);

        return $this->actingAs($this->admin(), 'sanctum')
            ->patchJson("/api/v1/admin/reconciliation-engine/cases/{$case->id}/status", ['status' => $status]);
    }

    /** @return array<string, array{0:string,1:string}> */
    public static function allowedEdges(): array
    {
        $edges = [];
        foreach (ReconciliationCase::STATUS_TRANSITIONS as $from => $targets) {
            foreach ($targets as $to) {
                $edges["$from -> $to"] = [$from, $to];
            }
        }

        return $edges;
    }

    #[DataProvider('allowedEdges')]
    public function test_every_allowed_edge_succeeds(string $from, string $to): void
    {
        $case = $this->caseWithStatus($from);

        $this->patchStatus($case, $to)->assertOk();

        $this->assertSame($to, DB::table('reconciliation_cases')->where('id', $case->id)->value('status'));
    }

    public function test_transition_map_matches_the_specification(): void
    {
        $map = ReconciliationCase::STATUS_TRANSITIONS;

        $this->assertEqualsCanonicalizing(
            ['open', 'investigating', 'awaiting_provider', 'awaiting_approval', 'escalated', 'rejected', 'resolved'],
            $map['open'],
        );
        $this->assertEqualsCanonicalizing(['escalated', 'investigating', 'resolved', 'rejected'], $map['escalated']);
        foreach (['awaiting_provider', 'awaiting_approval'] as $s) {
            $this->assertEqualsCanonicalizing([$s, 'investigating', 'resolved', 'rejected', 'escalated'], $map[$s]);
        }
        $this->assertSame(['resolved'], $map['resolved']);
        $this->assertSame(['rejected'], $map['rejected']);
        $this->assertSame(['auto_resolved'], $map['auto_resolved']);
    }

    public function test_every_target_status_is_storable_in_the_database(): void
    {
        foreach (ReconciliationCase::ADMIN_TARGET_STATUSES as $status) {
            $case = $this->caseWithStatus($status);
            $this->assertSame($status, DB::table('reconciliation_cases')->where('id', $case->id)->value('status'));
        }
    }

    /** @return array<string, array{0:string,1:string}> */
    public static function invalidEdges(): array
    {
        return [
            'escalated -> awaiting_provider' => ['escalated', 'awaiting_provider'],
            'escalated -> awaiting_approval' => ['escalated', 'awaiting_approval'],
            'awaiting_provider -> awaiting_approval' => ['awaiting_provider', 'awaiting_approval'],
            'open -> action_required' => ['open', 'action_required'],
            'investigating -> auto_resolved' => ['investigating', 'auto_resolved'],
            'resolved -> investigating' => ['resolved', 'investigating'],
            'resolved -> rejected' => ['resolved', 'rejected'],
            'rejected -> investigating' => ['rejected', 'investigating'],
            'rejected -> resolved' => ['rejected', 'resolved'],
            'auto_resolved -> investigating' => ['auto_resolved', 'investigating'],
        ];
    }

    #[DataProvider('invalidEdges')]
    public function test_invalid_edges_return_422_with_allowed_set_and_do_not_change_status(string $from, string $to): void
    {
        $case = $this->caseWithStatus($from);

        $this->patchStatus($case, $to)
            ->assertStatus(422)
            ->assertJsonPath('current_status', $from)
            ->assertJsonPath('allowed', ReconciliationCase::STATUS_TRANSITIONS[$from]);

        $this->assertSame($from, DB::table('reconciliation_cases')->where('id', $case->id)->value('status'));
    }

    public function test_terminal_cases_cannot_be_reopened(): void
    {
        foreach (['resolved', 'rejected'] as $terminal) {
            $case = $this->caseWithStatus($terminal);
            foreach (ReconciliationCase::ADMIN_TARGET_STATUSES as $target) {
                if ($target === $terminal) {
                    continue; // same-status PATCH is the idempotent no-op, covered below
                }
                $this->patchStatus($case, $target)->assertStatus(422)->assertJsonPath('allowed', [$terminal]);
            }
            $this->assertSame($terminal, DB::table('reconciliation_cases')->where('id', $case->id)->value('status'));
        }
    }

    public function test_uppercase_and_mixed_case_input_is_normalized_to_lowercase(): void
    {
        $case = $this->caseWithStatus('open');
        $this->patchStatus($case, 'AWAITING_PROVIDER')->assertOk()->assertJsonPath('status', 'awaiting_provider');
        $this->patchStatus($case, 'Escalated')->assertOk();

        $this->assertSame('escalated', DB::table('reconciliation_cases')->where('id', $case->id)->value('status'));
    }

    public function test_unknown_status_is_422_not_500(): void
    {
        $case = $this->caseWithStatus('open');

        $this->patchStatus($case, 'BOGUS')->assertStatus(422)->assertJsonValidationErrors('status');
        // 'OPEN' on an open case is now a valid same-status no-op; see test_same_status_patch_is_idempotent_noop.
        $this->patchStatus($case, 'investigating_x')->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_four_new_statuses_no_longer_cause_a_server_error(): void
    {
        foreach (['AWAITING_PROVIDER', 'AWAITING_APPROVAL', 'REJECTED', 'ESCALATED'] as $status) {
            $case = $this->caseWithStatus('investigating');
            $response = $this->patchStatus($case, $status);
            $this->assertLessThan(500, $response->getStatusCode());
            $response->assertOk();
        }
    }

    public function test_timestamps_set_on_resolve_and_escalate(): void
    {
        $case = $this->caseWithStatus('open');
        $this->patchStatus($case, 'escalated')->assertOk();
        $row = DB::table('reconciliation_cases')->where('id', $case->id)->first();
        $this->assertNotNull($row->escalated_at);
        $this->assertNull($row->resolved_at);

        $this->patchStatus($case, 'resolved')->assertOk();
        $row = DB::table('reconciliation_cases')->where('id', $case->id)->first();
        $this->assertNotNull($row->resolved_at);
    }

    public function test_unauthenticated_is_rejected(): void
    {
        Config::set('fintech.reconciliation.enabled', true);
        $case = $this->caseWithStatus('open');

        $this->patchJson("/api/v1/admin/reconciliation-engine/cases/{$case->id}/status", ['status' => 'resolved'])
            ->assertStatus(401);
    }

    public function test_legacy_flow_semantics_unchanged(): void
    {
        $case = $this->caseWithStatus('open');
        $case->investigate();
        $this->assertSame('investigating', $case->fresh()->status);
        $case->fresh()->escalate();
        $this->assertSame('action_required', $case->fresh()->status);

        // escalate() is a no-op for the new workflow statuses
        $other = $this->caseWithStatus('escalated');
        $other->escalate();
        $this->assertSame('escalated', $other->fresh()->status);

        $this->assertTrue($other->fresh()->isOpen());
        $this->assertTrue($this->caseWithStatus('rejected')->isResolved());
    }

    /** @return array<string, array{0:string}> */
    public static function everyStatus(): array
    {
        $out = [];
        foreach (array_keys(ReconciliationCase::STATUS_TRANSITIONS) as $s) {
            $out[$s] = [$s];
        }

        return $out;
    }

    #[DataProvider('everyStatus')]
    public function test_same_status_patch_is_idempotent_noop(string $status): void
    {
        $case = $this->caseWithStatus($status);
        // Stable, old timestamps so any mutation of updated_at/resolved_at/escalated_at is visible.
        DB::table('reconciliation_cases')->where('id', $case->id)->update([
            'updated_at' => '2020-01-02 03:04:05',
            'resolved_at' => null,
            'escalated_at' => null,
        ]);
        // Phase 2B-3: the admin fixture is created before the counts are taken. Its permission grant writes a
        // permission.granted audit row while audit is on, which is not part of the no-op being measured.
        $admin = $this->admin();
        $before = (array) DB::table('reconciliation_cases')->where('id', $case->id)->first();
        $outboxBefore = DB::table('outbox_events')->count();
        $auditBefore = DB::table('financial_audit_entries')->count();

        // Run twice (idempotent), with notes that must NOT be written.
        foreach ([1, 2] as $_) {
            Config::set('fintech.reconciliation.enabled', true);
            $this->actingAs($admin, 'sanctum')
                ->patchJson("/api/v1/admin/reconciliation-engine/cases/{$case->id}/status", ['status' => strtoupper($status), 'notes' => 'ignored'])
                ->assertOk()
                ->assertExactJson(['unchanged' => true, 'status' => $status]);
        }

        $after = (array) DB::table('reconciliation_cases')->where('id', $case->id)->first();
        $this->assertSame($before, $after, 'row must be byte-identical (incl. updated_at/resolved_at/escalated_at/resolution)');
        $this->assertSame($outboxBefore, DB::table('outbox_events')->count());
        $this->assertSame($auditBefore, DB::table('financial_audit_entries')->count());
    }

    public function test_same_status_patch_fires_no_model_events(): void
    {
        $case = $this->caseWithStatus('resolved');
        $fired = [];
        ReconciliationCase::updating(function () use (&$fired) {
            $fired[] = 'updating';
        });
        ReconciliationCase::saving(function () use (&$fired) {
            $fired[] = 'saving';
        });

        $this->patchStatus($case, 'resolved')->assertOk()->assertJsonPath('unchanged', true);

        $this->assertSame([], $fired);
    }

    public function test_real_transition_is_not_reported_as_unchanged(): void
    {
        $case = $this->caseWithStatus('open');

        $this->patchStatus($case, 'investigating')->assertOk()->assertJsonMissingPath('unchanged')->assertJsonPath('status', 'investigating');
    }}
