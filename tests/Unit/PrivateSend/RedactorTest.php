<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\PrivateSend\PrivateSendAddressHasher;
use App\Domain\PrivateSend\PrivateSendRedactor;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class RedactorTest extends TestCase
{
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    private const ETH = '0xd0c9a1b2c3d4e5f60718293a4b5c6d7e8f902501';

    private const BTC = 'bc1qz8abcdefghjklmnpqrstuvwxyz0123456789dwn';

    public function test_error_message_echoing_an_address_is_scrubbed(): void
    {
        $r = new PrivateSendRedactor([self::BTC]);

        $out = $r->scrubText(self::BTC.' is not valid ETH address');

        $this->assertStringNotContainsString(self::BTC, $out);
        $this->assertStringContainsString('is not valid ETH address', $out);
    }

    public function test_address_shapes_are_scrubbed_even_when_not_known(): void
    {
        $r = new PrivateSendRedactor;
        $samples = [
            self::ETH,
            self::BTC,
            '1BoatSLRHtKNngkdXEeobR76b53LETtpyT',
            'TJRabPrwbZy45sbavfcjinPJC18kjpRTv8',
            'GAAZI4TCR3TY5OJHCTJC2A4QSY6CJWJH5IAJTGKIN2ER7LBNVKOCCWN7',
            'EQDtFpEwcFAEcRe5mLVh2N6C0x-_hJEM7W61_JLnSF74p4q2',
        ];
        foreach ($samples as $s) {
            $this->assertStringNotContainsString($s, $r->scrubText("bad value {$s} here"), $s);
        }
    }

    public function test_known_values_are_scrubbed_in_free_text_even_when_short(): void
    {
        $r = new PrivateSendRedactor(['memo-77']);

        $this->assertSame('tag [ADDR] rejected', $r->scrubText('tag memo-77 rejected'));
    }

    public function test_api_key_value_is_scrubbed(): void
    {
        config(['providers.changenow.api_key' => 'k-secret-123']);

        $this->assertStringNotContainsString('k-secret-123', (new PrivateSendRedactor)->scrubText('Header was k-secret-123 ok'));
    }

    public function test_sensitive_keys_are_replaced_recursively_and_case_insensitively(): void
    {
        $r = new PrivateSendRedactor;
        $out = $r->redactArray([
            'id' => 'abc123',
            'PayinAddress' => self::ETH,
            'nested' => ['payoutHash' => 'deadbeef', 'rateId' => 'RATE', 'x-changenow-api-key' => 'k', 'ok' => 'fine'],
            'message' => self::BTC.' is not valid',
            'userId' => 'u-1',
            'amount' => '10.5',
        ]);
        $json = json_encode($out);

        $this->assertSame('abc123', $out['id']);
        $this->assertSame('10.5', $out['amount']);
        $this->assertSame('fine', $out['nested']['ok']);
        foreach ([self::ETH, self::BTC, 'deadbeef', 'RATE', 'u-1'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, $secret);
        }
    }

    public function test_address_keys_become_hash_prefix_and_last4_when_a_hasher_is_given(): void
    {
        $r = new PrivateSendRedactor([], new PrivateSendAddressHasher);
        $out = $r->redactArray(['payoutAddress' => self::ETH]);

        $this->assertSame('2501', $out['payoutAddress']['last4']);
        $this->assertSame(12, strlen($out['payoutAddress']['hash']));
        $this->assertStringNotContainsString(self::ETH, json_encode($out));
    }

    public function test_non_string_values_pass_through(): void
    {
        $this->assertSame(['a' => 1, 'b' => true, 'c' => null], (new PrivateSendRedactor)->redactArray(['a' => 1, 'b' => true, 'c' => null]));
    }
}
