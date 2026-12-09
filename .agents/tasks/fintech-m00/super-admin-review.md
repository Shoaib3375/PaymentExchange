**OWNER DECISION: REJECTED FOR NOW (kept uncommitted and isolated); reconsider after hierarchy + tests**

Next step: see `docs/fintech/AUTHORIZATION_HIERARCHY_PROPOSAL.md` (hierarchy, permission matrix, migration stages, acceptance tests). The middleware file stays uncommitted and unmodified by this workflow.

Correction to the counts below (re-measured with `php artisan route:list --json`): the `admin` alias is on 190 routes; 23 also carry a permission gate and 167 are alias-only. The text below says 185 and 3.

# super_admin middleware change: review

Status: **AWAITING OWNER APPROVAL**. Not committed, not staged. Isolated from the wallet-hardening commits.

## The diff (app/Http/Middleware/EnsureUserIsAdmin.php, uncommitted)

```diff
-        if (! $user || (! $user->is_admin && ! $user->hasAnyRole(['admin', 'super-admin']))) {
+        if (! $user || (! $user->is_admin && ! $user->hasAnyRole(['admin', 'super-admin', 'super_admin']))) {
```

## Findings

- The `admin` route alias maps to `EnsureUserIsAdmin` in `bootstrap/app.php`.
- `RolesAndPermissionsSeeder` seeds `super_admin` (underscore) with every permission (`__all__` sentinel). It does not seed `admin` or `super-admin` (hyphen). The hyphenated role is a legacy name that only the middleware references.
- Without this change, a user holding only the seeded `super_admin` role is blocked by the `admin` middleware unless `is_admin = true`. All existing tests that use `super_admin` (investigation tests) also set `is_admin = true`, so nothing in the repo currently depends on the change.
- `is_admin` and role checks overlap: either one is enough. The change only widens the role list.

## Privilege implications

- A user with `super_admin` and `is_admin = false` gains access to every route in the `Route::prefix('admin')` group in routes/api.php that is gated only by `auth:sanctum`, `admin`, and `throttle:admin`. That is 185 routes under `api/v1/admin/*` in `route:list`. Only 3 of them add a permission gate (for example `view-audit-log`, `view-maker-checker`). Roughly 180 routes depend on the `admin` alias alone, and many are mutating (currencies, exchange pairs, KYC, ledger, compliance, admins, broadcasts).
- `super_admin` already holds all permissions, so for the 3 permission-gated routes it already had access. The widening affects the ungated routes.
- Governance roles (auditor, support_operator, finance_admin, treasury_operator, compliance_officer, reconciliation_operator, withdrawal_approver, service_account) and the investigation service identity are NOT admitted. Confirmed by the new tests.
- Risk: granting `super_admin` now implies full legacy-admin access, which may be broader than intended for a role created for governance. Operators who assign `super_admin` to a non-`is_admin` user will get that access.

## Tests

New file: `tests/Feature/Admin/EnsureUserIsAdminTest.php`. Uses the real middleware on `GET /api/v1/admin/governance/summary` (admin alias, no extra gate) and calls the middleware directly.

Run with the working-tree change present (no stash): `docker exec payment-exchange-app php artisan test tests/Feature/Admin/EnsureUserIsAdminTest.php` -> **17 passed (31 assertions)**.

Covers: unauthenticated 401 (route) and 403 JSON (middleware alone); ordinary user 403; `is_admin` allowed; `admin` role allowed; `super-admin` allowed; `super_admin` allowed; eight governance roles each 403; investigation service identity 403; role removal returns 403.

Only `test_underscore_super_admin_role_is_allowed` depends on the diff (read from the diff: it is the only role string added). Not executed against the original middleware, because the working tree was not altered.

## Security findings

None. No governance role or the service identity passes the admin middleware.

## Recommendation

Approve only if `super_admin` is meant to be a full administrator. Otherwise, assign `is_admin` explicitly and leave the middleware as is. Consider later removing the legacy hyphenated `super-admin` after confirming no production user holds it.

## Owner commands (AWAITING OWNER APPROVAL)

```
git add app/Http/Middleware/EnsureUserIsAdmin.php tests/Feature/Admin/EnsureUserIsAdminTest.php
git commit -m 'feat(auth): allow super_admin role through admin middleware'
```
