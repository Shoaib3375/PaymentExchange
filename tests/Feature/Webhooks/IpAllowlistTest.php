<?php

namespace Tests\Feature\Webhooks;

use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M06 Section C — IpAllowlistTest
 *
 * Asserts that:
 *   - A request from a blocked IP returns 403 when the allowlist is configured.
 *   - A request from an allowed IP passes through.
 *   - When no allowlist is configured (empty), all IPs are allowed.
 *
 * Uses the Tatum webhook endpoint which now has 'webhook.ip_allowlist:tatum' middleware.
 *
 */
#[Group('m06')]
#[Group('webhooks')]
class IpAllowlistTest extends TestCase
{
    private const WEBHOOK_URL = '/api/v1/webhooks/tatum/eth';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['tatum.webhook_secret' => '']);
        // Disable timestamp protection to isolate IP test
        config(['fintech.webhooks.replay_protection_enabled' => false]);
    }

    public function test_blocked_ip_returns_403_when_allowlist_configured(): void
    {
        // Configure an allowlist that does NOT include 127.0.0.1 (Laravel test default)
        config(['webhook_security.providers.tatum.allowed_ips' => ['203.0.113.1', '203.0.113.2']]);

        $response = $this->postJson(self::WEBHOOK_URL, ['test' => true]);

        $response->assertStatus(403)
            ->assertJson(['error' => 'ip_not_allowed']);
    }

    public function test_allowed_ip_passes_through(): void
    {
        // 127.0.0.1 is the default test client IP in Laravel's test HTTP client
        config(['webhook_security.providers.tatum.allowed_ips' => ['127.0.0.1']]);

        $response = $this->postJson(self::WEBHOOK_URL, ['test' => true]);

        // Should NOT be 403
        $this->assertNotSame(403, $response->getStatusCode(), 'Allowed IP should not be rejected');
    }

    public function test_all_ips_allowed_when_no_allowlist_configured(): void
    {
        // Clear any allowlist configuration
        config(['webhook_security.providers.tatum.allowed_ips' => []]);
        config(['providers.ip_allowlist.providers.tatum' => null]);

        $response = $this->postJson(self::WEBHOOK_URL, ['test' => true]);

        // Should NOT be 403 (empty list = feature disabled)
        $this->assertNotSame(403, $response->getStatusCode(), 'Empty allowlist should allow all IPs');
    }

    public function test_cidr_range_allows_matching_ip(): void
    {
        // 127.0.0.0/8 covers 127.0.0.1
        config(['webhook_security.providers.tatum.allowed_ips' => ['127.0.0.0/8']]);

        $response = $this->postJson(self::WEBHOOK_URL, ['test' => true]);

        $this->assertNotSame(403, $response->getStatusCode(), 'IP within CIDR range should be allowed');
    }
}
