<?php

declare(strict_types=1);

namespace Tests\Support\PrivateSend;

trait LoadsFixtures
{
    protected function fixture(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/private_send/changenow/'.$name));
    }

    /** Make every lock condition true so a live create can proceed (still faked HTTP). */
    protected function unlockLiveCreate(int $userId = 42): void
    {
        config([
            'private_send.enabled' => true,
            'private_send.mode' => 'live',
            'private_send.live_create_enabled' => true,
            'private_send.create_enabled' => true,
            'private_send.live_create_allow_user_ids' => [$userId],
        ]);
        $this->fakeScreening('test_vendor');
    }
}
