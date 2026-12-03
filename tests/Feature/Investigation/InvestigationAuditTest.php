<?php

declare(strict_types=1);

namespace Tests\Feature\Investigation;

use App\Http\Middleware\Investigation\AuditInvestigationRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** FE-M11.1: every request to the investigation API is audited, with no token, body or raw query. */
class InvestigationAuditTest extends TestCase
{
    use InvestigationFixtures;
    use RefreshDatabase;

    private function rows(): \Illuminate\Support\Collection
    {
        return DB::table('investigation_api_requests')->orderBy('id')->get();
    }

    public function test_successful_request_is_audited_with_identity_and_hashed_params(): void
    {
        $this->bootInvestigation();
        $token = $this->investigationToken();

        $this->getJson($this->base() . 'permission-changes?limit=5&action=ROLE_ASSIGNED', $this->bearer($token) + ['X-Correlation-ID' => 'corr-abc-12345'])
            ->assertOk()->assertHeader('X-Correlation-ID', 'corr-abc-12345');

        $row = $this->rows()->last();
        $this->assertSame(200, (int) $row->response_status);
        $this->assertSame('ok', $row->outcome);
        $this->assertSame('GET', $row->http_method);
        $this->assertSame('/api/internal/investigation/v1/permission-changes', $row->endpoint);
        $this->assertSame('investigation.permission-changes.index', $row->route_name);
        $this->assertSame('corr-abc-12345', $row->correlation_id);
        $this->assertNotNull($row->service_user_id);
        $this->assertNotNull($row->token_id);
        $this->assertSame('test', $row->token_name);
        $this->assertSame(AuditInvestigationRequest::paramsHash(['limit' => '5', 'action' => 'ROLE_ASSIGNED']), $row->params_hash);
        $this->assertSame(64, strlen($row->params_hash));
    }

    public function test_params_hash_ignores_key_order_and_differs_by_value(): void
    {
        $a = AuditInvestigationRequest::paramsHash(['a' => '1', 'b' => '2']);

        $this->assertSame($a, AuditInvestigationRequest::paramsHash(['b' => '2', 'a' => '1']));
        $this->assertNotSame($a, AuditInvestigationRequest::paramsHash(['a' => '1', 'b' => '3']));
    }

    public function test_failures_are_audited_too(): void
    {
        $this->bootInvestigation();
        $good = $this->bearer($this->investigationToken());

        $this->getJson($this->base() . 'permission-changes')->assertStatus(401);
        $this->getJson($this->base() . 'permission-changes?bogus=1', $good)->assertStatus(422);
        $this->getJson($this->base() . 'permission-changes/pch_AAAAAAAAAAAAAAAAAAAAAA', $good)->assertStatus(404);
        $this->postJson($this->base() . 'permission-changes', [], $good)->assertStatus(405);
        $this->getJson($this->base() . 'no-such-endpoint', $good)->assertStatus(404);
        $this->bootInvestigation(false);
        config(['fintech.investigation.enabled' => false]);
        $this->getJson($this->base() . 'permission-changes', $good)->assertStatus(503);

        $byStatus = $this->rows()->pluck('outcome', 'response_status')->all();
        $this->assertSame('unauthenticated', $byStatus[401]);
        $this->assertSame('client_error', $byStatus[422]);
        $this->assertSame('client_error', $byStatus[404]);
        $this->assertSame('client_error', $byStatus[405]);
        $this->assertSame('disabled', $byStatus[503]);
        $this->assertCount(6, $this->rows());
    }

    public function test_forbidden_request_is_audited_with_outcome_forbidden(): void
    {
        $this->bootInvestigation();
        $token = $this->investigationToken(['*']);

        $this->getJson($this->base() . 'permission-changes', $this->bearer($token))->assertForbidden();

        $this->assertSame('forbidden', $this->rows()->last()->outcome);
    }

    public function test_audit_row_never_contains_token_or_raw_query(): void
    {
        $this->bootInvestigation();
        $token = $this->investigationToken();

        $this->getJson($this->base() . 'permission-changes?action=SENSITIVE-FILTER-VALUE', $this->bearer($token))->assertOk();

        $dump = json_encode($this->rows()->all());
        $this->assertStringNotContainsString($token, $dump);
        $this->assertStringNotContainsString(explode('|', $token)[1] ?? 'x', $dump);
        $this->assertStringNotContainsString('SENSITIVE-FILTER-VALUE', $dump);
        $this->assertStringNotContainsString('Bearer', $dump);
    }

    public function test_requests_outside_the_investigation_prefix_are_not_audited(): void
    {
        $this->bootInvestigation();

        $this->getJson('/api/v1/status')->assertOk();

        $this->assertCount(0, $this->rows());
    }

    public function test_audit_log_is_append_only(): void
    {
        $this->bootInvestigation();
        $this->getJson($this->base() . 'permission-changes')->assertStatus(401);
        $id = $this->rows()->first()->id;

        foreach ([
            fn () => DB::table('investigation_api_requests')->where('id', $id)->update(['outcome' => 'ok']),
            fn () => DB::table('investigation_api_requests')->where('id', $id)->delete(),
            fn () => DB::statement('TRUNCATE investigation_api_requests'),
        ] as $mutation) {
            try {
                DB::transaction($mutation);
                $this->fail('Mutation of investigation_api_requests must be rejected.');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringContainsString('immutable', $e->getMessage());
            }
        }

        $this->assertCount(1, $this->rows());
    }

    public function test_response_is_withheld_when_the_audit_row_cannot_be_written(): void
    {
        $this->bootInvestigation();
        $good = $this->bearer($this->investigationToken());
        $this->seedInvestigationData();

        Schema::rename('investigation_api_requests', 'investigation_api_requests_x');

        try {
            $response = $this->getJson($this->base() . 'wallet-movements', $good);
        } finally {
            Schema::rename('investigation_api_requests_x', 'investigation_api_requests');
        }

        $response->assertStatus(503)->assertJsonPath('code', 'AUDIT_UNAVAILABLE');
        $this->assertArrayNotHasKey('data', $response->json());
    }
}
