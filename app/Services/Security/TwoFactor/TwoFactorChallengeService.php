<?php

namespace App\Services\Security\TwoFactor;

use App\Models\User;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

/**
 * TwoFactorChallengeService — manages short-lived 2FA login challenge tokens.
 *
 * When a user passes credential validation but has 2FA enabled, the login
 * flow issues a challenge token (stored in Redis with 300-second TTL) instead
 * of a full access token. The user must supply a valid TOTP code to exchange
 * the challenge for a real access token.
 *
 * Token storage uses a SHA-256 hash of the token as the cache key so the raw
 * token is never persisted anywhere.
 */
class TwoFactorChallengeService
{
    /** Challenge TTL in seconds (5 minutes). */
    private const TTL = 300;

    public function __construct(
        private readonly CacheRepository $cache,
    ) {}

    /**
     * Create a new challenge token for the given user.
     *
     * @return string  40-character hex challenge token (not stored — hash stored in Redis).
     */
    public function createChallenge(User $user): string
    {
        $token = bin2hex(random_bytes(20));
        $key   = $this->getChallengeKey($token);

        $this->cache->put($key, json_encode([
            'user_id'    => $user->id,
            'created_at' => time(),
        ]), self::TTL);

        return $token;
    }

    /**
     * Validate a challenge token.
     *
     * Returns the User associated with the token, or null if the token
     * is not found or the user no longer exists.
     */
    public function validateChallenge(string $token): ?User
    {
        $key  = $this->getChallengeKey($token);
        $json = $this->cache->get($key);

        if ($json === null) {
            return null;
        }

        $data = json_decode($json, true);

        if (! isset($data['user_id'])) {
            return null;
        }

        return User::find($data['user_id']);
    }

    /**
     * Delete the challenge token from the cache (consume it).
     */
    public function consumeChallenge(string $token): void
    {
        $this->cache->forget($this->getChallengeKey($token));
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Derive the cache key for a given token.
     * Storing the hash means the raw token is never persisted.
     */
    private function getChallengeKey(string $token): string
    {
        return '2fa_challenge:' . hash('sha256', $token);
    }
}
