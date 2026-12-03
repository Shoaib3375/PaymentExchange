<?php

declare(strict_types=1);

namespace Tests\Feature\Investigation;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** FE-M11.1: authentication, ability, identity and feature-flag behaviour of the investigation API. */
class InvestigationApiAccessTest extends TestCase
{
    use InvestigationFixtures;
    use RefreshDatabase;

    private function url(): string
    {
        return $this->base() . 'permission-changes';
    }

    public function test_flag_defaults_to_false(): void
    {
        $this->assertFalse(config('fintech.investigation.enabled'));
    }

    public function test_returns_503_when_flag_is_off_even_with_a_valid_token(): void
    {
        $this->bootInvestigation(false);
        $token = $this->investigationToken();

        $this->getJson($this->url(), $this->bearer($token))
            ->assertStatus(503)
            ->assertJsonPath('code', 'INVESTIGATION_API_DISABLED');
    }

    public function test_unauthenticated_request_is_401(): void
    {
        $this->bootInvestigation();

        $this->getJson($this->url())->assertStatus(401);
    }

    public function test_valid_service_token_is_200(): void
    {
        $this->bootInvestigation();

        $this->getJson($this->url(), $this->bearer($this->investigationToken()))
            ->assertOk()
            ->assertJsonStructure(['data', 'meta' => ['schema_version', 'correlation_id', 'per_page', 'has_more', 'next_cursor']]);
    }

    public function test_normal_user_token_is_rejected(): void
    {
        $this->bootInvestigation();
        $user  = User::factory()->create();
        $token = $user->createToken('user', ['*'], now()->addDay())->plainTextToken;

        $this->getJson($this->url(), $this->bearer($token))->assertForbidden();
    }

    public function test_admin_token_without_the_ability_is_rejected(): void
    {
        $this->bootInvestigation();
        $admin = User::factory()->create(['is_admin' => true]);
        $admin->assignRole('super_admin');
        $token = $admin->createToken('admin', ['*'], now()->addDay())->plainTextToken;

        $this->getJson($this->url(), $this->bearer($token))->assertForbidden();
    }

    public function test_admin_token_with_the_ability_is_still_rejected(): void
    {
        $this->bootInvestigation();
        $admin = User::factory()->create(['is_admin' => true]);
        $admin->assignRole('super_admin');
        $token = $admin->createToken('admin', ['service:investigation:read'], now()->addDay())->plainTextToken;

        $this->getJson($this->url(), $this->bearer($token))
            ->assertForbidden()
            ->assertJsonPath('code', 'INVESTIGATION_IDENTITY');
    }

    public function test_service_account_token_with_extra_abilities_is_rejected(): void
    {
        $this->bootInvestigation();

        $this->getJson($this->url(), $this->bearer($this->investigationToken(['service:investigation:read', 'other'])))
            ->assertForbidden()->assertJsonPath('code', 'INVESTIGATION_TOKEN_SCOPE');
    }

    public function test_wildcard_token_is_rejected(): void
    {
        $this->bootInvestigation();

        $this->getJson($this->url(), $this->bearer($this->investigationToken(['*'])))->assertForbidden();
    }

    public function test_legacy_internal_ability_is_rejected(): void
    {
        $this->bootInvestigation();

        $this->getJson($this->url(), $this->bearer($this->investigationToken(['service:internal'])))->assertForbidden();
    }

    public function test_token_without_expiry_is_rejected(): void
    {
        $this->bootInvestigation();

        $this->getJson($this->url(), $this->bearer($this->investigationToken(null, null)))
            ->assertForbidden()->assertJsonPath('code', 'INVESTIGATION_TOKEN_EXPIRY');
    }

    public function test_expired_token_is_401(): void
    {
        $this->bootInvestigation();
        $token = $this->investigationToken(null, now()->subMinute());

        $this->getJson($this->url(), $this->bearer($token))->assertStatus(401);
    }

    public function test_stateful_session_cannot_reach_the_api(): void
    {
        $this->bootInvestigation();
        $admin = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($admin, ['service:investigation:read']);

        $this->getJson($this->url())->assertForbidden();
    }

    public function test_service_user_with_an_extra_role_is_rejected(): void
    {
        $this->bootInvestigation();
        $token = $this->investigationToken();
        User::query()->where('email', config('fintech.investigation.service_email'))->first()->assignRole('auditor');

        $this->getJson($this->url(), $this->bearer($token))->assertForbidden()->assertJsonPath('code', 'INVESTIGATION_IDENTITY');
    }

    public function test_revoked_token_is_401(): void
    {
        $this->bootInvestigation();
        $token = $this->investigationToken();
        User::query()->where('email', config('fintech.investigation.service_email'))->first()->tokens()->delete();

        $this->getJson($this->url(), $this->bearer($token))->assertStatus(401);
    }

    public function test_write_methods_are_not_routable(): void
    {
        $this->bootInvestigation();
        $headers = $this->bearer($this->investigationToken());

        foreach (['postJson', 'putJson', 'patchJson', 'deleteJson'] as $method) {
            $this->{$method}($this->url(), [], $headers)->assertStatus(405);
        }
    }

    public function test_unknown_query_parameter_is_422(): void
    {
        $this->bootInvestigation();

        $this->getJson($this->url() . '?bogus=1', $this->bearer($this->investigationToken()))->assertStatus(422);
    }

    public function test_limit_above_maximum_is_422(): void
    {
        $this->bootInvestigation();

        $this->getJson($this->url() . '?limit=100000', $this->bearer($this->investigationToken()))->assertStatus(422);
    }
}
