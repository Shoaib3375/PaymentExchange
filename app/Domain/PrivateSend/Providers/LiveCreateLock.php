<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Providers;

use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Domain\PrivateSend\Exceptions\LiveCreateLockedException;
use App\Domain\PrivateSend\PrivateSendFlags;
use Throwable;

/**
 * The live-create lock (design D4). A real POST to ChangeNOW is possible only when every condition holds:
 * flag on, mode live, live_create_enabled, create_enabled, a screening driver other than null, and the owner is an
 * allow-listed user (an empty list means nobody, guests are never allowed). The resolver and the real adapter both
 * call this, so the lock is enforced twice.
 */
final class LiveCreateLock
{
    /** @return list<string> keys of the conditions that are not met; empty means unlocked */
    public function failedConditions(?int $ownerUserId, bool $ownerIsGuest): array
    {
        $failed = [];

        if (! PrivateSendFlags::enabled()) {
            $failed[] = 'flag_disabled';
        }
        if (PrivateSendFlags::modeConfigured() !== PrivateSendFlags::MODE_LIVE) {
            $failed[] = 'mode_not_live';
        }
        if (! PrivateSendFlags::liveCreateEnabled()) {
            $failed[] = 'live_create_disabled';
        }
        if (! PrivateSendFlags::createEnabled()) {
            $failed[] = 'create_disabled';
        }
        if ($this->screeningDriver() === null || $this->screeningDriver() === 'null') {
            $failed[] = 'screening_unavailable';
        }
        if ($ownerIsGuest || $ownerUserId === null) {
            $failed[] = 'guest_not_allowed';
        } elseif (! in_array($ownerUserId, PrivateSendFlags::liveCreateAllowUserIds(), true)) {
            $failed[] = 'user_not_allowlisted';
        }

        return $failed;
    }

    public function allows(?int $ownerUserId, bool $ownerIsGuest): bool
    {
        return $this->failedConditions($ownerUserId, $ownerIsGuest) === [];
    }

    /** @throws LiveCreateLockedException */
    public function assertAllows(?int $ownerUserId, bool $ownerIsGuest): void
    {
        $failed = $this->failedConditions($ownerUserId, $ownerIsGuest);
        if ($failed !== []) {
            throw new LiveCreateLockedException($failed);
        }
    }

    private function screeningDriver(): ?string
    {
        try {
            return app(SanctionsScreeningInterface::class)->driver();
        } catch (Throwable) {
            return null;
        }
    }
}
