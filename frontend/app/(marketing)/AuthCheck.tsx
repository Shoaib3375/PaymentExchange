'use client'
import { useEffect, useState } from 'react'
import Link from 'next/link'
import { useQuery } from '@tanstack/react-query'
import { useAuthStore } from '@/lib/stores/authStore'
import { CurrencyApi, ProfileApi } from '@/lib/api'
import { getToken } from '@/lib/api/http'
import type { Currency } from '@/lib/types'
import QuoteExchangeWizard from '@/components/shared/QuoteExchangeWizard'

interface Props {
  /** The GuestExchangeWizard already instantiated by the server component */
  guestContent: React.ReactNode
  /** Currencies passed from the server component (used for guest path) */
  currencies: Currency[]
}

/**
 * AuthCheck — landing hero island.
 *
 * Guest:
 *   Two-column layout — left hero copy + right GuestExchangeWizard
 *
 * Logged-in:
 *   Just the QuoteExchangeWizard, centered, max-width constrained.
 *   No marketing copy — user already knows what the product does.
 */
function LoggedInWizard({ user, currencies }: { user: any; currencies: Currency[] }) {
  const [wizardStep, setWizardStep] = useState<string>('select')
  const isWide = wizardStep === 'quote'

  return (
    <div className={`mx-auto w-full space-y-3 py-4 transition-all duration-300 ${isWide ? 'max-w-6xl' : 'max-w-2xl'}`}>
      {/* Greeting bar */}
      <div className="flex items-center justify-between bg-ink2/80 border border-paper/10 rounded-xl px-4 py-2.5">
        <div className="flex items-center gap-2.5">
          <div className="w-7 h-7 rounded-full bg-gold flex items-center justify-center text-ink text-xs font-bold shrink-0">
            {user.name?.[0]?.toUpperCase() ?? 'U'}
          </div>
          <div className="leading-tight">
            <p className="text-paper text-xs font-semibold">{user.name}</p>
            <p className="text-paper/40 text-[10px]">{user.email}</p>
          </div>
        </div>
        <div className="flex items-center gap-2">
          <Link href="/orders" className="text-[11px] font-mono text-paper/50 hover:text-paper px-2 py-1 border border-paper/10 rounded hover:border-paper/30 transition-colors">
            My Orders
          </Link>
          <Link href="/dashboard" className="text-[11px] font-semibold bg-gold text-ink px-3 py-1.5 rounded-lg hover:opacity-90 transition-opacity">
            Dashboard →
          </Link>
        </div>
      </div>

      <QuoteExchangeWizard currencies={currencies} onStepChange={setWizardStep} />
    </div>
  )
}

export default function AuthCheck({ guestContent, currencies }: Props) {
  const { user, setUser } = useAuthStore()
  const [mounted, setMounted] = useState(false)

  useEffect(() => { setMounted(true) }, [])

  const hasToken = mounted && !!getToken()

  const profileQuery = useQuery({
    queryKey: ['me'],
    queryFn: () => ProfileApi.show().then(r => {
      const u = r.data?.user ?? r.data?.data ?? r.data
      setUser(u)
      return u
    }),
    retry: false,
    enabled: hasToken,
  })

  // Fetch currencies client-side for the logged-in wizard so images are
  // always fresh — not dependent on the Next.js server-render cache.
  const { data: freshCurrencies } = useQuery<Currency[]>({
    queryKey: ['currencies-public'],
    queryFn: () => CurrencyApi.list().then(r => {
      const d = r.data.data ?? r.data
      return Array.isArray(d) ? d : []
    }),
    staleTime: 5 * 60 * 1000, // 5 min client-side cache
    enabled: hasToken && !!user,
  })

  // ── Loading / SSR skeleton ────────────────────────────────────────────────
  if (!mounted || (hasToken && profileQuery.isPending)) {
    return <HeroSkeleton />
  }

  // ── Logged-in: just the form, centered ───────────────────────────────────
  if (user) {
    return <LoggedInWizard user={user} currencies={freshCurrencies ?? currencies} />
  }

  // ── Guest: full two-column hero ───────────────────────────────────────────
  return (
    <div className="grid grid-cols-1 lg:grid-cols-2 gap-14 items-center">
      {/* Left — marketing copy */}
      <div>
        <div className="inline-flex items-center gap-2 bg-gold/10 border border-gold/20 text-gold px-3 py-1 rounded-full text-xs font-mono mb-6">
          <span className="w-1.5 h-1.5 rounded-full bg-gold animate-pulse" />
          Live quotes · ChangeNOW liquidity
        </div>
        <h1 className="font-display text-4xl sm:text-5xl lg:text-[52px] font-bold tracking-tight leading-[1.07] text-paper">
          Convert USDT &amp; USDC
          <span className="text-gold"> instantly</span>
          <br />across any network
        </h1>
        <p className="text-paper/60 text-lg mt-5 max-w-lg leading-relaxed">
          Real executable quotes from professional liquidity providers. Fixed rate locked the moment you accept. Settlement confirmed on-chain — not just in a database.
        </p>

        {/* Feature badges */}
        <div className="flex flex-wrap gap-3 mt-7">
          {[
            { icon: '⚡', label: 'Sub-30s quote' },
            { icon: '🔒', label: 'Rate locked on accept' },
            { icon: '⛓', label: 'On-chain settlement' },
            { icon: '🛡', label: 'KYC compliant' },
          ].map(b => (
            <span key={b.label} className="flex items-center gap-1.5 bg-ink2 border border-paper/10 text-paper/70 px-3 py-1.5 rounded-lg text-xs font-medium">
              <span>{b.icon}</span>{b.label}
            </span>
          ))}
        </div>

        <div className="flex flex-col sm:flex-row gap-3 mt-8">
          <Link href="/auth" className="text-center bg-gold text-ink font-semibold px-7 py-3.5 rounded-lg hover:opacity-90 transition-opacity">
            Start exchanging free
          </Link>
          <a href="#how-it-works" className="text-center border border-paper/20 text-paper font-medium px-7 py-3.5 rounded-lg hover:bg-ink2 transition-colors">
            See how it works
          </a>
        </div>
      </div>

      {/* Right — guest exchange wizard */}
      <div className="relative">
        {guestContent}

        {/* Floating trust badge */}
        <div className="hidden sm:flex absolute -bottom-4 -left-4 bg-white border border-paper2 rounded-xl p-3.5 items-center gap-3 shadow-xl">
          <span className="w-9 h-9 rounded-full bg-emerald/10 flex items-center justify-center text-emerald shrink-0">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><path d="M20 6L9 17l-5-5"/></svg>
          </span>
          <div>
            <p className="text-xs font-semibold text-ink">Provider-backed rate</p>
            <p className="text-[10px] text-muted font-mono">ChangeNOW liquidity</p>
          </div>
        </div>

        {/* Network badge */}
        <div className="hidden sm:flex absolute -top-4 -right-4 bg-ink2 border border-paper/10 rounded-xl p-3 items-center gap-2 shadow-lg">
          {['TRC20', 'ERC20', 'BEP20'].map(n => (
            <span key={n} className="text-[10px] font-mono text-gold bg-gold/10 px-2 py-1 rounded">{n}</span>
          ))}
        </div>
      </div>
    </div>
  )
}

function HeroSkeleton() {
  return (
    <div className="grid grid-cols-1 lg:grid-cols-2 gap-14 items-center">
      {/* Left skeleton */}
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
      {/* Right skeleton */}
      <div className="rounded-xl bg-ink2 border border-paper/5 p-6 space-y-4 animate-pulse">
        <div className="h-4 w-40 bg-paper/10 rounded" />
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
