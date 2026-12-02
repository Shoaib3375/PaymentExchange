<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * FE-M09a: Step-up authentication token store.
 *
 * Tokens are keyed as: stepup:{userId}:{action}:{sessionId}
 * Stored in Redis cache with a configurable TTL (default 15 minutes).
 *
 * No PII is stored — only the opaque key signals that the user passed
 * the step-up challenge for a given (action, session) pair.
 */
final class StepUpAuthService
{
    private const KEY_PREFIX = 'stepup';

    /**
     * Issue a step-up token for the given user/action/session triple.
     *
     * @param  int  $ttlSeconds  Seconds until the token expires.
     */
    public function issue(int|string $userId, string $action, string $sessionId, int $ttlSeconds): void
    {
        Cache::put(
            $this->key($userId, $action, $sessionId),
            true,
            now()->addSeconds($ttlSeconds),
        );
    }

    /**
     * Validate whether a step-up token exists and has not expired.
     */
    public function validate(int|string $userId, string $action, string $sessionId): bool
    {
        return Cache::has($this->key($userId, $action, $sessionId));
    }

    /**
     * Revoke a step-up token immediately.
     */
    public function revoke(int|string $userId, string $action, string $sessionId): void
    {
        Cache::forget($this->key($userId, $action, $sessionId));
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function key(int|string $userId, string $action, string $sessionId): string
    {
        return implode(':', [self::KEY_PREFIX, $userId, $action, $sessionId]);
    }
}
