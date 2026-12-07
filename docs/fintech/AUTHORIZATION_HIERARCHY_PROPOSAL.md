# Authorization hierarchy proposal (PROPOSAL ONLY)

**Status: proposal for owner review. Nothing here is implemented.** No middleware, route, seeder, permission or test in the repository was changed to produce it.
Context: the owner **rejected for now** the uncommitted `EnsureUserIsAdmin.php` change (adds `super_admin` to the `admin` alias). It stays uncommitted and isolated until this hierarchy and the acceptance tests below exist.
Guest Exchange is untouched: its routes are public/guest routes and none of them uses the `admin` alias.

Measured on 2026-12 with `php artisan route:list --json` inside Docker (361 routes total). Summary file: `.agents/tasks/fintech-m00/uncommitted-edits/route-gating-summary.txt`.

## 1. Inventory of identities and roles

| Identity | Where defined | How it is used today |
|---|---|---|
| `users.is_admin` boolean | `users` table, `User` cast | Passes the `admin` alias on its own. Also read directly by `CheckMaintenanceMode`, `HorizonServiceProvider` (`viewHorizon`), `OrderResource`/`QuoteResource`/`CurrencyResource`/`ExchangeRequestResource`/`AssetNetworkResource` (extra fields for admins), `RoleController::admins()`. |
| role `admin` (spatie) | `DatabaseSeeder` (`firstOrCreate`) | Passes the `admin` alias. Holds no permissions. |
| role `customer` (spatie) | `DatabaseSeeder` | Ordinary users. |
| role `super-admin` (hyphen) | Not seeded. Only named in `EnsureUserIsAdmin` | Legacy name, passes the `admin` alias if someone created it by hand. |
| role `super_admin` (underscore) | `RolesAndPermissionsSeeder` | Seeded with every permission (`__all__`). Does NOT pass the `admin` alias unless `is_admin = true` (the uncommitted change would admit it). |
| roles `finance_admin`, `treasury_operator`, `compliance_officer`, `reconciliation_operator`, `withdrawal_approver`, `auditor`, `support_operator` | `RolesAndPermissionsSeeder` | Have explicit permissions. Do not pass the `admin` alias unless `is_admin = true`. |
| role `service_account` | `RolesAndPermissionsSeeder` | `view-ledger`, `view-wallet` only. Used for the investigation service identity. |
| Investigation service identity | `App\Domain\Investigation\InvestigationServiceIdentity`, `EnsureInvestigationServiceIdentity` | Sanctum token with ability `service:investigation:read`, `is_admin = false`, roles exactly `['service_account']`, status active. Rejected if `is_admin` is true. 44 `internal/investigation` routes. Not admitted by the `admin` alias. |
| Compliance / KYC roles | Only `compliance_officer`. KYC status is a user attribute (`users.kyc_status`), not a role | `compliance_officer` has no KYC-specific permission. KYC admin routes (`admin/kyc`) are alias-only. |

Permissions seeded (27): financial (14), governance (6), config (5), monitoring (2). Seeder comment states the intended rule: "No permissions are granted solely because an account has an admin role."

Facts about how admins get created:
- `RoleController::storeAdmin` (`POST api/v1/admin/admins`, alias-only) creates a user with `is_admin = true` for **any** role in `roles` (validation is `exists:roles,name`). So an admin created with role `auditor` is an `is_admin` user and therefore passes the alias on all 167 alias-only routes, and the auditor role's read-only intent is bypassed.
- Because that endpoint is alias-only, any `is_admin` user can create a new admin with `super_admin`.

## 2. How the `admin` alias and `can:` gates combine today

`bootstrap/app.php:31` maps `admin` to `App\Http\Middleware\EnsureUserIsAdmin`. It passes when `is_admin` is true, or the user has role `admin` or `super-admin`. The admin route group also applies `auth:sanctum`, `throttle:admin`, `CheckMaintenanceMode`.

A permission gate is added on a route as `Authorize:<permission>` (Laravel `can:`). Gated routes still require the alias first. There are no `can:` gated routes outside the admin group (0 found).

| Gating | Routes |
|---|---|
| Admin alias only (no permission check) | **167** |
| Admin alias + permission gate | **23** |
| Total routes using the alias | **190** |

(An earlier review said 185 and 3. The re-measured figures are 190 and 23.)

### Permission-gated routes (23), all also behind the alias
| Permission | Routes |
|---|---|
| `view-maker-checker` | `GET approval-requests`, `GET approval-requests/{id}` |
| `approve-maker-checker` | `POST approval-requests`, `.../{id}/approve`, `.../{id}/escalate`, `.../{id}/reject` |
| `emergency-override` | `POST approval-requests/{id}/emergency-override` |
| `view-audit-log` | `GET audit-log` |
| `view-monitoring` | `GET monitoring/cases`, `cases/{id}`, `dashboard`, `evaluations` |
| `view-monitoring` + `resolve-monitoring-case` | `PATCH monitoring/cases/{id}/status` |
| `view-permission-history` | `GET permission-history` |
| `view-reconciliation` | `GET reconciliation-engine/cases/{caseId}`, `dashboard`, `runs`, `runs/{id}`, `runs/{id}/cases` |
| `view-reconciliation` + `resolve-reconciliation-case` | `PATCH reconciliation-engine/cases/{caseId}/status` |
| `manage-permissions` | `POST users/{user}/revoke-permission` |
| `manage-roles` | `POST users/{user}/revoke-role` |
| `view-webhooks` | `GET webhook-explorer` |

### Alias-only routes (167) by resource
reconciliation 13, orders 12, liquidity-providers 10, exchange-pairs 9, subscription-services 8, withdraw-requests 8, compliance 8, wallets 7, deposit-requests 6, wallet-addresses 6, users 6, referrals 6, exchange-requests 5, ledger 5, networks 5, subscription-payment-methods 5, currencies 5, recovery-actions 4, kyc 4, support-tickets 4, asset-networks 4, subscription-orders 3, dashboard 3, quotes 3, webhook-events 3, settings 2, step-up 2, admins 2, broadcasts 2, reports 2, roles 1, governance 1, finance 1, files 1, activity-logs 1.

Notable alias-only sensitive areas: `withdraw-requests`, `wallets`, `ledger`, `settings`, `admins`, `roles`, `kyc`, `compliance`, `liquidity-providers`, `currencies`, `exchange-pairs`, `broadcasts`.

## 3. The gaps

1. **Roles with permissions, blocked by the alias.** `finance_admin`, `treasury_operator`, `compliance_officer`, `reconciliation_operator`, `withdrawal_approver`, `auditor`, `support_operator` hold explicit permissions but cannot reach any admin route unless also `is_admin = true` (or role `admin`). `super_admin` is in the same position. Confirmed by `EnsureUserIsAdminTest` (governance roles alone get 403).
2. **Alias grants broad power without permissions.** Anyone with `is_admin = true` or role `admin` reaches 167 routes with no permission check, including withdraw-requests, wallets, ledger, settings, admins and roles. The role `admin` has zero permissions yet full reach. No separation of duties applies on these routes.
3. **Seeded permissions with no route enforcement.** These permissions exist but no admin route requires them: `view-ledger`, `post-ledger-entry`, `reverse-ledger-entry`, `view-wallet`, `freeze-wallet`, `adjust-wallet-balance`, `approve-withdrawal`, `reject-withdrawal`, `view-provider-logs`, `replay-webhooks`, `manage-fee-config`, `manage-rate-config`, `manage-asset-config`, `manage-withdrawal-limits`, `manage-provider-config`. (Controller-level `authorize()` calls exist only for maker-checker, emergency-override, manage-roles, manage-permissions.) So the role matrix looks fine on paper but does not control the corresponding routes.
4. **Admin creation bypasses role intent.** `storeAdmin` always sets `is_admin = true` (see section 1).
5. **Naming drift.** `super_admin` (seeded) vs `super-admin` (middleware) vs `admin` (DatabaseSeeder).
6. **Break-glass and implicit supremacy.** `super_admin` has every permission by default, with no step-up requirement and no expiry.
7. **Other readers of `is_admin`** (Horizon, maintenance bypass, resource fields) would need a decision when `is_admin` is retired.

## 4. Proposed hierarchy and permission matrix

Principles (from the owner's decisions): least privilege, separation of duties, **no role implies another**, `super_admin` is a break-glass role with explicit permissions and step-up, not an implicit superset.

Proposed route gating: every admin route requires **one named permission**; the `admin` alias becomes "is a staff account" (authenticated + `staff` flag or any admin-area permission) and no longer grants power by itself.

Permissions marked `NEW` do not exist today and need an owner decision; everything else exists in the seeder.

| Role | Purpose | Permissions (proposed) | Explicitly NOT |
|---|---|---|---|
| `support_operator` | Read customer context | `view-wallet`, `view-ledger`, `view-audit-log`, `view-webhooks`, `NEW view-orders`, `NEW view-support-tickets`, `NEW manage-support-tickets` | any money movement, config, roles |
| `auditor` | Read-only oversight | all `view-*`, `view-monitoring` | any write, any approve |
| `reconciliation_operator` | Work reconciliation | `view-ledger`, `view-wallet`, `view-audit-log`, `view-reconciliation`, `resolve-reconciliation-case` | approve withdrawals, post ledger |
| `compliance_officer` | Monitoring and compliance queue | `view-monitoring`, `resolve-monitoring-case`, `view-audit-log`, `view-reconciliation`, `view-permission-history`, `NEW view-kyc`, `NEW manage-kyc` | `approve-withdrawal`; `emergency-override` is questionable for a reviewer role (owner decision) |
| `withdrawal_approver` | Checker for withdrawals | `view-wallet`, `view-ledger`, `approve-withdrawal`, `reject-withdrawal`, `approve-maker-checker`, `view-maker-checker` | `NEW create-withdrawal-request` (maker), config |
| `treasury_operator` | Maker for treasury moves | `view-ledger`, `view-wallet`, `post-ledger-entry`, `adjust-wallet-balance` (as maker only) | approving own entries |
| `finance_admin` | Finance configuration and approvals | `view-ledger`, `reverse-ledger-entry`, `manage-fee-config`, `manage-rate-config`, `manage-asset-config`, `manage-withdrawal-limits`, `approve-maker-checker`, `view-maker-checker` | `manage-roles`, `manage-permissions`; same user cannot be maker and checker |
| `service_account` | Machine read access | `view-ledger`, `view-wallet` plus token abilities | any admin route, `is_admin` |
| `super_admin` (break-glass) | Emergency and role administration | explicit list: `manage-roles`, `manage-permissions`, `emergency-override`, `view-permission-history`, `view-audit-log`. Not an implicit `__all__` | day-to-day finance or compliance work. Every use requires step-up 2FA and writes an audit entry |
| `admin` (legacy) | Migration shim | `NEW legacy-admin-access` (temporary, decays) | everything else |

Rules:
- Maker-checker: the user who creates a withdrawal, ledger entry, config change or role assignment cannot approve it.
- Role assignment and permission changes (`manage-roles`, `manage-permissions`) are held only by `super_admin`, with step-up, and require a second approver via the approval-request flow.
- `emergency-override` needs step-up and a mandatory reason; it is not part of any routine role.
- `is_admin` is demoted to a derived/legacy flag and stops granting route access (Stage 4).
- Guest Exchange routes are unaffected; they never go through the staff gate.

## 5. Staged migration (backward compatible)

| Stage | Change | What it breaks |
|---|---|---|
| 0 (now) | Inventory, proposal, acceptance tests written as specs. No code change. | Nothing. |
| 1 | Add the missing `NEW` permissions and seed them (additive). Add a **read-only audit mode**: log (not block) when an alias-only route is reached by a user without the matching permission. | Nothing. Produces the data needed to size Stage 2. |
| 2 | Seed the `admin` role and migrate existing `is_admin` users to explicit roles for the permissions they actually used (from Stage 1 logs). Fix `storeAdmin` to derive access from the role, not blanket `is_admin = true`. | Admin creation flow behavior changes (owner decision). |
| 3 | Add `can:<permission>` to every alias-only route in small batches, starting with money routes (withdraw-requests, wallets, ledger), then config (settings, currencies, exchange-pairs), then identity (admins, roles, kyc, compliance). Keep the alias as an outer gate. | Any admin currently relying on `is_admin` alone loses access to a batch until given the role. Do batch by batch with rollback = remove the `can:` middleware line. |
| 4 | Redefine the alias as "staff account". Retire direct `is_admin` checks in Horizon, maintenance mode and resources (replace with permission or role checks). Remove the legacy `super-admin` name. | Horizon access, maintenance-mode bypass and admin-only response fields change for users without the new permission. |
| 5 | Only now decide on `super_admin` and the middleware change (the rejected edit becomes either obsolete or a one-line follow-up). Enforce step-up on `manage-roles`, `manage-permissions`, `emergency-override`. | `super_admin` users lose implicit reach. |

Rollback at every stage: the stages are config/data additions plus route middleware lines, so rollback is removing the added middleware line or re-seeding the prior role map. No schema change is proposed in Stages 0 to 4; a `staff` flag, if chosen, would be an additive column.

## 6. Acceptance tests required before reconsidering the super_admin change

Proposed test names (to be written only after owner approval; not added to the repository now). Existing `EnsureUserIsAdminTest.php` (17 tests) stays as the baseline.

Alias and identity:
- `test_unauthenticated_user_gets_401_on_every_admin_route_group`
- `test_ordinary_customer_gets_403_on_every_admin_route_group`
- `test_is_admin_user_without_permission_is_denied_on_permission_gated_route`
- `test_admin_role_without_permissions_is_denied_on_money_routes`
- `test_super_admin_without_is_admin_is_allowed_only_on_explicitly_granted_permissions`
- `test_super_admin_cannot_use_routes_it_has_no_explicit_permission_for`
- `test_super_admin_role_manage_roles_requires_step_up`
- `test_super_admin_emergency_override_requires_step_up_and_reason`
- `test_legacy_super_dash_admin_role_is_rejected_after_stage_4`

Per-role matrix (data provider, one case per role and route group):
- `test_each_governance_role_can_reach_only_its_permitted_routes`
- `test_auditor_has_no_write_route_access`
- `test_support_operator_cannot_reach_withdraw_or_ledger_write_routes`
- `test_service_account_cannot_reach_any_admin_route`
- `test_investigation_service_identity_cannot_reach_admin_routes`
- `test_no_role_inherits_permissions_of_another_role`
- `test_role_permission_map_matches_seeder_snapshot`

Separation of duties:
- `test_maker_cannot_approve_own_withdrawal`
- `test_maker_cannot_approve_own_ledger_entry_or_config_change`
- `test_role_assignment_requires_second_approver`
- `test_store_admin_with_auditor_role_does_not_receive_full_alias_power`

Coverage and regression:
- `test_every_admin_route_declares_a_permission_after_stage_3` (fails when a new alias-only route appears)
- `test_all_seeded_permissions_are_referenced_by_a_route_or_documented_exempt`
- `test_guest_exchange_routes_do_not_require_staff_gate` (regression; Guest Exchange unchanged)
- `test_horizon_and_maintenance_bypass_follow_new_policy`

## 7. Open owner decisions

1. Is `super_admin` break-glass with an explicit permission list (as proposed), or should it remain "all permissions" (today's seeder)?
2. Retire `is_admin` as an access grant (Stage 4), keep it as a staff flag, or keep it as is?
3. Should `storeAdmin` stop setting `is_admin = true` for every created admin, and who may create admins?
4. Names and scope of the `NEW` permissions (kyc, orders, support tickets, create-withdrawal-request, `legacy-admin-access`).
5. Should `compliance_officer` keep `emergency-override`?
6. Which roles require step-up 2FA, and what is the session lifetime for break-glass use?
7. Order of the Stage 3 route batches and the observation period in Stage 1.
8. Does the owner want Horizon and maintenance bypass handled in this program or separately?
9. Legal/compliance review of role responsibilities for the guest manual-review roles (Compliance Officer, Operations Reviewer, Finance Approver) is a separate decision from this proposal and is not covered here.
