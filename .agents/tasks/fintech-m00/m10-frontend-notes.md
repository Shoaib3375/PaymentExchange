# FE-M10 Frontend Implementation Notes

**Branch:** `fintechEngineeringIntegration`
**Step:** M10 frontend implementation
**TypeScript compile:** `npx tsc --noEmit` → **exit 0, no errors**
**ESLint:** No config file present in `frontend/`; not applicable.

---

## Files Created or Modified

### New pages (5)

| Route | File |
|---|---|
| `/admin/finance` | `frontend/app/(admin)/admin/finance/page.tsx` |
| `/admin/ledger` | `frontend/app/(admin)/admin/ledger/page.tsx` |
| `/admin/wallets/[id]` | `frontend/app/(admin)/admin/wallets/[id]/page.tsx` |
| `/admin/reconciliation-ops` | `frontend/app/(admin)/admin/reconciliation-ops/page.tsx` |
| `/admin/governance` | `frontend/app/(admin)/admin/governance/page.tsx` |

### Existing files modified

| File | Change |
|---|---|
| `frontend/app/(admin)/layout.tsx` | Added 4 nav entries to `ADMIN_NAV`; updated sidebar section slice indices |
| `frontend/app/(admin)/admin/wallets/page.tsx` | Added search filter + "Detail" link to wallet rows; removed `parseFloat().toLocaleString()` on balance |
| `frontend/lib/api/admin/index.ts` | Added `AdminFinanceApi`, `AdminLedgerApi`, `AdminWalletHoldsApi`, `AdminReconEngineApi`, `AdminGovernanceApi` |

---

## Page-by-page decisions

### A. Finance Dashboard (`/admin/finance`)
- Calls `GET /api/v1/admin/finance/summary`.
- Renders five tables: customer liabilities, custody assets, available/reserved, fee revenue, outstanding settlements.
- All money values displayed as the raw string from the API — zero uses of `Number()`, `parseFloat()`, or `toFixed()`.
- Refresh button with spinning icon while `isFetching`; last-updated timestamp.
- Loading state: `CardSkeleton` + pulse blocks. Error state: red banner with retry.
- `refetchInterval: 60_000` for background refresh.

### B. Ledger Explorer (`/admin/ledger`)
- Three tabs: Accounts, Journals, Trial Balance.
- Accounts tab: type/status filter dropdowns, paginated table, click row to expand inline detail panel, "Journals →" button jumps to Journals tab with account filter set.
- Journals tab: date_from/to, asset_code, correlation_id filters; paginated; "Detail" button fetches `GET /admin/ledger/journals/{id}` and opens a modal showing all debit/credit entries, source transaction, correlation_id.
- Trial Balance tab: optional as-of-date picker; groups by asset_code, shows total_debits / total_credits / net as raw strings.
- All amounts are raw strings — no numeric coercion.

### C. Wallet Operations (`/admin/wallets` extended + `/admin/wallets/[id]` new)
- Existing wallets list page: added search input (filters by email, name, or currency client-side), replaced `parseFloat().toLocaleString()` with raw `w.balance` string, added "Detail" link to `[id]` page.
- New wallet detail page (`[id]`): shows balance/reserved/available breakdown; Holds tab (paginated, state filter) and Transactions tab (paginated). Uses `AdminWalletHoldsApi.holds()` and `.transactions()`.
- No new nav entry — the existing "Wallets" link is reused; the detail page is reachable from the list.

### D. Reconciliation Operations (`/admin/reconciliation-ops`)
- Uses the actual M08 engine path `GET /admin/reconciliation-engine/dashboard` (via `AdminReconEngineApi`), not the spec path `/admin/reconciliation/dashboard` which does not exist.
- Shows open cases by severity (four counter cards: critical/high/medium/low), recent engine runs table.
- Discrepancy queue below: severity + status filters, "Include resolved" checkbox.
- HIGH/CRITICAL rows get a red left border for visual prominence.
- Case detail modal: evidence comparison (expected vs actual state), escalate + resolve actions. Resolve button shown to all admins; backend enforces `can:resolve-reconciliation-case`.
- Nav entry: "Recon Operations" in Exchange Platform section.

### E. Governance Dashboard (`/admin/governance`)
- Summary row: 5 counters from `GET /admin/governance/summary` (pending, completed today, rejected today, emergency overrides last 30d, permission changes last 7d).
- Emergency overrides section: red-highlighted panel, only rendered when overrides exist.
- Pending / History tabs for approval requests from `GET /admin/approval-requests`.
- Permission changes log from `GET /admin/permission-history`, paginated.
- Nav entry: "Governance" in System section (between Roles & Admins and Activity Logs).
- Note on `can:resolve-reconciliation-case`: the authStore only exposes `isAdmin` (no granular Spatie permissions are exposed to the frontend). The resolve/manage buttons are shown to all admins and the backend gates the actual operation. This matches the existing pattern in reconciliation cases page.

---

## Nav / layout changes

The `ADMIN_NAV` array in `layout.tsx` grew from 35 to 39 entries. Sidebar section slice indices were updated:

| Section | Old slice | New slice |
|---|---|---|
| Overview | `(0,1)` | `(0,1)` — unchanged |
| Operations | `(1,6)` | `(1,6)` — unchanged |
| Exchange Platform | `(6,17)` | `(6,19)` — added Recon Operations at index 18 |
| Accounts & Finance | `(17,26)` | `(19,30)` — added Finance (20), Ledger (21) |
| Insights | `(26,29)` | `(30,33)` |
| System | `(29)` | `(33)` — added Governance at index 38 |

---

## Money safety

Every new page renders money values as the raw string from the API. No `Number()`, `parseFloat()`, `toFixed()`, or `.toLocaleString()` is applied to any money field. The existing wallets list page also had `parseFloat(w.balance).toLocaleString(...)` removed and replaced with the raw `w.balance` string.

---

## Backend endpoint path note

`GET /admin/reconciliation/dashboard` (from spec) does **not** exist. The M08 engine exposes this at `GET /admin/reconciliation-engine/dashboard`. `AdminReconEngineApi.dashboard()` calls the correct path.

---

## TypeScript compile result

```
npx tsc --noEmit → exit 0, no errors or warnings
```

---

## No new npm packages

All pages use existing dependencies: `react`, `@tanstack/react-query`, `axios` (via `lib/api/http`), `sonner`, `next/link`, `next/navigation`, `zustand`. No new packages were added.
