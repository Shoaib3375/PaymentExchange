<?php

declare(strict_types=1);

namespace Tests\Feature\Investigation;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * FE-M11.5: the Python investigation client simulated from the Laravel side. Every call uses a
 * Sanctum service token minted for the dedicated service identity and carries only the
 * service:investigation:read ability.
 */
class InvestigationPythonClientTest extends TestCase
{
    use InvestigationFixtures;
    use RefreshDatabase;

    /** Ledger and wallet tables that must be byte-identical after any number of read calls. */
    private const FINANCIAL_TABLES = ['ledger_postings', 'wallets', 'balance_holds', 'journal_entries'];

    /** @return array<string, array{int, string}> table => [row count, checksum] */
    private function snapshot(): array
    {
        $out = [];
        foreach (self::FINANCIAL_TABLES as $table) {
            $rows = DB::table($table)->orderBy(DB::raw('1'))->get();
            $out[$table] = [$rows->count(), md5((string) json_encode($rows))];
        }

        return $out;
    }

    private function auditCount(): int
    {
        return (int) DB::table('investigation_api_requests')->count();
    }

    /** Every list and detail GET the Python client may call. @return list<string> */
    private function sweep(array $headers, array $seed): array
    {
        $urls = [];
        foreach ($this->listPaths() as $path) {
            $list = $this->getJson($this->base() . $path, $headers)->assertOk();
            $this->assertNotEmpty($list->json('data'), "list {$path} returned no rows");
            $urls[] = $this->base() . $path;

            foreach ($list->json('data') as $row) {
                $this->getJson($this->base() . "{$path}/{$row['id']}", $headers)->assertOk();
                $urls[] = $this->base() . "{$path}/{$row['id']}";
            }
        }

        return $urls;
    }

    public function test_every_authorized_endpoint_is_retrievable_with_the_service_token(): void
    {
        $this->bootInvestigation();
        $seed = $this->seedInvestigationData();
        $headers = $this->bearer($this->investigationToken());

        $urls = $this->sweep($headers, $seed);

        $this->assertGreaterThanOrEqual(24, count($urls));
    }

    public function test_write_methods_are_rejected_on_every_list_and_detail_endpoint(): void
    {
        $this->bootInvestigation();
        $seed = $this->seedInvestigationData();
        $headers = $this->bearer($this->investigationToken());
        $before = $this->snapshot();

        foreach ($this->listPaths() as $path) {
            $id = $this->getJson($this->base() . $path, $headers)->assertOk()->json('data.0.id');

            foreach ([$this->base() . $path, $this->base() . "{$path}/{$id}"] as $url) {
                foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                    $status = $this->json($method, $url, ['amount' => '1'], $headers)->getStatusCode();
                    $this->assertContains($status, [403, 405], "{$method} {$url} returned {$status}");
                }
            }
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_token_without_the_ability_is_rejected_on_every_endpoint(): void
    {
        $this->bootInvestigation();
        $this->seedInvestigationData();
        $headers = $this->bearer($this->investigationToken(['service:internal']));

        foreach ($this->listPaths() as $path) {
            $this->getJson($this->base() . $path, $headers)->assertForbidden();
        }
    }

    public function test_admin_and_user_tokens_are_rejected_on_every_endpoint(): void
    {
        $this->bootInvestigation();
        $this->seedInvestigationData();

        $admin = User::factory()->create(['is_admin' => true]);
        $admin->assignRole('super_admin');
        $user = User::factory()->create();

        $tokens = [
            $admin->createToken('a', ['*'], now()->addDay())->plainTextToken,
            $admin->createToken('a2', ['service:investigation:read'], now()->addDay())->plainTextToken,
            $user->createToken('u', ['*'], now()->addDay())->plainTextToken,
            $user->createToken('u2', ['service:investigation:read'], now()->addDay())->plainTextToken,
        ];

        foreach ($tokens as $token) {
            foreach ($this->listPaths() as $path) {
                $this->getJson($this->base() . $path, $this->bearer($token))->assertForbidden();
            }
        }
    }

    public function test_flag_off_returns_503_on_every_endpoint_and_with_every_token_kind(): void
    {
        $this->bootInvestigation(false);
        $headers = $this->bearer($this->investigationToken());

        foreach ($this->listPaths() as $path) {
            $this->getJson($this->base() . $path, $headers)->assertStatus(503)->assertJsonPath('code', 'INVESTIGATION_API_DISABLED');
        }
        $this->getJson($this->base() . 'ledger/journals')->assertStatus(503);
    }

    public function test_every_request_produces_exactly_one_audit_record(): void
    {
        $this->bootInvestigation();
        $seed = $this->seedInvestigationData();
        $headers = $this->bearer($this->investigationToken());

        $start = $this->auditCount();
        $urls = $this->sweep($headers, $seed);

        // Also count failures: unauthenticated, forbidden, validation error, unknown id, wrong method.
        $this->app['auth']->forgetGuards(); // the test app reuses the resolved guard user between calls
        $this->getJson($this->base() . 'workflows')->assertStatus(401);
        $this->getJson($this->base() . 'workflows?bogus=1', $headers)->assertStatus(422);
        $this->getJson($this->base() . 'workflows/not-an-id', $headers)->assertNotFound();
        $this->postJson($this->base() . 'workflows', [], $headers)->assertStatus(405);

        $this->assertSame(count($urls) + 4, $this->auditCount() - $start);
        $this->assertSame(0, DB::table('investigation_api_requests')->whereNull('service_user_id')->where('response_status', 200)->count());
    }

    public function test_guest_exchange_records_never_appear_in_any_response(): void
    {
        $this->bootInvestigation();
        $seed = $this->seedInvestigationData();
        $headers = $this->bearer($this->investigationToken());

        $guestOrder = $seed['guestOrder'];
        $needles = [(string) $guestOrder->uuid, 'guest_exchange.created', 'GuestExchange', 'evt-guest', 'guest journal'];

        foreach ($this->listPaths() as $path) {
            $body = $this->getJson($this->base() . $path . '?limit=200', $headers)->assertOk()->getContent();
            foreach ($needles as $needle) {
                $this->assertStringNotContainsString($needle, $body, "{$path} leaked {$needle}");
            }
        }

        $this->assertStringNotContainsString(self::PII_MARKER, $this->getJson($this->base() . 'ledger/journals', $headers)->getContent());
    }

    public function test_financial_tables_are_unchanged_after_a_full_sweep(): void
    {
        $this->bootInvestigation();
        $seed = $this->seedInvestigationData();
        $headers = $this->bearer($this->investigationToken());

        $before = $this->snapshot();
        foreach (self::FINANCIAL_TABLES as $table) {
            $this->assertGreaterThan(0, $before[$table][0], "{$table} must be seeded for the check to mean anything");
        }

        $this->sweep($headers, $seed);
        $this->sweep($headers, $seed);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_rate_limiting_returns_429_and_is_audited(): void
    {
        $this->bootInvestigation();
        config(['fintech.investigation.rate_limit_per_minute' => 3]);
        $headers = $this->bearer($this->investigationToken());

        for ($i = 0; $i < 3; $i++) {
            $this->getJson($this->base() . 'permission-changes', $headers)->assertOk();
        }
        $this->getJson($this->base() . 'permission-changes', $headers)->assertStatus(429)->assertHeader('Retry-After');

        $this->assertSame(1, DB::table('investigation_api_requests')->where('response_status', 429)->count());
    }

    public function test_rate_limit_is_per_token(): void
    {
        $this->bootInvestigation();
        config(['fintech.investigation.rate_limit_per_minute' => 2]);
        $first = $this->bearer($this->investigationToken());
        $second = $this->bearer($this->investigationToken());

        $this->getJson($this->base() . 'permission-changes', $first)->assertOk();
        $this->getJson($this->base() . 'permission-changes', $first)->assertOk();
        $this->getJson($this->base() . 'permission-changes', $first)->assertStatus(429);
        $this->getJson($this->base() . 'permission-changes', $second)->assertOk();
    }
}
