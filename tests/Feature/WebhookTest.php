<?php

namespace Tests\Feature;

use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\ProviderExecution;
use App\Models\WebhookEvent;
use App\Services\FeeCalculator;
use App\Services\OrderService;
use App\Services\QuoteService;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    private function makeActiveProvider(): LiquidityProvider
    {
        return LiquidityProvider::create([
            'identifier'             => 'provider_test',
            'legal_name'             => 'Test Provider',
            'status'                 => 'production',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '9999',
            'max_daily_volume'       => '9999',
            'active'                 => true,
        ]);
    }

    private function webhookPayload(array $overrides = []): array
    {
        return array_merge([
            'event_id'   => 'EVT-' . uniqid(),
            'event_type' => 'execution.completed',
            'execution_id' => 'EXEC-' . uniqid(),
        ], $overrides);
    }

    private function signPayload(string $body, string $secret): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }

    // ── Signature verification ────────────────────────────────────────────────

    public function test_webhook_rejected_without_valid_signature(): void
    {
        $provider = $this->makeActiveProvider();

        // Configure a secret in config
        config(['providers.provider_test.webhook_secret' => 'test-secret-123']);

        $payload = json_encode($this->webhookPayload());

        $response = $this->postJson(
            "/api/v1/webhooks/providers/provider_test",
            json_decode($payload, true),
            ['X-Signature' => 'sha256=invalidsignature']
        );

        $response->assertStatus(401);
    }

    public function test_webhook_accepted_with_valid_signature(): void
    {
        $provider = $this->makeActiveProvider();
        $secret   = 'test-secret-abc';
        config(['providers.provider_test.webhook_secret' => $secret]);

        $payload = json_encode($this->webhookPayload());
        $sig     = $this->signPayload($payload, $secret);

        $response = $this->call(
            'POST',
            '/api/v1/webhooks/providers/provider_test',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X-Signature' => $sig, 'HTTP_X-Timestamp' => (string) time()],
            $payload
        );

        $response->assertStatus(200);
        $response->assertJson(['received' => true]);
    }

    public function test_webhook_rejected_for_unknown_provider(): void
    {
        $response = $this->postJson('/api/v1/webhooks/providers/no_such_provider', []);
        $response->assertStatus(404);
    }

    // ── Idempotency ───────────────────────────────────────────────────────────

    public function test_duplicate_webhook_returns_200_without_creating_second_record(): void
    {
        $provider = $this->makeActiveProvider();
        config(['providers.sandbox.enabled' => true]);

        // Use sandbox (no secret needed)
        $provider->update(['identifier' => 'sandbox']);

        $eventId = 'EVT-UNIQUE-' . uniqid();
        $payload = json_encode(['event_id' => $eventId, 'event_type' => 'execution.completed']);

        // First request
        $this->call('POST', '/api/v1/webhooks/providers/sandbox', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $payload);

        // Second identical request
        $response = $this->call('POST', '/api/v1/webhooks/providers/sandbox', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $payload);

        $response->assertStatus(200);
        $response->assertJson(['duplicate' => true]);

        // Only one DB record
        $this->assertSame(1, WebhookEvent::where('provider_event_id', $eventId)->count());
    }

    // ── Event persistence ─────────────────────────────────────────────────────

    public function test_webhook_persists_raw_body_before_processing(): void
    {
        $provider = $this->makeActiveProvider();
        $provider->update(['identifier' => 'sandbox']);
        config(['providers.sandbox.enabled' => true]);

        $payload = json_encode(['event_id' => 'EVT-PERSIST-' . uniqid(), 'event_type' => 'execution.completed']);

        $this->call('POST', '/api/v1/webhooks/providers/sandbox', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $payload);

        $event = WebhookEvent::latest()->first();
        $this->assertNotNull($event);
        $this->assertSame($payload, $event->raw_body);
    }

    // ── Admin retry ───────────────────────────────────────────────────────────

    public function test_admin_can_retry_failed_webhook(): void
    {
        $provider = $this->makeActiveProvider();
        $admin    = $this->makeAdmin();

        $event = WebhookEvent::create([
            'provider_id'       => $provider->id,
            'provider_event_id' => 'EVT-FAIL-001',
            'event_type'        => 'execution.completed',
            'payload'           => ['event_id' => 'EVT-FAIL-001'],
            'raw_body'          => '{}',
            'status'            => 'failed',
            'last_error'        => 'Previous error',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/webhook-events/{$event->id}/retry")
            ->assertStatus(200)
            ->assertJson(['message' => 'Event queued for re-processing.']);

        // Status should no longer be 'failed' after retry
        $this->assertNotSame('failed', $event->fresh()->status);
    }

    public function test_admin_cannot_retry_already_processed_webhook(): void
    {
        $provider = $this->makeActiveProvider();
        $admin    = $this->makeAdmin();

        $event = WebhookEvent::create([
            'provider_id'       => $provider->id,
            'provider_event_id' => 'EVT-PROCESSED-001',
            'event_type'        => 'settlement.completed',
            'payload'           => [],
            'raw_body'          => '{}',
            'status'            => 'processed',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/webhook-events/{$event->id}/retry")
            ->assertStatus(422);
    }
}
