<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\PrivateSend\Dto\CreateRequest;
use App\Domain\PrivateSend\Dto\CreateResult;
use App\Domain\PrivateSend\Dto\EstimateRequest;
use App\Domain\PrivateSend\Enums\NormalizedProviderStatus;
use App\Domain\PrivateSend\Enums\ProviderErrorKind;
use App\Domain\PrivateSend\Exceptions\ProviderCallException;
use App\Domain\PrivateSend\Providers\MockPrivateSendAdapter;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class MockAdapterTest extends TestCase
{
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        Http::fake();
    }

    private function create(string $amount = '100', string $address = 'TMockRecipientAddress0000000000000a'): CreateResult
    {
        return (new MockPrivateSendAdapter)->create(new CreateRequest('usdt', 'trx', $amount, $address, 'rate-1'));
    }

    public function test_estimate_is_deterministic_decimal_and_two_minutes_valid(): void
    {
        $e = (new MockPrivateSendAdapter)->estimate(new EstimateRequest('usdt', 'trx', '100'));

        $this->assertSame('101.01000000', $e->fromAmount);
        $this->assertSame('100', $e->toAmount);
        $this->assertEqualsWithDelta(120, now()->diffInSeconds($e->validUntil, true), 2);
        $this->assertNotSame('', $e->rateId);
    }

    public function test_create_is_deterministic_and_returns_a_payin_address(): void
    {
        $a = $this->create();
        $b = $this->create();

        $this->assertSame($a->providerTransferId, $b->providerTransferId);
        $this->assertSame($a->payinAddress, $b->payinAddress);
        $this->assertStringStartsWith('mk', $a->providerTransferId);
        $this->assertStringStartsWith('MOCK', $a->payinAddress);
        $this->assertSame('101.01000000', $a->fromAmount);
    }

    public function test_amount_suffix_13_simulates_a_timeout_and_14_a_definitive_refusal(): void
    {
        try {
            $this->create('100.13');
            $this->fail('expected exception');
        } catch (ProviderCallException $e) {
            $this->assertSame(ProviderErrorKind::Timeout, $e->kind);
            $this->assertFalse($e->kind->provesCreateNotCreated());
        }

        try {
            $this->create('100.14');
            $this->fail('expected exception');
        } catch (ProviderCallException $e) {
            $this->assertSame(ProviderErrorKind::RecipientInvalid, $e->kind);
            $this->assertTrue($e->kind->provesCreateNotCreated());
        }
    }

    public function test_status_scenarios_follow_the_id_suffix(): void
    {
        $m = new MockPrivateSendAdapter;
        $expect = [
            'a' => NormalizedProviderStatus::Awaiting, 'b' => NormalizedProviderStatus::Confirming,
            'c' => NormalizedProviderStatus::Exchanging, 'd' => NormalizedProviderStatus::Verifying,
            'e' => NormalizedProviderStatus::Sending, 'f' => NormalizedProviderStatus::Finished,
            '0' => NormalizedProviderStatus::Failed, '1' => NormalizedProviderStatus::Refunded,
            '2' => NormalizedProviderStatus::Unmapped,
        ];
        foreach ($expect as $suffix => $status) {
            $this->assertSame($status, $m->fetchStatus('mk00000000000'.$suffix)->status, (string) $suffix);
        }
        $this->assertFalse($m->fetchStatus('mk000000000003')->found);
        $this->assertSame(NormalizedProviderStatus::Awaiting, $m->fetchStatus('mk00000000000z')->status);
    }

    public function test_finished_status_carries_payout_evidence(): void
    {
        $this->assertNotNull((new MockPrivateSendAdapter)->fetchStatus('mk00000000000f')->payoutHash);
    }

    public function test_the_mock_never_uses_http(): void
    {
        $m = new MockPrivateSendAdapter;
        $m->estimate(new EstimateRequest('usdt', 'trx', '100'));
        $this->create();
        $m->fetchStatus('mk00000000000a');
        $m->validateAddress('usdt', 'x');

        Http::assertNothingSent();
    }

    public function test_dumping_a_create_request_hides_the_address(): void
    {
        $dump = print_r(new CreateRequest('usdt', 'trx', '1', 'SECRETADDRESSVALUE', 'RATEIDSECRET'), true);
        ob_start();
        var_dump(new CreateRequest('usdt', 'trx', '1', 'SECRETADDRESSVALUE', 'RATEIDSECRET'));
        $dump .= ob_get_clean();

        $this->assertStringNotContainsString('SECRETADDRESSVALUE', $dump);
        $this->assertStringNotContainsString('RATEIDSECRET', $dump);
    }
}
