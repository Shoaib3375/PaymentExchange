# FE-M10 Baseline Inspection Report

**Branch:** `fintechEngineeringIntegration`
**Captured:** FE-M10 start-gate inspection
**Prepared by:** Automated baseline step

---

## 1. Frontend Root and Router Type

| Item | Value |
|---|---|
| Frontend root | `e:\laravel\payments\PaymentExchange\frontend\` |
| Framework | Next.js 14.2.5 (confirmed in `package.json` and `next.config.mjs`) |
| Router type | **App Router** (`frontend/app/` with route-group folders) |
| Config file | `frontend/next.config.mjs` (ESM, PWA-wrapped via `@ducanh2912/next-pwa`) |
| TypeScript | Strict mode, `tsconfig.json` paths: `@/*` → `./` |
| Output mode | `standalone` |

---

## 2. Component Library

**Tailwind CSS** only. No shadcn/ui, MUI, Radix or Headless UI in `package.json`. All UI is bespoke inline Tailwind, with a custom design token palette visible in the sidebar layout (`bg-ink`, `text-gold`, `text-brick`, `text-muted`, `bg-paper`, `border-paper2`). No component library dependency was found in `devDependencies` or `dependencies`.

---

## 3. Auth HOC Pattern

No HOC. Auth is enforced at two levels:

1. **Middleware** (`frontend/middleware.ts`): cookie presence check only. If `auth_token` cookie is absent, redirects to `/auth`. Applies to `matcher: ['/admin/:path*', '/dashboard/:path*', ...]`. It does not validate the token server-side.

2. **Layout-level client guard** (`frontend/app/(admin)/layout.tsx`): calls `useProfile()` on mount. If the profile request returns an error, redirects to `/auth`. If the user is not an admin (`isAdmin` from `useAuthStore`), redirects to `/dashboard`. This is the effective auth HOC pattern — a `'use client'` layout component that guards the entire admin section.

There is no server-side permission check: `middleware.ts` comment states _"Server-side authorisation in middleware.ts verifying token validity"_ is a planned M10 change. `isAdmin` resolves from `useAuthStore`, which reads the profile response `is_admin` flag plus role membership.

---

## 4. API Client Pattern

| Item | Detail |
|---|---|
| HTTP client | **axios** (`^1.7.2`), single shared instance exported from `frontend/lib/api/http.ts` |
| Base URL | `process.env.NEXT_PUBLIC_API_BASE_URL` |
| Auth channel (primary) | HttpOnly `auth_token` cookie, sent via `withCredentials: true` |
| Auth channel (fallback) | localStorage `auth_token` → `Authorization: Bearer` header (for mobile/SSR clients that cannot rely on cookies) |
| Response normalisation | Interceptors: 429 → toast, 503 → redirect to `/maintenance`, 401 → `clearToken()` + redirect to `/auth` |
| Admin API module | `frontend/lib/api/admin/index.ts` — collection of typed API objects (`AdminDashboardApi`, `AdminWalletApi`, `AdminReconciliationApi`, etc.), each calling the shared `http` instance |
| Data fetching | **TanStack Query** (`@tanstack/react-query ^5.51.1`) throughout; queries use `queryKey` arrays and `refetchInterval` for live data |
| State management | **zustand** (`^4.5.4`) for global auth state (`useAuthStore`) |

**Token fallback status:** The localStorage fallback documented in roadmap A19 (`lib/api/http.ts:24-27`) remains present. It is now commented as an intentional fallback for non-browser clients, but it is still active code. The roadmap notes its removal is coordinated with M09b (not yet done).

**Money serialisation issue (gap L-1, A19):** The admin dashboard page (`frontend/app/(admin)/admin/dashboard/page.tsx`) contains `Number(stats.total_volume_usd).toLocaleString()`, which passes a money value through `Number`. No decimal library (`decimal.js`, `big.js`) is present in `package.json`. This is the existing finding AT-M10-01/AT-M10-02 targets.

---

## 5. Admin Section Structure Summary

### Route group: `frontend/app/(admin)/`

Top-level `layout.tsx` holds the entire admin chrome (header, sidebar nav, auth guard). The sidebar is defined by the `ADMIN_NAV` array and divides into sections:

| Sidebar section | Pages included |
|---|---|
| Overview | `dashboard` |
| Operations | `operations`, `users`, `currencies`, `exchanges`, `transactions` |
| Exchange Platform | `orders`, `quotes`, `exchange-pairs`, `providers`, `networks`, `webhooks`, `reconciliation`, `reconciliation/cases`, `recovery-actions`, `blockchain-deposits`, `blockchain-payouts` |
| Accounts & Finance | `compliance`, `wallets`, `wallet-addresses`, `deposit-requests`, `withdraw-requests`, `payments`, `subscriptions`, `subscription-catalog`, `subscription-management` |
| Insights | `kyc`, `reports`, `support` |
| System | `referrals`, `notifications`, `settings`, `roles`, `logs` |

### Pages under `frontend/app/(admin)/admin/`:
`blockchain-deposits`, `blockchain-payouts`, `cases`, `compliance`, `currencies`, `dashboard`, `deposit-requests`, `exchange-pairs`, `exchanges`, `kyc`, `logs`, `networks`, `notifications`, `operations`, `orders`, `payments`, `providers`, `quotes`, `reconciliation`, `recovery-actions`, `referrals`, `reports`, `roles`, `settings`, `subscription-catalog`, `subscription-management`, `subscription-payment-methods`, `subscriptions`, `support`, `transactions`, `users`, `wallet-addresses`, `wallets`, `webhooks`, `withdraw-requests`

**Pages that exist for M10 gap rows:**

| Gap row | Required page | Exists? | Notes |
|---|---|---|---|
| 10.1 | Finance dashboard | ✅ Partial | `dashboard/page.tsx` — covers basic counters, reconciliation case summary, treasury unsettled orders, failed webhooks. No fee revenue, FX P&L, or ledger summary. `Number()` on amount (gap L-1). |
| 10.2 | Ledger browser + trial balance | ❌ MISSING | No page found under `admin/`. No ledger browser, journal viewer, or trial balance page. |
| 10.3 | Wallet total/reserved/available | ✅ Partial | `wallets/page.tsx` — shows `balance`, freeze/unfreeze, adjust. No reserved/available columns (gap 4.1 not yet implemented). |
| 10.4 | Reconciliation dashboard | ✅ Partial | `reconciliation/page.tsx` and `reconciliation/cases/` exist. Backend M08 reconciliation-engine `dashboard` endpoint exists (`/admin/reconciliation-engine/dashboard`). Detail of reconciliation page internals not fully read but directory confirmed. |
| 10.5 | Governance dashboard (approvals, role history, break-glass) | ❌ Partial | `roles/page.tsx` exists. `approval-requests` and `permission-history` backend routes exist (M09b). No dedicated governance dashboard page; no break-glass log page visible in admin nav. |

---

## 6. Backend Endpoints — Existence Check

All routes are grouped under `Route::prefix('api/v1/admin')` with `auth:sanctum` + `admin` gate.

### GET /api/v1/admin/finance/summary (FinanceDashboardController)
**STATUS: ❌ MISSING.** No `FinanceDashboardController` exists under `app/Http/Controllers/Api/Admin/` or `app/Http/Controllers/Admin/`. No `finance/summary` route in `routes/api.php`. The closest is `GET /admin/dashboard/stats` (via `DashboardController`) which covers basic exchange/user counters but not the full finance summary defined for M10.

### GET /api/v1/admin/ledger/accounts
**STATUS: ❌ MISSING.** No `LedgerBrowseController`, no ledger account endpoint under `/admin/ledger/` in `routes/api.php`. The only ledger routes are under the internal investigation group (`/api/internal/investigation/v1/users/{id}/ledger`, `/api/internal/investigation/v1/orders/{uuid}/ledger`, `/api/internal/investigation/v1/ledger/journal/{uuid}`) — these are AGIO-facing, not admin-facing.

### GET /api/v1/admin/ledger/accounts/{id}, /journals, /journals/{id}, /trial-balance
**STATUS: ❌ MISSING.** Same finding as above — none of these admin-facing ledger routes exist.

### GET /api/v1/admin/wallets/{id}/holds
**STATUS: ❌ MISSING.** The `/admin/wallets/{wallet}` show route exists (`AdminWalletController`). `/admin/wallets/{wallet}/holds` does not appear in `routes/api.php`. `balance_holds` data is not exposed through any admin API endpoint.

### GET /api/v1/admin/wallets/{id}/transactions
**STATUS: ❌ MISSING.** Same pattern — no `/admin/wallets/{id}/transactions` route in `routes/api.php`. The wallet show endpoint returns wallet-level data only.

### GET /api/v1/admin/reconciliation/dashboard (M08)
**STATUS: ✅ EXISTS** — but at a different path. The M08 reconciliation dashboard endpoint is:
```
GET /api/v1/admin/reconciliation-engine/dashboard
```
Registered at `routes/api.php:361` via `M08ReconciliationController::dashboard`, prefixed under `reconciliation-engine` (not `reconciliation`), behind `can:view-reconciliation` middleware. The path in the task spec (`/admin/reconciliation/dashboard`) does not match the actual registered path (`/admin/reconciliation-engine/dashboard`).

### GET /api/v1/admin/governance/summary
**STATUS: ❌ MISSING.** No `governance/summary` route exists. `app/Http/Controllers/Admin/UserGovernanceController.php` exists (for role/permission revocation) and `app/Http/Controllers/Admin/ApprovalRequestController.php` exists (maker-checker). There is no governance summary endpoint. The `PermissionHistoryController.php` exists in `app/Http/Controllers/Admin/` but was not found with a registered route for `governance/summary`.

---

## 7. Backend Endpoints Summary Table

| Endpoint | Exists | Actual path (if different) |
|---|---|---|
| `GET /admin/finance/summary` | ❌ No | — |
| `GET /admin/ledger/accounts` | ❌ No | — |
| `GET /admin/ledger/accounts/{id}` | ❌ No | — |
| `GET /admin/ledger/journals` | ❌ No | — |
| `GET /admin/ledger/journals/{id}` | ❌ No | — |
| `GET /admin/ledger/trial-balance` | ❌ No | — |
| `GET /admin/wallets/{id}/holds` | ❌ No | — |
| `GET /admin/wallets/{id}/transactions` | ❌ No | — |
| `GET /admin/reconciliation/dashboard` (M08) | ⚠️ Path mismatch | `GET /admin/reconciliation-engine/dashboard` |
| `GET /admin/governance/summary` | ❌ No | — |

**Note on M08 path:** The spec path is `/admin/reconciliation/dashboard`; the actual registered path is `/admin/reconciliation-engine/dashboard`. The endpoint is fully implemented in `M08ReconciliationController::dashboard`.

---

## 8. Existing Admin Controllers Relevant to M10

| Controller | Location | Purpose |
|---|---|---|
| `DashboardController` | `Api/Admin/DashboardController.php` | Stats, rate-history, search (existing finance overview) |
| `WalletController` | `Api/Admin/WalletController.php` | Wallet list/show/freeze/unfreeze/adjust; no holds or transactions sub-routes |
| `ReconciliationController` (M08) | `Admin/ReconciliationController.php` | Full M08 engine: runs, cases, dashboard — at `/reconciliation-engine/*` |
| `ReconciliationController` (older) | `Api/Admin/ReconciliationController.php` | Older recon runs, items, treasury — at `/reconciliation/*` |
| `ReconciliationCasesController` | `Api/Admin/ReconciliationCasesController.php` | Swap recon cases summary, list, resolve, escalate |
| `ApprovalRequestController` | `Admin/ApprovalRequestController.php` | M09b maker-checker — at `/approval-requests/*` |
| `UserGovernanceController` | `Admin/UserGovernanceController.php` | Role/permission revocation — at `users/{user}/revoke-role` |
| `PermissionHistoryController` | `Admin/PermissionHistoryController.php` | Present; route registration not confirmed in this inspection |

---

## 9. Baseline Test Count

The Docker test suite timed out during this run. The authoritative test count carried from FE-M09 final is used:

| Metric | Count |
|---|---|
| Total | **917** |
| Passed | **917** |
| Failed | **0** |
| Skipped | **1** (`ProviderExecutionGuardTest` — awaiting governance activation) |
| Source | `.agents/tasks/fintech-m00/m09-test-results.txt` |

---

## 10. Hard Blockers

No single hard blocker prevents all M10 work. The analysis below distinguishes backend gaps from frontend gaps:

### Backend gaps (new controllers/routes required for M10)
All six backend endpoints listed in section 7 are missing. M10 frontend pages for ledger browser, trial balance, holds view, finance summary, and governance dashboard cannot be built until their backend APIs exist. These are planned M10 work items, not blockers discovered by this inspection.

**Exception:** The M08 reconciliation dashboard endpoint exists at a different path than the spec assumed. The frontend API client does not yet call it. This is a naming alignment task, not a missing feature.

### Frontend gaps (existing pages to be extended)
- `Number()` on money in `dashboard/page.tsx` (gap L-1) — must be fixed before M10 is complete (AT-M10-01).
- No decimal library in `package.json` — `decimal.js` or `big.js` must be added before money formatting changes (Q7, roadmap section 1.4).
- `localStorage` token fallback (`lib/api/http.ts`) — must be removed in coordination with M09b completion.
- `middleware.ts` does not validate token server-side — roadmap notes this as a planned M10 addition.

### Dependencies not yet complete
Per the roadmap (section 2, order 13), M10 depends on M02, M03, M08, M09a/M09b, and M04 (reserved balance). Of these:
- **M08**: ✅ Complete (reconciliation-engine endpoints live).
- **M09a / M09b**: ✅ Complete (governance routes, approval requests, role revocation all present in `routes/api.php`).
- **M02 (authoritative ledger)**: ledger browse endpoints do not yet exist — required before the ledger browser page can be built.
- **M03 (audit trail)**: `FinancialAuditLogController.php` exists in `Api/Admin/`; audit log routes present.
- **M04 (reservations)**: `balance_holds` table exists but no admin-facing holds endpoint exists yet.

**No hard blocker prevents starting M10 incrementally.** The existing dashboard page, reconciliation pages, and wallets page can be updated/improved immediately. New pages (ledger browser, finance summary, governance dashboard) are blocked on their respective backend milestones, which is expected by the roadmap dependency order.

---

## 11. Summary

| Item | Finding |
|---|---|
| Frontend root | `e:\laravel\payments\PaymentExchange\frontend\` |
| Router type | App Router (Next.js 14.2.5) |
| Component library | Tailwind CSS only (bespoke, no shadcn/ui or MUI) |
| Auth HOC pattern | `'use client'` layout guard: `useProfile()` + `useAuthStore().isAdmin`; `middleware.ts` checks cookie presence only |
| API client | axios singleton (`lib/api/http.ts`) with HttpOnly cookie primary + localStorage fallback; TanStack Query for data fetching |
| Admin section structure | 36+ pages under `app/(admin)/admin/`; sidebar divides into Overview / Operations / Exchange Platform / Accounts & Finance / Insights / System |
| Decimal library | ❌ Not present — `Number()`/`parseFloat()`/`toFixed()` on money still in dashboard page (AT-M10-01, AT-M10-02 targets) |
| `GET /admin/finance/summary` | ❌ Missing |
| `GET /admin/ledger/accounts` (and sub-routes) | ❌ Missing |
| `GET /admin/wallets/{id}/holds` | ❌ Missing |
| `GET /admin/wallets/{id}/transactions` | ❌ Missing |
| `GET /admin/reconciliation/dashboard` (M08) | ⚠️ Present at `/admin/reconciliation-engine/dashboard` |
| `GET /admin/governance/summary` | ❌ Missing |
| Baseline test count | **917 passed, 1 skipped, 0 failed** (from M09 final; suite timed out in this run) |
| Hard blockers | None — M10 can begin incrementally on existing pages; backend APIs for new pages follow their owning milestones |

---

*Report generated by FE-M10 baseline inspection step.*
