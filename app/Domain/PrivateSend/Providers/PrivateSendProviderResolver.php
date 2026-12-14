<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Providers;

use App\Domain\PrivateSend\Contracts\PrivateSendProviderInterface;
use App\Domain\PrivateSend\Exceptions\LiveCreateLockedException;
use App\Domain\PrivateSend\PrivateSendFlags;

/**
 * Chooses the adapter from the mode. It is the only place that can hand out the real adapter for a create:
 * resolveForCreate() throws before returning it unless the live-create lock is satisfied.
 * Mock and sandbox can never reach the real adapter's create().
 */
final class PrivateSendProviderResolver
{
    public function __construct(
        private readonly MockPrivateSendAdapter $mock,
        private readonly ChangeNowPrivateSendAdapter $live,
        private readonly LiveCreateLock $lock,
    ) {}

    /** Adapter for estimates and status reads. */
    public function resolve(): PrivateSendProviderInterface
    {
        return match (PrivateSendFlags::mode()) {
            PrivateSendFlags::MODE_LIVE => $this->live,
            PrivateSendFlags::MODE_SANDBOX => new SandboxPrivateSendAdapter($this->live, $this->mock),
            default => $this->mock,
        };
    }

    /**
     * Adapter for reading the status of an existing transfer, chosen by the mode the transfer was created in
     * (not the current mode): a mock transfer id must never be sent to the real provider, and a live transfer
     * keeps being polled after the mode changes. Read-only: it never returns something that can create.
     */
    public function forStatus(string $transferMode): PrivateSendProviderInterface
    {
        return $transferMode === PrivateSendFlags::MODE_LIVE ? $this->live : $this->mock;
    }

    /**
     * Adapter for a create. In live mode this throws LiveCreateLockedException unless every lock condition holds.
     *
     * @throws LiveCreateLockedException
     */
    public function resolveForCreate(?int $ownerUserId, bool $ownerIsGuest): PrivateSendProviderInterface
    {
        if (PrivateSendFlags::mode() === PrivateSendFlags::MODE_LIVE) {
            $this->lock->assertAllows($ownerUserId, $ownerIsGuest);

            return $this->live;
        }

        return $this->resolve();
    }
}
