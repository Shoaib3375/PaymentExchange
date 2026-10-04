# Circuit breaker visibility and reset UI for liquidity providers

The providers page gains a `CircuitBadge` component with four visual states (Healthy, failures accumulating, Degraded, Circuit Open with live countdown) and a per-row Reset Circuit button wired to the existing `POST /api/v1/admin/liquidity-providers/{id}/reset-circuit` endpoint via TanStack Query v5. The operations health panel gets a "Manage providers & reset circuits →" link to the same page. The goal is giving ops a single place to diagnose and recover from circuit trips without navigating away from the admin console.

Watch for: The optimistic update types the cached data as `Provider[]` but the query function resolves `r.data.data ?? r.data`, so the stored shape depends on what the API actually returns. If the cache ever holds an envelope object instead of a bare array, the optimistic `map` silently no-ops and the badge won't reflect the reset until the background refetch lands (**confirmed** gap, no TypeScript error would surface it). The `now` state in `CircuitBadge` is initialized at mount, not at interval tick, so the countdown is stale by up to one second on the first render — cosmetic only (**confirmed**).

**Verdict**: NEEDS_CHANGES

---

## High-level view

The per-row spinner isolation is correct: `resetCircuit.variables === p.id` uses the TanStack Query v5 `variables` field which is typed to `number`, so the strict equality check only spins and disables the row that's actually in-flight. Other rows stay interactive during a reset.

The optimistic update has a shape mismatch risk. The `queryFn` stores whatever `r.data.data ?? r.data` resolves to, and `qc.setQueryData<Provider[]>` in `onMutate` assumes that's a bare array. There is no shared type enforcing this contract — if the API response shape changes or the `??` branch resolves differently, the `(old ?? []).map(…)` call either silently no-ops (envelope object) or throws at runtime (non-array value), with no TypeScript error at the call site.

The `CircuitBadge` `useEffect` correctly guards and clears the countdown interval. The `degraded: false` field is explicitly included in the optimistic reset payload, so a degraded-but-not-open provider correctly snaps to Healthy rather than staying yellow after a reset.

---

<details>
<summary>Issues (1)</summary>

1. **Optimistic update / cache shape contract** — `qc.setQueryData<Provider[]>` assumes the cache holds a bare `Provider[]`, but the query function resolves `r.data.data ?? r.data`, and there is no shared type tying the two. If `old` is an envelope object, `(old ?? []).map(…)` silently no-ops (the `?? []` only guards `undefined`, not a wrong shape); if it's a non-array value, it throws at runtime. Fix: export a typed query-result helper and use it as the type argument in both `useQuery` and `setQueryData`, or add a runtime `Array.isArray(old)` guard in `onMutate` with a logged warning when the shape is unexpected.

</details>

---

<details>
<summary>Details</summary>

## Cache shape contract in the optimistic update

The list query fetches as:

```ts
queryFn: () => AdminProviderApi.list().then(r => r.data.data ?? r.data)
```

and `onMutate` types the cache entry as `Provider[]`:

```ts
const previous = qc.getQueryData<Provider[]>(['admin-providers'])
qc.setQueryData<Provider[]>(['admin-providers'], (old) =>
  (old ?? []).map((p) => p.id === id ? { ...p, circuit_open: false, … } : p)
)
```

The `?? []` fallback only guards against `undefined`. If `old` is an envelope object (e.g. `{ data: Provider[], meta: … }`), calling `.map` on it throws. If it's the inner array as expected, `.map` works but TypeScript won't catch a future divergence because the type annotation on `setQueryData` is asserted, not inferred from the `queryFn` signature. The fix is to share a concrete return type between the two call sites so a schema change produces a compile error rather than a silent UI glitch or runtime throw.

</details>

---

<details>
<summary>File map</summary>

- `frontend/app/(admin)/admin/providers/page.tsx` — Added `CircuitBadge` component, expanded Reset Circuit button visibility condition to `circuit_open || consecutive_failures > 0`, added optimistic update with rollback to `resetCircuit` mutation, per-row spinner using `resetCircuit.variables`
- `frontend/app/(admin)/admin/operations/page.tsx` — Added "Manage providers & reset circuits →" link to the Liquidity Providers health card

Full diff: run `git diff main -- frontend/app/\(admin\)/admin/providers/page.tsx frontend/app/\(admin\)/admin/operations/page.tsx`

</details>
