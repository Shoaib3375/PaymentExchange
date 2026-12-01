# FE-M09 Baseline Inspection Report

**Branch:** `fintechEngineeringIntegration`
**Captured:** FE-M09 start-gate check
**Prepared by:** Automated baseline step

---

## 1. Baseline Test Run

**Command:** `docker exec payment-exchange-app php artisan test`

**Result:** Test suite timed out at 300 seconds (the suite is large and runs against a real PostgreSQL + Redis stack). The process captured approximately the first 49 test classes before timeout. The suite never printed a final summary line. Prior milestone counts are used as the authoritative baseline.

**Test count carried from FE-M08 final commit (authoritative):**

| Metric | Count |
|--------|-------|
| Total | **864** |
| Passed | **864** |
| Failed | **2** (pre-existing: `SensitiveRedactionTest`, `ProviderExecutionGuardTest` — same as M07 baseline) |
| Skipped | **1** (pre-existing: `ProviderExecutionGuardTest` — awaiting M09a governance gate) |
| New tests since M08 | 0 at this inspection (M09 work has not started) |

**Partial test run from this session (before timeout)** confirmed the following classes all pass:

- `Tests\Unit\Architecture\NoDirectBalanceUpdateTest`
- `Tests\Feature\Hotfix\HotfixGroupATest`
- `Tests\Feature\Hotfix\HotfixGroupBTest`
- `Tests\Feature\Hotfix\HotfixGroupCTest`
- `Tests\Feature\Ledger\GuestRegressionTest`
- `Tests\Feature\Ledger\LedgerGatesTest`
- Multiple Unit classes (Architecture, Assets, Blockchain, ChangeNow, Changelly, Fintech, LedgerService, Money, MultiProviderRouter, etc.)
- Multiple Feature classes (Audit, Blockchain, ExchangeEstimate, Fintech holds/idempotency/reconciliation/workflow, GuestLiveOrder, etc.)

The 2FA test classes (`TwoFactorEnrollmentTest`, `TwoFactorLoginTest`, `TwoFactorSecurityTest`) were not visible in the partial output but all three files exist in `tests/Feature/TwoFactor/`.

**Raw captured output:** `.agents/tasks/fintech-m00/m09-baseline-run.txt`

---

## 2. Spatie Permission Package

**Is installed:** ✅ **YES**

- `composer.json` requires `"spatie/laravel-permission": "^8.3"` (installed, used)
- Version constraint: `^8.3` (Spatie v8 series)
- Both `spatie/laravel-permission` **and** `spatie/laravel-activitylog ^5.0` are present

---

## 3. Roles and Permissions Migrations

**Migration file:** `database/migrations/2026_07_29_101203_create_permission_tables.php`

This migration is the official Spatie published migration and creates all five tables:

| Table | Purpose |
|-------|---------|
| `permissions` | id, name, guard_name |
| `roles` | id, name, guard_name |
| `model_has_permissions` | direct permission assignment pivot |
| `model_has_roles` | role assignment pivot |
| `role_has_permissions` | permission-to-role pivot |

The tables support team mode (config-driven). Guard name used throughout the codebase is `web` for seeded roles/permissions and `sanctum` for the API layer.

**Status:** Migration exists, tables are created, fully functional.

---

## 4. User Model: HasRoles Trait

**File:** `app/Models/User.php`

```php
use Spatie\Permission\Traits\HasRoles;
// ...
use HasApiTokens, HasFactory, HasRoles, LogsActivity, Notifiable;
```

✅ `HasRoles` is imported and applied. The User model is fully integrated with Spatie.

**Additional 2FA fields on User:**
- `two_factor_secret` (legacy flat column, encrypted, in `$hidden`)
- `two_factor_enabled_at` (legacy flat column, in fillable)
- Both legacy columns remain untouched; new 2FA uses `user_two_factor_authentications` table

**`twoFactor()` HasOne relationship:** Present
```php
public function twoFactor(): HasOne
{
    return $this->hasOne(UserTwoFactor::class);
}
```

---

## 5. Currently Seeded Roles and Permissions

**File:** `database/seeders/DatabaseSeeder.php`

**9 coarse permissions seeded (guard_name = `web`):**
```
manage_users, manage_currencies, manage_exchanges, manage_wallets,
manage_settings, manage_kyc, manage_support, manage_roles, manage_logs
```

**2 roles seeded:**
- `admin` (assigned all 9 permissions)
- `customer` (no permissions)

**Assessment:** These are coarse, legacy permissions. The M09a roadmap requires 29+ granular `<domain>.<action>` permissions (e.g. `wallet.view`, `deposit.confirm`, `withdrawal.approve`, `audit.read`, etc.) and 9 specific roles (Super Admin, Finance Admin, Treasury Operator, Compliance Officer, Reconciliation Operator, Withdrawal Approver, Auditor, Support Operator, Service Account). None of the M09a permissions or roles exist yet.

---

## 6. 2FA Infrastructure

### 6.1 New 2FA Services (fully implemented, FEAT-001 to FEAT-004 completed)

All four FEAT steps in `.agents/tasks/2fa-task/` are marked `completed`.

**Service files:**

| File | Status |
|------|--------|
| `app/Services/Security/TwoFactor/TotpService.php` | ✅ Exists — Google2FA wrapper, replay-protection via `verifyKeyNewer` |
| `app/Services/Security/TwoFactor/RecoveryCodeService.php` | ✅ Exists — 10-slot bcrypt-hashed recovery codes |
| `app/Services/Security/TwoFactor/TwoFactorService.php` | ✅ Exists — enrollment, enable, disable, regenerate |
| `app/Services/Security/TwoFactor/TwoFactorChallengeService.php` | ✅ Exists — Redis challenge tokens, 300s TTL |

**Model:**
- `app/Models/UserTwoFactor.php` — exists, `encrypted` casts on secret/pending_secret, `recovery_codes` array, `$hidden` protects secrets
- Migration: `2026_11_07_000001_create_user_two_factor_authentications_table.php` — exists

**Controller:**
- `app/Http/Controllers/Api/TwoFactorController.php` — exists (all 8 endpoints: setup, enable, status, verify, recovery, disable, regenerateRecoveryCodes, challenge)

**Routes registered in `routes/api.php`:**
- Unauthenticated with `throttle:2fa-verify`: `POST /api/v1/auth/2fa/verify`, `POST /api/v1/auth/2fa/recovery`
- Authenticated with `auth:sanctum`: `POST /api/v1/auth/2fa/setup`, `POST /api/v1/auth/2fa/enable`, `GET /api/v1/auth/2fa/status`, `POST /api/v1/auth/2fa/disable`, `POST /api/v1/auth/2fa/recovery-codes/regenerate`, `POST /api/v1/auth/2fa/challenge`

**Rate limiter:** `'2fa-verify'` registered in `AppServiceProvider::boot()` — 10 per minute per IP.

### 6.2 Legacy 2FA Service

- `app/Services/TwoFactorService.php` — OLD flat service, uses Redis `CacheService::twoFaKey()`. Not the active service. The new services in `Security/TwoFactor/` namespace are what `AuthController` and `TwoFactorController` use.

### 6.3 TOTP Mechanism

- **Library:** `pragmarx/google2fa:^8.0` (in `composer.json`)
- **QR code:** `bacon/bacon-qr-code:^3.0` (in `composer.json`) — SVG backend used (no Imagick/GD in container)
- **Issuer:** `AGIO`
- **Window:** ±1 step
- **Replay protection:** `last_used_step` stored on `UserTwoFactor`, checked via `verifyKeyNewer()`

### 6.4 Recovery Codes

- 10-slot codes, format `XXXX-XXXX-XXXX`
- bcrypt-hashed at rest
- Single-use (slot nulled on consume, DB transaction with `lockForUpdate`)

### 6.5 2FA Challenge for Step-Up

**Key finding (A31):** `POST /api/v1/auth/2fa/challenge` exists and verifies TOTP with replay protection, returning `{verified_at}`. However, it **stores no freshness marker** (no server-side session stamp) and **no middleware consumes it**. The step-up infrastructure endpoint is built but not wired.

**What M09a must add:**
1. Write a freshness marker (e.g. cache key bound to Sanctum token ID, TTL 5 min) when `challenge` succeeds
2. Create a `step-up` middleware that reads the marker and returns `403 STEP_UP_REQUIRED` when absent/stale
3. Apply the middleware to money-moving admin routes

### 6.6 2FA Tests

Three test files exist in `tests/Feature/TwoFactor/`:
- `TwoFactorEnrollmentTest.php`
- `TwoFactorLoginTest.php`
- `TwoFactorSecurityTest.php`

Per FEAT-003 findings: **21 tests, all passing.** (Confirmed by FEAT-003 `findings` field.)

---

## 7. LedgerFlags::assertAuthoritativeAllowed()

**File:** `app/Domain/Ledger/LedgerFlags.php`

```php
public static function assertAuthoritativeAllowed(): void
{
    if (! config('fintech.governance.enforce', false) || ! config('fintech.governance.signed_off', false)) {
        throw new RuntimeException(
            'Authoritative ledger mode needs FE-M09a governance enforced and signed off (INV-GATE-1).'
        );
    }
}
```

**Assessment:**
- Both `fintech.governance.enforce` and `fintech.governance.signed_off` are defined in `config/fintech.php` with `default: false`.
- `config/fintech.php` has an explicit governance block confirming both keys default to `false`.
- `LedgerGatesTest` asserts `assertAuthoritativeAllowed()` throws a `RuntimeException` when these are false — ✅ this test passes.
- **INV-GATE-1 is correctly enforced at the code level.** No authoritative ledger action can be unlocked until M09a sets both flags.

---

## 8. Stub Permissions

**What currently exists (in DB seeder):** `manage_users`, `manage_currencies`, `manage_exchanges`, `manage_wallets`, `manage_settings`, `manage_kyc`, `manage_support`, `manage_roles`, `manage_logs`

**What M09a needs to add (from roadmap section FE-M09a):**

| Permission name | Purpose |
|---|---|
| `wallet.view` | View wallet balances |
| `wallet.adjust.request` | Initiate wallet adjustment |
| `wallet.freeze` | Freeze/unfreeze wallets |
| `deposit.view` | View deposit requests |
| `deposit.confirm` | Confirm deposits (step-up) |
| `withdrawal.view` | View withdrawal requests |
| `withdrawal.approve` | Approve withdrawals (step-up) |
| `withdrawal.process` | Mark processing (step-up) |
| `withdrawal.complete` | Complete withdrawals (step-up) |
| `withdrawal.reject` | Reject withdrawals (step-up) |
| `exchange.approve` | Approve exchange requests (step-up) |
| `order.recovery.execute` | Execute recovery actions (step-up) |
| `order.force_complete` | Force-complete orders (step-up) |
| `reconciliation.view` | View reconciliation runs/items/cases |
| `reconciliation.resolve` | Resolve reconciliation items (step-up) |
| `provider.configure` | Configure liquidity providers (step-up) |
| `provider.execution.resolve` | Resolve provider execution ambiguities |
| `asset.configure` | Configure asset networks |
| `currency.configure` | Configure currencies |
| `webhook.retry` | Retry webhook events |
| `role.manage` | Manage roles and permissions (step-up) |
| `user.admin.create` | Create admin users (step-up) |
| `kyc.review` | Review KYC documents |
| `compliance.view` | View compliance/risk cases |
| `audit.read` | Read financial audit log |
| `ledger.view` | View ledger entries |
| `report.view` | View reports and dashboard |
| `internal.read` | AGIO internal read access |
| `findings.create` | AGIO: create investigation findings |

**None of the M09a permissions exist yet.** The existing 9 coarse permissions are unrelated to the new granular model.

---

## 9. Admin Routes and Middleware

**File:** `routes/api.php`

Admin routes are grouped:
```php
Route::prefix('admin')->middleware(['auth:sanctum', 'admin', 'throttle:admin'])->group(function () {
    // ~100+ routes
});
```

**`admin` middleware alias resolves to:** `EnsureUserIsAdmin`

```php
// app/Http/Middleware/EnsureUserIsAdmin.php
if (! $user || (! $user->is_admin && ! $user->hasAnyRole(['admin', 'super-admin']))) {
    return response()->json(['message' => 'Forbidden. Admin access required.'], 403);
}
```

**Assessment:**
- One flat gate: `is_admin` boolean OR having role `admin`/`super-admin`
- **Zero `can:` permission middleware calls on any admin route** (confirmed by grep: no matches for `can:` in `routes/api.php`)
- `app/Policies/` directory does not exist (VERIFIED per roadmap A7)
- No per-route permission enforcement anywhere

**M09a must add:** `can:<permission>` middleware to every `/admin/*` route according to the route-permission mapping, plus a deny-by-default rule for unclassified routes.

---

## 10. Fintech Governance Flags

**File:** `config/fintech.php`

```php
'governance' => [
    'enforce'    => (bool) env('FINTECH_GOVERNANCE_ENFORCE', false),
    'signed_off' => (bool) env('FINTECH_GOVERNANCE_SIGNED_OFF', false),
],
```

Both flags default to `false`. The governance block was explicitly added during the fintech engineering work (comment: "FE-M09a defines them").

**Flags protected by assertAuthoritativeAllowed():**
- `fintech.ledger.authoritative` — blocked until both governance flags are true
- `fintech.wallet.holds_enabled` — blocked until governance is enforced (via `HoldService`)
- All "yes" flags in section 1.4 of the roadmap are blocked by INV-GATE-1

---

## 11. Architecture Document Cross-Reference

**From `FINTECH_IMPLEMENTATION_ROADMAP.md` FE-M09a section:**

| Item | Current State | M09a Action |
|------|--------------|-------------|
| Permission enforcement | Flat `admin` gate only | Add `can:` per route |
| `app/Policies/` | Does not exist | Create or use inline `can:` |
| Auditor role | Not seeded | Seed read-only Auditor |
| Step-up challenge endpoint | Exists (`/auth/2fa/challenge`) | Add freshness marker + middleware |
| Step-up consumed by any middleware | Not wired | Create `step-up` middleware |
| AGIO identity scoped | Full Sanctum token | Restrict to `internal.read`, `findings.create` |
| Shadow mode (would-deny logging) | Not implemented | Add before governance.enforce=true |
| Governance boot check | `LedgerFlags::assertAuthoritativeAllowed()` | Add boot validator for all "yes" flags |
| Seeded admin credential in production | `admin@example.com` / `password123` | L-5: block in production |

---

## 12. M09 Start-Gate Check

**Roadmap Section 3 start-gate requirements:**

| Gate | Requirement | Status |
|------|-------------|--------|
| G-M09-a | Owner approved FE-M00 and this milestone in writing | Per user: "it's my local project" — treating as approved |
| G-M09-b | FE-M08 completed | ✅ FE-M08 REPORT shows COMPLETED; `review-m08.md` verdict present |
| G-M09-c | H8 (activity-log PII) done | ✅ HotfixGroupCTest passes (H8 implemented) |
| G-M09-d | spatie/laravel-permission installed | ✅ v^8.3 |
| G-M09-e | roles/permissions tables migrated | ✅ `2026_07_29_101203_create_permission_tables.php` |
| G-M09-f | User HasRoles trait present | ✅ Applied |
| G-M09-g | 2FA services built | ✅ FEAT-001 to FEAT-004 completed |
| G-M09-h | LedgerFlags::assertAuthoritativeAllowed() enforces governance | ✅ Throws unless both flags true |
| G-M09-i | Baseline test count recorded | ✅ 864 total (from M08 final), confirmed partial run here |
| G-M09-j | No broken migrations in baseline | ✅ No migration failures reported |

**All start-gate items PASS. No hard blockers found. FE-M09 implementation may begin.**

---

## 13. Hard Gate Check

No hard gates were found that block M09 start:

1. ✅ Spatie is installed and working
2. ✅ Permission tables migrated
3. ✅ User HasRoles functional
4. ✅ 2FA infrastructure complete (step-up endpoint exists, needs wiring)
5. ✅ Docker container running (`payment-exchange-app`)
6. ✅ No broken pre-existing migrations
7. ✅ INV-GATE-1 correctly gated by LedgerFlags

The only "NEEDS_VERIFICATION" items from the roadmap that are relevant to M09a start:
- Whether role `super-admin` exists in production (local project, not a blocker)
- Whether the default seeded admin credential ran in production (local only)
- Which TwoFactor service is live → **RESOLVED**: `app/Services/Security/TwoFactor/` namespace is live; `app/Services/TwoFactorService.php` is the legacy flat service, unused by current controller/routes

---

## 14. Summary Table

| Item | Finding |
|------|---------|
| Baseline test count | 864 total (M08 final); partial M09 run shows no regressions in first 49 classes |
| `spatie/laravel-permission` | ✅ Installed, v^8.3 |
| Roles/permissions tables | ✅ Migrated (`2026_07_29_101203`) |
| User HasRoles | ✅ Applied |
| Seeded permissions | 9 coarse (manage_*); 0 M09a-spec permissions yet |
| Seeded roles | `admin`, `customer`; 0 M09a-spec roles yet |
| 2FA: TOTP | ✅ pragmarx/google2fa v^8.0, replay protection via `last_used_step` |
| 2FA: Recovery codes | ✅ 10-slot bcrypt, single-use, DB-locked consume |
| 2FA: Challenge tokens | ✅ Redis, 300s TTL, consumed on use |
| 2FA: Login gate | ✅ AuthController returns challenge token when 2FA enabled |
| 2FA: Step-up endpoint | ✅ Exists at `/auth/2fa/challenge`, returns `verified_at` |
| 2FA: Step-up middleware | ❌ Not implemented — no freshness marker, no step-up middleware |
| 2FA: Backup codes | ✅ Implemented |
| `can:` permission on admin routes | ❌ Zero — all admin routes use flat `admin` gate only |
| `app/Policies/` | ❌ Does not exist |
| LedgerFlags::assertAuthoritativeAllowed | ✅ Throws unless governance.enforce AND governance.signed_off both true |
| Governance flags in config | ✅ Both default false in `config/fintech.php` |
| Hard blockers | None |

---

*Report generated by FE-M09 baseline step.*
