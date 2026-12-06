<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use App\Listeners\PermissionChangeListener;
use App\Models\PermissionChange;
use App\Models\User;
use App\Services\Governance\PermissionHistoryHealth;
use Database\Seeders\GovernanceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Events\RoleAttachedEvent;
use Tests\TestCase;

/**
 * Phase 1b D6a: loud failure modes for permission history.
 */
class PermissionHistoryHealthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(GovernanceSeeder::class);
        Cache::flush();
    }

    public function test_command_passes_when_wired(): void
    {
        $this->artisan('fintech:permission-history-check')->assertExitCode(0);
    }

    public function test_command_fails_when_flag_is_off(): void
    {
        config(['permission.events_enabled' => false]);

        $this->artisan('fintech:permission-history-check')
            ->expectsOutputToContain('events_flag_off')
            ->assertExitCode(1);
    }

    public function test_command_fails_when_the_listener_is_missing(): void
    {
        app('events')->forget(RoleAttachedEvent::class);

        $this->artisan('fintech:permission-history-check')
            ->expectsOutputToContain('listener_RoleAttachedEvent')
            ->assertExitCode(1);
    }

    public function test_command_fails_when_the_listener_is_registered_twice(): void
    {
        Event::listen(RoleAttachedEvent::class, PermissionChangeListener::class . '@handleRoleAttached');

        $problems = app(PermissionHistoryHealth::class)->problems();

        $this->assertArrayHasKey('listener_RoleAttachedEvent', $problems);
        $this->assertStringContainsString('2 times', $problems['listener_RoleAttachedEvent']);
    }

    public function test_self_test_passes_and_rolls_back(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        PermissionChange::query()->delete();

        $this->artisan('fintech:permission-history-check', ['--self-test' => true])
            ->expectsOutputToContain('self-test passed')
            ->assertExitCode(0);

        $this->assertSame(0, PermissionChange::query()->count(), 'self-test must roll back its history row');
        $this->assertCount(0, $user->fresh()->getDirectPermissions(), 'self-test must roll back its grant');
    }

    public function test_self_test_fails_when_flag_is_off(): void
    {
        User::factory()->create(['is_admin' => true]);
        config(['permission.events_enabled' => false]);

        $this->artisan('fintech:permission-history-check', ['--self-test' => true])
            ->expectsOutputToContain('self-test failed')
            ->assertExitCode(1);
    }

    public function test_boot_warning_is_critical_and_logged_once_when_enforced_and_broken(): void
    {
        config(['fintech.governance.enforce' => true, 'permission.events_enabled' => false]);
        Log::spy();

        $health = app(PermissionHistoryHealth::class);
        $this->assertTrue($health->warnIfBroken());
        $this->assertFalse($health->warnIfBroken(), 'second call in the same window is deduplicated');

        Log::shouldHaveReceived('critical')->once()->withArgs(
            fn (string $m, array $ctx) => $m === 'permission_history.broken' && in_array('events_flag_off', $ctx['problems'], true)
        );
    }

    public function test_no_warning_when_enforce_is_off_or_healthy(): void
    {
        Log::spy();
        $health = app(PermissionHistoryHealth::class);

        config(['fintech.governance.enforce' => false, 'permission.events_enabled' => false]);
        $this->assertFalse($health->warnIfBroken());

        config(['fintech.governance.enforce' => true, 'permission.events_enabled' => true]);
        $this->assertFalse($health->warnIfBroken());

        Log::shouldNotHaveReceived('critical');
    }
}
