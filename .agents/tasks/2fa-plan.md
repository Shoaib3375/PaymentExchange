# Implementation Plan — AGIO Two-Factor Authentication (2FA)

> This plan is consumed by the FEAT-based coder steps that follow.
> Canonical implementation detail lives in the FEAT JSON files under
> `.agents/tasks/2fa-task/`. This file is the human-readable summary.

---

## Inspection Summary

| Item | Finding |
|---|---|
| Framework | Laravel 13 / PHP 8.4, Sanctum 4.3 |
| Auth token | `createToken('auth')->plainTextToken` + HttpOnly `auth_token` cookie (30-day) |
| User model | `app/Models/User.php` — has `two_factor_secret` (encrypted, hidden), `two_factor_enabled_at` columns; uses `HasApiTokens`, `HasRoles`, `LogsActivity` |
| Existing TotpService | `app/Services/TotpService.php` — pure PHP RFC 6238, **no** QR generation, **no** replay protection |
| Existing login gate | `AuthController::login()` checks `two_factor_enabled_at && two_factor_secret` inline, requires `code` field, returns 403 `two_factor_required` if missing |
| Activity logging | `spatie/laravel-activitylog ^5.0` — `activity('security')` channel used |
| Rate limiting | `AppServiceProvider::boot()` registers named limiters; `auth` limiter exists |
| Routes | `routes/api.php` — `v1` prefix, `api.maintenance` group, `auth:sanctum` guard |
| Old 2FA routes | `/api/v1/me/2fa/enable`, `/me/2fa/confirm`, `/me/2fa/disable` in ProfileController — will be superseded but NOT removed |
| Redis | `predis/predis ^3.5`, cache store = redis |
| Docker app container | `payment-exchange-app` |
| Test runner | PHPUnit 12, `docker exec payment-exchange-app php artisan test` |
| Frontend | Next.js, `frontend/lib/api/index.ts` for API calls, `frontend/lib/api/http.ts` for axios |
| Frontend 2FA view | `frontend/app/(auth)/auth/page.tsx` has `'2fa'` view type already (empty stub) |
| Settings page | `frontend/app/(app)/settings/page.tsx` redirects to `/profile` |

---

## Implementation Plan

- [ ] 1. **Install backend dependencies**
      Add `pragmarx/google2fa:^8.0` and `bacon/bacon-qr-code:^3.0` to `composer.json` and install inside the Docker container.
      Files: `composer.json`, `composer.lock`
      Verify: `docker exec payment-exchange-app composer show pragmarx/google2fa` exits 0.

- [ ] 2. **Create migration for `user_two_factor_authentications`**
      New table with: `id` bigserial PK, `user_id` bigint UNIQUE FK→`users.id` CASCADE DELETE, `secret` TEXT nullable (encrypted active TOTP), `pending_secret` TEXT nullable, `pending_expires_at` TIMESTAMP nullable, `enabled_at` TIMESTAMP nullable, `last_used_step` BIGINT nullable, `recovery_codes` JSONB nullable, `confirmed_at` TIMESTAMP nullable, timestamps. Do NOT touch existing `two_factor_secret`/`two_factor_enabled_at` columns on `users`.
      Files: `database/migrations/2026_11_07_000001_create_user_two_factor_authentications_table.php`
      Verify: `docker exec payment-exchange-app php artisan migrate --force` exits 0.

- [ ] 3. **Create `UserTwoFactor` Eloquent model**
      `$fillable`, `$hidden = ['secret','pending_secret','recovery_codes']`, `$casts` (encrypt secret/pending_secret, array recovery_codes, datetime enabled_at/pending_expires_at/confirmed_at), helper methods: `isEnabled()`, `isPendingExpired()`, `remainingRecoveryCodes()`.
      Files: `app/Models/UserTwoFactor.php`
      Verify: `docker exec payment-exchange-app php artisan test --filter TwoFactor` (new tests in step 16).

- [ ] 4. **Add `twoFactor()` relationship to User model**
      `hasOne(UserTwoFactor::class)` on `User`. No other changes to User.
      Files: `app/Models/User.php`
      Verify: existing tests still pass — `docker exec payment-exchange-app php artisan test`.

- [ ] 5. **Create `TotpService` (new, in Security namespace)**
      `app/Services/Security/TwoFactor/TotpService.php` — wraps `pragmarx/google2fa`. Methods: `generateSecret():string`, `generateQrCode(secret,email):string` (base64 PNG data URI via BaconQrCode), `getOtpauthUri(secret,email):string`, `verify(secret,code,lastUsedStep):array{matched:bool, step:int|null}` — uses `getMatchedStep()` for replay protection, returns the matched time-step index so the caller can store it. Issuer = `AGIO`, window = ±1.
      Files: `app/Services/Security/TwoFactor/TotpService.php`
      Verify: `docker exec payment-exchange-app php artisan test --filter TwoFactor`.

- [ ] 6. **Create `RecoveryCodeService`**
      `app/Services/Security/TwoFactor/RecoveryCodeService.php` — `generate():array` produces 10 `XXXX-XXXX-XXXX` codes (cryptographically random, uppercase alphanumeric), `hash(codes):array` bcrypt-hashes each, `verify(plain, hashedCodes):int|false` returns the index of the matching code or false, `consume(UserTwoFactor $tf, int $index):void` atomically nulls that slot with a DB transaction.
      Files: `app/Services/Security/TwoFactor/RecoveryCodeService.php`
      Verify: `docker exec payment-exchange-app php artisan test --filter TwoFactor`.

- [ ] 7. **Create `TwoFactorService`**
      `app/Services/Security/TwoFactor/TwoFactorService.php` — orchestrates enrollment and management. Methods: `initSetup(User):array` (generates pending_secret, QR, manual key, stores with 10-min expiry), `enable(User, code):array` (verifies TOTP against pending, promotes to active, generates recovery codes, writes audit event), `disable(User, password, code):void` (verifies password + TOTP or recovery code, writes audit event), `getStatus(User):array`, `regenerateRecoveryCodes(User, password, code):array`. All audit events use `activity('security')->causedBy($user)->log(...)`.
      Files: `app/Services/Security/TwoFactor/TwoFactorService.php`
      Verify: `docker exec payment-exchange-app php artisan test --filter TwoFactor`.

- [ ] 8. **Create `TwoFactorChallengeService`**
      `app/Services/Security/TwoFactor/TwoFactorChallengeService.php` — Redis-backed challenge tokens. Key pattern: `2fa_challenge:{sha256_hash}`, TTL 300 seconds, single-use. Methods: `createChallenge(User):string` (generates cryptographically random 40-char token, stores `user_id` JSON in Redis), `validateChallenge(token):?User` (looks up and returns User, does NOT consume), `consumeChallenge(token):void` (deletes Redis key — must be called after successful auth), `invalidateUserChallenges(userId):void` (not strictly possible without a scan, so store a per-user invalidation timestamp instead — any challenge created before that timestamp is rejected).
      Files: `app/Services/Security/TwoFactor/TwoFactorChallengeService.php`
      Verify: `docker exec payment-exchange-app php artisan test --filter TwoFactor`.

- [ ] 9. **Create Form Request classes**
      Three validation request classes following the pattern in `app/Http/Requests/`.
      - `SetupTwoFactorRequest` — authenticated, no body fields needed (optionally `password` for re-auth).
      - `VerifyTwoFactorRequest` — `challenge_token` required string, `code` required 6-digit string.
      - `DisableTwoFactorRequest` — `password` required string, `code` required (TOTP or recovery), `type` enum `totp|recovery_code`.
      Files: `app/Http/Requests/Auth/SetupTwoFactorRequest.php`, `VerifyTwoFactorRequest.php`, `DisableTwoFactorRequest.php`
      Verify: `docker exec payment-exchange-app php artisan test --filter TwoFactor`.

- [ ] 10. **Create `TwoFactorController`**
       `app/Http/Controllers/Api/TwoFactorController.php`. Methods:
       - `setup(Request)` — calls `TwoFactorService::initSetup()`, returns `{success,message,data:{qr_code,manual_key,issuer,expires_in}}`.
       - `enable(Request)` — calls `TwoFactorService::enable()`, returns `{success,message,data:{recovery_codes:[...10 plaintext]}}`.
       - `status(Request)` — calls `TwoFactorService::getStatus()`.
       - `verify(VerifyTwoFactorRequest)` — validates challenge token, verifies TOTP via `TotpService`, consumes challenge, issues Sanctum token + HttpOnly cookie using same shape as `AuthController::tokenResponse()`.
       - `recovery(Request)` — validates challenge token, verifies recovery code via `RecoveryCodeService`, consumes challenge + recovery code slot, issues token.
       - `disable(DisableTwoFactorRequest)` — calls `TwoFactorService::disable()`.
       - `regenerateRecoveryCodes(Request)` — calls `TwoFactorService::regenerateRecoveryCodes()`, returns new plaintext codes once.
       - `challenge(Request)` — sensitive-operation re-verify endpoint: authenticated user, verify TOTP, return `{success:true,verified_at}` for client to gate sensitive UI.
       Files: `app/Http/Controllers/Api/TwoFactorController.php`
       Verify: `docker exec payment-exchange-app php artisan test --filter TwoFactor`.

- [ ] 11. **Modify `AuthController::login()`**
       Replace the existing inline 2FA gate. After credential validation, check `$user->twoFactor?->isEnabled()` (new table). If enabled: call `TwoFactorChallengeService::createChallenge($user)`, return `{success:true, requires_2fa:true, challenge_token, expires_in:300, methods:['totp','recovery_code']}` with HTTP 200 — do NOT issue Sanctum token. If 2FA is not enabled, proceed with existing `createToken` + `tokenResponse` flow unchanged.
       Files: `app/Http/Controllers/Api/AuthController.php`
       Verify: `docker exec payment-exchange-app php artisan test --filter TwoFactorLogin`.

- [ ] 12. **Register routes in `routes/api.php`**
       Inside the existing `api.maintenance` group, add a new `prefix('auth/2fa')` block:
       - **Unauthenticated** (with `throttle:2fa-verify`): `POST verify`, `POST recovery`.
       - **Authenticated** (`auth:sanctum`): `POST setup`, `POST enable`, `GET status`, `POST disable`, `POST recovery-codes/regenerate`, `POST challenge`.
       The existing `/me/2fa/*` routes in ProfileController are left in place (they don't conflict).
       Files: `routes/api.php`
       Verify: `docker exec payment-exchange-app php artisan route:list --path=auth/2fa` shows all 8 routes.

- [ ] 13. **Register `2fa-verify` rate limiter in `AppServiceProvider`**
       Add `RateLimiter::for('2fa-verify', fn(Request $r) => Limit::perMinute(10)->by('2fa:'.$r->ip()))` to `boot()`.
       Files: `app/Providers/AppServiceProvider.php`
       Verify: `docker exec payment-exchange-app php artisan config:clear && php artisan route:list` exits 0.

- [ ] 14. **Frontend — API client, settings pages, auth flow update**
       a. Create `frontend/lib/api/twoFactor.ts` — `TwoFactorApi` object with: `setup()`, `enable(code)`, `status()`, `verify(challengeToken, code)`, `recovery(challengeToken, recoveryCode)`, `disable(password, code, type)`, `regenerateRecoveryCodes(password, code)`.
       b. Create `frontend/app/(app)/settings/security/page.tsx` — 2FA status card: shows enabled/disabled, enabled_at, remaining recovery codes, links to setup/disable/regenerate sub-pages.
       c. Create `frontend/app/(app)/settings/security/setup/page.tsx` — 3-step wizard: (1) show QR + manual key, (2) enter 6-digit code to confirm, (3) display 10 recovery codes once with copy/download button.
       d. Create `frontend/app/(app)/settings/security/disable/page.tsx` — password + TOTP/recovery code form.
       e. Update `frontend/app/(auth)/auth/page.tsx` `'2fa'` view — add `challengeToken` state, render a 6-digit code input + "Use recovery code" toggle, call `TwoFactorApi.verify()` or `TwoFactorApi.recovery()`, then `setToken(res.data.token)` and redirect. Update `login` mutation `onSuccess` to detect `requires_2fa:true` response, store `challenge_token`, and switch to `'2fa'` view.
       Files: `frontend/lib/api/twoFactor.ts`, `frontend/app/(app)/settings/security/page.tsx`, `frontend/app/(app)/settings/security/setup/page.tsx`, `frontend/app/(app)/settings/security/disable/page.tsx`, `frontend/app/(auth)/auth/page.tsx`
       Verify: Frontend builds without TypeScript errors — `docker exec payment-exchange-frontend npm run build` (or `npx tsc --noEmit` in `frontend/`).

- [ ] 15. **Run migration and clear caches**
       Run `php artisan migrate --force` and `php artisan config:clear && php artisan route:clear && php artisan cache:clear` inside the Docker container.
       Files: (no source changes)
       Verify: `docker exec payment-exchange-app php artisan migrate:status | Select-String user_two_factor` shows `Ran`.

- [ ] 16. **Write feature tests**
       Three test files following the `Tests\TestCase` base class with `RefreshDatabase`.
       - `TwoFactorEnrollmentTest` — setup endpoint creates pending_secret, enable endpoint promotes it and returns 10 recovery codes, status endpoint returns correct shape, re-enrollment while enabled fails.
       - `TwoFactorLoginTest` — login with 2FA enabled returns challenge token (no Sanctum token), verify endpoint with valid TOTP returns token, verify with wrong code returns 422, recovery code flow works, challenge token is single-use.
       - `TwoFactorSecurityTest` — rate limiting returns 429 after 10 attempts, replay protection rejects same TOTP step twice, disable with wrong password fails, regenerate returns new codes and invalidates old ones.
       Files: `tests/Feature/TwoFactor/TwoFactorEnrollmentTest.php`, `tests/Feature/TwoFactor/TwoFactorLoginTest.php`, `tests/Feature/TwoFactor/TwoFactorSecurityTest.php`
       Verify: `docker exec payment-exchange-app php artisan test --filter TwoFactor` — all new tests pass.

---

## Key Constraints Checklist

- [ ] `secret` and `recovery_codes` are in `$hidden` on `UserTwoFactor` and never serialized to API responses.
- [ ] New code exclusively reads/writes `user_two_factor_authentications`. Old `two_factor_secret`/`two_factor_enabled_at` columns on `users` are ignored by new code (not removed).
- [ ] `pragmarx/google2fa` for TOTP; `bacon/bacon-qr-code` for PNG QR rendering.
- [ ] Replay protection: `last_used_step` stored; same step index rejected.
- [ ] Recovery codes: 10 total, single-use (slot nulled on use), bcrypt-hashed at rest.
- [ ] Challenge tokens: Redis, 300-second TTL, deleted on use.
- [ ] All security events: `activity('security')->causedBy($user)->log(...)`.
- [ ] Token issuance shape unchanged: `createToken('auth')->plainTextToken` + HttpOnly cookie.
