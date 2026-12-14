<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\PrivateSend\Models\PrivateSendQuote;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class QuoteApiTest extends TestCase
{
    use EnablesPrivateSend;
    use PreventsRealHttp;

    private const BASE = '/api/v1/private-send';

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        $this->enablePrivateSend();
        $this->allowPrivateSendIn('US');
    }

    private function body(array $o = []): array
    {
        return array_merge(['asset' => 'USDT', 'network' => 'TRX', 'receive_amount' => '100.00'], $o);
    }

    public function test_user_quote_is_created_with_decimal_strings_and_no_token(): void
    {
        Sanctum::actingAs($this->makeUser(['country' => 'US']));

        $res = $this->postJson(self::BASE.'/quote', $this->body())->assertCreated();

        $res->assertJsonPath('asset', 'USDT')
            ->assertJsonPath('network', 'TRX')
            ->assertJsonPath('receive_amount', '100.00000000')
            ->assertJsonPath('deposit_amount', '101.01000000')
            ->assertJsonPath('fee.amount', '1.01000000')
            ->assertJsonPath('fee.level', 'ok');
        $this->assertArrayNotHasKey('access_token', $res->json());
        $this->assertStringContainsString('does not guarantee anonymity', (string) $res->json('notice'));
        $quote = PrivateSendQuote::query()->where('uuid', $res->json('id'))->firstOrFail();
        $this->assertSame('mock', $quote->provider_mode);
        $this->assertNotNull($quote->user_id);
        $this->assertNull($quote->access_token_hash);
        Http::assertNothingSent();
    }

    public function test_guest_quote_returns_a_token_once_and_stores_only_its_hash(): void
    {
        $this->enablePrivateSend(['private_send.guests_enabled' => true]);
        $this->trustCountryHeader();

        $res = $this->postJson(self::BASE.'/quote', $this->body(), ['CF-IPCountry' => 'US'])->assertCreated();

        $token = (string) $res->json('access_token');
        $this->assertSame(40, strlen($token));
        $quote = PrivateSendQuote::query()->where('uuid', $res->json('id'))->firstOrFail();
        $this->assertSame(hash('sha256', $token), $quote->access_token_hash);
        $this->assertNull($quote->user_id);
        $this->assertStringNotContainsString($quote->access_token_hash, $res->getContent());
    }

    public function test_guests_disabled_refuses_guest_quotes(): void
    {
        $this->postJson(self::BASE.'/quote', $this->body(), ['CF-IPCountry' => 'US'])
            ->assertForbidden()->assertJsonPath('code', 'PRIVATE_SEND_GUESTS_DISABLED');
    }

    public function test_no_jurisdiction_row_denies_users(): void
    {
        Sanctum::actingAs($this->makeUser(['country' => 'DE']));

        $this->postJson(self::BASE.'/quote', $this->body())
            ->assertForbidden()->assertJsonPath('code', 'JURISDICTION_BLOCKED');
        $this->assertSame(0, PrivateSendQuote::query()->count());
    }

    public function test_guest_without_trusted_country_is_denied(): void
    {
        $this->enablePrivateSend(['private_send.guests_enabled' => true]);

        $this->postJson(self::BASE.'/quote', $this->body(), ['CF-IPCountry' => 'US'])
            ->assertForbidden()->assertJsonPath('code', 'JURISDICTION_BLOCKED');
    }

    public function test_fee_at_or_above_block_threshold_is_refused_with_the_fee_block(): void
    {
        config(['private_send.quote.fee_warn_percent' => '0.5', 'private_send.quote.fee_block_percent' => '1']);
        Sanctum::actingAs($this->makeUser(['country' => 'US']));

        $this->postJson(self::BASE.'/quote', $this->body())
            ->assertStatus(422)
            ->assertJsonPath('code', 'PRIVATE_SEND_FEE_TOO_HIGH')
            ->assertJsonPath('fee.level', 'block')
            ->assertJsonPath('fee.block_threshold_percent', '1');
        $this->assertSame(0, PrivateSendQuote::query()->count());
    }

    public function test_fee_between_thresholds_is_a_warning(): void
    {
        config(['private_send.quote.fee_warn_percent' => '0.5', 'private_send.quote.fee_block_percent' => '15']);
        Sanctum::actingAs($this->makeUser(['country' => 'US']));

        $this->postJson(self::BASE.'/quote', $this->body())->assertCreated()->assertJsonPath('fee.level', 'warning');
    }

    public function test_amount_limits_and_format_are_enforced(): void
    {
        Sanctum::actingAs($this->makeUser(['country' => 'US']));

        $this->postJson(self::BASE.'/quote', $this->body(['receive_amount' => '1']))
            ->assertStatus(422)->assertJsonPath('code', 'PRIVATE_SEND_AMOUNT_TOO_SMALL');
        $this->postJson(self::BASE.'/quote', $this->body(['receive_amount' => '100001']))
            ->assertStatus(422)->assertJsonPath('code', 'PRIVATE_SEND_AMOUNT_TOO_LARGE');
        $this->postJson(self::BASE.'/quote', $this->body(['receive_amount' => 100]))
            ->assertStatus(422)->assertJsonPath('code', 'PRIVATE_SEND_VALIDATION_FAILED');
        $this->postJson(self::BASE.'/quote', $this->body(['receive_amount' => '100.123456789']))
            ->assertStatus(422)->assertJsonPath('code', 'PRIVATE_SEND_VALIDATION_FAILED');
        $this->postJson(self::BASE.'/quote', $this->body(['receive_amount' => '1e3']))
            ->assertStatus(422)->assertJsonPath('code', 'PRIVATE_SEND_VALIDATION_FAILED');
    }

    public function test_disabled_and_unknown_assets_are_unsupported(): void
    {
        Sanctum::actingAs($this->makeUser(['country' => 'US']));

        $this->postJson(self::BASE.'/quote', $this->body(['asset' => 'XMR', 'network' => 'XMR']))
            ->assertStatus(422)->assertJsonPath('code', 'PRIVATE_SEND_ASSET_UNSUPPORTED');
        $this->postJson(self::BASE.'/quote', $this->body(['asset' => 'USDT', 'network' => 'SOL']))
            ->assertStatus(422)->assertJsonPath('code', 'PRIVATE_SEND_ASSET_UNSUPPORTED');
    }

    public function test_create_disabled_pauses_quotes(): void
    {
        config(['private_send.create_enabled' => false]);
        Sanctum::actingAs($this->makeUser(['country' => 'US']));

        $this->postJson(self::BASE.'/quote', $this->body())
            ->assertStatus(503)->assertJsonPath('code', 'PRIVATE_SEND_DISABLED');
    }

    public function test_quote_response_never_carries_the_provider_rate_id_or_hashes(): void
    {
        Sanctum::actingAs($this->makeUser(['country' => 'US']));

        $res = $this->postJson(self::BASE.'/quote', $this->body())->assertCreated();

        $quote = PrivateSendQuote::query()->where('uuid', $res->json('id'))->firstOrFail();
        $this->assertStringNotContainsString($quote->getRawOriginal('provider_rate_id'), $res->getContent());
        $this->assertArrayNotHasKey('provider_rate_id', $res->json());
        $this->assertArrayNotHasKey('ip_bucket_hash', $res->json());
    }
}
