<?php

declare(strict_types=1);

namespace Tests\Feature\GuestReview;

use App\Domain\GuestReview\GuestReviewBootGuard;
use App\Domain\GuestReview\GuestReviewReadiness;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('guest-manual-review-ops')]
class GuestReviewReadinessTest extends TestCase
{
    use GuestReviewOpsFixtures;

    private function statusOf(string $key): string
    {
        foreach ((new GuestReviewReadiness)->checks() as $c) {
            if ($c['key'] === $key) {
                return $c['status'];
            }
        }
        $this->fail("no readiness item {$key}");
    }

    /** Everything the owner and engineering could satisfy, in config and data. */
    private function makeEverythingReady(): void
    {
        foreach (['operations_reviewer' => 2, 'finance_approver' => 2, 'compliance_officer' => 1] as $role => $n) {
            for ($i = 0; $i < $n; $i++) {
                $this->staff($role);
            }
        }
        config([
            'fintech.guest.manual_review.readiness.notification_channel' => 'TEST-CHANNEL-REF',
            'fintech.guest.manual_review.readiness.tests_attestation' => 'TEST-ATTESTATION-REF',
            'fintech.guest.manual_review.readiness.refund_policy_ref' => 'TEST-POLICY-REF',
            'fintech.guest.manual_review.readiness.legal_review_ref' => 'TEST-LEGAL-REF',
        ]);
    }

    public function test_flag_off_by_default_readiness_exits_1_and_reports_the_flag_as_false(): void
    {
        $this->bootOps(enabled: false);

        $this->assertSame(1, Artisan::call('fintech:guest-manual-review-readiness'));
        $out = Artisan::output();
        $this->assertStringContainsString('flag', $out);
        $this->assertStringContainsString('GUEST_MANUAL_REVIEW_ENABLED is false', $out);
        $this->assertStringContainsString('NEEDS_OWNER', $out);
        $this->assertStringContainsString('Keep GUEST_MANUAL_REVIEW_ENABLED=false', $out);
        $this->assertFalse((bool) config('fintech.guest.manual_review.enabled'), 'the command never enables the flag');
    }

    public function test_owner_items_are_needs_owner_and_not_invented(): void
    {
        $this->bootOps(enabled: false);

        foreach (['notification_channel', 'tests_passed', 'refund_policy', 'legal_review'] as $k) {
            $this->assertSame('NEEDS_OWNER', $this->statusOf($k), $k);
        }
        // Staffing is the owner's: with no users it is NEEDS_OWNER, never PASS.
        $this->assertSame('NEEDS_OWNER', $this->statusOf('staffing_operations_reviewer'));
        $this->assertSame('PASS', $this->statusOf('roles'));
        $this->assertSame('PASS', $this->statusOf('sop'));
        $this->assertSame('PASS', $this->statusOf('sla'));
        $this->assertSame('PASS', $this->statusOf('audit_chain'));
        $this->assertSame('PASS', $this->statusOf('sod_strict'));
        $this->assertSame('PASS', $this->statusOf('schema'));
    }

    public function test_staffing_minimums_and_each_failing_item_is_reported(): void
    {
        $this->bootOps(enabled: false);
        $this->staff('operations_reviewer');
        $this->assertSame('NEEDS_OWNER', $this->statusOf('staffing_operations_reviewer'), '1 of 2');
        $this->staff('operations_reviewer');
        $this->assertSame('PASS', $this->statusOf('staffing_operations_reviewer'));

        config(['fintech.guest.manual_review.sod.strict' => false]);
        $this->assertSame('FAIL', $this->statusOf('sod_strict'));
        config(['fintech.guest.manual_review.sla.initial_review_minutes' => 0]);
        $this->assertSame('FAIL', $this->statusOf('sla'));

        DB::unprepared('ALTER TABLE guest_review_audit_entries DISABLE TRIGGER trg_grae_no_update');
        [, $case] = $this->newCase();
        DB::table('guest_review_audit_entries')->where('case_id', $case->id)->update(['reason_code' => 'TAMPERED']);
        $this->assertSame('FAIL', $this->statusOf('audit_chain'));
    }

    public function test_all_pass_exits_0_but_the_command_still_does_not_enable_the_flag(): void
    {
        $this->bootOps(enabled: false);
        $this->makeEverythingReady();

        $this->assertSame(0, Artisan::call('fintech:guest-manual-review-readiness'), Artisan::output());
        $this->assertTrue((new GuestReviewReadiness)->allPass());
        $this->assertFalse((bool) config('fintech.guest.manual_review.enabled'));
    }

    public function test_flag_on_with_open_items_is_a_fail_for_the_flag_item(): void
    {
        $this->bootOps(enabled: true);
        $this->assertSame('FAIL', $this->statusOf('flag'));
        $this->assertSame(1, Artisan::call('fintech:guest-manual-review-readiness'));

        $this->makeEverythingReady();
        $this->assertSame('PASS', $this->statusOf('flag'));
    }

    public function test_boot_guard_logs_critical_once_per_gap_set_and_never_blocks(): void
    {
        $this->bootOps(enabled: true);
        Cache::flush();
        Log::spy();

        $this->assertTrue(GuestReviewBootGuard::run(), 'first run logs');
        $this->assertFalse(GuestReviewBootGuard::run(), 'same gaps, same window: not logged again');
        Log::shouldHaveReceived('critical')->once();

        // The guard returns normally (it cannot block), and a new gap set logs again.
        config(['fintech.guest.manual_review.sod.strict' => false]);
        $this->assertTrue(GuestReviewBootGuard::run());
        Log::shouldHaveReceived('critical')->twice();
    }

    public function test_boot_guard_is_silent_when_the_flag_is_off_or_everything_is_ready(): void
    {
        $this->bootOps(enabled: false);
        Cache::flush();
        Log::spy();
        $this->assertFalse(GuestReviewBootGuard::run());

        config(['fintech.guest.manual_review.enabled' => true]);
        $this->makeEverythingReady();
        $this->assertFalse(GuestReviewBootGuard::run());
        Log::shouldNotHaveReceived('critical');
    }

    public function test_boot_guard_is_wired_into_the_app_provider_for_web_processes_only(): void
    {
        $src = (string) file_get_contents(base_path('app/Providers/AppServiceProvider.php'));
        $this->assertStringContainsString('GuestReviewBootGuard::run()', $src);
        $this->assertMatchesRegularExpression('/if \(! \$this->app->runningInConsole\(\)\) \{\s*\\\\App\\\\Domain\\\\GuestReview\\\\GuestReviewBootGuard::run\(\);/', $src);
    }

    public function test_flag_default_stays_false_in_config(): void
    {
        $this->assertStringContainsString("env('GUEST_MANUAL_REVIEW_ENABLED', false)", (string) file_get_contents(base_path('config/fintech.php')));
    }
}
