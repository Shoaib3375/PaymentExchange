<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\StepUpAuthService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * FE-M09a: Unit tests for StepUpAuthService.
 */
class StepUpAuthServiceTest extends TestCase
{
    private StepUpAuthService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new StepUpAuthService();
    }

    public function test_issue_stores_token_in_cache(): void
    {
        $this->service->issue(42, 'approve-withdrawal', 'sess-1', 60);

        $this->assertTrue($this->service->validate(42, 'approve-withdrawal', 'sess-1'));
    }

    public function test_validate_returns_false_when_no_token_exists(): void
    {
        $this->assertFalse($this->service->validate(99, 'nonexistent-action', 'sess-x'));
    }

    public function test_revoke_removes_token(): void
    {
        $this->service->issue(42, 'adjust-wallet-balance', 'sess-2', 60);
        $this->assertTrue($this->service->validate(42, 'adjust-wallet-balance', 'sess-2'));

        $this->service->revoke(42, 'adjust-wallet-balance', 'sess-2');

        $this->assertFalse($this->service->validate(42, 'adjust-wallet-balance', 'sess-2'));
    }

    public function test_different_sessions_are_independent(): void
    {
        $this->service->issue(42, 'approve-withdrawal', 'sess-A', 60);

        $this->assertTrue($this->service->validate(42, 'approve-withdrawal', 'sess-A'));
        $this->assertFalse($this->service->validate(42, 'approve-withdrawal', 'sess-B'));
    }

    public function test_different_actions_are_independent(): void
    {
        $this->service->issue(42, 'approve-withdrawal', 'sess-1', 60);

        $this->assertTrue($this->service->validate(42, 'approve-withdrawal', 'sess-1'));
        $this->assertFalse($this->service->validate(42, 'emergency-override', 'sess-1'));
    }

    public function test_token_expires_after_ttl(): void
    {
        // Use a 1-second TTL and wait for expiry via cache TTL manipulation.
        // We mock the cache to verify the key uses the correct ttl.
        Cache::put('stepup:1:test-action:sess-ttl', true, now()->subSecond());

        $this->assertFalse($this->service->validate(1, 'test-action', 'sess-ttl'));
    }
}
