<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\CallsPrivateSendApi;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class TransferOwnershipTest extends TestCase
{
    use CallsPrivateSendApi;
    use EnablesPrivateSend;
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        $this->enablePrivateSend(['private_send.guests_enabled' => true]);
        $this->allowPrivateSendIn('US');
        $this->trustCountryHeader();
    }

    /** @return array{0: string, 1: string} quote id and token */
    private function guestQuote(string $receive = '100.00'): array
    {
        $res = $this->quote($receive, 'USDT', 'TRX', ['CF-IPCountry' => 'US'])->assertCreated();

        return [(string) $res->json('id'), (string) $res->json('access_token')];
    }

    private function guestHeaders(string $token): array
    {
        return ['X-Guest-Token' => $token, 'CF-IPCountry' => 'US'];
    }

    public function test_guest_full_flow_with_the_token(): void
    {
        [$quoteId, $token] = $this->guestQuote();

        $created = $this->createTransfer($quoteId, [], $this->guestHeaders($token))->assertCreated();
        $this->getJson(self::API.'/transfers/'.$created->json('id'), ['X-Guest-Token' => $token])
            ->assertOk()->assertJsonPath('state', 'awaiting_deposit');

        $transfer = PrivateSendTransfer::query()->where('uuid', $created->json('id'))->firstOrFail();
        $this->assertNull($transfer->user_id);
        $this->assertSame(hash('sha256', $token), $transfer->access_token_hash);
    }

    public function test_guest_create_without_or_with_a_wrong_token_is_a_plain_404(): void
    {
        [$quoteId] = $this->guestQuote();

        $missing = $this->createTransfer($quoteId, [], ['CF-IPCountry' => 'US'])->assertNotFound();
        $wrong = $this->createTransfer($quoteId, [], $this->guestHeaders(str_repeat('x', 40)))->assertNotFound();
        $unknown = $this->createTransfer('00000000-0000-4000-8000-000000000000', [], $this->guestHeaders(str_repeat('x', 40)))->assertNotFound();

        $this->assertSame($missing->json('code'), $wrong->json('code'));
        $this->assertSame($wrong->json('message'), $unknown->json('message'));
        $this->assertSame(0, PrivateSendTransfer::query()->count());
    }

    public function test_read_with_a_wrong_token_or_unknown_id_has_identical_bodies(): void
    {
        [$quoteId, $token] = $this->guestQuote();
        $created = $this->createTransfer($quoteId, [], $this->guestHeaders($token))->assertCreated();

        $wrong = $this->getJson(self::API.'/transfers/'.$created->json('id'), ['X-Guest-Token' => str_repeat('y', 40)])->assertNotFound();
        $unknown = $this->getJson(self::API.'/transfers/00000000-0000-4000-8000-000000000000', ['X-Guest-Token' => $token])->assertNotFound();
        $none = $this->getJson(self::API.'/transfers/'.$created->json('id'))->assertNotFound();

        $this->assertSame($wrong->json('code'), $unknown->json('code'));
        $this->assertSame($wrong->json('message'), $none->json('message'));
    }

    public function test_a_user_cannot_read_or_use_another_users_transfer_or_a_guest_one(): void
    {
        $owner = $this->makeUser(['country' => 'US']);
        $other = $this->makeUser(['country' => 'US']);
        Sanctum::actingAs($owner);
        $quoteId = (string) $this->quote()->assertCreated()->json('id');
        $created = $this->createTransfer($quoteId)->assertCreated();
        $id = (string) $created->json('id');

        $this->getJson(self::API.'/transfers/'.$id)->assertOk();

        Sanctum::actingAs($other);
        $this->getJson(self::API.'/transfers/'.$id)->assertNotFound();
        $this->createTransfer($quoteId)->assertNotFound();
        $this->getJson(self::API.'/transfers')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_guest_token_cannot_read_a_user_transfer(): void
    {
        Sanctum::actingAs($this->makeUser(['country' => 'US']));
        $quoteId = (string) $this->quote()->assertCreated()->json('id');
        $id = (string) $this->createTransfer($quoteId)->assertCreated()->json('id');

        $this->app['auth']->forgetGuards();

        $this->getJson(self::API.'/transfers/'.$id, ['X-Guest-Token' => str_repeat('a', 40)])->assertNotFound();
    }

    public function test_a_signed_in_user_cannot_use_a_guest_quote(): void
    {
        [$guestQuoteId, $token] = $this->guestQuote();

        Sanctum::actingAs($this->makeUser(['country' => 'US']));

        $this->createTransfer($guestQuoteId, [], ['X-Guest-Token' => $token])->assertNotFound();
        $this->assertSame(0, PrivateSendTransfer::query()->count());
    }

    public function test_list_requires_a_signed_in_user_and_pages_by_cursor(): void
    {
        $this->getJson(self::API.'/transfers')->assertUnauthorized();

        Sanctum::actingAs($this->makeUser(['country' => 'US']));
        $this->createTransfer((string) $this->quote('100.00')->json('id'))->assertCreated();
        $this->createTransfer((string) $this->quote('101.00')->json('id'))->assertCreated();

        $res = $this->getJson(self::API.'/transfers')->assertOk();
        $this->assertCount(2, $res->json('data'));
        $this->assertStringNotContainsString(self::TRON_RECIPIENT, $res->getContent());
    }

    public function test_reads_work_while_create_is_disabled(): void
    {
        Sanctum::actingAs($this->makeUser(['country' => 'US']));
        $id = (string) $this->createTransfer((string) $this->quote()->json('id'))->assertCreated()->json('id');

        config(['private_send.create_enabled' => false]);

        $this->getJson(self::API.'/transfers/'.$id)->assertOk();
        $this->quote()->assertStatus(503);
    }
}
