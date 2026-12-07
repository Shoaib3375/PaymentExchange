import { useMemo } from 'react'
import type { Currency } from '@/lib/types'
import QuoteExchangeWizard from '@/components/shared/QuoteExchangeWizard'
import Link from 'next/link'

interface Props {
  currencies: Currency[]
}

// Guest exchange uses the canonical provider-backed guest/orders flow only
// (QuoteExchangeWizard -> GuestOrderApi). The legacy "Classic Exchange" tab
// (POST guest/exchange with ID number + document upload) was removed; see
// docs/fintech/GUEST_LEGACY_EXCHANGE_RETIREMENT.md.

// ── Live guest wrapper ────────────────────────────────────────────────────────
function LiveGuestWizard({ currencies }: { currencies: Currency[] }) {
  const liveCurrencies = useMemo(
    () => currencies.filter((c) => c.source === 'live' && c.status === 'active'),
    [currencies]
  )
  return (
    <div className="space-y-3">
      <div className="flex items-center gap-2 bg-[#0B1319]/80 border border-gold/10 rounded-xl px-3 py-2">
        <span className="w-2 h-2 rounded-full bg-emerald animate-pulse shadow-[0_0_8px_rgba(16,185,129,0.8)]" />
        <span className="text-[11px] text-[#8FA3AD] font-mono flex-1 min-w-0">
          Live quotes from multiple providers · No account or KYC needed
        </span>
        <Link href="/auth" className="text-[10px] font-semibold text-gold hover:text-gold/80 transition-colors whitespace-nowrap">
          Sign in for full access →
        </Link>
      </div>
      <QuoteExchangeWizard currencies={liveCurrencies} guest />
    </div>
  )
}

// ── Main export ───────────────────────────────────────────────────────────────
export default function GuestExchangeWizard({ currencies }: Props) {
  return (
    <div className="bg-[#13222C]/90 backdrop-blur-md border border-gold/20 rounded-2xl p-6 shadow-2xl space-y-4 relative">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-3 border-b border-white/5">
        <div>
          <span className="px-2.5 py-0.5 rounded-full text-[10px] font-mono font-bold tracking-wider uppercase bg-gold/15 text-gold border border-gold/30">
            Exchange Without Account
          </span>
          <p className="text-[#F3F6F4] text-base font-semibold mt-1">Instant crypto swap — no login required</p>
        </div>
        <div className="flex items-center gap-1.5 self-start sm:self-auto">
          {['TRC20', 'ERC20', 'BEP20', 'SOL'].map((n) => (
            <span key={n} className="text-[10px] font-mono text-[#8FA3AD] bg-white/5 border border-white/10 px-2 py-0.5 rounded-full">
              {n}
            </span>
          ))}
        </div>
      </div>

      <LiveGuestWizard currencies={currencies} />
    </div>
  )
}
