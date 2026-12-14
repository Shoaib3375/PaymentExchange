<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\PrivateSend\PrivateSendFlags;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class FlagsTest extends TestCase
{
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    public function test_defaults(): void
    {
        $this->assertFalse(PrivateSendFlags::enabled());
        $this->assertSame('mock', PrivateSendFlags::mode());
        $this->assertTrue(PrivateSendFlags::createEnabled());
        $this->assertFalse(PrivateSendFlags::liveCreateEnabled());
        $this->assertFalse(PrivateSendFlags::guestsEnabled());
        $this->assertFalse(PrivateSendFlags::outboxEnabled());
        $this->assertSame([], PrivateSendFlags::liveCreateAllowUserIds());
    }

    public function test_unknown_mode_falls_back_to_mock(): void
    {
        config(['private_send.mode' => 'production-ish']);

        $this->assertSame('mock', PrivateSendFlags::mode());
        $this->assertFalse(PrivateSendFlags::modeIsValid());
    }

    public function test_known_modes_pass_through(): void
    {
        foreach (['mock', 'sandbox', 'live'] as $mode) {
            config(['private_send.mode' => $mode]);
            $this->assertSame($mode, PrivateSendFlags::mode());
        }
    }

    public function test_only_boolean_true_enables_flags(): void
    {
        config(['private_send.enabled' => 'true']);
        $this->assertFalse(PrivateSendFlags::enabled());

        config(['private_send.enabled' => true]);
        $this->assertTrue(PrivateSendFlags::enabled());
    }
}
