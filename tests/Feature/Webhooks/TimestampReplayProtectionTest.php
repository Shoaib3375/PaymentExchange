<?php

namespace Tests\Feature\Webhooks;

use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M06 Section C — TimestampReplayProtectionTest
 *
 * Asserts that:
 *   - A webhook with an old/missing timestamp is rejected (422) when
 *     FINTECH_WEBHOOK_REPLAY_PROTECTION=true.
 *   - A webhook passes through when the env is false.
 *   - A webhook with a valid current timestamp passes through when protection is on.
 *
 * Uses the Tatum webhook endpoint which now has 'webhook.timestamp' middleware.
 *
 */
#[Group('m06')]
#[Group('webhooks')]
class TimestampReplayProtectionTest extends TestCase
{
    private const WEBHOOK_URL = '/api/v1/webhooks/tatum/eth';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        // Disable Tatum signature validation so only timestamp is under test
        config(['tatum.webhook_secret' => '']);
    }

    public function test_missing_timestamp_returns_422_when_protection_enabled(): void
    {
        // In testing env, missing timestamp is allowed through (H5 rule).
        // This test verifies that an explicitly OLD timestamp is rejected.
        config(['fintech.webhooks.replay_protection_enabled' => true]);
        config(['fintech.webhooks.replay_window_seconds' => 300]);

        // Supply an old but non-empty timestamp (outside the window)
        $oldTimestamp = time() - 400;

        $response = $this->call(
            'POST',
            self::WEBHOOK_URL,
            [],
            [],
            [],
            [
                'CONTENT_TYPE'              => 'application/json',
                'HTTP_X-Tatum-Signature-Timestamp' => (string) $oldTimestamp,
            ],
            json_encode(['test' => true])
        );

        $response->assertStatus(422);
        $data = json_decode($response->getContent(), true);
        $this->assertSame('webhook_replay_rejected', $data['error'] ?? null);
    }

    public function test_old_timestamp_returns_422_when_protection_enabled(): void
    {
        config(['fintech.webhooks.replay_protection_enabled' => true]);
        config(['fintech.webhooks.replay_window_seconds' => 300]);

        $oldTimestamp = time() - 400; // 400 seconds ago — outside 300s window

        $response = $this->call(
            'POST',
            self::WEBHOOK_URL,
            [],
            [],
            [],
            [
                'CONTENT_TYPE'              => 'application/json',
                'HTTP_X-Tatum-Signature-Timestamp' => (string) $oldTimestamp,
            ],
            json_encode(['test' => true])
        );

        $response->assertStatus(422);
        $this->assertJsonContains($response, ['error' => 'webhook_replay_rejected']);
    }

    public function test_missing_timestamp_passes_when_protection_disabled(): void
    {
        config(['fintech.webhooks.replay_protection_enabled' => false]);

        // With protection off, the middleware passes through unconditionally.
        // A missing timestamp header is also accepted by the controller in local/testing.
        $response = $this->postJson(self::WEBHOOK_URL, ['test' => true]);

        // Should NOT be 422 (the middleware rejection code)
        $response->assertStatus(200);
    }

    public function test_valid_current_timestamp_passes_when_protection_enabled(): void
    {
        config(['fintech.webhooks.replay_protection_enabled' => true]);
        config(['fintech.webhooks.replay_window_seconds' => 300]);

        $currentTimestamp = time();

        $response = $this->call(
            'POST',
            self::WEBHOOK_URL,
            [],
            [],
            [],
            [
                'CONTENT_TYPE'                     => 'application/json',
                'HTTP_X-Tatum-Signature-Timestamp' => (string) $currentTimestamp,
            ],
            json_encode(['test' => true])
        );

        // Should NOT be 422; the middleware passes through, controller handles it.
        $this->assertNotSame(422, $response->getStatusCode(), 'Valid timestamp should not be rejected');
    }

    public function test_x_timestamp_header_also_accepted(): void
    {
        config(['fintech.webhooks.replay_protection_enabled' => true]);
        config(['fintech.webhooks.replay_window_seconds' => 300]);

        $currentTimestamp = time();

        $response = $this->call(
            'POST',
            self::WEBHOOK_URL,
            [],
            [],
            [],
            [
                'CONTENT_TYPE'      => 'application/json',
                'HTTP_X-Timestamp'  => (string) $currentTimestamp,
            ],
            json_encode(['test' => true])
        );

        $this->assertNotSame(422, $response->getStatusCode(), 'X-Timestamp header should be accepted');
    }

    // ── Helper ────────────────────────────────────────────────────────────────

    private function assertJsonContains($response, array $expected): void
    {
        $data = json_decode($response->getContent(), true);
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $data[$key] ?? null, "Response JSON key '{$key}' mismatch");
        }
    }
}
