<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\CallsPrivateSendApi;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

/** A full quote and create flow in mock and sandbox mode never issues a POST. Sandbox reads estimates with GET only. */
#[Group('private-send')]
class PrivateSendNoRealHttpTest extends TestCase
{
    use CallsPrivateSendApi;
    use EnablesPrivateSend;
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        $this->allowPrivateSendIn('US');
        Sanctum::actingAs($this->makeUser(['country' => 'US']));
    }

    public function test_mock_mode_sends_nothing_at_all(): void
    {
        $this->enablePrivateSend(['private_send.mode' => 'mock']);

        $quote = $this->quote()->assertCreated();
        $this->createTransfer((string) $quote->json('id'))->assertCreated();

        Http::assertNothingSent();
    }

    public function test_sandbox_mode_sends_only_estimate_gets_and_creates_with_the_mock(): void
    {
        $this->enablePrivateSend(['private_send.mode' => 'sandbox']);
        $this->fakeHttp([
            '*' => Http::response([
                'currency' => 'usdt', 'network' => 'trx', 'fromAmount' => '101.01', 'toAmount' => '100',
                'rateId' => 'rate-sandbox-not-real', 'validUntil' => now()->addMinutes(2)->toIso8601ZuluString('millisecond'),
            ], 200),
        ]);

        $quote = $this->quote()->assertCreated();
        $res = $this->createTransfer((string) $quote->json('id'))->assertCreated();

        $this->assertStringStartsWith('MOCK', (string) $res->json('payin.address'));
        $this->assertSame(0, Http::recorded(fn (Request $r) => $r->method() !== 'GET')->count());
        $this->assertGreaterThan(0, Http::recorded()->count());
    }

    public function test_live_mode_without_the_extra_lock_never_posts(): void
    {
        $this->enablePrivateSend(['private_send.mode' => 'live', 'private_send.live_create_enabled' => false]);
        $this->fakeHttp([
            '*' => Http::response([
                'currency' => 'usdt', 'network' => 'trx', 'fromAmount' => '101.01', 'toAmount' => '100',
                'rateId' => 'rate-live-not-real', 'validUntil' => now()->addMinutes(2)->toIso8601ZuluString('millisecond'),
            ], 200),
        ]);

        $quote = $this->quote()->assertCreated();
        // Refused before any POST: 403 (null screening driver in live) or 503 (locked).
        $this->assertContains($this->createTransfer((string) $quote->json('id'))->status(), [403, 503]);

        $this->assertSame(0, Http::recorded(fn (Request $r) => $r->method() !== 'GET')->count());
    }

    public function test_the_default_configuration_is_off_mock_and_locked(): void
    {
        $this->assertFalse((bool) config('private_send.enabled'));
        $this->assertSame('mock', config('private_send.mode'));
        $this->assertFalse((bool) config('private_send.live_create_enabled'));
        $this->assertSame([], config('private_send.live_create_allow_user_ids'));
    }
}
