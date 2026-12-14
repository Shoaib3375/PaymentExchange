<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\PrivateSend\Models\PrivateSendQuote;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class CountryNameJurisdictionTest extends TestCase
{
    use EnablesPrivateSend;
    use PreventsRealHttp;

    private const QUOTE = '/api/v1/private-send/quote';

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        $this->enablePrivateSend();
        $this->allowPrivateSendIn('BD');
    }

    private function body(): array
    {
        return ['asset' => 'USDT', 'network' => 'TRX', 'receive_amount' => '100.00'];
    }

    public static function allowedCountries(): array
    {
        return [['Bangladesh'], ['bangladesh'], ['BD'], ['BGD'], ['  Bangladesh ']];
    }

    #[DataProvider('allowedCountries')]
    public function test_user_whose_country_resolves_to_bd_gets_a_mock_quote(string $country): void
    {
        Sanctum::actingAs($this->makeUser(['country' => $country]));

        $res = $this->postJson(self::QUOTE, $this->body())->assertCreated();

        $this->assertNotNull($res->json('deposit_amount'));
        $this->assertSame('mock', PrivateSendQuote::query()->where('uuid', $res->json('id'))->firstOrFail()->provider_mode);
        Http::assertNothingSent();
    }

    public static function blockedCountries(): array
    {
        return [['Atlantis'], ['United States'], ['XX']];
    }

    #[DataProvider('blockedCountries')]
    public function test_user_whose_country_is_unknown_or_has_no_rule_is_blocked(string $country): void
    {
        Sanctum::actingAs($this->makeUser(['country' => $country]));

        $this->postJson(self::QUOTE, $this->body())
            ->assertForbidden()->assertJsonPath('code', 'JURISDICTION_BLOCKED');

        $this->assertSame(0, PrivateSendQuote::query()->count());
    }
}
