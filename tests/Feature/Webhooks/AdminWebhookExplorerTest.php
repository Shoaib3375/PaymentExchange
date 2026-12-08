<?php

namespace Tests\Feature\Webhooks;

use App\Models\LiquidityProvider;
use App\Models\WebhookEvent;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M06 Section C — AdminWebhookExplorerTest
 *
 * Asserts that:
 *   - GET /api/v1/admin/webhook-explorer returns paginated results.
 *   - Filters by provider, status, date_from/date_to, event_type work.
 *   - Unauthenticated or non-admin requests are rejected.
 *
 */
#[Group('m06')]
#[Group('webhooks')]
class AdminWebhookExplorerTest extends TestCase
{
    private const EXPLORER_URL = '/api/v1/admin/webhook-explorer';

    private LiquidityProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = LiquidityProvider::firstOrCreate(
            ['identifier' => 'explorer_test_provider'],
            [
                'legal_name'             => 'Explorer Test Provider',
                'status'                 => 'production',
                'risk_rating'            => 'low',
                'max_unsettled_exposure' => '9999',
                'max_daily_volume'       => '9999',
                'active'                 => true,
                'circuit_open'           => false,
                'consecutive_failures'   => 0,
                'degraded'               => false,
            ]
        );
    }

    // ── Authentication / authorisation ────────────────────────────────────────

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson(self::EXPLORER_URL)
            ->assertStatus(401);
    }

    public function test_non_admin_user_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user, 'sanctum')
            ->getJson(self::EXPLORER_URL)
            ->assertStatus(403);
    }

    // ── Pagination ────────────────────────────────────────────────────────────

    public function test_returns_paginated_results(): void
    {
        $admin = $this->makeAdmin();

        $this->createWebhookEvent(['event_type' => 'deposit.incoming']);
        $this->createWebhookEvent(['event_type' => 'deposit.incoming']);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson(self::EXPLORER_URL);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [['id', 'uuid', 'provider', 'event_type', 'processing_status']],
                'meta' => ['current_page', 'last_page', 'total', 'per_page'],
            ]);

        $this->assertSame(25, $response->json('meta.per_page'));
    }

    // ── Filters ───────────────────────────────────────────────────────────────

    public function test_filter_by_provider(): void
    {
        $admin = $this->makeAdmin();

        $this->createWebhookEvent(['event_type' => 'deposit.incoming']);
        $otherProvider = LiquidityProvider::firstOrCreate(
            ['identifier' => 'other_provider_x'],
            [
                'legal_name'             => 'Other Provider X',
                'status'                 => 'production',
                'risk_rating'            => 'low',
                'max_unsettled_exposure' => '9999',
                'max_daily_volume'       => '9999',
                'active'                 => true,
            ]
        );
        WebhookEvent::create([
            'provider_id'       => $otherProvider->id,
            'provider_event_id' => 'OTHER-EVT-' . uniqid(),
            'event_type'        => 'execution.completed',
            'payload'           => [],
            'raw_body'          => '{}',
            'status'            => 'received',
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson(self::EXPLORER_URL . '?provider=explorer_test_provider');

        $response->assertStatus(200);

        // All returned rows should have the filtered provider
        foreach ($response->json('data') as $row) {
            $this->assertSame('explorer_test_provider', $row['provider']);
        }
    }

    public function test_filter_by_processing_status(): void
    {
        $admin = $this->makeAdmin();

        $this->createWebhookEvent(['processing_status' => 'RECEIVED']);
        $this->createWebhookEvent(['processing_status' => 'FAILED']);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson(self::EXPLORER_URL . '?status=RECEIVED');

        $response->assertStatus(200);

        foreach ($response->json('data') as $row) {
            $this->assertSame('RECEIVED', $row['processing_status']);
        }
    }

    public function test_filter_by_event_type(): void
    {
        $admin = $this->makeAdmin();

        $this->createWebhookEvent(['event_type' => 'deposit.incoming']);
        $this->createWebhookEvent(['event_type' => 'execution.completed']);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson(self::EXPLORER_URL . '?event_type=deposit.incoming');

        $response->assertStatus(200);

        foreach ($response->json('data') as $row) {
            $this->assertSame('deposit.incoming', $row['event_type']);
        }
    }

    public function test_filter_by_date_from(): void
    {
        $admin = $this->makeAdmin();

        $event = $this->createWebhookEvent(['event_type' => 'deposit.incoming']);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson(self::EXPLORER_URL . '?date_from=' . now()->toDateString());

        $response->assertStatus(200);

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($event->id), 'Event created today should appear in date_from filter');
    }

    public function test_filter_by_date_to(): void
    {
        $admin = $this->makeAdmin();

        $event = $this->createWebhookEvent(['event_type' => 'deposit.incoming']);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson(self::EXPLORER_URL . '?date_to=' . now()->toDateString());

        $response->assertStatus(200);

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($event->id), 'Event created today should appear in date_to filter');
    }

    public function test_no_replay_endpoint_exists(): void
    {
        $admin = $this->makeAdmin();

        // The explorer is READ-ONLY — no POST/replay endpoint
        $response = $this->actingAs($admin, 'sanctum')
            ->postJson(self::EXPLORER_URL . '/1/replay', []);

        $response->assertStatus(404);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function createWebhookEvent(array $overrides = []): WebhookEvent
    {
        return WebhookEvent::create(array_merge([
            'provider_id'       => $this->provider->id,
            'provider_event_id' => 'EVT-EXPLORER-' . uniqid(),
            'event_type'        => 'deposit.incoming',
            'payload'           => [],
            'raw_body'          => '{}',
            'status'            => 'received',
            'processing_status' => 'RECEIVED',
        ], $overrides));
    }
}
