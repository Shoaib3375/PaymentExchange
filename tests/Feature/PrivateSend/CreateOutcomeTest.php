<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\Monitoring\Screening\NullSanctionsScreening;
use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Domain\PrivateSend\Models\PrivateSendProviderEvent;
use App\Domain\PrivateSend\Models\PrivateSendReconciliationRecord;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\CallsPrivateSendApi;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\FakesScreening;
use Tests\Support\PrivateSend\LoadsFixtures;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

/** The create path against the real adapter with every HTTP call faked. No request can leave the process. */
#[Group('private-send')]
class CreateOutcomeTest extends TestCase
{
    use CallsPrivateSendApi;
    use EnablesPrivateSend;
    use FakesScreening;
    use LoadsFixtures;
    use PreventsRealHttp;

    private const PAYIN = 'TPayinAddressForTestsOnly123456789ab';

    private int $userId;

    private int $createCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        $user = $this->makeUser(['country' => 'US']);
        $this->userId = $user->id;
        $this->enablePrivateSend();
        $this->unlockLiveCreate($user->id);
        $this->allowPrivateSendIn('US');
        Sanctum::actingAs($user);
    }

    private function estimateBody(): array
    {
        return [
            'currency' => 'usdt', 'network' => 'trx', 'fromAmount' => '101.01', 'toAmount' => '100',
            'rateId' => 'rate-id-test-not-real', 'validUntil' => now()->addMinutes(2)->toIso8601ZuluString('millisecond'), 'warningMessage' => null,
        ];
    }

    private function createBody(): array
    {
        return [
            'id' => 'pt-test-0001', 'currency' => 'usdt', 'network' => 'trx', 'fromAmount' => '101.01', 'toAmount' => '100',
            'payinAddress' => self::PAYIN, 'payoutAddress' => self::TRON_RECIPIENT,
        ];
    }

    /** @param \Closure|array<string, mixed>|null $create handler for the POST; counts every attempt, even one that throws */
    private function fakeProvider($create): void
    {
        $this->createCalls = 0;
        $this->fakeHttp([
            'api.changenow.io/v2/private-transfer/estimated-amount*' => Http::response($this->estimateBody(), 200),
            'api.changenow.io/v2/private-transfer' => function (Request $request) use ($create) {
                $this->createCalls++;
                if ($create instanceof \Closure) {
                    return $create($request);
                }

                return Http::response($create ?? $this->createBody(), 200);
            },
        ]);
    }

    private function posts(): int
    {
        return $this->createCalls;
    }

    private function quoteId(): string
    {
        return (string) $this->quote()->assertCreated()->json('id');
    }

    public function test_live_create_posts_exactly_once_with_the_key_in_a_header_only(): void
    {
        $this->fakeProvider(null);
        $quoteId = $this->quoteId();

        $res = $this->createTransfer($quoteId)->assertCreated();

        $res->assertJsonPath('state', 'awaiting_deposit')->assertJsonPath('payin.address', self::PAYIN);
        $this->assertSame(1, $this->posts());
        Http::assertSent(function (Request $r) {
            if ($r->method() !== 'POST') {
                return true;
            }

            return $r->hasHeader('x-changenow-api-key', 'test-key-not-real')
                && ! str_contains($r->url(), 'test-key-not-real')
                && ! $r->hasHeader('x-forwarded-for')
                && $r['address'] === self::TRON_RECIPIENT && $r['toAmount'] === '100' && ! array_key_exists('userId', $r->data());
        });
        $transfer = PrivateSendTransfer::query()->where('uuid', $res->json('id'))->firstOrFail();
        $this->assertSame('live', $transfer->provider_mode);
        $this->assertSame('pt-test-0001', $transfer->provider_transfer_id);
    }

    public function test_replay_after_success_does_not_post_again(): void
    {
        $this->fakeProvider(null);
        $quoteId = $this->quoteId();
        $this->createTransfer($quoteId)->assertCreated();
        $this->createTransfer($quoteId)->assertOk();

        $this->assertSame(1, $this->posts());
    }

    public function test_a_timeout_is_unknown_and_is_never_retried(): void
    {
        $this->fakeProvider(fn () => throw new ConnectionException('timed out'));
        $quoteId = $this->quoteId();

        $res = $this->createTransfer($quoteId)->assertStatus(202);

        $res->assertJsonPath('state', 'create_unknown');
        $this->assertArrayNotHasKey('payin', $res->json());
        $this->assertSame(1, $this->posts());
        $this->createTransfer($quoteId)->assertStatus(202);
        $this->assertSame(1, $this->posts(), 'a replay must not post again');
        $this->assertSame(1, PrivateSendReconciliationRecord::query()->where('kind', 'create_unknown')->count());
    }

    public function test_a_server_error_is_unknown_not_failed(): void
    {
        $this->fakeProvider(fn () => Http::response('boom', 500));

        $res = $this->createTransfer($this->quoteId())->assertStatus(202);

        $res->assertJsonPath('state', 'create_unknown');
        $this->assertSame(1, $this->posts());
    }

    public function test_a_malformed_success_is_unknown(): void
    {
        $this->fakeProvider(fn () => Http::response(['unexpected' => true], 200));

        $this->createTransfer($this->quoteId())->assertStatus(202)->assertJsonPath('state', 'create_unknown');
        $this->assertSame(1, $this->posts());
        $this->assertNull(PrivateSendTransfer::query()->firstOrFail()->provider_transfer_id);
    }

    public function test_a_definitive_invalid_address_answer_fails_without_echoing_the_address(): void
    {
        $this->fakeProvider(fn () => Http::response(['error' => 'BAD_PARAMS', 'message' => self::TRON_RECIPIENT.' is not valid TRX address'], 400));
        $quoteId = $this->quoteId();

        $res = $this->createTransfer($quoteId)->assertStatus(422);

        $res->assertJsonPath('code', 'PRIVATE_SEND_RECIPIENT_INVALID');
        $this->assertStringNotContainsString(self::TRON_RECIPIENT, $res->getContent());
        $this->assertSame('create_failed', PrivateSendTransfer::query()->firstOrFail()->state);
        $this->assertSame(1, $this->posts());
        $stored = json_encode(PrivateSendProviderEvent::query()->get()->toArray());
        $this->assertStringNotContainsString(self::TRON_RECIPIENT, (string) $stored);
        $this->assertStringNotContainsString('test-key-not-real', (string) $stored);
    }

    public function test_locked_live_create_never_posts_and_writes_no_transfer(): void
    {
        $this->fakeProvider(null);
        $quoteId = $this->quoteId();

        config(['private_send.live_create_enabled' => false]);
        $this->createTransfer($quoteId)->assertStatus(503)->assertJsonPath('code', 'PRIVATE_SEND_LIVE_CREATE_LOCKED');

        config(['private_send.live_create_enabled' => true, 'private_send.live_create_allow_user_ids' => []]);
        $this->createTransfer($quoteId)->assertStatus(503);

        config(['private_send.live_create_allow_user_ids' => [$this->userId], 'private_send.create_enabled' => false]);
        $this->createTransfer($quoteId)->assertStatus(503);

        $this->assertSame(0, $this->posts());
        $this->assertSame(0, PrivateSendTransfer::query()->count());
    }

    public function test_live_create_is_refused_when_the_screening_driver_is_null(): void
    {
        $this->fakeProvider(null);
        $quoteId = $this->quoteId();
        $this->app->forgetInstance(SanctionsScreeningInterface::class);
        $this->app->singleton(SanctionsScreeningInterface::class, NullSanctionsScreening::class);

        $this->createTransfer($quoteId)->assertForbidden()->assertJsonPath('code', 'PRIVATE_SEND_COMPLIANCE_HOLD');

        $this->assertSame(0, $this->posts());
        $this->assertSame(0, PrivateSendTransfer::query()->count());
    }

    public function test_provider_events_hold_no_address_key_or_raw_body(): void
    {
        $this->fakeProvider(fn () => Http::response('boom '.self::TRON_RECIPIENT, 500));
        $this->createTransfer($this->quoteId())->assertStatus(202);

        $rows = json_encode(DB::table('private_send_provider_events')->get()->all());
        $this->assertStringNotContainsString(self::TRON_RECIPIENT, (string) $rows);
        $this->assertStringNotContainsString('test-key-not-real', (string) $rows);
        $this->assertGreaterThan(0, PrivateSendProviderEvent::query()->where('operation', 'create')->count());
    }

    public function test_the_end_user_ip_is_forwarded_only_when_the_option_is_on(): void
    {
        config(['private_send.provider.forward_end_user_ip' => true]);
        $this->fakeProvider(null);

        $this->createTransfer($this->quoteId())->assertCreated();

        Http::assertSent(fn (Request $r) => $r->method() !== 'POST' || $r->hasHeader('x-forwarded-for', '127.0.0.1'));
        $this->assertSame(1, $this->posts());
    }

    public function test_neither_key_nor_addresses_reach_any_log_line(): void
    {
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$lines): void {
            $lines[] = $e->message.' '.json_encode($e->context);
        });
        $this->fakeProvider(fn () => Http::response('boom '.self::TRON_RECIPIENT, 500));

        $this->createTransfer($this->quoteId(), ['refund_address' => self::TRON_REFUND])->assertStatus(202);

        $this->assertNotEmpty($lines, 'the create outcome should have logged something to inspect');
        $all = implode("\n", $lines);
        $this->assertStringNotContainsString('test-key-not-real', $all);
        $this->assertStringNotContainsString(self::TRON_RECIPIENT, $all);
        $this->assertStringNotContainsString(self::TRON_REFUND, $all);
    }
}
