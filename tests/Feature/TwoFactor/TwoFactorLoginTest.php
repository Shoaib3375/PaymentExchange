<?php

namespace Tests\Feature\TwoFactor;

use App\Models\UserTwoFactor;
use App\Services\Security\TwoFactor\RecoveryCodeService;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TwoFactorLoginTest extends TestCase
{
    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Enable 2FA for a user and return the user + plaintext recovery codes.
     *
     * @return array{user: \App\Models\User, recovery_codes: string[], password: string}
     */
    private function enableTwoFactor(string $password = 'password123'): array
    {
        $user = $this->makeUser(['password' => Hash::make($password)]);

        // Setup — get pending secret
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

    public function test_login_with_2fa_enabled_returns_challenge_not_token(): void
    {
        ['user' => $user, 'password' => $password] = $this->enableTwoFactor();

        $response = $this->postJson('/api/v1/auth/login', [
            'login'    => $user->email,
            'password' => $password,
        ]);

        $response->assertStatus(200)
            ->assertJsonFragment([
                'success'      => true,
                'requires_2fa' => true,
                'expires_in'   => 300,
            ]);

        $challengeToken = $response->json('challenge_token');
        $this->assertIsString($challengeToken);
        $this->assertEquals(40, strlen($challengeToken), 'challenge_token should be 40 chars');

        // Must NOT contain a full access token
        $this->assertNull($response->json('token'), 'Response must not include a token when 2FA is required');
    }

    public function test_login_without_2fa_returns_token_directly(): void
    {
        $password = 'password123';
        $user     = $this->makeUser(['password' => Hash::make($password)]);

        $response = $this->postJson('/api/v1/auth/login', [
            'login'    => $user->email,
            'password' => $password,
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure(['token', 'user']);

        $this->assertNotNull($response->json('token'));
    }

    public function test_verify_with_valid_totp_issues_sanctum_token(): void
    {
        ['user' => $user, 'password' => $password] = $this->enableTwoFactor();

        $challengeToken = $this->loginForChallenge($user, $password);

        $tf   = UserTwoFactor::where('user_id', $user->id)->first();
        /** @var \PragmaRX\Google2FA\Google2FA $g2fa */
        $g2fa = app(\PragmaRX\Google2FA\Google2FA::class);
        $code = $g2fa->getCurrentOtp($tf->secret);

        $response = $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_token' => $challengeToken,
            'code'            => $code,
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure(['user', 'token']);

        $this->assertNotNull($response->json('token'));

        // HttpOnly auth_token cookie must be set
        $this->assertNotEmpty(
            $response->headers->getCookies(),
            'Response should set auth_token cookie'
        );

        $cookieNames = array_map(fn ($c) => $c->getName(), $response->headers->getCookies());
        $this->assertContains('auth_token', $cookieNames, 'auth_token cookie must be present');
    }

    public function test_verify_with_wrong_code_returns_422(): void
    {
        ['user' => $user, 'password' => $password] = $this->enableTwoFactor();

        $challengeToken = $this->loginForChallenge($user, $password);

        $response = $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_token' => $challengeToken,
            'code'            => '000000',
        ]);

        $response->assertStatus(422);
    }

    public function test_verify_challenge_is_single_use(): void
    {
        ['user' => $user, 'password' => $password] = $this->enableTwoFactor();

        $challengeToken = $this->loginForChallenge($user, $password);

        $tf   = UserTwoFactor::where('user_id', $user->id)->first();
        /** @var \PragmaRX\Google2FA\Google2FA $g2fa */
        $g2fa = app(\PragmaRX\Google2FA\Google2FA::class);
        $code = $g2fa->getCurrentOtp($tf->secret);

        // First verify — should succeed
        $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_token' => $challengeToken,
            'code'            => $code,
        ])->assertStatus(200);

        // Second verify with same challenge_token — should fail (consumed)
        $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_token' => $challengeToken,
            'code'            => $code,
        ])->assertStatus(422);
    }

    public function test_recovery_code_flow(): void
    {
        ['user' => $user, 'recovery_codes' => $recoveryCodes, 'password' => $password]
            = $this->enableTwoFactor();

        $challengeToken  = $this->loginForChallenge($user, $password);
        $firstPlainCode  = $recoveryCodes[0];

        $response = $this->postJson('/api/v1/auth/2fa/recovery', [
            'challenge_token' => $challengeToken,
            'recovery_code'   => $firstPlainCode,
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure(['user', 'token']);

        $this->assertNotNull($response->json('token'));

        // The used recovery slot (index 0) must now be null in the DB
        $tf     = UserTwoFactor::where('user_id', $user->id)->first();
        $stored = $tf->recovery_codes;
        $this->assertNull($stored[0], 'Used recovery code slot should be null after use');
    }

    public function test_recovery_code_is_single_use(): void
    {
        ['user' => $user, 'recovery_codes' => $recoveryCodes, 'password' => $password]
            = $this->enableTwoFactor();

        $firstPlainCode = $recoveryCodes[0];

        // First use — get a challenge
        $challengeToken1 = $this->loginForChallenge($user, $password);
        $this->postJson('/api/v1/auth/2fa/recovery', [
            'challenge_token' => $challengeToken1,
            'recovery_code'   => $firstPlainCode,
        ])->assertStatus(200);

        // Second use — get a new challenge and try the same code again
        $challengeToken2 = $this->loginForChallenge($user, $password);
        $this->postJson('/api/v1/auth/2fa/recovery', [
            'challenge_token' => $challengeToken2,
            'recovery_code'   => $firstPlainCode,
        ])->assertStatus(422);
    }
}
