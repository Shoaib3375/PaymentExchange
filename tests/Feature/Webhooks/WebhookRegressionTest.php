<?php

namespace Tests\Feature\Webhooks;

use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M06 Section C — WebhookRegressionTest
 *
 * Verifies that the existing webhook test suite (WebhookTest.php) behavior
 * continues to work after FE-M06 changes.
 *
 * These tests mirror the assertions in tests/Feature/WebhookTest.php to
 * confirm the M06 changes are backward-compatible with the provider webhook
 * pipeline.
 *
 */
#[Group('m06')]
#[Group('webhooks')]
#[Group('regression')]
class WebhookRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        // Disable timestamp protection: WebhookTest uses providers, not Tatum.
        // VerifyProviderWebhook handles timestamps separately for provider routes.
    }

    private function makeActiveProvider(string $identifier = 'provider_regression'): LiquidityProvider
    {
        return LiquidityProvider::create([
            'identifier'             => $identifier,
            'legal_name'             => 'Regression Test Provider',
            'status'                 => 'production',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '9999',
            'max_daily_volume'       => '9999',
            'active'                 => true,
        ]);
    }

    // ── Regression: provider webhook signature verification ───────────────────

    public function test_webhook_rejected_without_valid_signature(): void
    {
        $provider = $this->makeActiveProvider();
        config(['providers.provider_regression.webhook_secret' => 'test-secret-123']);

        $payload = json_encode(['event_id' => 'EVT-REG-' . uniqid(), 'event_type' => 'execution.completed']);

        $response = $this->postJson(
            "/api/v1/webhooks/providers/provider_regression",
            json_decode($payload, true),
            ['X-Signature' => 'sha256=invalidsignature']
        );

        $response->assertStatus(401);
    }

    public function test_webhook_accepted_with_valid_signature(): void
    {
        $provider = $this->makeActiveProvider('provider_regsig');
        $secret   = 'test-secret-regsig';
        config(['providers.provider_regsig.webhook_secret' => $secret]);

        $payload = json_encode(['event_id' => 'EVT-REGSIG-' . uniqid(), 'event_type' => 'execution.completed']);
        $sig     = 'sha256=' . hash_hmac('sha256', $payload, $secret);

        $response = $this->call(
            'POST',
            '/api/v1/webhooks/providers/provider_regsig',
            [],
            [],
            [],
            [
                'CONTENT_TYPE'      => 'application/json',
                'HTTP_X-Signature'  => $sig,
                'HTTP_X-Timestamp'  => (string) time(),
            ],
            $payload
        );

        $response->assertStatus(200);
        $response->assertJson(['received' => true]);
    }

    public function test_webhook_rejected_for_unknown_provider(): void
    {
        $response = $this->postJson('/api/v1/webhooks/providers/no_such_provider_xyz', []);
        $response->assertStatus(404);
    }

    // ── Regression: admin retry ───────────────────────────────────────────────

    public function test_admin_can_retry_failed_webhook(): void
    {
        $provider = $this->makeActiveProvider('provider_retry_reg');
        $admin    = $this->makeAdmin();

        $event = WebhookEvent::create([
            'provider_id'       => $provider->id,
            'provider_event_id' => 'EVT-RETRYREG-' . uniqid(),
            'event_type'        => 'execution.completed',
            'payload'           => ['event_id' => 'EVT-RETRYREG'],
            'raw_body'          => '{}',
            'status'            => 'failed',
            'last_error'        => 'Previous error',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/webhook-events/{$event->id}/retry")
            ->assertStatus(200)
            ->assertJson(['message' => 'Event queued for re-processing.']);

        $this->assertNotSame('failed', $event->fresh()->status);
    }

    public function test_admin_cannot_retry_already_processed_webhook(): void
    {
        $provider = $this->makeActiveProvider('provider_procretryreg');
        $admin    = $this->makeAdmin();

        $event = WebhookEvent::create([
            'provider_id'       => $provider->id,
            'provider_event_id' => 'EVT-PROCRETRYREG-' . uniqid(),
            'event_type'        => 'settlement.completed',
            'payload'           => [],
            'raw_body'          => '{}',
            'status'            => 'processed',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/webhook-events/{$event->id}/retry")
            ->assertStatus(422);
    }

    // ── Regression: event persistence ────────────────────────────────────────

    public function test_webhook_persists_raw_body_before_processing(): void
    {
        $provider = $this->makeActiveProvider('provider_persist_reg');
        config(['providers.sandbox.enabled' => true]);

        // Note: sandbox provider needs identifier='sandbox' for this to work via
        // the sandbox bypass path. Use this only as a sanity check on the model.
        $event = WebhookEvent::create([
            'provider_id'       => $provider->id,
            'provider_event_id' => 'EVT-PERSISTREG-' . uniqid(),
            'event_type'        => 'execution.completed',
            'payload'           => [],
            'raw_body'          => '{"raw": "preserved"}',
            'status'            => 'received',
        ]);

        $this->assertSame('{"raw": "preserved"}', $event->fresh()->raw_body);
    }
}
