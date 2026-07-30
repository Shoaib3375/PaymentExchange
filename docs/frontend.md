# AGIO — Frontend Build Prompt (React + Next.js, SEO-first)

Paste this into your coding agent (Claude Code, Cursor, etc.) as the task brief. It assumes the Laravel API in `routes/api.php` is already built and working, and that static HTML/Tailwind mockups already exist for every screen — the job is to turn those mockups into a real React app wired to the API, fast, with minimal redesign, and with the public-facing pages properly indexable by search engines.

---

## Goal

Build a **Next.js (App Router) + React** app that reproduces the existing HTML mockups pixel-for-pixel (same Tailwind classes, same layout, same copy) but with every screen wired to a real endpoint instead of static/fake data. **Do not redesign anything.** Speed matters more than cleverness — copy markup from the mockups, convert to components, wire to data, done.

Next.js is the choice here specifically **because of SEO**: the marketing/landing pages need to be server-rendered or statically generated so search engines see real content on first load, while the authenticated app (dashboard, wallets, admin, etc.) can stay client-rendered since it's behind login and doesn't need to be indexed anyway.

---

## 1. Stack & Setup

- **Next.js 14+, App Router** (`app/` directory), TypeScript.
- **Server Components by default**; add `'use client'` only where interactivity requires it (forms, tabs, modals, pickers, the guest exchange wizard, anything using `useState`/`useEffect`).
- **TanStack Query** for all server data (lists, details, mutations) — gives you caching, refetch-on-mutation, and loading/error states for free, replacing the "manual array + toast" pattern from the HTML mockups.
- **Zustand** for small pieces of client-only state that don't belong in React Query (auth session, sidebar open/closed, wizard step, active tab).
- **Axios** (or `fetch` with a thin wrapper — either is fine, keep it consistent) for API calls.
- **Tailwind CSS** — copy the config (colors: `ink`, `ink2`, `paper`, `paper2`, `emerald`, `brick`, `gold`, `goldDark`, `muted`; fonts: Space Grotesk / IBM Plex Sans / IBM Plex Mono) directly from the mockup `<head>` blocks into `tailwind.config.ts`.
- **`next/font/google`** instead of the `<link>` tags the mockups use — same three font families, but self-hosted via Next's font optimizer (avoids render-blocking font requests, which matters for Core Web Vitals and therefore SEO).
- `.env.local`: `NEXT_PUBLIC_API_BASE_URL=https://api.agio.test/api/v1` (client-readable) and `API_BASE_URL_INTERNAL=...` if server components hit the API directly without going through the browser.

```
app/
  (marketing)/                 # SEO-critical, server-rendered/static
    layout.tsx                 # includes JSON-LD Organization schema
    page.tsx                   # landing page (ex landing-page.html)
    subscriptions/page.tsx     # ex subscription-payments.html
    sitemap.ts
    robots.ts
  (auth)/
    auth/page.tsx               # ex auth.html — login/register/forgot tabs, client component
  (app)/                        # authenticated user area, client-rendered, noindex
    layout.tsx                  # UserLayout: topbar + sidebar + ticker
    dashboard/page.tsx
    wallets/page.tsx
    wallets/[currency]/page.tsx
    exchange/page.tsx
    transactions/page.tsx
    payment-methods/page.tsx
    kyc/page.tsx
    notifications/page.tsx
    profile/page.tsx
    settings/page.tsx
    support/page.tsx
  (admin)/                      # authenticated admin area, client-rendered, noindex
    layout.tsx                  # AdminLayout
    dashboard/page.tsx
    users/page.tsx
    currencies/page.tsx
    exchanges/page.tsx
    transactions/page.tsx
    wallets/page.tsx
    payments/page.tsx
    kyc/page.tsx
    reports/page.tsx
    support/page.tsx
    notifications/page.tsx
    settings/page.tsx
    roles/page.tsx
    logs/page.tsx
lib/
  api/                          # one file per resource, thin axios/fetch wrappers (§3)
  hooks/                        # useAuth, useToast, useCurrencies, etc. (React Query hooks)
  stores/                       # Zustand stores
components/
  shared/                       # TickerStrip, Sidebar, Topbar, StatCard, StatusStamp,
                                 # CurrencyPicker, Modal, Drawer, Toast, DataTable
```

---

## 2. SEO Strategy — this is the part that changes everything vs. a plain SPA

### 2.1 What actually needs to be indexed
Only the **`(marketing)` route group** matters for SEO: the landing page and the subscriptions page. Everything under `(app)` and `(admin)` is behind login — it should be explicitly excluded from indexing, not just "not linked."

### 2.2 Rendering strategy per route
| Route | Strategy | Why |
|---|---|---|
| `/` (landing) | **Static (SSG) + ISR**, revalidate every 5–10 min | Content is mostly stable (features, currencies list, pricing); the rate ticker can hydrate live values client-side after first paint |
| `/subscriptions` | **Static (SSG) + ISR** | Same reasoning — service list and prices change occasionally, not per-request |
| `/auth`, `/app/*`, `/admin/*` | **Client-rendered** (`'use client'`), no special SSR needed | Behind auth, not indexed, correctness matters more than first-paint content |

### 2.3 Metadata — use the App Router Metadata API, not `next/head`
```tsx
// app/(marketing)/page.tsx
export const metadata: Metadata = {
  title: 'AGIO — Exchange currency at the rate on the board',
  description: "Buy, sell, and hold 12 fiat and crypto currencies with fees shown before you confirm. No hidden spread.",
  alternates: { canonical: 'https://agio.example.com/' },
  openGraph: {
    title: 'AGIO — Exchange currency at the rate on the board',
    description: '...',
    url: 'https://agio.example.com/',
    siteName: 'AGIO',
    images: ['/og/landing.png'],
    type: 'website',
  },
  twitter: { card: 'summary_large_image', images: ['/og/landing.png'] },
}
```
Do this per-page for `/` and `/subscriptions` at minimum. Generate a real OG image (1200×630) matching the brand — don't ship without one, social shares look broken.

### 2.4 Block indexing of the authenticated app
```tsx
// app/(app)/layout.tsx and app/(admin)/layout.tsx
export const metadata: Metadata = { robots: { index: false, follow: false } }
```
Also exclude these paths in `robots.ts` (§2.6) as a second layer of defense.

### 2.5 Structured data (JSON-LD)
Add an `Organization` (or `FinancialService`) schema block in the marketing layout, and `Product`/`Offer`-style JSON-LD for each subscription service on `/subscriptions` — this is what lets Google show rich results for "ChatGPT Plus BDT payment" type searches, which is presumably why that page exists.

### 2.6 `sitemap.ts` and `robots.ts`
```tsx
// app/sitemap.ts
export default function sitemap() {
  return [
    { url: 'https://agio.example.com/', lastModified: new Date(), priority: 1 },
    { url: 'https://agio.example.com/subscriptions', lastModified: new Date(), priority: 0.9 },
  ]
}

// app/robots.ts
export default function robots() {
  return {
    rules: [
      { userAgent: '*', allow: '/', disallow: ['/app/', '/admin/', '/auth'] },
    ],
    sitemap: 'https://agio.example.com/sitemap.xml',
  }
}
```

### 2.7 Performance = SEO
- `next/image` for every image (service badges can stay as inline SVG/CSS like the mockups — no change needed there, they're already cheap).
- `next/font/google` per §1 — eliminates the render-blocking `<link>` font requests the mockups use.
- Keep the rate ticker's *initial* render as static/approximate values baked into the SSG page (so crawlers and first paint see real-looking numbers), then swap to live values via React Query once mounted client-side. Don't block first paint on a live rate fetch.
- Avoid loading the Tailwind Play CDN (`cdn.tailwindcss.com`) in production — that's fine for the static mockup files but **must** be replaced by a proper Tailwind build step in the Next.js app (PostCSS pipeline) for performance.

---

## 3. API Layer — one file per resource

Same pattern as before, just called from either Server Components (marketing pages, direct `fetch` with Next's caching) or React Query hooks (everything client-rendered).

```ts
// lib/api/http.ts
import axios from 'axios'
export const http = axios.create({
  baseURL: process.env.NEXT_PUBLIC_API_BASE_URL,
  withCredentials: true, // Sanctum SPA cookie mode
})
```

```ts
// lib/api/auth.ts
export const AuthApi = {
  register: (payload: RegisterPayload) => http.post('/auth/register', payload),
  login: (payload: LoginPayload) => http.post('/auth/login', payload),
  logout: () => http.post('/auth/logout'),
  forgotPassword: (payload: { email: string }) => http.post('/auth/forgot-password', payload),
  resetPassword: (payload: ResetPayload) => http.post('/auth/reset-password', payload),
}

// lib/api/currencies.ts
export const CurrencyApi = {
  list: () => http.get('/currencies'),
  feeTiers: () => http.get('/fee-tiers'),
}

export const PaymentMethodApi = { list: () => http.get('/payment-methods') }

export const ExchangeApi = {
  calculate: (payload: CalcPayload) => http.post('/exchange/calculate', payload),
  list: (params: ExchangeFilters) => http.get('/exchange-requests', { params }),
  create: (payload: ExchangeCreatePayload) => http.post('/exchange-requests', payload),
  show: (id: string) => http.get(`/exchange-requests/${id}`),
}

export const GuestExchangeApi = {
  create: (formData: FormData) => http.post('/guest/exchange', formData),
  show: (reference: string) => http.get(`/guest/exchange/${reference}`),
  uploadProof: (reference: string, formData: FormData) =>
    http.post(`/guest/exchange/${reference}/proof`, formData),
}

export const WalletApi = {
  list: () => http.get('/wallets'),
  show: (currency: string) => http.get(`/wallets/${currency}`),
}

export const KycApi = {
  list: () => http.get('/kyc/documents'),
  upload: (formData: FormData) => http.post('/kyc/documents', formData),
}

export const SupportTicketApi = {
  list: () => http.get('/support-tickets'),
  create: (payload: TicketPayload) => http.post('/support-tickets', payload),
  show: (id: string) => http.get(`/support-tickets/${id}`),
  addMessage: (id: string, payload: { body: string }) =>
    http.post(`/support-tickets/${id}/messages`, payload),
}

export const NotificationApi = {
  list: () => http.get('/notifications'),
  markAllRead: () => http.post('/notifications/read-all'),
  markRead: (id: string) => http.post(`/notifications/${id}/read`),
}

export const ProfileApi = {
  show: () => http.get('/me'),
  update: (payload: ProfilePayload) => http.patch('/me', payload),
  changePassword: (payload: PasswordPayload) => http.post('/me/password', payload),
  sessions: () => http.get('/me/sessions'),
  revokeSession: (id: string) => http.delete(`/me/sessions/${id}`),
  enable2fa: () => http.post('/me/2fa/enable'),
  disable2fa: () => http.post('/me/2fa/disable'),
}

// lib/api/admin/*.ts — same pattern, one file per admin resource:
// dashboard.ts       -> GET stats, GET rate-history
// users.ts           -> GET list/show, POST :id/suspend|ban|activate
// currencies.ts      -> full REST (index/store/show/update/destroy)
// exchanges.ts       -> GET list/show, POST :id/approve|reject|complete
// wallets.ts         -> GET index/show, POST :id/freeze|unfreeze|adjust,
//                       GET users/:id/wallets
// paymentMethods.ts  -> full REST
// kyc.ts             -> GET index, POST :id/approve|reject
// reports.ts         -> GET summary, GET exchanges (export)
// supportTickets.ts  -> GET index/show, POST :id/reply, POST :id/close
// broadcasts.ts      -> GET index, POST store
// settings.ts        -> GET index, PATCH update
// roles.ts           -> GET roles, GET admins, POST admins
// logs.ts            -> GET index
```

---

## 4. Data Layer — React Query hooks, mirrored to the mockup state shapes

Each mockup already has an in-page JS "shape" (see the `state` object in `admin-*.html` / `agio-admin-shared.js`, and the inline arrays in `user-dashboard.html`, `wallets.html`, etc.). Use those exact shapes as your TypeScript types so the component markup you copy over needs zero restructuring.

```ts
// lib/hooks/useWallets.ts
export function useWallets() {
  return useQuery({ queryKey: ['wallets'], queryFn: () => WalletApi.list().then(r => r.data) })
}

// lib/hooks/useExchangeRequests.ts
export function useCreateExchange() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ExchangeApi.create,
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['wallets'] })
      qc.invalidateQueries({ queryKey: ['exchange-requests'] })
      toast.success('Exchange submitted')
    },
  })
}
```

Port `AgioAdmin.toast` from `agio-admin-shared.js` into a `useToast()` hook/provider (e.g. wrapping `sonner` or a hand-rolled version matching the existing toast markup/animation) — reuse the exact visual design, just call it from `onSuccess`/`onError` of mutations instead of manually.

**Auth/session** lives in a small Zustand store (`lib/stores/authStore.ts`) hydrated from `ProfileApi.show()` on app load — this is client state, not server-cache state, so it doesn't belong in React Query.

---

## 5. Page-by-Page Wiring — do these in order

1. **Landing + Subscriptions pages** (`app/(marketing)/*`) — build these as **Server Components** first, since they're the SEO-critical ones. Fetch `CurrencyApi.list()` server-side for the ticker/currency chips where possible (or bake in static approximate values + client hydration per §2.7). Get metadata, sitemap, robots, and JSON-LD right before moving on — this is the part that's easy to forget once you're deep in the authenticated app.
2. **Auth** (`/auth`) → `AuthApi.register/login/forgotPassword/resetPassword`. On success, redirect to `/dashboard`.
3. **Currency picker component** → `CurrencyApi.list()` via React Query, cached, feeds every picker (Exchange, guest wizard, subscription page's BDT conversion).
4. **Dashboard** → `WalletApi.list()` for stat cards, `ExchangeApi.list({status:'pending'})` etc. for counts, `NotificationApi.list()` for the feed.
5. **Wallets + Wallet Details** → `WalletApi.list()` / `WalletApi.show()`. Buy/Sell/History buttons are `next/link`s, not new API calls.
6. **Exchange** → `ExchangeApi.calculate()` on every amount/currency change (debounce 300ms via a `useDebouncedValue` hook), `ExchangeApi.create()` on submit. Invalidate `wallets` query after success.
7. **Transactions** → `ExchangeApi.list()` with filters as query params (mirror them into the URL's search params so filtered views are shareable/bookmarkable — free SEO-adjacent UX win, though this page itself is noindexed).
8. **Payment Methods** → `PaymentMethodApi.list()`, read-only on the user side.
9. **KYC** → `KycApi.list()` + `KycApi.upload()` (multipart, one call per document type).
10. **Notifications / Profile / Settings** → `NotificationApi.*`, `ProfileApi.*`. Keep the tabbed single-page pattern from `kyc-notifications-profile.html`.
11. **Support Tickets** → `SupportTicketApi.*`.
12. **Guest exchange wizard** (lives on `/`, but is a `'use client'` island inside the otherwise-server-rendered landing page) → `GuestExchangeApi.create()` on final submit (multipart with ID photo + payment proof). **Keep the BDT client-side block** as a UX nicety, but the backend must also reject it.
13. **Admin pages** → wire each mockup's action buttons (Approve/Reject/Suspend/Ban/Freeze/Enable/Disable) to the matching endpoint via a mutation hook, invalidate the relevant query on success, let React Query refetch rather than hand-patching local state.

---

## 6. Cross-cutting UX (copy from mockups, don't rebuild)

- **Toasts**: port `AgioAdmin.toast`'s exact visual design into `useToast()`.
- **Loading states**: match the existing card/table shapes with skeletons — don't flash empty UI.
- **Empty states**: keep the copy from the mockups verbatim (`"No users match."`, etc.).
- **Pagination**: wire to `?page=` search params once confirmed (§7).
- **File uploads**: one shared `toFormData(file, extraFields)` helper — KYC docs, exchange proof, and guest exchange ID/proof all need it.
- **Currency picker**: the category-filtered search dropdown (Fiat/Stablecoins/Coins/Bank Transfer) from `exchange.html` becomes one shared component used everywhere.
- **Hydration safety**: anything using `Math.random()`, `Date.now()`, or `localStorage` for demo data (like the admin mockups' reference-number generation) needs to move to the server response or be wrapped so it doesn't cause a hydration mismatch — generate reference numbers server-side, not client-side.

---

## 7. Gaps to flag back to whoever owns the API (don't silently work around these)

- No `POST /auth/2fa/verify`-style endpoint for the login-time 2FA challenge — only `me/2fa/enable|disable` exist, which manage the *setting*, not a *login step*. Confirm whether 2FA-at-login is in scope for v1.
- No visible pagination params/response shape documented — confirm whether admin list endpoints (`users`, `exchange-requests`, `logs`, etc.) return Laravel's default `{ data, links, meta: { current_page, last_page, total } }` paginate() shape.
- No documented fields for `POST /admin/wallets/:id/adjust` — confirm body shape (amount, direction, reason) before building that form.
- Guest exchange's "create account" opt-in (temp password, 12-hour deadline) has no obviously separate endpoint — likely folded into `GuestExchangeController@store`, but confirm the response includes what's needed to show the "check your email" confirmation state.
- Confirm whether `GET /currencies` and `GET /payment-methods` (the public, unauthenticated ones) are cacheable/CDN-friendly (stable `Cache-Control` headers) — this affects whether the marketing pages' ISR revalidation window can be trusted or needs to be shorter.

---

## 8. Definition of Done

- `/` and `/subscriptions` are statically generated, have correct per-page metadata (title, description, canonical, OG/Twitter tags), a working `sitemap.xml` and `robots.txt`, and pass Lighthouse SEO ≥ 95.
- `/app/*` and `/admin/*` are explicitly `noindex` and excluded in `robots.ts`.
- Every button in every existing HTML mockup that isn't purely cosmetic makes a real API call.
- No page ships with hardcoded arrays where an endpoint exists in `routes/api.php`.
- Auth guard redirects unauthenticated users out of `(app)` and non-admins out of `(admin)`.
- Every mutation (approve, reject, ban, freeze, submit exchange, upload KYC doc, etc.) shows a toast and refetches the relevant query.
- No hydration mismatch warnings in the console on any page.
- Visual output matches the existing mockups closely enough that a side-by-side screenshot comparison wouldn't raise questions — this is a wiring job, not a redesign.