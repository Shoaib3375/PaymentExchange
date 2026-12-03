<?php

declare(strict_types=1);

namespace Tests\Feature\Investigation;

use App\Models\User;
use Database\Seeders\InvestigationServiceAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** FE-M11.1: service identity seeder and token commands. */
class InvestigationCommandsTest extends TestCase
{
    use InvestigationFixtures;
    use RefreshDatabase;

    private function serviceUser(): User
    {
        return User::query()->where('email', config('fintech.investigation.service_email'))->firstOrFail();
    }

    public function test_seeder_creates_least_privilege_user_and_is_idempotent(): void
    {
        $this->bootInvestigation();

        $this->seed(InvestigationServiceAccountSeeder::class);
        $this->seed(InvestigationServiceAccountSeeder::class);

        $this->assertSame(1, User::query()->where('email', config('fintech.investigation.service_email'))->count());
        $user = $this->serviceUser();
        $this->assertFalse((bool) $user->is_admin);
        $this->assertSame(['service_account'], $user->getRoleNames()->all());
        $this->assertCount(0, $user->getDirectPermissions());
        $this->assertEqualsCanonicalizing(['view-ledger', 'view-wallet'], $user->getAllPermissions()->pluck('name')->all());
    }

    public function test_issue_token_mints_one_read_only_expiring_token(): void
    {
        $this->bootInvestigation();

        $this->artisan('fintech:investigation-issue-token', ['--expires-days' => 10])
            ->expectsOutputToContain('Token: ')
            ->assertExitCode(0);

        $tokens = $this->serviceUser()->tokens;
        $this->assertCount(1, $tokens);
        $this->assertSame(['service:investigation:read'], $tokens->first()->abilities);
        $this->assertNotNull($tokens->first()->expires_at);
        $this->assertEqualsWithDelta(10, now()->diffInDays($tokens->first()->expires_at, false), 1);
    }

    public function test_issued_token_works_against_the_api(): void
    {
        $this->bootInvestigation();
        Artisan::call('fintech:investigation-issue-token');
        preg_match('/Token: (\S+)/', Artisan::output(), $m);

        $this->getJson($this->base() . 'permission-changes', $this->bearer($m[1]))->assertOk();
    }

    public function test_default_expiry_comes_from_configuration(): void
    {
        $this->bootInvestigation();
        config(['fintech.investigation.token_ttl_days' => 7]);

        Artisan::call('fintech:investigation-issue-token');

        $this->assertEqualsWithDelta(7, now()->diffInDays($this->serviceUser()->tokens->first()->expires_at, false), 1);
    }

    public function test_expiry_outside_bounds_is_refused(): void
    {
        $this->bootInvestigation();

        $this->artisan('fintech:investigation-issue-token', ['--expires-days' => 0])->assertExitCode(1);
        $this->artisan('fintech:investigation-issue-token', ['--expires-days' => 4000])->assertExitCode(1);
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_rotate_revokes_earlier_tokens(): void
    {
        $this->bootInvestigation();
        Artisan::call('fintech:investigation-issue-token');
        $firstId = $this->serviceUser()->tokens->first()->id;

        Artisan::call('fintech:investigation-issue-token', ['--rotate' => true]);

        $tokens = $this->serviceUser()->tokens()->get();
        $this->assertCount(1, $tokens);
        $this->assertNotSame($firstId, $tokens->first()->id);
    }

    public function test_revoke_command_removes_all_or_one_token(): void
    {
        $this->bootInvestigation();
        Artisan::call('fintech:investigation-issue-token');
        Artisan::call('fintech:investigation-issue-token');
        $ids = $this->serviceUser()->tokens()->pluck('id')->all();

        Artisan::call('fintech:investigation-revoke-tokens', ['--token-id' => $ids[0]]);
        $this->assertCount(1, $this->serviceUser()->tokens()->get());

        Artisan::call('fintech:investigation-revoke-tokens');
        $this->assertCount(0, $this->serviceUser()->tokens()->get());
    }

    public function test_command_refuses_a_service_user_that_gained_privileges(): void
    {
        $this->bootInvestigation();
        Artisan::call('fintech:investigation-issue-token');
        $this->serviceUser()->assignRole('auditor');

        $this->artisan('fintech:investigation-issue-token')->assertExitCode(1);
    }

    public function test_command_requires_the_service_account_role(): void
    {
        config(['fintech.investigation.enabled' => true]);

        $this->artisan('fintech:investigation-issue-token')->assertExitCode(1);
    }

    public function test_token_is_never_written_to_the_log(): void
    {
        $this->bootInvestigation();
        Log::spy();

        Artisan::call('fintech:investigation-issue-token');
        preg_match('/Token: (\S+)/', Artisan::output(), $m);

        Log::shouldNotHaveReceived('info', [\Mockery::on(fn ($msg) => str_contains((string) $msg, $m[1]))]);
        $this->assertNotEmpty($m[1]);
    }

    public function test_service_account_holds_no_write_permission(): void
    {
        $this->bootInvestigation();
        $user = \App\Domain\Investigation\InvestigationServiceIdentity::ensure();

        $names = $user->getAllPermissions()->pluck('name')->all();

        $this->assertNotEmpty($names);
        foreach ($names as $name) {
            $this->assertMatchesRegularExpression('/^view-/', $name, "service account holds non-read permission {$name}");
        }
        foreach (['approve-withdrawal', 'adjust-wallet-balance', 'emergency-override', 'manage-roles'] as $forbidden) {
            $this->assertFalse($user->can($forbidden));
        }
    }
}
