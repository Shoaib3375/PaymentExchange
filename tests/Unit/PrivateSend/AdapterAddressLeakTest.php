<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\PrivateSend\Dto\CreateRequest;
use App\Domain\PrivateSend\Exceptions\ProviderCallException;
use App\Domain\PrivateSend\Models\PrivateSendProviderEvent;
use App\Domain\PrivateSend\Providers\ChangeNowPrivateSendAdapter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\FakesScreening;
use Tests\Support\PrivateSend\LoadsFixtures;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

/**
 * No recipient or pay-in address and no API key may appear in logs, provider events or exception messages.
 */
#[Group('private-send')]
class AdapterAddressLeakTest extends TestCase
{
    use FakesScreening;
    use LoadsFixtures;
    use PreventsRealHttp;

    private const RECIPIENT = 'bc1qz8zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzdwn';

    private const REFUND = '0xrefund00000000000000000000000000000000ab';

    private const PAYIN = '0x5a96000000000000000000000000000000006537';

    private const KEY = 'test-key-not-real';

    private TestHandler $logs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        $this->unlockLiveCreate();
        $this->logs = new TestHandler;
        Log::getLogger()->pushHandler($this->logs);
    }

    private function request(): CreateRequest
    {
        return new CreateRequest('eth', 'eth', '10', self::RECIPIENT, 'RATEIDSECRET', 'MEMO-998877', self::REFUND, null, null, 42);
    }

    private function everything(array $thrown): string
    {
        $events = PrivateSendProviderEvent::query()->get()->toJson();
        $logs = json_encode(array_map(fn ($r) => $r->formatted ?? $r->message.json_encode($r->context), $this->logs->getRecords()));

        return $events.$logs.implode('|', $thrown).DB::table('private_send_provider_events')->get()->toJson();
    }

    private function assertNoSecrets(string $haystack): void
    {
        foreach ([self::RECIPIENT, self::REFUND, self::PAYIN, self::KEY, 'RATEIDSECRET', 'MEMO-998877'] as $secret) {
            $this->assertStringNotContainsString($secret, $haystack, "leaked: {$secret}");
        }
    }

    public function test_a_400_that_echoes_the_recipient_address_is_scrubbed_everywhere(): void
    {
        $this->fakeHttp(['*' => Http::response($this->fixture('create_400_invalid_address.json'), 400)]);

        $messages = [];
        try {
            app(ChangeNowPrivateSendAdapter::class)->create($this->request());
        } catch (ProviderCallException $e) {
            $messages[] = $e->getMessage().$e->getTraceAsString();
        }

        $this->assertNoSecrets($this->everything($messages));
        $event = PrivateSendProviderEvent::query()->latest('id')->first();
        $this->assertSame('recipient_invalid', $event->error_kind);
        $this->assertSame(substr(self::RECIPIENT, -4), $event->redacted_request['address']['last4']);
        $this->assertSame(12, strlen($event->redacted_request['address']['hash']));
        $this->assertSame('[REDACTED]', $event->redacted_request['rateId']);
        $this->assertSame('[REDACTED]', $event->redacted_request['extraId']);
    }

    public function test_a_successful_create_does_not_leak_the_payin_or_recipient_address(): void
    {
        $this->fakeHttp(['*' => Http::response($this->fixture('create_200.json'), 200)]);

        app(ChangeNowPrivateSendAdapter::class)->create($this->request());

        $this->assertNoSecrets($this->everything([]));
        $event = PrivateSendProviderEvent::query()->latest('id')->first();
        $this->assertSame('success', $event->outcome);
        $this->assertSame(substr(self::PAYIN, -4), $event->redacted_response['payinAddress']['last4']);
        $this->assertSame(12, strlen($event->redacted_response['payinAddress']['hash']));
    }

    public function test_server_error_and_timeout_do_not_leak(): void
    {
        $messages = [];
        foreach ([fn () => Http::response('boom '.self::RECIPIENT.' '.self::KEY, 500), fn () => throw new ConnectionException('timeout talking to '.self::RECIPIENT)] as $responder) {
            $this->fakeHttp(['*' => $responder]);
            try {
                app(ChangeNowPrivateSendAdapter::class)->create($this->request());
            } catch (ProviderCallException $e) {
                $messages[] = $e->getMessage().$e->getTraceAsString();
            }
        }

        $this->assertNoSecrets($this->everything($messages));
    }

    public function test_401_critical_alert_carries_no_key_or_address(): void
    {
        $this->fakeHttp(['*' => Http::response('Unauthorized', 401)]);

        try {
            app(ChangeNowPrivateSendAdapter::class)->create($this->request());
        } catch (ProviderCallException) {
        }

        $this->assertNoSecrets($this->everything([]));
        $this->assertTrue($this->logs->hasCriticalThatContains('private_send.provider_auth'));
    }

    public function test_status_lookup_does_not_leak_a_payin_address(): void
    {
        $this->fakeHttp(['*' => Http::response('{"id":"x","status":"teleporting","payinAddress":"'.self::PAYIN.'"}', 200)]);

        app(ChangeNowPrivateSendAdapter::class)->fetchStatus('366e345a27d6a1');

        $this->assertNoSecrets($this->everything([]));
    }
}
