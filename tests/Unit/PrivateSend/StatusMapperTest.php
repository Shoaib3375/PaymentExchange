<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\PrivateSend\Enums\NormalizedProviderStatus;
use App\Domain\PrivateSend\Enums\ProviderErrorKind;
use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\Exceptions\ProviderCallException;
use App\Domain\PrivateSend\Providers\ChangeNowStatusMapper;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\LoadsFixtures;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class StatusMapperTest extends TestCase
{
    use LoadsFixtures;
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    public function test_every_documented_status_maps_as_assumed(): void
    {
        $m = new ChangeNowStatusMapper;
        $expect = [
            'new' => TransferState::AwaitingDeposit, 'waiting' => TransferState::AwaitingDeposit,
            'confirming' => TransferState::DepositDetected, 'exchanging' => TransferState::Processing,
            'verifying' => TransferState::ProviderReview, 'sending' => TransferState::PayoutPending,
            'finished' => TransferState::Completed, 'failed' => TransferState::Failed, 'refunded' => TransferState::Refunded,
        ];
        foreach ($expect as $raw => $state) {
            $this->assertSame($state, $m->normalize($raw)->toTransferState(), $raw);
        }
    }

    public function test_unknown_statuses_never_map_to_a_state_and_never_to_completed(): void
    {
        $m = new ChangeNowStatusMapper;

        foreach (['expired', 'cancelled', 'teleporting', '', 'FINISHEDD', 'finish', 'done', 'complete', 'completed', 'success'] as $raw) {
            $this->assertSame(NormalizedProviderStatus::Unmapped, $m->normalize($raw), $raw);
            $this->assertNull($m->normalize($raw)->toTransferState(), $raw);
        }
        $this->assertSame(NormalizedProviderStatus::Unmapped, $m->normalize(null));
    }

    public function test_case_and_whitespace_are_normalized_for_known_statuses(): void
    {
        $this->assertSame(NormalizedProviderStatus::Finished, (new ChangeNowStatusMapper)->normalize(' Finished '));
    }

    public function test_fixture_snapshots(): void
    {
        $m = new ChangeNowStatusMapper;

        foreach (['waiting', 'confirming', 'exchanging', 'verifying', 'sending', 'finished', 'failed', 'refunded'] as $s) {
            $snap = $m->map(json_decode($this->fixture("status_{$s}_assumed.json"), true));
            $this->assertTrue($snap->found);
            $this->assertSame($s, $snap->rawStatus);
            $this->assertNotNull($snap->status->toTransferState(), $s);
        }

        $finished = $m->map(json_decode($this->fixture('status_finished_assumed.json'), true));
        $this->assertNotNull($finished->payoutHash);
        $this->assertSame('10', $finished->amountTo);
        $this->assertSame('10.10113071', $finished->amountFrom);
    }

    public function test_unknown_status_fixture_is_unmapped(): void
    {
        $snap = (new ChangeNowStatusMapper)->map(json_decode($this->fixture('status_unknown_assumed.json'), true));

        $this->assertSame(NormalizedProviderStatus::Unmapped, $snap->status);
        $this->assertSame('teleporting', $snap->rawStatus);
    }

    public function test_v1_field_names_are_read_as_a_fallback(): void
    {
        $snap = (new ChangeNowStatusMapper)->map(['status' => 'finished', 'amountSend' => '5', 'amountReceive' => '4.9']);

        $this->assertSame('5', $snap->amountFrom);
        $this->assertSame('4.9', $snap->amountTo);
    }

    public function test_missing_status_and_bad_amounts_are_malformed(): void
    {
        $m = new ChangeNowStatusMapper;
        foreach ([['id' => 'x'], ['status' => ''], ['status' => 'finished', 'amountTo' => '1e5'], ['status' => 'finished', 'amountTo' => 1.5]] as $body) {
            try {
                $m->map($body);
                $this->fail('expected exception');
            } catch (ProviderCallException $e) {
                $this->assertSame(ProviderErrorKind::Malformed, $e->kind);
            }
        }
    }

    public function test_raw_status_is_truncated(): void
    {
        $snap = (new ChangeNowStatusMapper)->map(['status' => str_repeat('x', 100)]);

        $this->assertSame(32, strlen($snap->rawStatus));
    }
}
