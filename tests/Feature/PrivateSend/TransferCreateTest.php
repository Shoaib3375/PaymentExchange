<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\Monitoring\Screening\ScreeningResult;
use App\Domain\PrivateSend\Models\PrivateSendQuote;
use App\Domain\PrivateSend\Models\PrivateSendReconciliationRecord;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendAddressHasher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\CallsPrivateSendApi;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\FakesScreening;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class TransferCreateTest extends TestCase
{
    use CallsPrivateSendApi;
    use EnablesPrivateSend;
    use FakesScreening;
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        $this->enablePrivateSend();
        $this->allowPrivateSendIn('US');
        Sanctum::actingAs($this->makeUser(['country' => 'US']));
    }

    private function quoteId(string $receive = '100.00', string $asset = 'USDT', string $network = 'TRX'): string
    {
        return (string) $this->quote($receive, $asset, $network)->assertCreated()->json('id');
    }

    public function test_create_returns_pay_in_details_and_stores_the_recipient_encrypted(): void
    {
        $res = $this->createTransfer($this->quoteId())->assertCreated();

        $res->assertJsonPath('state', 'awaiting_deposit')
            ->assertJsonPath('recipient.last4', substr(self::TRON_RECIPIENT, -4))
            ->assertJsonPath('payin.asset', 'USDT')
            ->assertJsonPath('payin.network', 'TRX');
        $this->assertStringStartsWith('MOCK', (string) $res->json('payin.address'));
        $this->assertStringNotContainsString(self::TRON_RECIPIENT, $res->getContent());

        $transfer = PrivateSendTransfer::query()->where('uuid', $res->json('id'))->firstOrFail();
        $raw = (string) DB::table('private_send_transfers')->where('id', $transfer->id)->value('recipient_address_enc');
        $this->assertStringNotContainsString(self::TRON_RECIPIENT, $raw);
        $this->assertSame(self::TRON_RECIPIENT, $transfer->recipient_address_enc);
        $this->assertNotNull($transfer->provider_transfer_id);
        $this->assertSame('mock', $transfer->provider_mode);
        $this->assertNotNull($transfer->next_sync_at);
        $this->assertNotNull($transfer->deposit_deadline_at);
        $this->assertSame(64, strlen((string) $transfer->recipient_hash));
        $this->assertSame('consumed', PrivateSendQuote::query()->findOrFail($transfer->quote_id)->status);
        $this->assertSame(['create_requested', 'awaiting_deposit'], $transfer->events()->pluck('to_state')->all());
        Http::assertNothingSent();
    }

    public function test_replay_with_identical_request_returns_the_same_transfer_once(): void
    {
        $quoteId = $this->quoteId();
        $first = $this->createTransfer($quoteId)->assertCreated();
        $second = $this->createTransfer($quoteId)->assertOk();

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame($first->json('payin.address'), $second->json('payin.address'));
        $this->assertSame(1, PrivateSendTransfer::query()->count());
        $this->assertSame(2, PrivateSendTransfer::query()->first()->events()->count());
    }

    public function test_replay_with_a_different_recipient_is_a_conflict(): void
    {
        $quoteId = $this->quoteId();
        $this->createTransfer($quoteId)->assertCreated();

        $this->createTransfer($quoteId, ['recipient_address' => self::TRON_REFUND])
            ->assertStatus(409)->assertJsonPath('code', 'PRIVATE_SEND_QUOTE_ALREADY_USED');
        $this->assertSame(1, PrivateSendTransfer::query()->count());
    }

    public function test_expired_quote_is_gone(): void
    {
        $quoteId = $this->quoteId();
        PrivateSendQuote::query()->where('uuid', $quoteId)->firstOrFail()->forceFill(['expires_at' => now()->subSecond()])->save();

        $this->createTransfer($quoteId)->assertStatus(410)->assertJsonPath('code', 'PRIVATE_SEND_QUOTE_EXPIRED');
        $this->assertSame(0, PrivateSendTransfer::query()->count());
    }

    public function test_quote_from_another_mode_is_refused(): void
    {
        $quoteId = $this->quoteId();
        PrivateSendQuote::query()->where('uuid', $quoteId)->firstOrFail()->forceFill(['provider_mode' => 'sandbox'])->save();

        $this->createTransfer($quoteId)->assertStatus(409)->assertJsonPath('code', 'PRIVATE_SEND_QUOTE_MODE_MISMATCH');
        $this->assertSame(0, PrivateSendTransfer::query()->count());
    }

    public function test_a_warning_fee_must_be_acknowledged(): void
    {
        config(['private_send.quote.fee_warn_percent' => '0.5']);
        $quoteId = $this->quoteId();

        $this->createTransfer($quoteId)->assertStatus(422)->assertJsonPath('code', 'PRIVATE_SEND_FEE_NOT_ACKNOWLEDGED');
        $this->createTransfer($quoteId, ['acknowledge_fee' => true])->assertCreated();
    }

    public function test_terms_must_be_accepted(): void
    {
        $this->createTransfer($this->quoteId(), ['acknowledge_terms' => false])
            ->assertStatus(422)->assertJsonPath('code', 'PRIVATE_SEND_VALIDATION_FAILED');
    }

    public function test_an_invalid_recipient_is_refused_without_echoing_it(): void
    {
        $bad = 'not-a-tron-address-at-all-1234567890';
        $res = $this->createTransfer($this->quoteId(), ['recipient_address' => $bad])
            ->assertStatus(422)->assertJsonPath('code', 'PRIVATE_SEND_RECIPIENT_INVALID');

        $this->assertStringNotContainsString($bad, $res->getContent());
        $this->assertSame(0, PrivateSendTransfer::query()->count());
    }

    public function test_memo_rules_follow_the_asset(): void
    {
        $xrp = $this->quoteId('20', 'XRP', 'XRP');
        $xrpAddress = 'rEb8TK3gBgk5auZkwc6sHnwrGVJH8DuaLh';

        $this->createTransfer($xrp, ['recipient_address' => $xrpAddress])->assertCreated();

        $this->createTransfer($this->quoteId(), ['recipient_extra_id' => '12345'])
            ->assertStatus(422)->assertJsonPath('code', 'PRIVATE_SEND_RECIPIENT_INVALID');
    }

    public function test_a_pay_in_address_of_another_transfer_cannot_be_a_recipient(): void
    {
        $first = $this->createTransfer($this->quoteId())->assertCreated();
        $payin = (string) $first->json('payin.address');
        $this->assertNotSame('', $payin);

        // The mock pay-in address is not a valid Tron address, so patch the stored hash to a valid-looking one.
        $transfer = PrivateSendTransfer::query()->where('uuid', $first->json('id'))->firstOrFail();
        $hash = app(PrivateSendAddressHasher::class)->hash(self::TRON_REFUND, 'TRX');
        DB::table('private_send_transfers')->where('id', $transfer->id)->update(['payin_address_hash' => $hash]);

        $this->createTransfer($this->quoteId('101.00'), ['recipient_address' => self::TRON_REFUND])
            ->assertStatus(422)->assertJsonPath('code', 'PRIVATE_SEND_RECIPIENT_INVALID');
    }

    public function test_a_sanctions_hit_refuses_the_create_and_keeps_the_quote_open(): void
    {
        $quoteId = $this->quoteId();
        $this->fakeScreening('test_vendor', ScreeningResult::HIT);

        $this->createTransfer($quoteId)->assertForbidden()->assertJsonPath('code', 'PRIVATE_SEND_COMPLIANCE_HOLD');

        $this->assertSame(0, PrivateSendTransfer::query()->count());
        $this->assertSame('active', PrivateSendQuote::query()->where('uuid', $quoteId)->firstOrFail()->status);
    }

    public function test_screening_failure_fails_closed(): void
    {
        $quoteId = $this->quoteId();
        $this->fakeScreening('test_vendor', new \RuntimeException('vendor down'));

        $this->createTransfer($quoteId)->assertForbidden()->assertJsonPath('code', 'PRIVATE_SEND_COMPLIANCE_HOLD');
        $this->assertSame(0, PrivateSendTransfer::query()->count());
    }

    public function test_provider_timeout_creates_an_unknown_transfer_and_shows_no_address(): void
    {
        $res = $this->createTransfer($this->quoteId('100.13'))->assertStatus(202);

        $res->assertJsonPath('state', 'create_unknown');
        $this->assertArrayNotHasKey('payin', $res->json());
        $this->assertStringContainsString('Do not send funds', (string) $res->json('message'));
        $transfer = PrivateSendTransfer::query()->where('uuid', $res->json('id'))->firstOrFail();
        $this->assertNull($transfer->provider_transfer_id);
        $record = PrivateSendReconciliationRecord::query()->where('transfer_id', $transfer->id)->firstOrFail();
        $this->assertSame('create_unknown', $record->kind);
        $this->assertSame('critical', $record->severity);
    }

    public function test_replay_of_an_unknown_create_is_accepted_and_does_not_create_again(): void
    {
        $quoteId = $this->quoteId('100.13');
        $first = $this->createTransfer($quoteId)->assertStatus(202);
        $second = $this->createTransfer($quoteId)->assertStatus(202);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, PrivateSendTransfer::query()->count());
        $this->assertSame(1, PrivateSendReconciliationRecord::query()->count());
    }

    public function test_a_definitive_provider_refusal_fails_the_transfer_and_stays_failed_on_replay(): void
    {
        $quoteId = $this->quoteId('100.14');

        $this->createTransfer($quoteId)->assertStatus(422)->assertJsonPath('code', 'PRIVATE_SEND_RECIPIENT_INVALID');
        $this->assertSame('create_failed', PrivateSendTransfer::query()->firstOrFail()->state);

        $this->createTransfer($quoteId)->assertStatus(502)->assertJsonPath('code', 'PRIVATE_SEND_CREATE_REFUSED');
        $this->assertSame(1, PrivateSendTransfer::query()->count());
    }

    public function test_an_unclaimed_intent_is_finished_by_a_replay_and_a_claimed_one_is_not(): void
    {
        $quoteId = $this->quoteId();
        $created = $this->createTransfer($quoteId)->assertCreated();
        $transfer = PrivateSendTransfer::query()->where('uuid', $created->json('id'))->firstOrFail();

        // Simulate a process that died after recording the intent but before the claim.
        DB::table('private_send_transfers')->where('id', $transfer->id)->update([
            'state' => 'create_requested', 'create_attempted_at' => null, 'provider_transfer_id' => null,
            'payin_address_enc' => null, 'payin_address_hash' => null,
        ]);
        $this->createTransfer($quoteId)->assertOk()->assertJsonPath('state', 'awaiting_deposit');

        // A claimed intent is never posted a second time: the answer is 202 until the watchdog decides.
        DB::table('private_send_transfers')->where('id', $transfer->id)->update([
            'state' => 'create_requested', 'create_attempted_at' => now(), 'provider_transfer_id' => null,
            'payin_address_enc' => null, 'payin_address_hash' => null,
        ]);
        $this->createTransfer($quoteId)->assertStatus(202)->assertJsonPath('state', 'create_requested');
    }

    public function test_response_and_logs_never_contain_the_recipient_address(): void
    {
        $res = $this->createTransfer($this->quoteId(), ['refund_address' => self::TRON_REFUND])->assertCreated();

        $this->assertStringNotContainsString(self::TRON_RECIPIENT, $res->getContent());
        $this->assertStringNotContainsString(self::TRON_REFUND, $res->getContent());
        $events = json_encode(DB::table('private_send_transfer_events')->get()->all());
        $this->assertStringNotContainsString(self::TRON_RECIPIENT, (string) $events);
        $providerEvents = json_encode(DB::table('private_send_provider_events')->get()->all());
        $this->assertStringNotContainsString(self::TRON_RECIPIENT, (string) $providerEvents);
    }
}
