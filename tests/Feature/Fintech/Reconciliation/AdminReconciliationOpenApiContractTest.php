<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech\Reconciliation;

use App\Models\ReconciliationCase;
use App\Models\ReconciliationRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Lightweight contract check: the real admin reconciliation responses carry exactly the keys
 * documented in docs/fintech/openapi/admin-reconciliation-v1.yaml. The spec is read with a small
 * line parser (no YAML library is installed): it reads the `required: [...]` line of a schema.
 */
class AdminReconciliationOpenApiContractTest extends TestCase
{
    use RefreshDatabase;

    private const SPEC = __DIR__.'/../../../../docs/fintech/openapi/admin-reconciliation-v1.yaml';

    private const BASE = '/api/v1/admin/reconciliation-engine';

    /** @return list<string> */
    private function required(string $schema): array
    {
        $lines = file(self::SPEC, FILE_IGNORE_NEW_LINES);
        $inSchemas = false;
        $inside = false;
        foreach ($lines as $line) {
            if (str_starts_with($line, '  schemas:')) {
                $inSchemas = true;

                continue;
            }
            if (! $inSchemas) {
                continue;
            }
            if (preg_match('/^    (\w+):\s*$/', $line, $m)) {
                $inside = $m[1] === $schema;

                continue;
            }
            if ($inside && preg_match('/^\s+required: \[(.*)\]\s*$/', $line, $m)) {
                return array_map('trim', explode(',', $m[1]));
            }
        }
        $this->fail("No required list found for schema {$schema}");
    }

    /** @return list<string> */
    private function enum(string $schema): array
    {
        $lines = file(self::SPEC, FILE_IGNORE_NEW_LINES);
        $inside = false;
        foreach ($lines as $line) {
            if (preg_match('/^    (\w+):\s*$/', $line, $m)) {
                $inside = $m[1] === $schema;

                continue;
            }
            if ($inside && preg_match('/enum: \[(.*)\]/', $line, $m)) {
                return array_map('trim', explode(',', $m[1]));
            }
        }
        $this->fail("No enum found for schema {$schema}");
    }

    private function admin(bool $resolve = true): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Admin Contract', 'username' => 'admct_'.uniqid(), 'email' => 'admct_'.uniqid().'@example.com',
            'password' => bcrypt('password'), 'country' => 'US', 'status' => 'active', 'kyc_status' => 'approved',
            'is_admin' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = User::find($id);
        foreach (['view-reconciliation', 'resolve-reconciliation-case'] as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        $admin->givePermissionTo($resolve ? ['view-reconciliation', 'resolve-reconciliation-case'] : ['view-reconciliation']);

        return $admin;
    }

    private function seedCase(string $status = 'open', ?array $evidence = null): ReconciliationCase
    {
        $run = ReconciliationRun::factory()->create();
        $case = ReconciliationCase::factory()->create([
            'reconciliation_run_id' => $run->id, 'case_type' => 'payout_missing', 'status' => $status,
            'severity' => 'high', 'asset_code' => 'USDT',
        ]);
        if ($evidence !== null) {
            DB::table('reconciliation_cases')->where('id', $case->id)->update([
                'evidence' => DB::raw(DB::connection()->getPdo()->quote(json_encode($evidence)).'::json'),
            ]);
        }

        return $case;
    }

    private function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }

    public function test_status_enum_and_severity_enum_match_the_code(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(ReconciliationCase::STATUS_TRANSITIONS), $this->enum('CaseStatus'));
        $this->assertEqualsCanonicalizing(['low', 'medium', 'high', 'critical'], $this->enum('Severity'));
        $this->assertContains('awaiting_provider', $this->enum('CaseStatus'));
        $this->assertContains('awaiting_approval', $this->enum('CaseStatus'));
        $this->assertContains('rejected', $this->enum('CaseStatus'));
        $this->assertContains('escalated', $this->enum('CaseStatus'));
    }

    public function test_runs_and_cases_responses_carry_the_documented_keys(): void
    {
        Config::set('fintech.reconciliation.enabled', true);
        $case = $this->seedCase();
        $this->actingAs($this->admin(), 'sanctum');

        $list = $this->getJson(self::BASE.'/runs')->assertOk();
        $this->assertEqualsCanonicalizing($this->required('Run'), array_keys($list->json('data.0')));
        $this->assertEqualsCanonicalizing($this->required('PageMeta'), array_keys($list->json('meta')));

        $run = $this->getJson(self::BASE.'/runs/'.$case->reconciliation_run_id)->assertOk()->json();
        $this->assertEqualsCanonicalizing([...$this->required('Run'), 'case_summary'], array_keys($run));

        $cases = $this->getJson(self::BASE.'/runs/'.$case->reconciliation_run_id.'/cases')->assertOk();
        $this->assertEqualsCanonicalizing($this->required('Case'), array_keys($cases->json('data.0')));
        $this->assertEqualsCanonicalizing($this->required('PageMeta'), array_keys($cases->json('meta')));

        $detail = $this->getJson(self::BASE.'/cases/'.$case->id)->assertOk()->json();
        $this->assertEqualsCanonicalizing([...$this->required('Case'), ...$this->required('CaseDetail')], array_keys($detail));
    }

    public function test_severity_normalization_and_decimal_strings_match_the_documentation(): void
    {
        Config::set('fintech.reconciliation.enabled', true);
        $norm = ['method' => 'usd_equivalent', 'asset_code' => 'BTC', 'rate' => '60000', 'rate_source' => 'currencies.exchange_rate',
            'rate_timestamp' => '2026-12-01T00:00:00+00:00', 'normalized_amount' => '60000.00000000', 'normalized_unit' => 'USD'];
        $case = $this->seedCase('open', ['ledger_posting:1', 'severity_normalization' => $norm]);
        DB::table('reconciliation_cases')->where('id', $case->id)->update(['amount_a' => '1.50000000', 'difference_amount' => '0.10000000']);
        $this->actingAs($this->admin(), 'sanctum');

        $detail = $this->getJson(self::BASE.'/cases/'.$case->id)->assertOk()->json();

        $this->assertSame(['ledger_posting:1'], $detail['evidence']);
        foreach ($this->required('SeverityNormalization') as $key) {
            $this->assertArrayHasKey($key, $detail['severity_normalization']);
        }
        $this->assertContains($detail['severity_normalization']['method'], $this->enum('SeverityNormalization'));
        $this->assertIsString($detail['severity_normalization']['normalized_amount']);
        $this->assertIsString($detail['amount_a']);
        $this->assertIsString($detail['difference_amount']);
    }

    public function test_dashboard_has_the_documented_keys(): void
    {
        Config::set('fintech.reconciliation.enabled', true);
        $this->seedCase();
        $this->actingAs($this->admin(), 'sanctum');

        $json = $this->getJson(self::BASE.'/dashboard')->assertOk()->json();
        $this->assertEqualsCanonicalizing(['by_status', 'by_severity', 'aging', 'outstanding_discrepancy'], array_keys($json));
        $this->assertEqualsCanonicalizing(['over_1d', 'over_7d', 'over_30d'], array_keys($json['aging']));
    }

    public function test_patch_idempotent_and_invalid_transition_bodies_match_the_documentation(): void
    {
        Config::set('fintech.reconciliation.enabled', true);
        $this->actingAs($this->admin(), 'sanctum');

        $open = $this->seedCase('open');
        $same = $this->patchJson(self::BASE."/cases/{$open->id}/status", ['status' => 'OPEN'])->assertOk()->json();
        $this->assertEqualsCanonicalizing(['unchanged', 'status'], array_keys($same));
        $this->assertTrue($same['unchanged']);

        $esc = $this->seedCase('escalated');
        $bad = $this->patchJson(self::BASE."/cases/{$esc->id}/status", ['status' => 'awaiting_provider'])->assertStatus(422)->json();
        $this->assertEqualsCanonicalizing($this->required('InvalidTransition'), array_keys($bad));
        $this->assertEqualsCanonicalizing(ReconciliationCase::STATUS_TRANSITIONS['escalated'], $bad['allowed']);

        $changed = $this->patchJson(self::BASE."/cases/{$open->id}/status", ['status' => 'awaiting_approval'])->assertOk()->json();
        $this->assertEqualsCanonicalizing($this->required('Case'), array_keys($changed));
        $this->assertSame('awaiting_approval', $changed['status']);
    }

    public function test_disabled_flag_returns_the_documented_503_body(): void
    {
        Config::set('fintech.reconciliation.enabled', false);
        $this->actingAs($this->admin(), 'sanctum');

        $this->assertEqualsCanonicalizing(['message', 'hint'], array_keys($this->getJson(self::BASE.'/dashboard')->assertStatus(503)->json()));
    }

    public function test_view_only_admin_cannot_patch_status(): void
    {
        Config::set('fintech.reconciliation.enabled', true);
        $case = $this->seedCase();
        $this->actingAs($this->admin(false), 'sanctum');

        $this->patchJson(self::BASE."/cases/{$case->id}/status", ['status' => 'investigating'])->assertForbidden();
    }
}
