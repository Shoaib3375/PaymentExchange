<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class ConfigDefaultsTest extends TestCase
{
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    public function test_safe_defaults(): void
    {
        $this->assertFalse(config('private_send.enabled'));
        $this->assertSame('mock', config('private_send.mode'));
        $this->assertFalse(config('private_send.live_create_enabled'));
        $this->assertSame([], config('private_send.live_create_allow_user_ids'));
        $this->assertFalse(config('private_send.guests_enabled'));
        $this->assertFalse(config('private_send.outbox_enabled'));
        $this->assertFalse(config('private_send.compliance_attested'));
        $this->assertFalse(config('private_send.provider.forward_end_user_ip'));
        $this->assertFalse(config('private_send.provider.validate_with_provider'));
        $this->assertSame('/v2/exchange/by-id', config('private_send.provider.status_path'));
        $this->assertSame('5', config('private_send.quote.fee_warn_percent'));
        $this->assertSame('15', config('private_send.quote.fee_block_percent'));
        $this->assertNull(config('private_send.retention.sensitive_days'));
    }

    public function test_xmr_is_disabled_and_status_path_has_no_api_key_placeholder(): void
    {
        $xmr = collect(config('private_send.assets'))->firstWhere('code', 'XMR');
        $this->assertFalse($xmr['enabled']);
        $this->assertStringNotContainsString('key', strtolower((string) config('private_send.provider.status_path')));
    }

    public function test_env_is_read_only_in_config_file(): void
    {
        $root = dirname(__DIR__, 3);
        $files = array_merge(
            glob($root.'/app/Domain/PrivateSend/**/*.php') ?: [],
            glob($root.'/app/Domain/PrivateSend/*.php') ?: [],
            glob($root.'/app/Providers/PrivateSendServiceProvider.php') ?: [],
        );
        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('/\benv\(/', (string) file_get_contents($file), $file);
        }
    }
}
