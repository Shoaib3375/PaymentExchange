<?php

declare(strict_types=1);

namespace Tests\Feature\Compliance;

use App\Domain\Compliance\ScreeningDecision;
use App\Domain\Compliance\ScreeningGate;
use App\Domain\Monitoring\Screening\NullSanctionsScreening;
use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Domain\Monitoring\Screening\ScreeningResult;
use App\Domain\Monitoring\Screening\ScreeningSubject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * Fail-closed gate decisions. No order, no database write: the gate only maps a driver answer to a decision.
 */
#[Group('screening-gate')]
class ScreeningGateTest extends TestCase
{
    private function subject(): ScreeningSubject
    {
        return new ScreeningSubject('order-uuid-1', 'hash', 'USDT', 'TRX', null);
    }

    private function gate(SanctionsScreeningInterface $driver): ScreeningGate
    {
        return new ScreeningGate($driver);
    }

    private function fake(callable $fn, string $driver = 'fake_vendor'): SanctionsScreeningInterface
    {
        return new class($fn, $driver) implements SanctionsScreeningInterface
        {
            public int $calls = 0;

            public function __construct(private $fn, private string $driver) {}

            public function screen(ScreeningSubject $subject): ScreeningResult
            {
                $this->calls++;

                return ($this->fn)($this->driver);
            }

            public function driver(): string
            {
                return $this->driver;
            }
        };
    }

    private function require(): void
    {
        config(['fintech.compliance.fail_closed.enabled' => true, 'fintech.compliance.sanctions.required_products' => ['guest_order']]);
    }

    public function test_defaults_are_off_and_empty(): void
    {
        $this->assertFalse(config('fintech.compliance.fail_closed.enabled'));
        $this->assertSame([], config('fintech.compliance.sanctions.required_products'));
        $this->assertNull(config('fintech.compliance.sanctions.list_source'));
    }

    public function test_gate_off_proceeds_without_calling_the_driver(): void
    {
        config(['fintech.compliance.sanctions.required_products' => ['guest_order']]);
        $driver = $this->fake(fn ($d) => new ScreeningResult(ScreeningResult::HIT, $d));
        $this->assertSame(ScreeningDecision::PROCEED, $this->gate($driver)->evaluate($this->subject(), 'guest_order')->outcome);
        $this->assertSame(0, $driver->calls);
    }

    public function test_gate_on_with_empty_required_list_proceeds_without_calling_the_driver(): void
    {
        config(['fintech.compliance.fail_closed.enabled' => true]);
        $driver = $this->fake(fn ($d) => new ScreeningResult(ScreeningResult::HIT, $d));
        $this->assertSame(ScreeningDecision::PROCEED, $this->gate($driver)->evaluate($this->subject(), 'guest_order')->outcome);
        $this->assertSame(0, $driver->calls);
    }

    public function test_product_not_in_the_required_list_proceeds(): void
    {
        $this->require();
        $this->assertSame(ScreeningDecision::PROCEED, $this->gate(new NullSanctionsScreening)->evaluate($this->subject(), 'withdrawal')->outcome);
    }

    public function test_required_with_the_null_driver_pauses_and_never_proceeds(): void
    {
        $this->require();
        $d = $this->gate(new NullSanctionsScreening)->evaluate($this->subject(), 'guest_order');
        $this->assertSame(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $d->outcome);
        $this->assertSame('SCREENING_UNAVAILABLE', $d->manualReviewReason());
    }

    public function test_a_null_named_driver_cannot_produce_proceed_even_if_it_says_clear(): void
    {
        $this->require();
        $driver = $this->fake(fn ($d) => new ScreeningResult(ScreeningResult::CLEAR, 'null'), 'null');
        $this->assertSame(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $this->gate($driver)->evaluate($this->subject(), 'guest_order')->outcome);
    }

    public function test_driver_exception_pauses(): void
    {
        $this->require();
        $driver = $this->fake(fn () => throw new RuntimeException('connection refused to https://vendor.example/?addr=SECRET'));
        $d = $this->gate($driver)->evaluate($this->subject(), 'guest_order');
        $this->assertSame(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $d->outcome);
        $this->assertStringNotContainsString('SECRET', json_encode($d));
    }

    public function test_slow_driver_pauses_as_a_timeout_even_with_a_clear_answer(): void
    {
        $this->require();
        config(['fintech.compliance.fail_closed.timeout_seconds' => 0.001]);
        $driver = $this->fake(function ($d) {
            usleep(20_000);

            return new ScreeningResult(ScreeningResult::CLEAR, $d);
        });
        $d = $this->gate($driver)->evaluate($this->subject(), 'guest_order');
        $this->assertSame(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $d->outcome);
        $this->assertSame('timeout', $d->detail);
    }

    /** @return array<string, array{string}> */
    public static function unavailableStatuses(): array
    {
        return ['error' => [ScreeningResult::ERROR], 'not_screened' => [ScreeningResult::NOT_SCREENED], 'unknown' => ['something_new'], 'empty' => ['']];
    }

    #[DataProvider('unavailableStatuses')]
    public function test_error_not_screened_or_unknown_status_pauses(string $status): void
    {
        $this->require();
        $driver = $this->fake(fn ($d) => new ScreeningResult($status, $d));
        $this->assertSame(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $this->gate($driver)->evaluate($this->subject(), 'guest_order')->outcome);
    }

    public function test_hit_pauses_with_the_hit_decision(): void
    {
        $this->require();
        $driver = $this->fake(fn ($d) => new ScreeningResult(ScreeningResult::HIT, $d));
        $d = $this->gate($driver)->evaluate($this->subject(), 'guest_order');
        $this->assertSame(ScreeningDecision::PAUSE_SCREENING_HIT, $d->outcome);
        $this->assertSame('SCREENING_HIT', $d->manualReviewReason());
    }

    public function test_only_a_definitive_clear_from_a_real_driver_proceeds(): void
    {
        $this->require();
        $driver = $this->fake(fn ($d) => new ScreeningResult(ScreeningResult::CLEAR, $d));
        $d = $this->gate($driver)->evaluate($this->subject(), 'guest_order');
        $this->assertSame(ScreeningDecision::PROCEED, $d->outcome);
        $this->assertFalse($d->isPause());
        $this->assertNull($d->manualReviewReason());
        $this->assertSame(1, $driver->calls);
    }

    public function test_the_container_default_driver_is_the_null_driver(): void
    {
        $this->assertInstanceOf(NullSanctionsScreening::class, app(SanctionsScreeningInterface::class));
    }
}
