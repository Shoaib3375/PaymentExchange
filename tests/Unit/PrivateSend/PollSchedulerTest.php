<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\PrivateSendPollScheduler;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class PollSchedulerTest extends TestCase
{
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    public function test_base_cadence_table(): void
    {
        $s = new PrivateSendPollScheduler;

        $this->assertSame(30, $s->baseInterval(TransferState::AwaitingDeposit, 100));
        $this->assertSame(60, $s->baseInterval(TransferState::AwaitingDeposit, 1800));
        $this->assertSame(300, $s->baseInterval(TransferState::AwaitingDeposit, 7200));
        $this->assertSame(30, $s->baseInterval(TransferState::Processing, 100));
        $this->assertSame(60, $s->baseInterval(TransferState::Processing, 1000));
        $this->assertSame(300, $s->baseInterval(TransferState::ProviderReview, 1));
        $this->assertSame(300, $s->baseInterval(TransferState::RefundPending, 1));
        $this->assertSame(1800, $s->baseInterval(TransferState::Expired, 1));
        $this->assertSame(3600, $s->baseInterval(TransferState::Failed, 1));
    }

    public function test_non_pollable_states_have_no_schedule(): void
    {
        $s = new PrivateSendPollScheduler;
        $now = CarbonImmutable::parse('2027-07-01 12:00:00');

        foreach ([TransferState::CreateRequested, TransferState::CreateUnknown, TransferState::Completed, TransferState::Refunded, TransferState::CreateFailed, TransferState::Abandoned] as $state) {
            $this->assertNull($s->next($state, 10, 0, $now), $state->value);
        }
    }

    public function test_jitter_stays_within_twenty_percent(): void
    {
        $s = new PrivateSendPollScheduler;
        for ($i = 0; $i < 200; $i++) {
            $j = $s->jitter(100);
            $this->assertGreaterThanOrEqual(80, $j);
            $this->assertLessThanOrEqual(120, $j);
        }
        $this->assertSame(80, (new PrivateSendPollScheduler(fn () => -20))->jitter(100));
        $this->assertSame(120, (new PrivateSendPollScheduler(fn () => 20))->jitter(100));
    }

    public function test_backoff_doubles_and_is_capped(): void
    {
        $s = new PrivateSendPollScheduler;

        $this->assertSame(60, $s->backoffSeconds(0));
        $this->assertSame(120, $s->backoffSeconds(1));
        $this->assertSame(240, $s->backoffSeconds(2));
        $this->assertSame(1800, $s->backoffSeconds(20));
    }

    public function test_retry_after_overrides_backoff_and_cadence(): void
    {
        $s = new PrivateSendPollScheduler(fn () => 0);
        $now = CarbonImmutable::parse('2027-07-01 12:00:00');

        $this->assertSame('2027-07-01 12:02:00', $s->next(TransferState::Processing, 10, 3, $now, 120)->format('Y-m-d H:i:s'));
        $this->assertSame('2027-07-01 12:00:30', $s->next(TransferState::Processing, 10, 0, $now)->format('Y-m-d H:i:s'));
        $this->assertSame('2027-07-01 12:08:00', $s->next(TransferState::Processing, 10, 3, $now)->format('Y-m-d H:i:s'));
    }
}
