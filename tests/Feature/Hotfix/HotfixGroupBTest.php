<?php

namespace Tests\Feature\Hotfix;

use App\Http\Middleware\VerifyProviderWebhook;
use App\Models\LiquidityProvider;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tests\TestCase;

/**
 * FE-M00.1 group B: H3 (signature prefix), H5 (unsigned webhooks outside local/testing).
 * H6 is an owner action and has no code change.
 */
class HotfixGroupBTest extends TestCase
{
    private function makeProvider(string $identifier): LiquidityProvider
    {
        return LiquidityProvider::create([
            'identifier'             => $identifier,
            'legal_name'             => 'Hotfix ' . $identifier,
            'status'                 => 'production',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '9999',
            'max_daily_volume'       => '9999',
            'active'                 => true,
        ]);
    }

    private function run_middleware(string $identifier, string $body, array $headers): int
    {
        $request = Request::create('/api/v1/webhooks/providers/' . $identifier, 'POST', [], [], [], [], $body);
        foreach ($headers as $k => $v) {
            $request->headers->set($k, $v);
        }
        $route = new Route('POST', 'api/v1/webhooks/providers/{provider}', fn () => null);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);

        $response = (new VerifyProviderWebhook())->handle($request, fn () => response()->json(['ok' => true]));

        return $response->getStatusCode();
    }

    // ── H3 (AT-H3-01) ─────────────────────────────────────────────────────────

    public function test_h3_valid_signatures_accepted_including_leading_prefix_charset(): void
    {
        $this->makeProvider('hotfix_prov');
        config(['providers.hotfix_prov.webhook_secret' => 'unit-test-secret']);

        $seenLeading = [];
        for ($i = 0; $i < 400; $i++) {
            $body = json_encode(['n' => $i]);
            $sig  = hash_hmac('sha256', $body, 'unit-test-secret');
            $seenLeading[$sig[0]] = true;
            $ts   = (string) time();

            foreach ([$sig, 'sha256=' . $sig, 'sha256=' . strtoupper($sig)] as $header) {
                $this->assertSame(200, $this->run_middleware('hotfix_prov', $body, [
                    'X-Signature' => $header, 'X-Timestamp' => $ts,
                ]), "valid signature rejected for digest starting with {$sig[0]}");
            }
        }
        // The old ltrim character set (s,h,a,2,5,6,=): digests starting with a, 2, 5, 6 must be covered.
        foreach (['a', '2', '5', '6'] as $c) {
            $this->assertArrayHasKey($c, $seenLeading, "no sample digest started with {$c}");
        }
    }

    public function test_h3_altered_or_wrong_signatures_rejected(): void
    {
        $this->makeProvider('hotfix_prov');
        config(['providers.hotfix_prov.webhook_secret' => 'unit-test-secret']);
        $body = '{"a":1}';
        $sig  = hash_hmac('sha256', $body, 'unit-test-secret');
        $ts   = (string) time();

        $altered = ($sig[0] === '0' ? '1' : '0') . substr($sig, 1);
        foreach ([$altered, 'sha256=' . $altered, 'sha256=sha256=' . $sig, 'sha' . $sig, substr($sig, 1), ''] as $header) {
            $this->assertSame(401, $this->run_middleware('hotfix_prov', $body, [
                'X-Signature' => $header, 'X-Timestamp' => $ts,
            ]));
        }
    }

    // ── H5 (AT-H5-01) ─────────────────────────────────────────────────────────

    public static function environments(): array
    {
        return [
            'local'      => ['local', true],
            'testing'    => ['testing', true],
            'staging'    => ['staging', false],
            'production' => ['production', false],
            'qa'         => ['qa', false],
            'Local-case' => ['Local2', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('environments')]
    public function test_h5_tatum_unsigned_accepted_only_in_local_or_testing(string $env, bool $accepted): void
    {
        $this->app['env'] = $env;
        config(['tatum.webhook_secret' => '']);

        $response = $this->postJson('/api/v1/webhooks/tatum/trc20', ['test' => true]);

        if ($accepted) {
            $response->assertStatus(200);
        } else {
            $response->assertStatus(401);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('environments')]
    public function test_h5_sandbox_provider_unsigned_accepted_only_in_local_or_testing(string $env, bool $accepted): void
    {
        $this->makeProvider('sandbox');
        $this->app['env'] = $env;
        config(['providers.sandbox.enabled' => true, 'providers.sandbox.webhook_secret' => '']);

        $status = $this->run_middleware('sandbox', '{"a":1}', []);

        $this->assertSame($accepted ? 200 : 401, $status);
    }

    public function test_h5_non_sandbox_provider_without_secret_is_rejected_everywhere(): void
    {
        $this->makeProvider('hotfix_prov');
        config(['providers.hotfix_prov.webhook_secret' => '']);

        foreach (['local', 'testing', 'production'] as $env) {
            $this->app['env'] = $env;
            $this->assertSame(401, $this->run_middleware('hotfix_prov', '{"a":1}', []));
        }
    }
}
