# Uncommitted edits review pack

**Status: AWAITING OWNER REVIEW - NOT COMMITTED.** Nothing in this document has been staged or committed for the four files below.

- Base HEAD: `9a27a7986ced940d83c804ceee5a0028351834a0` (branch `fintechEngineeringIntegration`), also in `.agents/tasks/fintech-m00/signoff-a-base-sha.txt`.
- Full diffs are saved under `.agents/tasks/fintech-m00/uncommitted-edits/` as `EnsureUserIsAdmin.php.patch`, `Order.php.patch`, `phpunit.xml.patch`, `docker-compose.yml.patch`.
- Untracked companion test (not part of the four, left untouched): `tests/Feature/Admin/EnsureUserIsAdminTest.php`.
- Authorship: all commits in this repo are by `Shoaib3375`. Git cannot attribute uncommitted edits. File mtimes are listed per file; who typed each edit is NEEDS_VERIFICATION.

## The four changes are NOT related to each other

| # | File | Change | Related to other three? |
|---|------|--------|-------------------------|
| 1 | `app/Http/Middleware/EnsureUserIsAdmin.php` | admin alias also accepts role `super_admin` | No |
| 2 | `app/Models/Order.php` | adds `Order::blockchainDeposits()` relation | No |
| 3 | `phpunit.xml` | forces test log channels to `null`, blanks Slack webhook | No |
| 4 | `docker-compose.yml` | `restart: unless-stopped` on `redis` | No |

None of them touches Guest Exchange logic, wallet-hardening code, or the monitoring code. Relationship to the wallet-hardening / guest / monitoring work is stated per file.

## Commands actually run for this pack (all inside Docker, sequentially)

| Run | Result |
|-----|--------|
| `php artisan test tests/Unit/OrderBlockchainDepositsRelationTest.php` | 2 passed (5 assertions) |
| `php artisan test tests/Unit/ReviewPackLogNotSentToSlackTest.php` | 1 passed (3 assertions) |
| `php artisan test tests/Feature/Admin/EnsureUserIsAdminTest.php` | 17 passed (31 assertions) |
| `docker compose config --quiet` | exit 0 |

Incident to disclose: my first attempt to run the admin test file failed 17/17 with PostgreSQL "relation already exists / migrations does not exist" errors. A previous command of mine in the same step had been interrupted while test runs were in flight against the shared `paymentexchange_test` database, so the database was left half-migrated. I confirmed no artisan process was still running and re-ran the file alone: 17 passed. The failed run is not counted as a result of the code under review.

---

## 1. `app/Http/Middleware/EnsureUserIsAdmin.php` (mtime 2026-12-07 00:54)

### Complete diff

```diff
diff --git a/app/Http/Middleware/EnsureUserIsAdmin.php b/app/Http/Middleware/EnsureUserIsAdmin.php
index 6bcbd9d..cf8783e 100644
--- a/app/Http/Middleware/EnsureUserIsAdmin.php
+++ b/app/Http/Middleware/EnsureUserIsAdmin.php
@@ -12,7 +12,7 @@ public function handle(Request $request, Closure $next): Response
     {
         $user = $request->user();
-        if (! $user || (! $user->is_admin && ! $user->hasAnyRole(['admin', 'super-admin']))) {
+        if (! $user || (! $user->is_admin && ! $user->hasAnyRole(['admin', 'super-admin', 'super_admin']))) {
             return response()->json(['message' => 'Forbidden. Admin access required.'], 403);
         }
```

### Purpose
- Makes the `admin` route alias (`bootstrap/app.php:31`) admit a user whose only qualification is the spatie role `super_admin` (underscore, the name seeded by `RolesAndPermissionsSeeder`). Before, only `is_admin = true`, role `admin`, or the legacy hyphenated `super-admin` passed.
- Intent: NEEDS_VERIFICATION. It reads as a fix for a naming mismatch between the seeder (`super_admin`) and the middleware (`super-admin`). No commit message or code comment states it.
- Evidence of origin: none beyond mtime. The mtime is earlier than the last several commits, so the edit has been sitting uncommitted for a while.

### Related task
Super_admin hierarchy question. Not wallet hardening, guest exchange or monitoring. Owner decision (this workflow): **REJECTED FOR NOW**, keep isolated, reconsider only after the authorization hierarchy and dedicated tests exist. See `docs/fintech/AUTHORIZATION_HIERARCHY_PROPOSAL.md` and `.agents/tasks/fintech-m00/super-admin-review.md`.

### Risk assessment
- Security: HIGH. The `admin` alias gates 190 admin routes. 167 of them are gated by the alias alone with no permission check (route inventory in the proposal doc). A `super_admin` user without `is_admin` would gain all 167. This turns the role into an implicit superset of the legacy admin, which conflicts with the "no role implies another" principle in the owner's decisions.
- Behavior: widens access only; no existing user loses access. Nobody currently depends on it (every repo test that uses `super_admin` also sets `is_admin = true`).
- Deploy: no migration. Takes effect at deploy for any existing `super_admin` holder whose `is_admin` is false.
- Relation to the app's own rule: the seeder header says "No permissions are granted solely because an account has an admin role." This edit goes the other way.

### Tests and results actually run
- Existing `tests/Feature/Admin/EnsureUserIsAdminTest.php` (untracked), run now with the working-tree change present: **17 passed (31 assertions)**.
- Only `underscore super admin role is allowed` depends on this diff. I did not run the file against the original middleware because I may not revert or stash the working tree. That the other 16 would still pass on the original middleware is inferred from the diff, not executed.

### Recommendation: **REJECT / HOLD (owner already rejected for now)**
Keep uncommitted and isolated. Reconsider after the hierarchy and acceptance tests in the proposal exist.

### Commit commands (do NOT run until owner changes the decision)
Not offered while the decision is REJECTED. If the owner later approves, the commit should include the middleware and its test only:
```
git add app/Http/Middleware/EnsureUserIsAdmin.php tests/Feature/Admin/EnsureUserIsAdminTest.php
git commit -m "fix: admit seeded super_admin role through admin middleware" -- app/Http/Middleware/EnsureUserIsAdmin.php tests/Feature/Admin/EnsureUserIsAdminTest.php
```
**AWAITING OWNER REVIEW - NOT COMMITTED.**

---

## 2. `app/Models/Order.php` (mtime 2026-12-07 23:18)

### Complete diff

```diff
diff --git a/app/Models/Order.php b/app/Models/Order.php
index 553657b..cb0e5a7 100644
--- a/app/Models/Order.php
+++ b/app/Models/Order.php
@@ -228,6 +228,11 @@ public function buyNetwork(): BelongsTo
         return $this->belongsTo(Network::class, 'buy_network_id');
     }
+    public function blockchainDeposits(): HasMany
+    {
+        return $this->hasMany(BlockchainDeposit::class);
+    }
+
     public function events(): HasMany
     {
         return $this->hasMany(OrderEvent::class)->orderBy('created_at');
```

### Purpose
Adds the `Order -> BlockchainDeposit` has-many relation. `BlockchainDeposit` already has the inverse `order()` and an `order_id` column (`app/Models/BlockchainDeposit.php:61,95`).

Verified caller (note: it is a queued job, not a console command as the task text said):
- `app/Jobs/Blockchain/ReconcileBlockchainDeposits.php:68`: `Order::where('status','awaiting_deposit')...->whereDoesntHave('blockchainDeposits')`, used by `reconcileStuckAwaiting()` (the periodic recovery sweep for missed deposit webhooks).
- `git grep blockchainDeposits -- app tests routes database` finds only that caller and the new method. `git log -S"blockchainDeposits" -- app` returns nothing, so the relation never existed in committed history.
- The job file was introduced in `44f8962` (Tatum deposit scanner) and extended in `2517c25` (M18). No test references `ReconcileBlockchainDeposits`.

### Does the call fail without it?
- Executed evidence: `git show HEAD:app/Models/Order.php` contains no `blockchainDeposits` (it is absent at HEAD), so at HEAD the relation does not exist.
- Eloquent's `whereDoesntHave('x')` on an undefined relation throws `RelationNotFoundException` (framework behavior). I did not execute the job against HEAD's `Order.php`, because I may not revert the working tree. The conclusion "currently fails at HEAD" is therefore from code reading plus Laravel semantics, not a run.
- Consequence at HEAD: `reconcileStuckAwaiting()` throws on every sweep, so stuck `awaiting_deposit` orders are not recovered. Whether the exception is caught upstream in the job's `handle()` is NEEDS_VERIFICATION.

### Related task
Blockchain deposit reconciliation (M18). Loosely adjacent to the owner's "reconciliation / deposit tracking" requirement, but not part of wallet hardening, guest exchange logic, or monitoring. Guest orders that reach `awaiting_deposit` with a `deposit_address` would also pass through this sweep; the relation itself does not alter guest behavior.

### Risk assessment
- Security: none (read relation, no new route or input).
- Behavior: enables a recovery sweep that currently cannot run. After merge the job will start recovering deposits for stuck orders, which is the intended behavior but is a visible change in production (it may mark orders or write deposit rows).
- Deploy: no migration; relies on existing `blockchain_deposits.order_id`.

### Tests and results actually run
New file (uncommitted, named as part of this pack): `tests/Unit/OrderBlockchainDepositsRelationTest.php`. No pre-existing test covered the relation. It needs no edits to `Order.php` beyond the working-tree state.
- `order exposes blockchain deposits has many relation`: passed.
- `where doesnt have blockchain deposits builds a query`: passed.
- Result: **2 passed (5 assertions)**.
Not covered: the job's behavior end to end (no existing test, and none written).

### Recommendation: **COMMIT SEPARATELY** (low risk, clear defect, relation is required by existing committed code).

### Commit commands (do NOT run until owner approves)
```
git add app/Models/Order.php tests/Unit/OrderBlockchainDepositsRelationTest.php
git commit -m "fix: add Order::blockchainDeposits relation used by deposit reconciliation job" -- app/Models/Order.php tests/Unit/OrderBlockchainDepositsRelationTest.php
```
**AWAITING OWNER REVIEW - NOT COMMITTED.**

---

## 3. `phpunit.xml` (mtime 2026-12-07 23:23)

### Complete diff

```diff
diff --git a/phpunit.xml b/phpunit.xml
index e6d5afa..d139714 100644
--- a/phpunit.xml
+++ b/phpunit.xml
@@ -48,5 +48,9 @@
         <server name="DB_READ_HOST_2" value="" force="true"/>
         <server name="QUEUE_CONNECTION" value="sync" force="true"/>
         <server name="SESSION_DRIVER" value="array" force="true"/>
+        <!-- Never send test log output (e.g. Log::critical) to the real Slack webhook. -->
+        <server name="LOG_CHANNEL" value="null" force="true"/>
+        <server name="LOG_STACK" value="null" force="true"/>
+        <server name="LOG_SLACK_WEBHOOK_URL" value="" force="true"/>
     </php>
 </phpunit>
```

### Purpose
Defense so test runs cannot post `Log::critical` output to a real Slack webhook. The code comment states this.

### What I verified (webhook value never printed)
- `config/logging.php`: default channel `env('LOG_CHANNEL','stack')`; stack channels `explode(',', env('LOG_STACK','single'))`; `slack` channel url `env('LOG_SLACK_WEBHOOK_URL')`, level `critical`.
- The container's dev `.env` has `LOG_STACK=stderr,slack` and a non-empty `LOG_SLACK_WEBHOOK_URL` (value not shown). So with the dev `.env` loaded, `Log::critical` WOULD go to Slack.
- `.env.testing` contains no `LOG_*` keys. phpunit.xml sets `APP_ENV=testing`, so Laravel loads `.env.testing` instead of `.env`. I booted the app with `APP_ENV=testing` and without these overrides (they are env-level; the probe bypassed phpunit.xml) and read the effective config: default channel `stack`, stack channels `["single"]`, Slack url empty. So in the normal container run, `Log::critical` already does NOT reach Slack even without this edit.
- The container process environment has no `LOG_*` variables (only `APP_ENV=local`), so nothing overrides that.
- Conclusion: the claim "the .env.testing/phpunit combination really would send Log::critical to Slack without it" is **NOT proven for the standard Docker run**. The edit is a belt-and-braces guard that matters only if `.env.testing` is missing, if `APP_ENV` is not `testing`, or if someone exports `LOG_STACK`/`LOG_SLACK_WEBHOOK_URL` in the shell or container. Whether an actual Slack post occurred in the past is NEEDS_VERIFICATION (no evidence either way).
- Side effect to know: with `LOG_CHANNEL=null`, test log output is discarded, so failures that used to leave traces in `storage/logs` will not. Tests using `Log::spy()`/`Log::shouldReceive` are unaffected.

### Related task
Test hygiene. Unrelated to wallet hardening, guest exchange, or monitoring, apart from protecting them from leaking alerts during tests.

### Risk assessment
- Security: positive (prevents secret-bearing webhook use in tests).
- Behavior: affects only the test runner. Possible loss of log output in test debugging.
- Deploy: none (not shipped to runtime).

### Tests and results actually run
New file (uncommitted, part of this pack): `tests/Unit/ReviewPackLogNotSentToSlackTest.php`. It asserts the effective config has an empty Slack url and no `slack` in the stack, then calls `Log::critical(...)` with `Http::fake()` and asserts nothing was sent. Result: **1 passed (3 assertions)**, run with the working-tree `phpunit.xml`.
Limit: Monolog's Slack handler uses its own curl transport, not Laravel's `Http` facade, so `Http::assertNothingSent()` alone would not detect a Slack post. The meaningful assertions are the config ones. The test also passes without the override in the standard container (see above), so it does not discriminate between "with" and "without" the edit.

### Recommendation: **COMMIT SEPARATELY** (low risk, harmless guard), with the owner aware that the Slack leak is unproven in the standard run.

### Commit commands (do NOT run until owner approves)
```
git add phpunit.xml tests/Unit/ReviewPackLogNotSentToSlackTest.php
git commit -m "test: stop phpunit runs from using Slack log channel" -- phpunit.xml tests/Unit/ReviewPackLogNotSentToSlackTest.php
```
(The helper test may be dropped from the command if the owner does not want it; it passes with or without the edit.)
**AWAITING OWNER REVIEW - NOT COMMITTED.**

---

## 4. `docker-compose.yml` (mtime 2026-12-07 17:02)

### Complete diff

```diff
diff --git a/docker-compose.yml b/docker-compose.yml
index 9363a52..7c492dc 100644
--- a/docker-compose.yml
+++ b/docker-compose.yml
@@ -76,6 +76,7 @@ services:
   redis:
     image: redis:7-alpine
     container_name: payment-exchange-redis
+    restart: unless-stopped
     # maxmemory-policy allkeys-lru: evict least-recently-used keys under memory
     # pressure instead of returning errors (default noeviction is wrong for a cache).
     # maxmemory 256mb: cap Redis memory — adjust to suit your server.
```

### Purpose
Redis restarts automatically after a crash or Docker/host restart, unless it was stopped by hand. Intent: NEEDS_VERIFICATION (no comment or commit). Other services in the file may or may not already carry a restart policy; I did not compare.

### Verification
- `docker compose config --quiet`: exit 0 (file parses and validates).
- `git diff -U0 -- docker-compose.yml` shows a single hunk (`@@ -78,0 +79 @@`) that adds one line inside the `redis` service. No other service changed.

### Related task
Infrastructure resilience. Unrelated to wallet hardening, guest exchange, or monitoring, except that cache/session/queue availability depends on Redis.

### Risk assessment
- Security: none.
- Behavior: only on restart events. A crash-looping Redis would restart forever (visible via `docker ps`).
- Deploy: takes effect when the redis container is recreated (`docker compose up -d redis`). The same file is used for local dev; a restart policy is also not what a dev machine usually wants, which is why it is a local-vs-production decision for the owner.

### Tests and results actually run
No application tests apply. Ran `docker compose config --quiet`: **exit 0**. Did not recreate the redis container.

### Recommendation: **COMMIT SEPARATELY** (one line, low risk), after the owner confirms it is wanted in the shared compose file and not only on this machine.

### Commit commands (do NOT run until owner approves)
```
git add docker-compose.yml
git commit -m "chore: restart redis container unless stopped" -- docker-compose.yml
```
**AWAITING OWNER REVIEW - NOT COMMITTED.**

---

## Files created by this review pack (all new, uncommitted state noted)

Committed in the docs commit (explicit paths): this report, `docs/fintech/AUTHORIZATION_HIERARCHY_PROPOSAL.md`, the four `.patch` files, `signoff-a-base-sha.txt`, `route-gating-summary.txt`.

Left untracked on purpose:
- `tests/Unit/OrderBlockchainDepositsRelationTest.php` and `tests/Unit/ReviewPackLogNotSentToSlackTest.php`. The relation test fails on a clean HEAD (the relation only exists in the uncommitted `Order.php`), so committing it alone would break the suite. Each test is included in the matching per-file commit command above.
- `tests/Feature/Admin/EnsureUserIsAdminTest.php` and `.agents/tasks/fintech-m00/super-admin-review.md` (edited on disk with the owner-decision header).
