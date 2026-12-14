<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\Compliance\ScreeningDecision;
use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Domain\Monitoring\Screening\ScreeningResult;
use App\Domain\Monitoring\Screening\ScreeningSubject;
use App\Domain\PrivateSend\PrivateSendComplianceGate;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\FakesScreening;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class ComplianceGateTest extends TestCase
{
    use FakesScreening;
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    private function decide(): ScreeningDecision
    {
        $gate = app(PrivateSendComplianceGate::class);

        return $gate->evaluate($gate->subjectFor('quote-uuid', str_repeat('a', 64), 'USDT', 'TRX', 'US'));
    }

    public function test_null_driver_proceeds_only_in_mock_and_sandbox(): void
    {
        foreach (['mock', 'sandbox'] as $mode) {
            config(['private_send.mode' => $mode]);
            $this->fakeScreening('null', ScreeningResult::NOT_SCREENED);

            $d = $this->decide();

            $this->assertSame(ScreeningDecision::PROCEED, $d->outcome, $mode);
            $this->assertSame('null', $d->driver);
        }

        config(['private_send.mode' => 'live']);
        $this->fakeScreening('null', ScreeningResult::NOT_SCREENED);
        $this->assertSame(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $this->decide()->outcome);
    }

    public function test_the_real_null_binding_pauses_in_live_mode_and_in_an_unknown_mode_proceeds_like_mock(): void
    {
        config(['private_send.mode' => 'live']);
        $this->app->forgetInstance(SanctionsScreeningInterface::class);
        $this->assertSame(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $this->decide()->outcome);

        config(['private_send.mode' => 'garbage']);
        $this->assertSame(ScreeningDecision::PROCEED, $this->decide()->outcome);
    }

    public function test_clear_from_a_real_driver_proceeds_in_every_mode(): void
    {
        foreach (['mock', 'sandbox', 'live'] as $mode) {
            config(['private_send.mode' => $mode]);
            $this->fakeScreening('vendor_x', ScreeningResult::CLEAR);

            $d = $this->decide();

            $this->assertSame(ScreeningDecision::PROCEED, $d->outcome, $mode);
            $this->assertSame('vendor_x', $d->driver);
        }
    }

    public function test_a_real_driver_is_always_consulted_even_in_mock_mode(): void
    {
        config(['private_send.mode' => 'mock']);
        $this->fakeScreening('vendor_x', ScreeningResult::HIT);

        $this->assertSame(ScreeningDecision::PAUSE_SCREENING_HIT, $this->decide()->outcome);
    }

    public function test_every_non_clear_answer_pauses(): void
    {
        config(['private_send.mode' => 'live']);
        $cases = [
            [ScreeningResult::HIT, ScreeningDecision::PAUSE_SCREENING_HIT],
            [ScreeningResult::NOT_SCREENED, ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE],
            [ScreeningResult::ERROR, ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE],
            ['mystery', ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE],
            ['', ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE],
        ];
        foreach ($cases as [$status, $outcome]) {
            $this->fakeScreening('vendor_x', $status);
            $d = $this->decide();
            $this->assertSame($outcome, $d->outcome, "status {$status}");
            $this->assertTrue($d->isPause());
        }
    }

    public function test_an_exception_pauses_and_is_logged_without_its_message(): void
    {
        config(['private_send.mode' => 'live']);
        Log::spy();
        $this->fakeScreening('vendor_x', new \RuntimeException('vendor said address 0xSECRET failed'));

        $d = $this->decide();

        $this->assertSame(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $d->outcome);
        $this->assertSame('exception', $d->detail);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($m, $ctx) => $m === 'private_send.screening.unavailable' && ! str_contains(json_encode($ctx), '0xSECRET'))
            ->once();
    }

    public function test_a_slow_driver_pauses_as_a_timeout(): void
    {
        config(['private_send.mode' => 'live', 'private_send.compliance.timeout_ms' => 1]);
        $this->app->instance(SanctionsScreeningInterface::class, new class implements SanctionsScreeningInterface
        {
            public function screen(ScreeningSubject $subject): ScreeningResult
            {
                usleep(20_000);

                return new ScreeningResult(ScreeningResult::CLEAR, 'slow_vendor');
            }

            public function driver(): string
            {
                return 'slow_vendor';
            }
        });

        $d = $this->decide();

        $this->assertSame(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $d->outcome);
        $this->assertSame('timeout', $d->detail);
    }

    public function test_the_gate_is_required_even_when_the_shared_gate_would_not_be(): void
    {
        config(['fintech.compliance.fail_closed.enabled' => false, 'fintech.compliance.sanctions.required_products' => [], 'private_send.mode' => 'live']);
        $this->fakeScreening('vendor_x', ScreeningResult::HIT);

        $this->assertSame(ScreeningDecision::PAUSE_SCREENING_HIT, $this->decide()->outcome);
    }

    public function test_the_subject_carries_the_hash_and_codes_only(): void
    {
        $subject = app(PrivateSendComplianceGate::class)->subjectFor('q-1', str_repeat('b', 64), 'USDT', 'TRX', 'US');

        $this->assertSame(['subjectId', 'addressHash', 'assetCode', 'network', 'countryCode'], array_keys(get_object_vars($subject)));
        $this->assertSame(64, strlen((string) $subject->addressHash));
    }
}
