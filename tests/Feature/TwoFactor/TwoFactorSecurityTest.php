<?php

namespace Tests\Feature\TwoFactor;

use App\Models\UserTwoFactor;
use App\Services\Security\TwoFactor\TwoFactorChallengeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TwoFactorSecurityTest extends TestCase
{
    /**
     * Clear the cache before each test so rate-limiter counters from other tests
     * do not bleed through (CACHE_STORE=array persists across the whole PHPUnit run).
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }
    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Enable 2FA for a user, return user + recovery codes + password.
     *
     * @return array{user: \App\Models\User, recovery_codes: string[], password: string}
     */
    private function enableTwoFactor(string $password = 'password123'): array
    {
        $user = $this->makeUser(['password' => Hash::make($password)]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/setup')
            ->assertStatus(200);

        $tf          = UserTwoFactor::where('user_id', $user->id)->first();
        $plainSecret = $tf->pending_secret; // encrypted cast auto-decrypts

        /** @var \PragmaRX\Google2FA\Google2FA $g2fa */
        $g2fa = app(\PragmaRX\Google2FA\Google2FA::class);
        $code = $g2fa->getCurrentOtp($plainSecret);

        $enableResponse = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/enable', ['code' => $code])
            ->assertStatus(200);

        $recoveryCodes = $enableResponse->json('data.recovery_codes');

        return ['user' => $user, 'recovery_codes' => $recoveryCodes, 'password' => $password];
    }

    /**
     * Login and return the challenge_token for a 2FA-enabled user.
     */
    private function loginForChallenge(\App\Models\User $user, string $password = 'password123'): string
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'login'    => $user->email,
            'password' => $password,
        ]);

        $response->assertStatus(200)
            ->assertJsonFragment(['requires_2fa' => true]);

        return $response->json('challenge_token');
    }

    // ── Tests ─────────────────────────────────────────────────────────────────

    public function test_replay_protection_rejects_same_step_twice(): void
    {
        ['user' => $user, 'password' => $password] = $this->enableTwoFactor();

        // Step 1 — do a successful verify to record the last_used_step
        $challengeToken1 = $this->loginForChallenge($user, $password);

        $tf   = UserTwoFactor::where('user_id', $user->id)->first();
        /** @var \PragmaRX\Google2FA\Google2FA $g2fa */
        $g2fa = app(\PragmaRX\Google2FA\Google2FA::class);
        $code = $g2fa->getCurrentOtp($tf->secret);

        $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_token' => $challengeToken1,
            'code'            => $code,
        ])->assertStatus(200);

        // Step 2 — record the step that was just used
        $tf->refresh();
        $usedStep = $tf->last_used_step;
        $this->assertNotNull($usedStep, 'last_used_step should be recorded after verify');

        // Step 3 — get a NEW challenge and manually set last_used_step to the CURRENT
        //          time counter so the same TOTP code will appear to be "already used"
        $currentStep = (int) floor(time() / 30);
        $tf->update(['last_used_step' => $currentStep]);

        $challengeToken2 = $this->loginForChallenge($user, $password);

        // The same OTP for the current 30-second window should be rejected
        // because last_used_step is set to this window's counter.
        $replayCode = $g2fa->getCurrentOtp($tf->secret);

        $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_token' => $challengeToken2,
            'code'            => $replayCode,
        ])->assertStatus(422);
    }

    public function test_rate_limiting_on_verify_endpoint(): void
    {
        // The '2fa-verify' rate limiter allows 10 requests per minute per IP.
        // The 11th request must receive 429 Too Many Requests.
        // Note: in testing, CACHE_STORE=array so the rate limiter persists
        // across requests within this test run.

        $lastResponse = null;

        for ($i = 1; $i <= 11; $i++) {
            $lastResponse = $this->postJson('/api/v1/auth/2fa/verify', [
                'challenge_token' => str_repeat('a', 40),
                'code'            => '123456',
            ]);
        }

        $lastResponse->assertStatus(429);
    }

    public function test_expired_challenge_token_rejected(): void
    {
        ['user' => $user, 'password' => $password] = $this->enableTwoFactor();

        // Create a challenge token and then manually delete it from the cache
        // to simulate expiry.
        $challengeToken = $this->loginForChallenge($user, $password);

        /** @var TwoFactorChallengeService $challengeService */
        $challengeService = app(TwoFactorChallengeService::class);
        $challengeService->consumeChallenge($challengeToken); // deletes from cache

        $tf   = UserTwoFactor::where('user_id', $user->id)->first();
        /** @var \PragmaRX\Google2FA\Google2FA $g2fa */
        $g2fa = app(\PragmaRX\Google2FA\Google2FA::class);
        $code = $g2fa->getCurrentOtp($tf->secret);

        $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_token' => $challengeToken,
            'code'            => $code,
        ])->assertStatus(422);
    }

    public function test_regenerate_recovery_codes_invalidates_old_codes(): void
    {
        $password = 'password123';
        ['user' => $user, 'recovery_codes' => $oldCodes] = $this->enableTwoFactor($password);

        $tf          = UserTwoFactor::where('user_id', $user->id)->first();
        /** @var \PragmaRX\Google2FA\Google2FA $g2fa */
        $g2fa        = app(\PragmaRX\Google2FA\Google2FA::class);
        $totpCode    = $g2fa->getCurrentOtp($tf->secret);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/recovery-codes/regenerate', [
                'password' => $password,
                'code'     => $totpCode,
            ]);

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => ['recovery_codes']]);

        $newCodes = $response->json('data.recovery_codes');
        $this->assertCount(10, $newCodes);

        // New codes must differ from old codes
        $this->assertNotEquals(
            $oldCodes,
            $newCodes,
            'Regenerated codes must be different from the original codes'
        );

        // Verify that the old recovery code is no longer valid in the DB
        $tf->refresh();
        $storedHashes = $tf->recovery_codes;

        $oldCodeStillWorks = false;
        foreach ($storedHashes as $hash) {
            if ($hash !== null && Hash::check($oldCodes[0], $hash)) {
                $oldCodeStillWorks = true;
                break;
            }
        }

        $this->assertFalse($oldCodeStillWorks, 'Old recovery code should be invalidated after regeneration');
    }

    public function test_disable_with_recovery_code(): void
    {
        $password = 'password123';
        ['user' => $user, 'recovery_codes' => $recoveryCodes] = $this->enableTwoFactor($password);

        $firstCode = $recoveryCodes[0];

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/disable', [
                'password' => $password,
                'code'     => $firstCode,
                'type'     => 'recovery_code',
            ]);

        $response->assertStatus(200)
            ->assertJsonFragment(['success' => true]);

        $this->assertNull(
            UserTwoFactor::where('user_id', $user->id)->first(),
            'UserTwoFactor record should be deleted after disabling with recovery code'
        );
    }

    public function test_qr_code_not_exposed_after_enrollment(): void
    {
        ['user' => $user] = $this->enableTwoFactor();

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/auth/2fa/status');

        $response->assertStatus(200);

        $data = $response->json('data');

        $this->assertArrayNotHasKey(
            'qr_code',
            $data,
            'qr_code must not appear in the status response'
        );

        $this->assertArrayNotHasKey(
            'secret',
            $data,
            'secret must not appear in the status response'
        );
    }
}
