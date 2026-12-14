<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use Illuminate\Container\Attributes\Singleton;

/**
 * Which quote or transfer the next provider call belongs to. Services set it before a call so the adapter can tag
 * the redacted provider_events row. A container singleton, so the recorder sees what the service set.
 */
#[Singleton]
final class PrivateSendCallContext
{
    public ?int $quoteId = null;

    public ?int $transferId = null;

    public function set(?int $quoteId, ?int $transferId): void
    {
        $this->quoteId = $quoteId;
        $this->transferId = $transferId;
    }

    public function clear(): void
    {
        $this->quoteId = null;
        $this->transferId = null;
    }
}
