<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\PrivateSend\Enums\ProviderErrorKind;
use App\Domain\PrivateSend\Providers\ChangeNowErrorClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\LoadsFixtures;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class ErrorClassifierTest extends TestCase
{
    use LoadsFixtures;
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    /** @return array<string, array{int, string, ProviderErrorKind}> */
    public static function rows(): array
    {
        return [
            '200 json' => [200, '{"id":"x"}', ProviderErrorKind::Ok],
            '200 not json' => [200, '<html>', ProviderErrorKind::Malformed],
            '200 empty' => [200, '', ProviderErrorKind::Malformed],
            '400 too small' => [400, '{"error":"BAD_PARAMS","message":"amountTo is too small"}', ProviderErrorKind::AmountTooSmall],
            '400 unsupported' => [400, '{"error":"BAD_PARAMS","message":"Currency foo is not supported"}', ProviderErrorKind::AssetUnsupported],
            '400 invalid address' => [400, '{"error":"BAD_PARAMS","message":"0xabc is not valid ETH address"}', ProviderErrorKind::RecipientInvalid],
            '400 rate id error' => [400, '{"error":"rate_id_not_found_or_expired","message":"x"}', ProviderErrorKind::RateExpired],
            '400 rate message' => [400, '{"error":"BAD_PARAMS","message":"Rate expired"}', ProviderErrorKind::RateExpired],
            '400 numeric 404' => [400, '{"error":404,"message":"Request failed with status 404 Not Found Info: Not Found"}', ProviderErrorKind::NotFound],
            '400 string 404' => [400, '{"error":"404","message":"x"}', ProviderErrorKind::NotFound],
            '400 message 404 only' => [400, '{"error":"x","message":"Request failed with status 404 Not Found"}', ProviderErrorKind::NotFound],
            '400 bad id' => [400, '{"error":"not_valid_params","message":"Not valid ID"}', ProviderErrorKind::BadId],
            '400 other' => [400, '{"error":"BAD_PARAMS","message":"currency is invalid"}', ProviderErrorKind::BadParams],
            '400 not json' => [400, 'Bad Request', ProviderErrorKind::BadParams],
            '401 text/plain' => [401, 'Unauthorized', ProviderErrorKind::Auth],
            '401 json' => [401, '{"error":"x"}', ProviderErrorKind::Auth],
            '403' => [403, '{"error":"forbidden","message":"The transaction was made from another api key"}', ProviderErrorKind::Forbidden],
            '404 text' => [404, 'Not Found', ProviderErrorKind::PathError],
            '405 text' => [405, 'Method Not Allowed', ProviderErrorKind::PathError],
            '429' => [429, '', ProviderErrorKind::RateLimited],
            '500' => [500, 'boom', ProviderErrorKind::Server],
            '503' => [503, '', ProviderErrorKind::Server],
            '418 other 4xx' => [418, '', ProviderErrorKind::Malformed],
        ];
    }

    #[DataProvider('rows')]
    public function test_classification_table(int $status, string $body, ProviderErrorKind $expected): void
    {
        $this->assertSame($expected, (new ChangeNowErrorClassifier)->classify($status, $body)['kind']);
    }

    public function test_http_status_wins_over_body(): void
    {
        $c = new ChangeNowErrorClassifier;

        $this->assertSame(ProviderErrorKind::Server, $c->classify(500, '{"error":404}')['kind']);
        $this->assertSame(ProviderErrorKind::Auth, $c->classify(401, '{"error":404}')['kind']);
    }

    public function test_retry_after_is_read_only_for_numeric_values(): void
    {
        $c = new ChangeNowErrorClassifier;

        $this->assertSame(30, $c->classify(429, '', '30')['retryAfter']);
        $this->assertNull($c->classify(429, '', null)['retryAfter']);
        $this->assertNull($c->classify(429, '', 'Wed, 21 Oct 2027 07:28:00 GMT')['retryAfter']);
        $this->assertNull($c->classify(500, '', '30')['retryAfter']);
    }

    public function test_only_documented_refusals_prove_a_create_did_not_happen(): void
    {
        $proves = array_values(array_filter(ProviderErrorKind::cases(), fn (ProviderErrorKind $k) => $k->provesCreateNotCreated()));

        $this->assertEqualsCanonicalizing([
            ProviderErrorKind::AmountTooSmall, ProviderErrorKind::AssetUnsupported, ProviderErrorKind::RecipientInvalid,
            ProviderErrorKind::RateExpired, ProviderErrorKind::BadParams, ProviderErrorKind::Auth,
            ProviderErrorKind::Forbidden, ProviderErrorKind::RateLimited,
        ], $proves);
        foreach ([ProviderErrorKind::Server, ProviderErrorKind::Timeout, ProviderErrorKind::Malformed, ProviderErrorKind::PathError, ProviderErrorKind::NotFound, ProviderErrorKind::Ok] as $ambiguous) {
            $this->assertFalse($ambiguous->provesCreateNotCreated(), $ambiguous->value);
        }
    }

    public function test_fixture_files_classify_as_documented(): void
    {
        $c = new ChangeNowErrorClassifier;

        $this->assertSame(ProviderErrorKind::Auth, $c->classify(401, $this->fixture('unauthorized_401.txt'))['kind']);
        $this->assertSame(ProviderErrorKind::PathError, $c->classify(404, $this->fixture('not_found_404.txt'))['kind']);
        $this->assertSame(ProviderErrorKind::RecipientInvalid, $c->classify(400, $this->fixture('create_400_invalid_address.json'))['kind']);
        $this->assertSame(ProviderErrorKind::NotFound, $c->classify(400, $this->fixture('status_400_not_found.json'))['kind']);
    }
}
