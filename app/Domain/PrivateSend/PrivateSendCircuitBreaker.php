<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Domain\PrivateSend\Enums\ProviderErrorKind;
use Illuminate\Support\Facades\Cache;

/**
 * Cache-backed breaker private to this module (never LiquidityProvider). Counts consecutive Server, Timeout,
 * Auth, PathError and Forbidden outcomes, opens after 5 for 60 seconds, then lets one probe through: a failure
 * of the probe reopens immediately. Advisory only: Redis is allkeys-lru, so correctness never depends on it.
 * It only gates new quotes and creates, never polling.
 */
final class PrivateSendCircuitBreaker
{
    public const THRESHOLD = 5;

    public const OPEN_SECONDS = 60;

    private const FAILURES = 'private_send:breaker:failures';

    private const OPEN_UNTIL = 'private_send:breaker:open_until';

    private const TRIPPED = 'private_send:breaker:tripped';

    public function isOpen(): bool
    {
        $until = Cache::get(self::OPEN_UNTIL);

        return is_int($until) && $until > time();
    }

    public function recordFailure(ProviderErrorKind $kind): void
    {
        if (! $kind->countsAsProviderFailure()) {
            return;
        }

        Cache::add(self::FAILURES, 0, 300);
        $count = (int) Cache::increment(self::FAILURES);

        if ($count >= self::THRESHOLD || Cache::has(self::TRIPPED)) {
            Cache::put(self::OPEN_UNTIL, time() + self::OPEN_SECONDS, 3600);
            Cache::put(self::TRIPPED, 1, 3600);
            Cache::forget(self::FAILURES);
        }
    }

    public function recordSuccess(): void
    {
        Cache::forget(self::FAILURES);
        Cache::forget(self::TRIPPED);
        Cache::forget(self::OPEN_UNTIL);
    }
}
