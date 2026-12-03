<?php

declare(strict_types=1);

namespace Tests\Unit\Governance;

use App\Services\StepUpAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * FE-M09: Unit tests for StepUpAuthService and step-up middleware passthrough.
 */
class StepUpAuthTest extends TestCase
{
    use RefreshDatabase;

    private StepUpAuthService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new StepUpAuthService();
        Cache::flush();
    }

    // ── Tests ─────────────────────────────────────────────────────────────────

    public function test_step_up_token_required_when_enabled(): void
    {
        config(['fintech.governance.step_up.enabled' => true]);

        // No token issued — validation with wrong token returns false.
        $result = $this->service->validate(1, 'approve-maker-checker', 'wrong-session-token');

        $this->assertFalse($result);
    }

    public function test_step_up_token_valid_when_issued(): void
    {
        $userId    = 42;
        $action    = 'approve-withdrawal';
        $sessionId = 'session-abc-123';

        $this->service->issue($userId, $action, $sessionId, 300);

        $this->assertTrue($this->service->validate($userId, $action, $sessionId));
    }

    public function test_step_up_token_expires(): void
    {
        $userId    = 1;
        $action    = 'test-action';
        $sessionId = 'sess-expire-test';

        // Insert a cache entry that is already expired (past TTL).
        Cache::put(
            "stepup:{$userId}:{$action}:{$sessionId}",
            true,
            now()->subSeconds(2),
        );

        $this->assertFalse($this->service->validate($userId, $action, $sessionId));
    }

    public function test_step_up_token_consumed_after_use(): void
    {
        $userId    = 7;
        $action    = 'emergency-override';
        $sessionId = 'sess-consume-test';

        $this->service->issue($userId, $action, $sessionId, 300);
        $this->assertTrue($this->service->validate($userId, $action, $sessionId));

        // Revoke (consume) the token.
        $this->service->revoke($userId, $action, $sessionId);

        $this->assertFalse($this->service->validate($userId, $action, $sessionId));
    }

    public function test_middleware_passthrough_when_disabled(): void
    {
        // Ensure step-up is disabled (the default).
        config(['fintech.governance.step_up.enabled' => false]);

        // The step-up middleware is a no-op when disabled.
        // Verify by hitting a route that has the stepup middleware applied.
        // We use a simple test: the middleware class itself returns $next($request) when disabled.
        $middleware = app(\App\Http\Middleware\StepUpAuthMiddleware::class);

        $request  = \Illuminate\Http\Request::create('/test', 'GET');
        $called   = false;
        $response = $middleware->handle($request, function ($req) use (&$called) {
            $called = true;
            return response()->json(['ok' => true]);
        }, 'some-action');

        $this->assertTrue($called, 'Next middleware was not called — passthrough failed');
        $this->assertSame(200, $response->getStatusCode());
    }
}
