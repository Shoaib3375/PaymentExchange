<?php

declare(strict_types=1);

namespace Tests\Feature\Investigation;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * FE-M11.1: architecture guards. The investigation API is read-only by construction,
 * and its credential cannot be used anywhere else.
 */
class InvestigationArchitectureTest extends TestCase
{
    use InvestigationFixtures;
    use RefreshDatabase;

    private const PREFIX = 'api/internal/investigation/v1';

    /** @return list<\Illuminate\Routing\Route> */
    private function investigationRoutes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn ($route) => str_starts_with($route->uri(), self::PREFIX)
        ));
    }

    public function test_no_route_in_the_investigation_group_accepts_a_non_get_method(): void
    {
        $routes = $this->investigationRoutes();
        $this->assertGreaterThanOrEqual(24, count($routes));

        foreach ($routes as $route) {
            foreach ($route->methods() as $method) {
                $this->assertContains($method, ['GET', 'HEAD'], "{$route->uri()} accepts {$method}");
            }
        }
    }

    public function test_investigation_prefix_is_only_declared_in_routes_api(): void
    {
        $this->assertSame([], array_filter(
            glob(base_path('routes/*.php')),
            fn ($f) => basename($f) !== 'api.php' && str_contains((string) file_get_contents($f), 'internal/investigation')
        ));
    }

    public function test_new_routes_carry_the_full_middleware_stack_in_order(): void
    {
        $new = array_filter($this->investigationRoutes(), fn ($r) => str_starts_with((string) $r->getName(), 'investigation.'));
        $this->assertCount(24, $new);

        foreach ($new as $route) {
            $mw = $route->gatherMiddleware();
            $positions = array_map(fn ($m) => array_search($m, $mw, true), [
                'investigation.enabled', 'throttle:investigation', 'auth:sanctum',
                'abilities:service:investigation:read', 'investigation.identity',
            ]);

            $this->assertNotContains(false, $positions, "{$route->uri()} lacks a required middleware: " . implode(',', $mw));
            $sorted = $positions;
            sort($sorted);
            $this->assertSame($sorted, $positions, "{$route->uri()} has the middleware in the wrong order");
            $this->assertNotContains('auth.internal', $mw);
        }
    }

    public function test_every_route_under_the_prefix_requires_authentication(): void
    {
        foreach ($this->investigationRoutes() as $route) {
            $mw = $route->gatherMiddleware();
            $this->assertTrue(
                in_array('auth:sanctum', $mw, true) || in_array('auth.internal', $mw, true),
                "{$route->uri()} is not authenticated"
            );
        }
    }

    public function test_investigation_controllers_never_write(): void
    {
        $forbidden = '/(->insert\w*\(|->update\w*\(|->delete\(|->upsert\(|->truncate\(|->create\(|::create\(|->save\(|->forceFill\(|->increment\(|->decrement\(|->touch\(|DB::(statement|unprepared|insert|update|delete)\(|Model::|::unguard|->dispatch\(|dispatch\(|Event::|->sync\()/';

        $files = array_merge(
            glob(app_path('Http/Controllers/Api/Internal/Investigation/*.php')),
            glob(app_path('Http/Resources/Investigation/*.php')),
        );
        $this->assertGreaterThanOrEqual(25, count($files));

        foreach ($files as $file) {
            $this->assertSame(0, preg_match($forbidden, (string) file_get_contents($file), $m), basename($file) . ' contains a write call: ' . ($m[0] ?? ''));
        }
    }

    public function test_the_only_write_of_the_api_is_the_request_audit_row(): void
    {
        $writers = [];
        foreach (glob(app_path('Http/Middleware/Investigation/*.php')) as $file) {
            if (preg_match('/->insert\(|->update\(|->delete\(|DB::statement/', (string) file_get_contents($file))) {
                $writers[] = basename($file);
            }
        }

        $this->assertSame(['AuditInvestigationRequest.php'], $writers);
        $this->assertStringContainsString("investigation_api_requests", (string) file_get_contents(app_path('Http/Middleware/Investigation/AuditInvestigationRequest.php')));
    }

    public function test_investigation_controllers_do_not_reference_guest_or_financial_write_services(): void
    {
        foreach (glob(app_path('Http/Controllers/Api/Internal/Investigation/*.php')) as $file) {
            $src = (string) file_get_contents($file);
            $this->assertStringNotContainsString('App\Services', $src, basename($file));
            $this->assertStringNotContainsString('LedgerPostingService', $src, basename($file));
            $this->assertStringNotContainsString('GuestExchange', $src, basename($file));
        }
    }

    public function test_a_read_run_changes_no_financial_table(): void
    {
        $this->bootInvestigation();
        $this->seedInvestigationData();
        $h = $this->bearer($this->investigationToken());
        $tables = ['journal_entries', 'ledger_postings', 'ledger_accounts', 'wallets', 'wallet_transactions', 'wallet_holds', 'balance_holds', 'orders',
            'financial_workflows', 'workflow_steps', 'workflow_events', 'webhook_events', 'provider_responses', 'reconciliation_runs',
            'reconciliation_cases', 'financial_audit_entries', 'approval_requests', 'permission_changes', 'outbox_events', 'withdraw_requests',
            'deposit_requests', 'guest_exchanges'];

        $snapshot = fn () => array_map(fn ($t) => md5(json_encode(DB::table($t)->orderBy(DB::raw('1'))->get())), array_combine($tables, $tables));
        $before = $snapshot();

        foreach ($this->listPaths() as $path) {
            $id = $this->getJson($this->base() . $path, $h)->assertOk()->json('data.0.id');
            $this->getJson($this->base() . "{$path}/{$id}", $h)->assertOk();
        }

        $this->assertSame($before, $snapshot());
    }

    public function test_investigation_token_is_refused_on_every_route_outside_its_api(): void
    {
        $this->bootInvestigation();
        $h = $this->bearer($this->investigationToken());
        $checked = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/') || str_starts_with($uri, self::PREFIX)) {
                continue;
            }

            $path = '/' . preg_replace('/\{[^}]+\}/', '1', $uri);
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->json($method, $path, [], $h)->assertStatus(403)->assertJsonPath('code', 'INVESTIGATION_TOKEN_SCOPE_RESTRICTED');
                $checked++;
            }
        }

        $this->assertGreaterThan(100, $checked);
        $this->assertContains('POST', array_merge(...array_map(fn ($r) => $r->methods(), Route::getRoutes()->getRoutes())));
    }

    public function test_ordinary_user_tokens_are_not_affected_by_the_scope_guard(): void
    {
        $this->bootInvestigation();
        $user = \App\Models\User::factory()->create();
        $token = $user->createToken('web', ['*'])->plainTextToken;

        $this->getJson('/api/v1/status', $this->bearer($token))->assertOk();
    }
}
