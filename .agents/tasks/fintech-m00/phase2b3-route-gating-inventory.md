# Phase 2B-3 Part B.1: admin money route gating inventory (state at base `8ada553`)

Source: `docker exec payment-exchange-app php artisan route:list --json --path=admin`, raw output `.agents/tasks/fintech-m00/phase2b3-runs/step1-route-list-admin.json` (210 admin routes). Run environment: `.agents/tasks/fintech-m00/phase2b3-runs/step1-env.txt` (image `sha256:e55e6f7ee78e5fe6184c75b4bb50c7d88a35f395bed0a4116c4e519eaa2a6ebf`, PHP 8.4.28; this container was built from the working-tree `Dockerfile` that carries the uncommitted owner change).

Every route below carries the same base stack: `api, Authenticate:sanctum, ThrottleRequests:api, CheckMaintenanceMode, EnsureUserIsAdmin (alias 'admin'), ThrottleRequests:admin`. The column "Extra gate" lists anything beyond that stack. Runtime flags at inventory time: `fintech.governance.enforce=false`, `fintech.audit.enabled=false`, `fintech.wallet.holds_enabled=false`, `fintech.wallet.withdrawal_holds.enabled=false` (read via artisan tinker, dev `.env` not opened).

## In-scope money routes

| Method | URI (`api/v1/admin/...`) | Controller@method | Extra gate today | Only the `admin` alias? | In-controller governance today (all only when `enforce` = true unless noted) | Proposed permission under enforce (Part B.2) |
|---|---|---|---|---|---|---|
| POST | `withdraw-requests/{withdrawRequest}/approve` | `Api\Admin\WithdrawRequestController@approve` | none | **YES** | self-approval `:200-204`; large-withdrawal gate `:210-220`; `bindWallet` policy `:232` (always); pending recheck under lock `:187-197` (always) | `approve-withdrawal` |
| POST | `withdraw-requests/{withdrawRequest}/reject` | `...@reject` | none | **YES** | status recheck under lock `:433-439` (always); no self-reject check | `reject-withdrawal` |
| POST | `withdraw-requests/bulk-action` | `...@bulkAction` | none | **YES** | per item the same cores; no size cap (`withdrawal_ids` `min:1`, no max, `:527`) | `approve-withdrawal` when `action=approve`, `reject-withdrawal` when `action=reject` (controller-level check, the action is in the body) |
| POST | `withdraw-requests/{withdrawRequest}/mark-processing` | `...@markProcessing` | none | **YES** | status recheck under lock `:360` (always) | `approve-withdrawal` (reuse; see design note D-B2) |
| POST | `withdraw-requests/{withdrawRequest}/complete` | `...@complete` | none | **YES** | status recheck under lock `:397` (always) | `approve-withdrawal` (reuse) |
| POST | `wallets/{wallet}/adjust` | `Api\Admin\WalletController@adjust` | none | **YES** | `MANUAL_WALLET_ADJUSTMENT` approval must exist for the wallet (`:72-80`, enforce only; not bound to amount, not consumed) | `adjust-wallet-balance` |
| POST | `wallets/{wallet}/freeze` | `...@freeze` | none | **YES** | none (no lock, no transaction) | `freeze-wallet` |
| POST | `wallets/{wallet}/unfreeze` | `...@unfreeze` | none | **YES** | none | `freeze-wallet` |
| POST | `wallet-holds/release-requests` | `Admin\WalletHoldReleaseController@store` | `can:release-wallet-hold` | no | service: reason, reference, eligibility (always) | already gated; add self-release check under enforce |
| POST | `wallet-holds/release-requests/{id}/approve` | `...@approve` | `can:release-wallet-hold` | no | maker != checker (service + DB constraint, always); eligibility re-checked under locks (always) | already gated |
| POST | `wallet-holds/release-requests/{id}/reject` | `...@reject` | `can:release-wallet-hold` | no | maker != checker | already gated |
| POST | `wallet-holds/repair-requests` | `Admin\WalletHoldRepairController@store` | `can:repair-wallet-hold` | no | `repair_enabled` switch; service re-checks permission (`RepairWithdrawalHold.php:667-673`) | already gated |
| POST | `wallet-holds/repair-requests/{id}/approve` | `...@approve` | `can:repair-wallet-hold` | no | maker != checker; evidence token; locks withdrawal -> wallet -> hold (always); inline ownership check `RepairWithdrawalHold.php:487-488` (not the `bindWallet` policy); no large-withdrawal gate; no self check | already gated; add `bindWallet`, self check, large-withdrawal gate under enforce |
| POST | `wallet-holds/repair-requests/{id}/reject` | `...@reject` | `can:repair-wallet-hold` | no | maker != checker | already gated |
| POST | `approval-requests` | `Admin\ApprovalRequestController@store` | `can:approve-maker-checker` (+ `$this->authorize` in controller) | no | dedicated types refused | already gated |
| POST | `approval-requests/{id}/approve` | `...@approve` | `can:approve-maker-checker` | no | maker != checker (service); no row lock | already gated |
| POST | `approval-requests/{id}/reject` | `...@reject` | `can:approve-maker-checker` | no | maker != checker | already gated |
| POST | `approval-requests/{id}/escalate` | `...@escalate` | `can:approve-maker-checker` | no | actor/escalatee != maker | already gated |
| POST | `approval-requests/{id}/emergency-override` | `...@emergencyOverride` | `can:emergency-override` | no | service checks `hasPermissionTo('emergency-override')`; **no PENDING check** | already gated; add PENDING check under enforce |
| PATCH | `reconciliation-engine/cases/{caseId}/status` | `Admin\ReconciliationController@updateCaseStatus` | `can:view-reconciliation`, `can:resolve-reconciliation-case` | no | transition table; no lock, no transaction, no audit | already gated (audit added in Part A) |
| PATCH | `monitoring/cases/{id}/status` | `Admin\MonitoringController@updateStatus` | `can:view-monitoring`, `can:resolve-monitoring-case` | no | own audit chain, in txn | already gated |
| - | ledger correction / reversal / posting | none | - | - | No HTTP endpoint exists for `LedgerPostingService::post/reverse/correct/adjustDifference` or period close (route list has no non-GET `ledger` route). They are service/CLI only. | `post-ledger-entry` / `reverse-ledger-entry`: nothing to gate on HTTP; recorded as N/A |

## Admin-alias-only routes that touch money or permissions but are OUT of this workflow's scope

Listed so the owner sees them; not changed (protected areas or outside the Phase 2 money paths):

| Route | Why out of scope |
|---|---|
| `deposit-requests/{id}/confirm`, `/reject`, `deposit-requests/bulk-action` | deposits are protected ("do not change unrelated deposit behavior") |
| `exchange-requests/{id}/approve`, `/complete`, `/reject` | exchange purchases are excluded from Phase 2; debits there already pass the O2 guard |
| `orders/{order}/refund`, `/mark-refunded`, `/retry-payout`, `/mark-payout-verified`, `/cancel`, `/fail`, `/resume-from-hold`, `/clear-risk` | guest/orders and provider integrations are protected |
| `referrals/manual-reward`, `referrals/rewards/{reward}/cancel` | referral credits go through `WalletLedgerService::record()` (audited by Part A once audit is on) but the route is not a Phase 2 governance route |
| `admins` (POST, `RoleController@storeAdmin`, assigns a role, sets `is_admin`) | permission change; audited by Part A (role listener), no new route gate in this workflow (owner decision, see `AUTHORIZATION_HIERARCHY_PROPOSAL.md` finding 4) |
| `users/{user}/revoke-role`, `/revoke-permission` | already gated `can:manage-roles` / `can:manage-permissions` |
| `reconciliation/cases/{id}/resolve|escalate|investigate`, `reconciliation/items/{id}/resolve`, `reconciliation/runs` | legacy order reconciliation (orders domain), alias only; inventory only |

## Summary

- Admin money routes protected by the `admin` alias ONLY (no permission): withdraw approve, reject, bulk-action, mark-processing, complete; wallet adjust, freeze, unfreeze (8 routes).
- Already permission-gated: hold release (3), hold repair (3), approval requests (5), reconciliation-engine case status, monitoring case status.
- No ledger posting/reversal/correction HTTP endpoints exist.
- Existing permission names cover every action (seeder `database/seeders/RolesAndPermissionsSeeder.php:28-56`): `approve-withdrawal`, `reject-withdrawal`, `adjust-wallet-balance`, `freeze-wallet`, `release-wallet-hold`, `repair-wallet-hold`, `approve-maker-checker`, `emergency-override`, `post-ledger-entry`, `reverse-ledger-entry`. No new permission name is required if mark-processing and complete reuse `approve-withdrawal` (design note D-B2).
- Roles holding them today (seeder `ROLE_PERMISSIONS` `:105-225`): `approve-withdrawal`/`reject-withdrawal` -> `finance_admin`, `withdrawal_approver`, `super_admin`; `adjust-wallet-balance` -> `finance_admin`, `treasury_operator`, `super_admin`; `freeze-wallet` -> `finance_admin`, `super_admin`. The role `admin` (DatabaseSeeder) holds no permission, so under enforce an `is_admin`/`admin`-role user without one of these roles loses access to the 8 routes. That is the intended governance effect and happens only when `FINTECH_GOVERNANCE_ENFORCE=true`.
