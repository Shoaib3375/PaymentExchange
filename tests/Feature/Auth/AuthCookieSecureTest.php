<?php

namespace Tests\Feature\Auth;

use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The auth_token cookie Secure flag follows SESSION_SECURE_COOKIE when it is set,
 * and falls back to "production only" when it is not (IP-only HTTP deployments).
 */
class AuthCookieSecureTest extends TestCase
{
    private function loginCookieSecureFlag(): bool
    {
        $user = $this->makeUser(['password' => Hash::make('password123')]);

        $response = $this->postJson('/api/v1/auth/login', [
            'login'    => $user->email,
            'password' => 'password123',
        ])->assertStatus(200);

        $cookie = collect($response->headers->getCookies())
            ->first(fn ($c) => $c->getName() === 'auth_token');
        $this->assertNotNull($cookie, 'auth_token cookie was not set');

        return $cookie->isSecure();
    }

    public function test_cookie_is_not_secure_when_session_secure_is_false_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['session.secure' => false]);

        $this->assertFalse($this->loginCookieSecureFlag());
    }

    public function test_cookie_is_secure_in_production_when_session_secure_is_unset(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['session.secure' => null]);

        $this->assertTrue($this->loginCookieSecureFlag());
    }
}
