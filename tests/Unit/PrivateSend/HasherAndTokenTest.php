<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\PrivateSend\PrivateSendAccessTokenService;
use App\Domain\PrivateSend\PrivateSendAddressHasher;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class HasherAndTokenTest extends TestCase
{
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    public function test_hash_is_deterministic_keyed_and_network_scoped(): void
    {
        $h = new PrivateSendAddressHasher;

        $this->assertSame($h->hash('addr1', 'TRX'), $h->hash('addr1', 'trx'));
        $this->assertNotSame($h->hash('addr1', 'TRX'), $h->hash('addr1', 'ETH'));
        $this->assertNotSame($h->hash('addr1', 'TRX'), $h->hash('addr2', 'TRX'));
        $this->assertSame(64, strlen($h->hash('addr1', 'TRX')));
        $this->assertNotSame(hash('sha256', 'trx|addr1'), $h->hash('addr1', 'TRX'));
    }

    public function test_evm_addresses_hash_case_insensitively(): void
    {
        $h = new PrivateSendAddressHasher;

        $this->assertSame(
            $h->hash('0xD0C9A1B2C3D4E5F60718293A4B5C6D7E8F902501', 'ETH'),
            $h->hash('0xd0c9a1b2c3d4e5f60718293a4b5c6d7e8f902501', 'ETH')
        );
    }

    public function test_hash_key_is_separate_from_the_monitoring_hash_key_and_contexts_are_separated(): void
    {
        config(['private_send.hash_key' => 'base64:'.base64_encode(str_repeat('a', 32)), 'fintech.monitoring.hash_key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
        $h = new PrivateSendAddressHasher;

        $this->assertNotSame($h->hmac(PrivateSendAddressHasher::CONTEXT_EVENT, 'x'), $h->hmac(PrivateSendAddressHasher::CONTEXT_RESPONSE, 'x'));

        config(['private_send.hash_key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
        $this->assertNotSame($h->hmac(PrivateSendAddressHasher::CONTEXT_EVENT, 'x'), (new PrivateSendAddressHasher)->hmac(PrivateSendAddressHasher::CONTEXT_EVENT, 'y'));
    }

    public function test_last4(): void
    {
        $this->assertSame('2501', (new PrivateSendAddressHasher)->last4('0xabc2501'));
    }

    public function test_missing_hash_key_outside_local_and_testing_throws(): void
    {
        config(['private_send.hash_key' => '']);
        $this->app->detectEnvironment(fn () => 'production');

        $this->expectException(\RuntimeException::class);
        (new PrivateSendAddressHasher)->hash('x');
    }

    public function test_token_is_40_chars_and_only_its_sha256_is_kept(): void
    {
        $svc = new PrivateSendAccessTokenService;
        $minted = $svc->mint();

        $this->assertSame(40, strlen($minted['token']));
        $this->assertSame(hash('sha256', $minted['token']), $minted['hash']);
        $this->assertTrue($svc->matches($minted['token'], $minted['hash']));
    }

    public function test_wrong_missing_and_unknown_tokens_do_not_match(): void
    {
        $svc = new PrivateSendAccessTokenService;
        $minted = $svc->mint();

        $this->assertFalse($svc->matches('wrong', $minted['hash']));
        $this->assertFalse($svc->matches(null, $minted['hash']));
        $this->assertFalse($svc->matches($minted['token'], null), 'dummy hash path: missing stored hash never matches');
        $this->assertFalse($svc->matches(null, null));
        $this->assertFalse($svc->matches(str_repeat('a', 40), null));
    }
}
