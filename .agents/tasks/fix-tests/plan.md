# Implementation Plan — Fix Failing Feature Tests

> Written by planning agent. All root causes confirmed by running the tests
> inside the `payment-exchange-app` Docker container before writing this plan.
> Source files are at `/app/` inside the container, mirrored at
> `e:\laravel\payments\PaymentExchange\` on the host.

---

## Confirmed Failure Summary (from live test runs)

| Group | Count | Root Cause |
|---|---|---|
| Fintech (HoldAuditEvent, HoldConcurrency, HoldExpiry, HoldOutboxAtomicity, OrphanDetection, OverdraftFlagging, PropertyBased, WalletIntegrityCheck) | 19 tests | `username` NOT NULL — `DB::table('users')->insertGetId()` omits `username` |
| ReferralSystemTest | 2 tests | Registration endpoint hits real SMTP (Mailtrap quota exceeded → 500) |
| BackendArchitectureJobsTest | 1 test | `$job->handle(app(ReconciliationService::class))` passes only 1 arg; `handle()` requires 2 (`ReconciliationService` + `OperatorAlert`) |
| SwapFailureTest (refund flow) | 1 test | `makeAdmin()` calls `Role::create(['name'=>'admin'])` then `assignRole('admin')` — Spatie permission cache does not update after `Role::create()` within a test transaction, so `assignRole` can't find the role |
| SwapFailureTest + SwapLifecycleTest (ProviderExecution) | 5 tests | `ProviderExecution::create(['provider_id' => 1, ...])` and `markProviderExecutionPending(..., 1, ...)` reference a hardcoded `liquidity_providers.id = 1` that does not exist in the test DB |
| SwapMinimalTest (test B) | 1 test | `Quote::factory()` — `Quote` model has no `HasFactory` trait and no `QuoteFactory` exists |
| WebhookTest (duplicate webhook) | 1 test | `WebhookController` catches `UniqueConstraintViolationException` but PostgreSQL marks the outer `DatabaseTransactions` test transaction as aborted, so the subsequent `assertSame(1, WebhookEvent::where(...)->count())` fails with `SQLSTATE[25P02]` |

**Total failing: 30 tests across 8 test files**

---

## Fix Order

Fixes are ordered so that each step leaves the suite in a runnable state.
Fintech fixes come first (most tests, simplest fix), then the others.

---

## Step 1 — Add `username` to every raw `users` insert in Fintech tests

**Root cause confirmed:** `SQLSTATE[23502]: null value in column "username" of relation "users" violates not-null constraint`. Every `DB::table('users')->insertGetId([...])` in the eight Fintech test files omits `username`. The `users` table has a NOT NULL constraint on that column.

**What to do:** In each of the eight Fintech test files, find the `DB::table('users')->insertGetId([...])` call in `setUp()` (and in `createWalletWithBalance()` for `WalletIntegrityCheckCommandTest`) and add:

```php
'username' => 'testuser_' . uniqid(),
```

immediately after the `'name'` field.

**Files to modify — exact locations:**

1. `tests/Feature/Fintech/HoldAuditEventTest.php`
   — `setUp()`: the `users` insert starting at line 48.
   Add `'username' => 'testuser_' . uniqid(),` after `'name' => 'Audit Event Test ...'`.

2. `tests/Feature/Fintech/HoldConcurrencyTest.php`
   — `setUp()`: the `users` insert starting at line 55.
   Add `'username' => 'testuser_' . uniqid(),` after `'name' => 'Concurrency Test ...'`.

3. `tests/Feature/Fintech/HoldExpiryCommandTest.php`
   — `setUp()`: the `users` insert starting at line 37.
   Add `'username' => 'testuser_' . uniqid(),` after `'name' => 'Expiry Test ...'`.

4. `tests/Feature/Fintech/HoldOutboxAtomicityTest.php`
   — `setUp()`: the `users` insert starting at line 44.
   Add `'username' => 'testuser_' . uniqid(),` after `'name' => 'Atomicity Test ...'`.

5. `tests/Feature/Fintech/OrphanDetectionCommandTest.php`
   — `setUp()`: the `users` insert starting at line 37.
   Add `'username' => 'testuser_' . uniqid(),` after `'name' => 'Orphan Test ...'`.

6. `tests/Feature/Fintech/OverdraftFlaggingTest.php`
   — `setUp()`: the `users` insert starting at line 42.
   Add `'username' => 'testuser_' . uniqid(),` after `'name' => 'Overdraft Test ...'`.

7. `tests/Feature/Fintech/PropertyBasedHoldTest.php`
   — `setUp()`: the `users` insert starting at line 55.
   Add `'username' => 'testuser_' . uniqid(),` after `'name' => 'Property Test ...'`.

8. `tests/Feature/Fintech/WalletIntegrityCheckCommandTest.php`
   — Private helper `createWalletWithBalance()`: the `users` insert starting at line 34.
   Add `'username' => 'testuser_' . uniqid(),` after `'name' => 'Integrity Test ...'`.

**Verify:**
```
docker exec payment-exchange-app php artisan test --filter "HoldAuditEventTest|HoldConcurrencyTest|HoldExpiryCommandTest|HoldOutboxAtomicityTest|OrphanDetectionCommandTest|OverdraftFlaggingTest|PropertyBasedHoldTest|WalletIntegrityCheckCommandTest"
```
Expected: all 19 tests pass (0 failures).

---

## Step 2 — Disable real SMTP in ReferralSystemTest

**Root cause confirmed:** The two registration tests (`test_user_registration_with_referral_code_sets_referrer` and `test_user_registration_with_username_sets_referrer`) call `POST /api/v1/auth/register`, which triggers a verification/welcome email through the configured Mailtrap SMTP transport. The Mailtrap free quota is exceeded, so the SMTP auth returns `535 5.7.0 The email limit is reached`, and the endpoint returns HTTP 500. The other four tests in the file do not hit the register endpoint and pass.

**What to do:** In `ReferralSystemTest::setUp()`, add a mail driver override to prevent any real SMTP connection:

```php
protected function setUp(): void
{
    parent::setUp();
    Cache::flush();
    config(['mail.default' => 'array']); // ← add this line
}
```

The `array` driver accepts mail and silently discards it. No mail-sending code needs to change.

**Files to modify:**
- `tests/Feature/ReferralSystemTest.php` — `setUp()` method (after `Cache::flush();`)

**Verify:**
```
docker exec payment-exchange-app php artisan test --filter "ReferralSystemTest"
```
Expected: all 6 tests pass.

---

## Step 3 — Fix `BackendArchitectureJobsTest::test_reconcile_wallet_balances_runs_without_error`

**Root cause confirmed:** `ArgumentCountError: Too few arguments to function App\Jobs\ReconcileWalletBalances::handle(), 1 passed ... and exactly 2 expected`. The test calls:

```php
$job->handle(app(\App\Services\ReconciliationService::class));
```

but `ReconcileWalletBalances::handle()` has this signature:

```php
public function handle(ReconciliationService $reconciliation, OperatorAlert $alert): void
```

It requires both `ReconciliationService` and `OperatorAlert` to be injected.

**What to do:** Pass both arguments. Change line 158 of the test from:

```php
$job->handle(app(\App\Services\ReconciliationService::class));
```

to:

```php
$job->handle(
    app(\App\Services\ReconciliationService::class),
    app(\App\Services\OperatorAlert::class),
);
```

**Files to modify:**
- `tests/Feature/BackendArchitectureJobsTest.php` — `test_reconcile_wallet_balances_runs_without_error()`, line 158

**Verify:**
```
docker exec payment-exchange-app php artisan test --filter "BackendArchitectureJobsTest"
```
Expected: all 7 tests pass (the seeder-dependent tests already pass; only the reconcile test was broken).

---

## Step 4 — Fix Spatie permission cache in `TestCase::makeAdmin()`

**Root cause confirmed:** `RoleDoesNotExist: There is no role named 'admin' for guard 'web'` at `TestCase.php:77` (`$admin->assignRole('admin')`). This happens even when `makeAdmin()` runs in isolation. The sequence:

1. `Role::create(['name' => 'admin'])` succeeds at the DB level (inside the `DatabaseTransactions` outer transaction).
2. `$admin->assignRole('admin')` calls Spatie's role lookup, which uses the in-memory permission cache.
3. The cache was populated (by a prior permission check in the same process) **before** the `Role::create()` and therefore does not contain `'admin'`.
4. Spatie throws `RoleDoesNotExist`.

The fix is to flush Spatie's in-memory cache immediately after creating a role, so the next `assignRole` lookup re-queries the database.

**What to do:** In `TestCase::makeAdmin()`, add `app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();` immediately after `Role::create(...)`. Do the same in `makeUser()` for the `'customer'` role to prevent the same issue if the cache is warm from a prior test.

Change `makeUser()` from:
```php
protected function makeUser(array $overrides = []): \App\Models\User
{
    if (!\Spatie\Permission\Models\Role::where('name', 'customer')->exists()) {
        \Spatie\Permission\Models\Role::create(['name' => 'customer']);
    }
    // ...
```
to:
```php
protected function makeUser(array $overrides = []): \App\Models\User
{
    if (!\Spatie\Permission\Models\Role::where('name', 'customer')->exists()) {
        \Spatie\Permission\Models\Role::create(['name' => 'customer']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
    // ...
```

Change `makeAdmin()` from:
```php
protected function makeAdmin(array $overrides = []): \App\Models\User
{
    if (!\Spatie\Permission\Models\Role::where('name', 'admin')->exists()) {
        \Spatie\Permission\Models\Role::create(['name' => 'admin']);
    }
    // ...
```
to:
```php
protected function makeAdmin(array $overrides = []): \App\Models\User
{
    if (!\Spatie\Permission\Models\Role::where('name', 'admin')->exists()) {
        \Spatie\Permission\Models\Role::create(['name' => 'admin']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
    // ...
```

**Files to modify:**
- `tests/TestCase.php` — `makeUser()` and `makeAdmin()` methods

**Verify:**
```
docker exec payment-exchange-app php artisan test --filter "SwapFailureTest::test_refund_flow_from_failed_to_refunded"
```
Expected: 1 test passes.

---

## Step 5 — Fix `provider_id` FK violation in SwapFailureTest and SwapLifecycleTest

**Root cause confirmed:** `SQLSTATE[23503]: Foreign key violation: insert or update on table "provider_executions" violates foreign key constraint "provider_executions_provider_id_foreign". Key (provider_id)=(1) is not present in table "liquidity_providers"`.

The affected call sites hardcode `provider_id: 1` and also pass `1` as the `$providerId` argument to `markProviderExecutionPending()`. Because the `liquidity_providers` table starts empty in the test DB (each test is wrapped in `DatabaseTransactions` with no seeder), there is no row with `id = 1`.

The fix is to create a `LiquidityProvider` record via `LiquidityProvider::create()` and use its actual `id` wherever `1` is hardcoded.

**Files to modify — 5 specific call sites across 3 locations:**

### A. `SwapFailureTest.php` — `driveToSettlementPending()` private helper (lines 48–65)

Replace:
```php
$order = $svc->markProviderExecutionPending($order, 'EXEC_FAILURE_TEST', 1, 'system');

$execution = ProviderExecution::create([
    'order_id'              => $order->id,
    'provider_id'           => 1,
    'provider_execution_id' => 'EXEC_FAILURE_TEST',
    'status'                => 'pending',
]);
```
With:
```php
$provider = \App\Models\LiquidityProvider::firstOrCreate(
    ['identifier' => 'test_provider_fixture'],
    [
        'legal_name'             => 'Test Provider Fixture',
        'status'                 => 'production',
        'risk_rating'            => 'low',
        'max_unsettled_exposure' => '9999.00',
        'max_daily_volume'       => '9999.00',
        'active'                 => true,
        'circuit_open'           => false,
        'consecutive_failures'   => 0,
        'degraded'               => false,
    ]
);

$order = $svc->markProviderExecutionPending($order, 'EXEC_FAILURE_TEST', $provider->id, 'system');

$execution = ProviderExecution::create([
    'order_id'              => $order->id,
    'provider_id'           => $provider->id,
    'provider_execution_id' => 'EXEC_FAILURE_TEST',
    'status'                => 'pending',
]);
```

### B. `SwapFailureTest.php` — `test_provider_api_down_does_not_mark_order_failed()` (lines 220–230)

Replace:
```php
$order = $svc->markProviderExecutionPending($order, 'EXEC_DOWN_TEST', 1, 'system');

ProviderExecution::create([
    'order_id'              => $order->id,
    'provider_id'           => 1,
    'provider_execution_id' => 'EXEC_DOWN_TEST',
    'status'                => 'pending',
]);
```
With (reuse the same `firstOrCreate` pattern):
```php
$provider = \App\Models\LiquidityProvider::firstOrCreate(
    ['identifier' => 'test_provider_fixture'],
    [
        'legal_name'             => 'Test Provider Fixture',
        'status'                 => 'production',
        'risk_rating'            => 'low',
        'max_unsettled_exposure' => '9999.00',
        'max_daily_volume'       => '9999.00',
        'active'                 => true,
        'circuit_open'           => false,
        'consecutive_failures'   => 0,
        'degraded'               => false,
    ]
);

$order = $svc->markProviderExecutionPending($order, 'EXEC_DOWN_TEST', $provider->id, 'system');

ProviderExecution::create([
    'order_id'              => $order->id,
    'provider_id'           => $provider->id,
    'provider_execution_id' => 'EXEC_DOWN_TEST',
    'status'                => 'pending',
]);
```

### C. `SwapFailureTest.php` — `test_refund_flow_from_failed_to_refunded()` (lines 479–486)

Replace:
```php
$order = $svc->markProviderExecutionPending($order, 'EXEC_REFUND_TEST', 1, 'system');

ProviderExecution::create([
    'order_id'              => $order->id,
    'provider_id'           => 1,
    'provider_execution_id' => 'EXEC_REFUND_TEST',
    'status'                => 'failed',
]);
```
With the same `firstOrCreate` pattern then `$provider->id`.

### D. `SwapLifecycleTest.php` — `test_full_swap_lifecycle_from_quote_to_completed()` (lines 115–120)

Replace:
```php
$execution = ProviderExecution::create([
    'order_id'              => $order->id,
    'provider_id'           => 1,
    'provider_execution_id' => 'EXEC_ID_XYZ789',
    'status'                => 'pending',
]);
```
Add `firstOrCreate` for `LiquidityProvider` before this block (using the same `'test_provider_fixture'` identifier), then use `$provider->id`. Also update the `markProviderExecutionPending` call two lines earlier (line 110 uses literal `1`):
```php
$order = $orderService->markProviderExecutionPending(
    $order, 'EXEC_ID_XYZ789', $provider->id, 'system',
);
```

### E. `SwapLifecycleTest.php` — `test_verify_payout_completes_order_when_all_checks_pass()` (lines 338–345)

Replace the `markProviderExecutionPending` call (line 338) and `ProviderExecution::create` block (lines 339–345) using the same `firstOrCreate` pattern and `$provider->id`.

**Shared helper approach (reduces duplication):** Because all five call sites use the same attributes, extract the provider creation into a `TestCase` helper method so it can be reused across test files. Add to `tests/TestCase.php`:

```php
protected function makeOrGetTestProvider(): \App\Models\LiquidityProvider
{
    return \App\Models\LiquidityProvider::firstOrCreate(
        ['identifier' => 'test_provider_fixture'],
        [
            'legal_name'             => 'Test Provider Fixture',
            'status'                 => 'production',
            'risk_rating'            => 'low',
            'max_unsettled_exposure' => '9999.00',
            'max_daily_volume'       => '9999.00',
            'active'                 => true,
            'circuit_open'           => false,
            'consecutive_failures'   => 0,
            'degraded'               => false,
        ]
    );
}
```

Then in each of the five call sites above, replace the `firstOrCreate` block with `$provider = $this->makeOrGetTestProvider();`.

**Files to modify:**
- `tests/TestCase.php` — add `makeOrGetTestProvider()` helper
- `tests/Feature/SwapFailureTest.php` — 3 call sites (lines 52–59, 222–230, 479–486)
- `tests/Feature/SwapLifecycleTest.php` — 2 call sites (lines 110–120, 338–345)

**Verify:**
```
docker exec payment-exchange-app php artisan test --filter "SwapFailureTest|SwapLifecycleTest"
```
Expected: all tests in both files pass (the previously-passing tests still pass; the FK-broken ones now pass).

---

## Step 6 — Fix `Quote::factory()` missing factory in SwapMinimalTest

**Root cause confirmed:** `BadMethodCallException: Call to undefined method App\Models\Quote::factory()`. The `Quote` model has no `HasFactory` trait and there is no `database/factories/QuoteFactory.php`. The only factory files are `UserFactory.php`, `CurrencyFactory.php`, and `NetworkFactory.php`.

`test_b_order_service_direct` creates a `Quote` row directly via `Quote::factory()->create([...])` to bypass HTTP and test `OrderService::createFromQuote()`.

**Two options; choose Option A** (creates the factory — no test logic change):

**Option A — Create a `QuoteFactory` and add `HasFactory` to `Quote`.**

1. Add `use Illuminate\Database\Eloquent\Factories\HasFactory;` to `app/Models/Quote.php` and add `use HasFactory;` inside the class body.

2. Create `database/factories/QuoteFactory.php`:

```php
<?php

namespace Database\Factories;

use App\Models\Quote;
use App\Models\Currency;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Quote>
 */
class QuoteFactory extends Factory
{
    protected $model = Quote::class;

    public function definition(): array
    {
        return [
            'uuid'             => (string) Str::uuid(),
            'user_id'          => User::factory(),
            'sell_currency_id' => Currency::factory(),
            'buy_currency_id'  => Currency::factory(),
            'sell_network_id'  => null,
            'buy_network_id'   => null,
            'sell_amount'      => '100.00000000',
            'buy_amount'       => '100.00000000',
            'fee_amount'       => '0.00000000',
            'fee_percent'      => '0.0000',
            'rate'             => '1.00000000',
            'provider_fee'     => '0.00000000',
            'network_cost'     => '0.00000000',
            'platform_fee'     => '0.00000000',
            'customer_output'  => '100.00000000',
            'pricing_version'  => 'v1',
            'status'           => 'pending',
            'expires_at'       => now()->addMinutes(5),
            'accepted_at'      => null,
        ];
    }
}
```

The `sell_network_id` and `buy_network_id` are nullable on the `quotes` table (the `Quote` model docblock lists them as `int|null`), so `null` is correct for the factory default. The test overrides `sell_currency_id` and `buy_currency_id` explicitly, so the factory defaults for those are only used if the test doesn't pass its own values — but the test does pass them, so the factory-generated user/currency are only created if the test omits that key.

**Files to modify/create:**
- `app/Models/Quote.php` — add `use HasFactory;` trait and `use Illuminate\Database\Eloquent\Factories\HasFactory;` import
- `database/factories/QuoteFactory.php` — create new file

**Verify:**
```
docker exec payment-exchange-app php artisan test --filter "SwapMinimalTest"
```
Expected: all 3 tests pass.

---

## Step 7 — Fix WebhookTest duplicate webhook PostgreSQL transaction abort

**Root cause confirmed:** `SQLSTATE[25P02]: In failed sql transaction: 7 ERROR: current transaction is aborted`. When `WebhookEvent::create()` throws `UniqueConstraintViolationException`, PostgreSQL marks the current transaction as aborted. The `WebhookController` catches the exception and returns a 200 response, but the PostgreSQL session-level transaction (the outer `DatabaseTransactions` test wrapper) is now in an aborted state. All subsequent queries in that transaction fail with `25P02` — including the `assertSame(1, WebhookEvent::where(...)->count())` at line 119.

The root cause is in `WebhookController::receive()`: it catches the unique constraint violation **after** PostgreSQL has already aborted the outer transaction. The correct fix is to prevent the duplicate insert by checking for existence first (pre-check idempotency), so the unique constraint is never violated and the PostgreSQL transaction never enters an aborted state.

**What to do:** In `WebhookController::receive()`, replace the try/catch around `WebhookEvent::create()` with an existence check followed by an unconditional create:

Replace the current block:
```php
try {
    $event = WebhookEvent::create([
        'provider_id'       => $providerModel->id,
        'provider_event_id' => (string) $providerEventId,
        'event_type'        => $eventType,
        'payload'           => $payload,
        'raw_body'          => $rawBody,
        'signature'         => $request->header('X-Signature')
            ?? $request->header('X-Webhook-Signature')
            ?? $request->header('X-Signature-256'),
        'status'            => 'received',
    ]);
} catch (UniqueConstraintViolationException $e) {
    // Duplicate event — return 200 silently (provider retried)
    Log::info("Webhook [{$provider}]: duplicate event_id '{$providerEventId}' — ignored.");
    return response()->json(['received' => true, 'duplicate' => true]);
}
```

With:
```php
// Pre-check for duplicate before attempting insert, to avoid aborting the
// PostgreSQL transaction on a unique constraint violation.
$existing = WebhookEvent::where('provider_id', $providerModel->id)
    ->where('provider_event_id', (string) $providerEventId)
    ->exists();

if ($existing) {
    Log::info("Webhook [{$provider}]: duplicate event_id '{$providerEventId}' — ignored.");
    return response()->json(['received' => true, 'duplicate' => true]);
}

$event = WebhookEvent::create([
    'provider_id'       => $providerModel->id,
    'provider_event_id' => (string) $providerEventId,
    'event_type'        => $eventType,
    'payload'           => $payload,
    'raw_body'          => $rawBody,
    'signature'         => $request->header('X-Signature')
        ?? $request->header('X-Webhook-Signature')
        ?? $request->header('X-Signature-256'),
    'status'            => 'received',
]);
```

Also remove the now-unused `use Illuminate\Database\UniqueConstraintViolationException;` import from the top of the file (it is no longer referenced). **Only remove it if no other code in that file references it.**

> **Note on trade-offs:** This introduces a TOCTOU race window (check-then-insert) under genuine concurrent webhook delivery. The existing unique constraint on `(provider_id, provider_event_id)` remains and will prevent duplicate rows if two requests arrive simultaneously — the second concurrent request would still trigger a constraint violation. For the test scenario (single-process, sequential) this is entirely safe. For production, the remaining unique constraint is the hard guard. If the application needs true concurrent safety without transaction-level side effects, the alternative is to wrap the insert in a `DB::transaction()` using a PostgreSQL savepoint, but that is a larger change outside the scope of these test fixes.

**Files to modify:**
- `app/Http/Controllers/Api/WebhookController.php`

**Verify:**
```
docker exec payment-exchange-app php artisan test --filter "WebhookTest"
```
Expected: all 7 tests pass.

---

## Step 8 — Full suite verification

After all fixes are applied, run the complete set of previously-failing tests together to confirm no regressions and no cross-test interference:

```
docker exec payment-exchange-app php artisan test --filter "HoldAuditEventTest|HoldConcurrencyTest|HoldExpiryCommandTest|HoldOutboxAtomicityTest|OrphanDetectionCommandTest|OverdraftFlaggingTest|PropertyBasedHoldTest|WalletIntegrityCheckCommandTest|ReferralSystemTest|BackendArchitectureJobsTest|SwapFailureTest|SwapLifecycleTest|SwapMinimalTest|WebhookTest"
```

Expected: **0 failures**. All 30 previously-failing tests pass.

Also run the full Feature suite to confirm no regressions in tests that were already passing:

```
docker exec payment-exchange-app php artisan test --testsuite=Feature
```

Expected: same number of passing tests as before, plus the 30 newly-fixed tests.

---

## Summary of files changed

| File | Change |
|---|---|
| `tests/Feature/Fintech/HoldAuditEventTest.php` | Add `'username' => 'testuser_' . uniqid()` to users insert |
| `tests/Feature/Fintech/HoldConcurrencyTest.php` | Add `'username' => 'testuser_' . uniqid()` to users insert |
| `tests/Feature/Fintech/HoldExpiryCommandTest.php` | Add `'username' => 'testuser_' . uniqid()` to users insert |
| `tests/Feature/Fintech/HoldOutboxAtomicityTest.php` | Add `'username' => 'testuser_' . uniqid()` to users insert |
| `tests/Feature/Fintech/OrphanDetectionCommandTest.php` | Add `'username' => 'testuser_' . uniqid()` to users insert |
| `tests/Feature/Fintech/OverdraftFlaggingTest.php` | Add `'username' => 'testuser_' . uniqid()` to users insert |
| `tests/Feature/Fintech/PropertyBasedHoldTest.php` | Add `'username' => 'testuser_' . uniqid()` to users insert |
| `tests/Feature/Fintech/WalletIntegrityCheckCommandTest.php` | Add `'username' => 'testuser_' . uniqid()` to users insert in `createWalletWithBalance()` |
| `tests/Feature/ReferralSystemTest.php` | Add `config(['mail.default' => 'array'])` in `setUp()` |
| `tests/Feature/BackendArchitectureJobsTest.php` | Pass `app(\App\Services\OperatorAlert::class)` as second arg to `$job->handle()` |
| `tests/TestCase.php` | Add `forgetCachedPermissions()` after `Role::create()` in `makeUser()` and `makeAdmin()`; add `makeOrGetTestProvider()` helper |
| `tests/Feature/SwapFailureTest.php` | Replace 3 hardcoded `provider_id: 1` blocks with `$this->makeOrGetTestProvider()` |
| `tests/Feature/SwapLifecycleTest.php` | Replace 2 hardcoded `provider_id: 1` blocks with `$this->makeOrGetTestProvider()` |
| `app/Models/Quote.php` | Add `use HasFactory;` trait |
| `database/factories/QuoteFactory.php` | Create new file with factory definition |
| `app/Http/Controllers/Api/WebhookController.php` | Replace try/catch unique violation with pre-check existence query |
