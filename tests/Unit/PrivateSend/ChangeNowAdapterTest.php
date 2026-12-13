<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\PrivateSend\Dto\CreateRequest;
use App\Domain\PrivateSend\Dto\EstimateRequest;
use App\Domain\PrivateSend\Enums\NormalizedProviderStatus;
use App\Domain\PrivateSend\Enums\ProviderErrorKind;
use App\Domain\PrivateSend\Exceptions\LiveCreateLockedException;
use App\Domain\PrivateSend\Exceptions\ProviderCallException;
use App\Domain\PrivateSend\Models\PrivateSendProviderEvent;
use App\Domain\PrivateSend\PrivateSendCallContext;
use App\Domain\PrivateSend\Providers\ChangeNowPrivateSendAdapter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\FakesScreening;
use Tests\Support\PrivateSend\LoadsFixtures;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class ChangeNowAdapterTest extends TestCase
{
    use FakesScreening;
    use LoadsFixtures;
    use PreventsRealHttp;

    private const KEY = 'test-key-not-real';

    private const RECIPIENT = '0xd0c9a1b2c3d4e5f60718293a4b5c6d7e8f902501';

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        Sleep::fake();
        $this->unlockLiveCreate();
    }

    private function adapter(): ChangeNowPrivateSendAdapter
    {
        return app(ChangeNowPrivateSendAdapter::class);
    }

    private function createRequest(?string $ip = null, ?int $user = 42, bool $guest = false): CreateRequest
    {
        return new CreateRequest('eth', 'eth', '10', self::RECIPIENT, 'rate-id-test', null, null, null, $ip, $user, $guest);
    }

    private function sentCount(): int
    {
        return Http::recorded()->count();
    }

    public function test_estimate_sends_the_key_only_in_the_header_and_parses_decimal_strings(): void
    {
        $this->fakeHttp(['*' => Http::response($this->fixture('estimate_200.json'), 200)]);

        $e = $this->adapter()->estimate(new EstimateRequest('usdt', 'trx', '100'));

        $this->assertSame('110.013365', $e->fromAmount);
        $this->assertSame('100', $e->toAmount);
        Http::assertSent(function (Request $r) {
            return $r->method() === 'GET'
                && str_starts_with($r->url(), 'https://api.changenow.io/v2/private-transfer/estimated-amount?')
                && $r->hasHeader('x-changenow-api-key', self::KEY)
                && ! str_contains($r->url(), self::KEY)
                && $r['currency'] === 'usdt' && $r['network'] === 'trx' && $r['toAmount'] === '100';
        });
    }

    public function test_estimate_retries_only_server_errors_up_to_two_times(): void
    {
        $this->fakeHttp(['*' => Http::sequence()->push('err', 500)->push('err', 503)->push($this->fixture('estimate_200.json'), 200)]);
        $this->assertSame('110.013365', $this->adapter()->estimate(new EstimateRequest('usdt', 'trx', '100'))->fromAmount);
        $this->assertSame(3, $this->sentCount());

        $this->fakeHttp(['*' => Http::response('err', 500)]);
        try {
            $this->adapter()->estimate(new EstimateRequest('usdt', 'trx', '100'));
            $this->fail('expected exception');
        } catch (ProviderCallException $e) {
            $this->assertSame(ProviderErrorKind::Server, $e->kind);
        }
        $this->assertSame(3, $this->sentCount(), 'second call made exactly 3 requests');
    }

    public function test_estimate_does_not_retry_definitive_errors(): void
    {
        $this->fakeHttp(['*' => Http::response($this->fixture('estimate_400_too_small.json'), 400)]);

        try {
            $this->adapter()->estimate(new EstimateRequest('btc', 'btc', '0.00000001'));
            $this->fail('expected exception');
        } catch (ProviderCallException $e) {
            $this->assertSame(ProviderErrorKind::AmountTooSmall, $e->kind);
        }
        $this->assertSame(1, $this->sentCount());
    }

    public function test_estimate_429_honours_retry_after_and_is_bounded(): void
    {
        $this->fakeHttp(['*' => Http::response('slow down', 429, ['Retry-After' => '2'])]);

        try {
            $this->adapter()->estimate(new EstimateRequest('btc', 'btc', '1'));
            $this->fail('expected exception');
        } catch (ProviderCallException $e) {
            $this->assertSame(ProviderErrorKind::RateLimited, $e->kind);
            $this->assertSame(2, $e->retryAfterSeconds);
        }
        $this->assertSame(3, $this->sentCount());
    }

    public function test_401_plain_text_is_an_auth_failure_without_echoing_the_body(): void
    {
        $this->fakeHttp(['*' => Http::response($this->fixture('unauthorized_401.txt'), 401, ['Content-Type' => 'text/plain'])]);

        try {
            $this->adapter()->estimate(new EstimateRequest('btc', 'btc', '1'));
            $this->fail('expected exception');
        } catch (ProviderCallException $e) {
            $this->assertSame(ProviderErrorKind::Auth, $e->kind);
            $this->assertStringNotContainsString('Unauthorized', $e->getMessage());
        }
        $this->assertSame(1, $this->sentCount());
    }

    public function test_create_success_posts_once_with_the_documented_body(): void
    {
        $this->fakeHttp(['*' => Http::response($this->fixture('create_200.json'), 200)]);

        $result = $this->adapter()->create($this->createRequest());

        $this->assertSame('366e345a27d6a1', $result->providerTransferId);
        $this->assertSame('10.10113071', $result->fromAmount);
        $this->assertSame('10', $result->toAmount);
        $this->assertNull($result->payinExtraId);
        $this->assertSame(1, $this->sentCount());
        Http::assertSent(function (Request $r) {
            return $r->method() === 'POST'
                && $r->url() === 'https://api.changenow.io/v2/private-transfer'
                && $r->data() === ['currency' => 'eth', 'network' => 'eth', 'toAmount' => '10', 'address' => self::RECIPIENT, 'rateId' => 'rate-id-test']
                && ! $r->hasHeader('x-forwarded-for')
                && $r->hasHeader('x-changenow-api-key', self::KEY);
        });
    }

    public function test_create_sends_optional_fields_only_when_present(): void
    {
        $this->fakeHttp(['*' => Http::response($this->fixture('create_200.json'), 200)]);

        $this->adapter()->create(new CreateRequest('xrp', 'xrp', '10', 'rAddr', 'rate', '123', 'rRefund', '456', null, 42));

        Http::assertSent(fn (Request $r) => ($r->data()['extraId'] ?? null) === '123'
            && ($r->data()['refundAddress'] ?? null) === 'rRefund' && ($r->data()['refundExtraId'] ?? null) === '456');
    }

    public function test_forwarded_ip_is_off_by_default_and_sent_only_when_enabled(): void
    {
        $this->fakeHttp(['*' => Http::response($this->fixture('create_200.json'), 200)]);

        $this->adapter()->create($this->createRequest('203.0.113.9'));
        Http::assertSent(fn (Request $r) => ! $r->hasHeader('x-forwarded-for'));

        config(['private_send.provider.forward_end_user_ip' => true]);
        $this->adapter()->create($this->createRequest('203.0.113.9'));
        Http::assertSent(fn (Request $r) => $r->hasHeader('x-forwarded-for', '203.0.113.9'));

        $this->adapter()->create($this->createRequest(null));
        $this->assertSame(3, $this->sentCount());
    }

    public function test_create_never_retries_on_timeout_500_malformed_or_400(): void
    {
        $cases = [
            'timeout' => fn () => throw new ConnectionException('cURL error 28: timed out'),
            '500' => fn () => Http::response('boom', 500),
            'not json' => fn () => Http::response('<html>', 200),
            'missing payin' => fn () => Http::response('{"id":"abc","fromAmount":"1","toAmount":"1"}', 200),
            '400' => fn () => Http::response($this->fixture('create_400_invalid_address.json'), 400),
            '429' => fn () => Http::response('', 429),
            '502' => fn () => Http::response('', 502),
        ];

        foreach ($cases as $label => $responder) {
            $calls = 0;
            $this->fakeHttp(['*' => function () use (&$calls, $responder) {
                $calls++;

                return $responder();
            }]);
            try {
                $this->adapter()->create($this->createRequest());
                $this->fail("expected exception for {$label}");
            } catch (ProviderCallException) {
                // expected
            }
            $this->assertSame(1, $calls, "{$label}: exactly one attempt");
        }
    }

    public function test_create_failures_classify_for_the_outcome_rule(): void
    {
        $expect = [
            [fn () => Http::response($this->fixture('create_400_invalid_address.json'), 400), ProviderErrorKind::RecipientInvalid, true],
            [fn () => Http::response('Unauthorized', 401), ProviderErrorKind::Auth, true],
            [fn () => Http::response('{"error":"forbidden"}', 403), ProviderErrorKind::Forbidden, true],
            [fn () => Http::response('', 429), ProviderErrorKind::RateLimited, true],
            [fn () => Http::response('', 500), ProviderErrorKind::Server, false],
            [fn () => Http::response('Not Found', 404), ProviderErrorKind::PathError, false],
            [fn () => Http::response('x', 200), ProviderErrorKind::Malformed, false],
            [fn () => throw new ConnectionException('timeout'), ProviderErrorKind::Timeout, false],
        ];
        foreach ($expect as [$responder, $kind, $provesNotCreated]) {
            $this->fakeHttp(['*' => $responder]);
            try {
                $this->adapter()->create($this->createRequest());
                $this->fail('expected exception');
            } catch (ProviderCallException $e) {
                $this->assertSame($kind, $e->kind);
                $this->assertSame($provesNotCreated, $e->kind->provesCreateNotCreated(), $kind->value);
            }
        }
    }

    public function test_create_json_numbers_are_parsed_as_decimal_strings_not_floats(): void
    {
        $this->fakeHttp(['*' => Http::response('{"id":"abc","payinAddress":"PAYIN","fromAmount":10.10113071,"toAmount":10,"payoutAddress":"x"}', 200)]);

        $result = $this->adapter()->create($this->createRequest());

        $this->assertSame('10.10113071', $result->fromAmount);
        $this->assertSame('10', $result->toAmount);
    }

    public function test_locked_create_makes_no_http_request_at_all(): void
    {
        $this->fakeHttp();
        $cases = [
            fn () => config(['private_send.live_create_enabled' => false]),
            fn () => config(['private_send.mode' => 'sandbox']),
            fn () => config(['private_send.mode' => 'mock']),
            fn () => config(['private_send.live_create_allow_user_ids' => []]),
            fn () => config(['private_send.create_enabled' => false]),
            fn () => config(['private_send.enabled' => false]),
            fn () => $this->fakeScreening('null'),
        ];
        foreach ($cases as $break) {
            $this->unlockLiveCreate();
            $break();
            try {
                $this->adapter()->create($this->createRequest());
                $this->fail('expected lock');
            } catch (LiveCreateLockedException $e) {
                $this->assertNotEmpty($e->reasons);
            }
        }

        $this->unlockLiveCreate();
        try {
            $this->adapter()->create($this->createRequest(null, null, true));
            $this->fail('guests are never allowed live');
        } catch (LiveCreateLockedException) {
        }

        Http::assertNothingSent();
    }

    public function test_missing_api_key_makes_no_request(): void
    {
        $this->fakeHttp();
        config(['providers.changenow.api_key' => '']);

        try {
            $this->adapter()->estimate(new EstimateRequest('btc', 'btc', '1'));
            $this->fail('expected exception');
        } catch (ProviderCallException $e) {
            $this->assertSame(ProviderErrorKind::Auth, $e->kind);
        }

        Http::assertNothingSent();
    }

    public function test_status_uses_the_configured_path_and_never_puts_the_key_in_the_url(): void
    {
        $this->fakeHttp(['*' => Http::response($this->fixture('status_finished_assumed.json'), 200)]);

        $snap = $this->adapter()->fetchStatus('366e345a27d6a1');

        $this->assertTrue($snap->found);
        $this->assertSame(NormalizedProviderStatus::Finished, $snap->status);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && str_starts_with($r->url(), 'https://api.changenow.io/v2/exchange/by-id?')
            && $r['id'] === '366e345a27d6a1'
            && ! str_contains($r->url(), self::KEY));

        config(['private_send.provider.status_path' => '/v2/other-status', 'private_send.provider.status_id_param' => 'transactionId']);
        $this->adapter()->fetchStatus('366e345a27d6a1');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v2/other-status?transactionId=366e345a27d6a1') && ! str_contains($r->url(), self::KEY));
    }

    public function test_status_not_found_is_a_snapshot_not_an_exception(): void
    {
        $this->fakeHttp(['*' => Http::response($this->fixture('status_400_not_found.json'), 400)]);

        $snap = $this->adapter()->fetchStatus('00000000000000');

        $this->assertFalse($snap->found);
        $this->assertSame(NormalizedProviderStatus::NotFound, $snap->status);
        $this->assertSame('not_found', PrivateSendProviderEvent::query()->latest('id')->value('outcome'));
    }

    public function test_status_errors_are_classified(): void
    {
        foreach ([[400, 'status_400_bad_id.json', ProviderErrorKind::BadId], [403, 'status_403_other_key.json', ProviderErrorKind::Forbidden]] as [$status, $fixture, $kind]) {
            $this->fakeHttp(['*' => Http::response($this->fixture($fixture), $status)]);
            try {
                $this->adapter()->fetchStatus('x');
                $this->fail('expected exception');
            } catch (ProviderCallException $e) {
                $this->assertSame($kind, $e->kind);
            }
        }
    }

    public function test_status_unknown_string_is_unmapped_and_a_status_without_a_status_is_malformed(): void
    {
        $this->fakeHttp(['*' => Http::response($this->fixture('status_unknown_assumed.json'), 200)]);
        $this->assertSame(NormalizedProviderStatus::Unmapped, $this->adapter()->fetchStatus('x')->status);

        $this->fakeHttp(['*' => Http::response('{"id":"x"}', 200)]);
        $this->expectException(ProviderCallException::class);
        $this->adapter()->fetchStatus('x');
    }

    public function test_validate_address_is_off_by_default_and_makes_no_request(): void
    {
        $this->fakeHttp();

        $this->assertNull($this->adapter()->validateAddress('eth', self::RECIPIENT));

        Http::assertNothingSent();
    }

    public function test_validate_address_when_enabled(): void
    {
        config(['private_send.provider.validate_with_provider' => true]);
        $this->fakeHttp(['*' => Http::response('{"isActivated":null,"result":false,"message":"bad"}', 200)]);

        $this->assertFalse($this->adapter()->validateAddress('eth', self::RECIPIENT));
    }

    public function test_provider_events_carry_the_call_context(): void
    {
        $context = app(PrivateSendCallContext::class);
        $context->set(null, null);
        $this->fakeHttp(['*' => Http::response('boom', 500)]);

        try {
            $this->adapter()->create($this->createRequest());
        } catch (ProviderCallException) {
        }

        $event = PrivateSendProviderEvent::query()->latest('id')->first();
        $this->assertSame('create', $event->operation);
        $this->assertSame('unknown', $event->outcome);
        $this->assertSame('server', $event->error_kind);
        $this->assertSame(500, $event->http_status);
        $this->assertNotNull($event->response_hmac);
    }
}
