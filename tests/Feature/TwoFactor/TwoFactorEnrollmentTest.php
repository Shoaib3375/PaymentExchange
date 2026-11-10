<?php

namespace Tests\Feature\TwoFactor;

use App\Models\UserTwoFactor;
use App\Services\Security\TwoFactor\TotpService;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TwoFactorEnrollmentTest extends TestCase
{
    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Call the setup endpoint and return the response + user.
     */
    private function doSetup(): array
    {
        $user = $this->makeUser(['password' => Hash::make('password123')]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/setup');

        return ['user' => $user, 'response' => $response];
    }

    /**
     * Enable 2FA completely for a user and return the plaintext recovery codes.
     *
     * @return array{user: \App\Models\User, recovery_codes: string[]}
     */
    private function doEnable(): array
    {
        ['user' => $user, 'response' => $setupResponse] = $this->doSetup();

        $setupResponse->assertStatus(200);

        $pendingSecret = $user->fresh()->twoFactor->getRawOriginal('pending_secret')
            ?? UserTwoFactor::where('user_id', $user->id)->value('pending_secret');

        // The model stores the encrypted value; retrieve the decrypted one via the model cast
        $tf            = UserTwoFactor::where('user_id', $user->id)->first();
        $plainSecret   = $tf->pending_secret; // cast:encrypted auto-decrypts

        /** @var TotpService $totp */
        $totp = app(TotpService::class);
        $code = app(\PragmaRX\Google2FA\Google2FA::class)->getCurrentOtp($plainSecret);

        $enableResponse = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/enable', ['code' => $code]);

        $enableResponse->assertStatus(200);

        $recoveryCodes = $enableResponse->json('data.recovery_codes');

        return ['user' => $user, 'recovery_codes' => $recoveryCodes];
    }

    // ── Tests ─────────────────────────────────────────────────────────────────

    public function test_setup_generates_qr_and_pending_secret(): void
    {
        ['user' => $user, 'response' => $response] = $this->doSetup();

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => ['qr_code', 'manual_key', 'issuer', 'expires_in'],
            ])
            ->assertJsonFragment([
                'success'    => true,
                'issuer'     => 'AGIO',
                'expires_in' => 600,
            ]);

        // QR code must be a data URI
        $qrCode = $response->json('data.qr_code');
        $this->assertStringStartsWith('data:image/', $qrCode);

        // DB record created with pending_secret; not yet enabled
        $tf = UserTwoFactor::where('user_id', $user->id)->first();
        $this->assertNotNull($tf, 'UserTwoFactor record should exist');
        $this->assertNotNull($tf->pending_secret, 'pending_secret should be set');
        $this->assertNull($tf->enabled_at, 'enabled_at should be null during enrollment');
    }

    public function test_enable_promotes_pending_to_active_and_returns_recovery_codes(): void
    {
        ['user' => $user, 'response' => $setupResponse] = $this->doSetup();
        $setupResponse->assertStatus(200);

        $tf          = UserTwoFactor::where('user_id', $user->id)->first();
        $plainSecret = $tf->pending_secret; // encrypted cast auto-decrypts

        /** @var \PragmaRX\Google2FA\Google2FA $g2fa */
        $g2fa = app(\PragmaRX\Google2FA\Google2FA::class);
        $code = $g2fa->getCurrentOtp($plainSecret);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/enable', ['code' => $code]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => ['recovery_codes'],
            ]);

        $recoveryCodes = $response->json('data.recovery_codes');
        $this->assertIsArray($recoveryCodes);
        $this->assertCount(10, $recoveryCodes);
        foreach ($recoveryCodes as $rc) {
            $this->assertIsString($rc);
            $this->assertNotEmpty($rc);
        }

        $tf->refresh();
        $this->assertNotNull($tf->enabled_at,     'enabled_at should be set after enable');
        $this->assertNotNull($tf->secret,          'secret should be set after enable');
        $this->assertNull($tf->pending_secret,     'pending_secret should be cleared');

        // recovery_codes in DB are individually hashed (not plaintext)
        $storedCodes = $tf->recovery_codes;
        $this->assertIsArray($storedCodes);
        $this->assertCount(10, $storedCodes);
        foreach ($storedCodes as $hashed) {
            $this->assertNotNull($hashed);
            $this->assertStringStartsWith('$2y$', $hashed, 'Each slot should be a bcrypt hash');
        }
    }

    public function test_enable_rejects_expired_pending_secret(): void
    {
        ['user' => $user, 'response' => $setupResponse] = $this->doSetup();
        $setupResponse->assertStatus(200);

        // Manually expire the pending enrollment
        UserTwoFactor::where('user_id', $user->id)
            ->update(['pending_expires_at' => now()->subMinutes(1)]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/enable', ['code' => '123456']);

        $response->assertStatus(422);
    }

    public function test_enable_rejects_wrong_code(): void
    {
        ['user' => $user, 'response' => $setupResponse] = $this->doSetup();
        $setupResponse->assertStatus(200);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/enable', ['code' => '000000']);

        $response->assertStatus(422);
    }

    public function test_status_returns_correct_shape(): void
    {
        ['user' => $user] = $this->doEnable();

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/auth/2fa/status');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => ['enabled', 'enabled_at', 'recovery_codes_remaining'],
            ])
            ->assertJsonFragment([
                'enabled'                  => true,
                'recovery_codes_remaining' => 10,
            ]);

        $this->assertNotNull($response->json('data.enabled_at'));
    }

    public function test_status_when_disabled(): void
    {
        $user = $this->makeUser();

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/auth/2fa/status');

        $response->assertStatus(200)
            ->assertJsonFragment(['enabled' => false]);
    }

    public function test_disable_requires_correct_password_and_code(): void
    {
        $password = 'correctPassword1!';
        $user     = $this->makeUser(['password' => Hash::make($password)]);

        // Enable 2FA for this user
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/setup')
            ->assertStatus(200);

        $tf          = UserTwoFactor::where('user_id', $user->id)->first();
        $plainSecret = $tf->pending_secret;

        /** @var \PragmaRX\Google2FA\Google2FA $g2fa */
        $g2fa = app(\PragmaRX\Google2FA\Google2FA::class);
        $code = $g2fa->getCurrentOtp($plainSecret);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/enable', ['code' => $code])
            ->assertStatus(200);

        // Attempt disable with wrong password — should fail
        $wrongResponse = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/disable', [
                'password' => 'wrongpassword',
                'code'     => '000000',
                'type'     => 'totp',
            ]);

        $wrongResponse->assertStatus(422);

        // Attempt disable with correct password and valid TOTP
        $tf->refresh();
        $validCode = $g2fa->getCurrentOtp($tf->secret);

        $okResponse = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/auth/2fa/disable', [
                'password' => $password,
                'code'     => $validCode,
                'type'     => 'totp',
            ]);

        $okResponse->assertStatus(200)
            ->assertJsonFragment(['success' => true]);

        $this->assertNull(
            UserTwoFactor::where('user_id', $user->id)->first(),
            'UserTwoFactor record should be deleted after disabling'
        );
    }

    public function test_recovery_codes_are_hidden_from_api(): void
    {
        ['user' => $user] = $this->doEnable();

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/auth/2fa/status');

        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertArrayNotHasKey(
            'recovery_codes',
            $data,
            'recovery_codes must never appear in the status response'
        );
    }
}
