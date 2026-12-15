'use client'
import { useEffect, useRef, useState } from 'react'
import Link from 'next/link'
import { useQuery } from '@tanstack/react-query'
import { useAuthStore } from '@/lib/stores/authStore'
import { CurrencyApi } from '@/lib/api'
import { useProfile } from '@/lib/hooks'
import type { Currency } from '@/lib/types'
import QuoteExchangeWizard from '@/components/shared/QuoteExchangeWizard'
import AuthenticatedExchangeWizard from '@/components/shared/AuthenticatedExchangeWizard'

// ── Tab type ──────────────────────────────────────────────────────────────────
type ExchangeTab = 'live' | 'classic'

interface Props {
  /** The GuestExchangeWizard already instantiated by the server component */
  guestContent: React.ReactNode
  /** Currencies passed from the server component */
  currencies: Currency[]
}

// ── Shared tab bar used by both guest and authenticated layouts ───────────────
function ExchangeTabBar({
  tab,
  onChange,
}: {
  tab: ExchangeTab
  onChange: (t: ExchangeTab) => void
}) {
  return (
    <div className="flex gap-1 bg-ink2/80 rounded-xl p-1 border border-paper/5" role="tablist">
      <button
        type="button"
        role="tab"
        aria-selected={tab === 'live'}
        onClick={() => onChange('live')}
        className={`flex-1 flex items-center justify-center gap-1.5 py-2.5 px-2 sm:px-3 rounded-lg text-[13px] sm:text-sm font-medium whitespace-nowrap transition-all ${
          tab === 'live'
            ? 'bg-ink text-paper shadow-sm'
            : 'text-paper/50 hover:text-paper/80'
        }`}
      >
        Live Exchange
        <span className="hidden min-[420px]:inline text-[9px] font-mono bg-gold/20 text-gold px-1.5 py-0.5 rounded-full">
          Live
        </span>
      </button>
      <button
        type="button"
        role="tab"
        aria-selected={tab === 'classic'}
        onClick={() => onChange('classic')}
        className={`flex-1 flex items-center justify-center gap-1.5 py-2.5 px-2 sm:px-3 rounded-lg text-[13px] sm:text-sm font-medium whitespace-nowrap transition-all ${
          tab === 'classic'
            ? 'bg-ink text-paper shadow-sm'
            : 'text-paper/50 hover:text-paper/80'
        }`}
      >
        Classic Exchange
        <span className="hidden min-[420px]:inline text-[9px] font-mono bg-white/10 text-paper/50 px-1.5 py-0.5 rounded-full">
          Manual
        </span>
      </button>
    </div>
  )
}

// ── Logged-in wizard layout ───────────────────────────────────────────────────
function LoggedInWizard({
  user,
  currencies,
}: {
  user: any
  currencies: Currency[]
}) {
  const [tab, setTab] = useState<ExchangeTab>('live')
  const [wizardStep, setWizardStep] = useState<string>('select')

  // Live tab needs a wider container when the quote panel expands
  const isWide = tab === 'live' && wizardStep === 'quote'

  const liveCurrencies    = currencies.filter(c => c.source === 'live' && c.status === 'active')
  const classicCurrencies = currencies.filter(c => (c.source === 'classic' || !c.source) && c.status === 'active')

  return (
    <div
      className={`mx-auto w-full space-y-3 py-4 transition-all duration-300 ${
        isWide ? 'max-w-6xl' : tab === 'classic' ? 'max-w-5xl' : 'max-w-2xl'
      }`}
    >
      {/* Greeting bar */}
      <div className="flex items-center justify-between bg-ink2/80 border border-paper/10 rounded-xl px-4 py-2.5">
        <div className="flex items-center gap-2.5 min-w-0">
          <div className="w-7 h-7 rounded-full bg-gold flex items-center justify-center text-ink text-xs font-bold shrink-0">
            {user.name?.[0]?.toUpperCase() ?? 'U'}
          </div>
          <div className="leading-tight min-w-0">
            <p className="text-paper text-xs font-semibold truncate">{user.name}</p>
            <p className="text-paper/40 text-[10px] hidden sm:block truncate">{user.email}</p>
          </div>
        </div>
        <div className="flex items-center gap-2 shrink-0">
          <Link
            href="/orders"
            className="whitespace-nowrap text-[11px] font-mono text-paper/50 hover:text-paper px-2 py-1 border border-paper/10 rounded hover:border-paper/30 transition-colors"
          >
            My Orders
          </Link>
          <Link
            href="/dashboard"
            className="whitespace-nowrap text-[11px] font-semibold bg-gold text-ink px-3 py-1.5 rounded-lg hover:opacity-90 transition-opacity"
          >
            Dashboard →
          </Link>
        </div>
      </div>

      {/* Tab bar */}
      <ExchangeTabBar tab={tab} onChange={(t) => { setTab(t); setWizardStep('select') }} />

      {/* Tab content */}
      {tab === 'live' && (
        <QuoteExchangeWizard
          currencies={liveCurrencies}
          onStepChange={setWizardStep}
        />
      )}
      {tab === 'classic' && (
        <AuthenticatedExchangeWizard currencies={classicCurrencies} compact />
      )}
    </div>
  )
}

// ── Guest layout ──────────────────────────────────────────────────────────────
// The guestContent prop already contains the full GuestExchangeWizard (which
// has its own Live/Classic tabs internally). We render the two-column hero
// around it — no extra tab bar needed at this level.
function GuestLayout({ guestContent }: { guestContent: React.ReactNode }) {
  return (
    <div className="grid grid-cols-1 lg:grid-cols-2 gap-14 items-center">
      {/* Left — marketing copy */}
      <div>
        <div className="inline-flex items-center gap-2 bg-gold/10 border border-gold/20 text-gold px-3 py-1 rounded-full text-xs font-mono mb-6">
          <span className="w-1.5 h-1.5 rounded-full bg-gold animate-pulse" />
          Live quotes · multiple providers
        </div>
        <h1 className="font-display text-4xl sm:text-5xl lg:text-[52px] font-bold tracking-tight leading-[1.07] text-paper">
          Convert USDT &amp; USDC
          <span className="text-gold"> instantly</span>
          <br />across any network
        </h1>
        <p className="text-paper/60 text-lg mt-5 max-w-lg leading-relaxed">
          Real executable quotes from professional liquidity providers. Fixed rate
          locked the moment you accept. Settlement confirmed on-chain — not just
          in a database.
        </p>

        {/* Feature badges */}
        <div className="flex flex-wrap gap-3 mt-7">
          {[
            { icon: '⚡', label: 'Sub-30s quote' },
            { icon: '🔒', label: 'Rate locked on accept' },
            { icon: '⛓', label: 'On-chain settlement' },
            { icon: '👤', label: 'No account needed' },
          ].map((b) => (
            <span
              key={b.label}
              className="flex items-center gap-1.5 bg-ink2 border border-paper/10 text-paper/70 px-3 py-1.5 rounded-lg text-xs font-medium"
            >
              <span>{b.icon}</span>
              {b.label}
            </span>
          ))}
        </div>

        <div className="flex flex-col sm:flex-row gap-3 mt-8">
          <Link
            href="/auth"
            className="text-center bg-gold text-ink font-semibold px-7 py-3.5 rounded-lg hover:opacity-90 transition-opacity"
          >
            Start exchanging free
          </Link>
          <a
            href="#how-it-works"
            className="text-center border border-paper/20 text-paper font-medium px-7 py-3.5 rounded-lg hover:bg-ink2 transition-colors"
          >
            See how it works
          </a>
        </div>
      </div>

      {/* Right — guest exchange wizard (already has Live/Classic tabs) */}
      <div className="w-full">{guestContent}</div>
    </div>
  )
}

// ── Skeleton ──────────────────────────────────────────────────────────────────
function HeroSkeleton() {
  return (
    <div className="grid grid-cols-1 lg:grid-cols-2 gap-14 items-center">
      <div className="space-y-4 animate-pulse">
        <div className="h-3 w-48 bg-paper/10 rounded-full" />
        <div className="h-12 w-full bg-paper/10 rounded-lg" />
        <div className="h-12 w-4/5 bg-paper/10 rounded-lg" />
        <div className="h-4 w-full bg-paper/5 rounded" />
        <div className="h-4 w-3/4 bg-paper/5 rounded" />
        <div className="flex gap-2 mt-4">
          <div className="h-12 flex-1 bg-gold/20 rounded-lg" />
          <div className="h-12 w-40 bg-paper/10 rounded-lg" />
        </div>
      </div>
      <div className="rounded-xl bg-ink2 border border-paper/5 p-6 space-y-4 animate-pulse">
        <div className="h-4 w-40 bg-paper/10 rounded" />
        {/* Tab bar skeleton */}
        <div className="h-10 w-full bg-paper/10 rounded-xl" />
        <div className="grid grid-cols-2 gap-3">
          <div className="h-20 bg-paper/5 rounded-lg" />
          <div className="h-20 bg-paper/5 rounded-lg" />
        </div>
        <div className="h-10 bg-paper/5 rounded-lg" />
        <div className="h-11 bg-gold/20 rounded-lg" />
      </div>
    </div>
  )
}

// ── Root export ───────────────────────────────────────────────────────────────
export default function AuthCheck({ guestContent, currencies }: Props) {
  const { user } = useAuthStore()
  const [mounted, setMounted] = useState(false)

  useEffect(() => { setMounted(true) }, [])

  // Always attempt the profile query after mount.
  // With HttpOnly cookies the token is not JS-readable, so we can't gate on
  // getToken(). Instead we always try /me — it returns 401 quickly for guests
  // (no token in cookie), so the cost for unauthenticated users is one fast 401.
  // getToken() still works as a secondary check for non-browser clients that
  // use localStorage (mobile apps).

  // Shared ['me'] query (same options as LandingNav); a guest 401 is never refetched.
  const profileQuery = useProfile({ enabled: mounted })

  // Once the first check has settled, never swap the hero back to the skeleton:
  // that would unmount (and reset) the quote widget.
  const settledRef = useRef(false)
  if (!profileQuery.isPending) settledRef.current = true

  // Fresh currencies for the logged-in wizard (avoids Next.js server-cache staleness)
  const { data: freshCurrencies } = useQuery<Currency[]>({
    queryKey: ['currencies-public'],
    queryFn: () =>
      CurrencyApi.list().then((r) => {
        const d = r.data.data ?? r.data
        return Array.isArray(d) ? d : []
      }),
    staleTime: 5 * 60 * 1000,
    enabled: mounted && !!user,
  })

  if (!mounted || (profileQuery.isPending && !settledRef.current)) {
    return <HeroSkeleton />
  }

  if (user) {
    return (
      <LoggedInWizard
        user={user}
        currencies={freshCurrencies ?? currencies}
      />
    )
  }

  return <GuestLayout guestContent={guestContent} />
}
