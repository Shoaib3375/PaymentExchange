<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech\Reconciliation;

use App\Models\ReconciliationCase;
use App\Models\ReconciliationRun;
use App\Models\User;
use App\Support\Reconciliation\CaseEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Phase 1b D6b: the admin case detail API returns the same `evidence` shape for every stored
 * row shape, and adds `severity_normalization` as an additive sibling field.
 * Stored data is never rewritten here; rows are inserted raw to reproduce each historic form.
 */
class CaseEvidenceCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    private const NORM = ['method' => 'usd_equivalent', 'normalized_unit' => 'USD', 'normalized_amount' => '1500'];

    /** @return array<string, array{0: mixed, 1: ?array, 2: ?array}> */
    public static function storedShapes(): array
    {
        $refs = ['ledger_posting:1', 'tx:abc'];

        return [
            'legacy double-encoded list' => [json_encode(json_encode($refs)), $refs, null],
            'legacy single-encoded list' => [json_encode($refs), $refs, null],
            'new keyed: list plus top-level key, double-encoded' => [json_encode(json_encode(['ledger_posting:1', 'tx:abc', 'severity_normalization' => self::NORM])), $refs, self::NORM],
            'new keyed, single-encoded' => [json_encode(['0' => 'ledger_posting:1', '1' => 'tx:abc', 'severity_normalization' => self::NORM]), $refs, self::NORM],
            'transient nested shape' => [json_encode(json_encode(['match_evidence' => $refs, 'severity_normalization' => self::NORM])), $refs, self::NORM],
            'null' => [null, null, null],
            'garbage string' => [json_encode('not json {'), null, null],
            'empty list' => [json_encode(json_encode([])), [], null],
        ];
    }

    #[DataProvider('storedShapes')]
    public function test_normalizer_returns_the_legacy_evidence_shape_for_every_stored_form(mixed $stored, ?array $evidence, ?array $norm): void
    {
        $arrayCast = is_string($stored) ? json_decode($stored, true) : $stored; // what the model's array cast hands over

        $out = CaseEvidence::normalize($arrayCast);

        $this->assertSame($evidence, $out['evidence']);
        $this->assertSame($norm, $out['severity_normalization']);
    }

    #[DataProvider('storedShapes')]
    public function test_admin_case_detail_api_is_tolerant_of_every_stored_form(mixed $stored, ?array $evidence, ?array $norm): void
    {
        $case = $this->caseWithRawEvidence($stored);

        $json = $this->detail($case)->assertOk()->json();

        $this->assertSame($evidence, $json['evidence']);
        $this->assertSame($norm, $json['severity_normalization']);
        // The existing detail keys are all still present.
        foreach (['id', 'uuid', 'case_type', 'severity', 'status', 'internal_ref', 'external_ref', 'root_cause', 'resolution'] as $key) {
            $this->assertArrayHasKey($key, $json);
        }
    }

    public function test_list_endpoint_shape_is_unchanged(): void
    {
        $case = $this->caseWithRawEvidence(json_encode(json_encode(['a', 'b'])));
        Config::set('fintech.reconciliation.enabled', true);

        $item = $this->actingAs($this->admin(), 'sanctum')
            ->getJson("/api/v1/admin/reconciliation-engine/runs/{$case->reconciliation_run_id}/cases")
            ->assertOk()->json('data.0');

        $this->assertArrayNotHasKey('evidence', $item);
        $this->assertArrayNotHasKey('severity_normalization', $item);
    }

    public function test_stored_evidence_is_not_modified_by_reading(): void
    {
        $stored = json_encode(json_encode(['x', 'severity_normalization' => self::NORM]));
        $case = $this->caseWithRawEvidence($stored);

        $this->detail($case)->assertOk();

        $this->assertSame($stored, DB::table('reconciliation_cases')->where('id', $case->id)->value('evidence'));
    }

    private function caseWithRawEvidence(?string $stored): ReconciliationCase
    {
        $run = ReconciliationRun::factory()->create();
        $case = ReconciliationCase::factory()->create(['reconciliation_run_id' => $run->id, 'case_type' => 'MISSING_INTERNAL']);
        DB::table('reconciliation_cases')->where('id', $case->id)->update([
            'evidence' => $stored === null ? null : DB::raw(DB::connection()->getPdo()->quote($stored).'::json'),
        ]);

        return $case;
    }

    private function detail(ReconciliationCase $case)
    {
        Config::set('fintech.reconciliation.enabled', true);

        return $this->actingAs($this->admin(), 'sanctum')->getJson("/api/v1/admin/reconciliation-engine/cases/{$case->id}");
    }

    private function admin(): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Admin Evidence', 'username' => 'admev_'.uniqid(), 'email' => 'admev_'.uniqid().'@example.com',
            'password' => bcrypt('password'), 'country' => 'US', 'status' => 'active', 'kyc_status' => 'approved',
            'is_admin' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = User::find($id);
        Permission::firstOrCreate(['name' => 'view-reconciliation', 'guard_name' => 'web']);
        $admin->givePermissionTo('view-reconciliation');

        return $admin;
    }
}
