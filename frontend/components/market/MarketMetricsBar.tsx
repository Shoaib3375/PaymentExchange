'use client'

import type { MarketOverview } from '@/lib/types'

interface ExchangerSummaryProps {
  exchangers_compared: number
  active_offers: number
  best_to_worst_gap_usd: number
  fastest_exchanger: {
    name: string
    time_minutes: number
  }
  benchmark?: {
    sell_asset: string
    buy_asset: string
    amount: string
    timestamp: string
  }
}

interface MarketMetricsBarProps {
  overview?: MarketOverview | null
  exchangerSummary?: ExchangerSummaryProps | null
  mode?: 'global' | 'exchangers'
}

function formatCurrencyBillionsOrTrillions(val: number): string {
  if (val >= 1e12) {
    return `$${(val / 1e12).toFixed(3)} T`
  }
  if (val >= 1e9) {
    return `$${(val / 1e9).toFixed(2)} B`
  }
  if (val >= 1e6) {
    return `$${(val / 1e6).toFixed(2)} M`
  }
  return `$${val.toLocaleString()}`
}

function formatUtcTimestamp(dateStr?: string): string {
  if (!dateStr) return 'Oct 14, 2026, 03:20 AM UTC'
  try {
    const d = new Date(dateStr)
    return d.toUTCString().replace('GMT', 'UTC')
  } catch {
    return dateStr
  }
}

export default function MarketMetricsBar({
  overview,
  exchangerSummary,
  mode = 'global',
}: MarketMetricsBarProps) {
  if (mode === 'exchangers' && exchangerSummary) {
    const pairText = exchangerSummary.benchmark
      ? `${exchangerSummary.benchmark.sell_asset} → ${exchangerSummary.benchmark.buy_asset}`
      : 'BTC → ETH'
    const amountText = exchangerSummary.benchmark ? `${exchangerSummary.benchmark.amount} ${exchangerSummary.benchmark.sell_asset}` : '0.1 BTC'

    return (
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
        {/* Card 1: Exchangers compared */}
        <div className="bg-[#13222C]/90 backdrop-blur-md border border-gold/15 hover:border-gold/30 rounded-2xl p-5 shadow-lg transition-all group">
          <p className="text-[11px] font-semibold uppercase tracking-wider text-muted group-hover:text-gold transition-colors">Exchangers compared</p>
          <div className="mt-2 text-2xl font-bold font-mono text-[#F3F6F4]">
            {exchangerSummary.exchangers_compared}
          </div>
          <p className="text-xs text-muted mt-1.5 flex items-center gap-1.5">
            <span className="w-1.5 h-1.5 rounded-full bg-gold animate-pulse" />
            We request every rate at once
          </p>
        </div>

        {/* Card 2: Offers on pair */}
        <div className="bg-[#13222C]/90 backdrop-blur-md border border-gold/15 hover:border-gold/30 rounded-2xl p-5 shadow-lg transition-all group">
          <p className="text-[11px] font-semibold uppercase tracking-wider text-muted group-hover:text-gold transition-colors">Offers on {pairText}</p>
          <div className="mt-2 text-2xl font-bold font-mono text-[#F3F6F4]">
            {exchangerSummary.active_offers} <span className="text-base text-muted font-normal font-sans">of {exchangerSummary.exchangers_compared}</span>
          </div>
          <p className="text-xs text-muted mt-1.5 truncate">
            {amountText} · {formatUtcTimestamp(exchangerSummary.benchmark?.timestamp)}
          </p>
        </div>

        {/* Card 3: Best to worst gap */}
        <div className="bg-[#13222C]/90 backdrop-blur-md border border-gold/15 hover:border-gold/30 rounded-2xl p-5 shadow-lg transition-all group">
          <p className="text-[11px] font-semibold uppercase tracking-wider text-muted group-hover:text-gold transition-colors">Best to worst gap</p>
          <div className="mt-2 text-2xl font-bold font-mono text-gold">
            ${exchangerSummary.best_to_worst_gap_usd.toFixed(2)}
          </div>
          <p className="text-xs text-muted mt-1.5 truncate">ChangeHero against lowest quote</p>
        </div>

        {/* Card 4: Fastest */}
        <div className="bg-[#13222C]/90 backdrop-blur-md border border-gold/15 hover:border-gold/30 rounded-2xl p-5 shadow-lg transition-all group">
          <p className="text-[11px] font-semibold uppercase tracking-wider text-muted group-hover:text-gold transition-colors">Fastest</p>
          <div className="mt-2 text-2xl font-bold font-mono text-emerald">
            ≈ {exchangerSummary.fastest_exchanger?.time_minutes ?? 10} min
          </div>
          <p className="text-xs text-muted mt-1.5 truncate">
            {exchangerSummary.fastest_exchanger?.name ?? 'FixedFloat'} on {pairText}
          </p>
        </div>
      </div>
    )
  }

  // Global market overview cards
  const cap = overview?.crypto_market_cap_usd ?? 2823450000000
  const capChange = overview?.crypto_market_cap_change_24h ?? -1.6
  const isCapPositive = capChange >= 0
  const btcDom = overview?.btc_dominance ?? 59.18
  const usdtCap = overview?.usdt_market_cap_usd ?? 184030000000
  const fgScore = overview?.fear_and_greed?.score ?? 62
  const fgClass = overview?.fear_and_greed?.classification ?? 'Greed'
  const isGreed = fgClass.toLowerCase().includes('greed')

  return (
    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
      {/* 1. Crypto Market Cap */}
      <div className="bg-[#13222C]/90 backdrop-blur-md border border-gold/15 hover:border-gold/30 rounded-2xl p-5 shadow-lg transition-all group">
        <p className="text-[11px] font-semibold uppercase tracking-wider text-muted group-hover:text-gold transition-colors">Crypto market cap</p>
        <div className="mt-2 text-2xl font-bold font-mono text-[#F3F6F4]">
          {formatCurrencyBillionsOrTrillions(cap)}
        </div>
        <p className={`text-xs font-mono font-medium mt-1.5 flex items-center gap-1 ${isCapPositive ? 'text-emerald' : 'text-rose-500'}`}>
          <span>{isCapPositive ? '▲' : '▼'}</span>
          <span>{isCapPositive ? '+' : ''}{capChange.toFixed(2)} % in 24h</span>
        </p>
      </div>

      {/* 2. BTC Dominance */}
      <div className="bg-[#13222C]/90 backdrop-blur-md border border-gold/15 hover:border-gold/30 rounded-2xl p-5 shadow-lg transition-all group">
        <p className="text-[11px] font-semibold uppercase tracking-wider text-muted group-hover:text-gold transition-colors">BTC dominance</p>
        <div className="mt-2 text-2xl font-bold font-mono text-gold">
          {btcDom.toFixed(2)} %
        </div>
        <p className="text-[11px] text-muted mt-1.5 truncate">
          {formatUtcTimestamp(overview?.btc_dominance_updated_at)}
        </p>
      </div>

      {/* 3. USDT Market Cap */}
      <div className="bg-[#13222C]/90 backdrop-blur-md border border-gold/15 hover:border-gold/30 rounded-2xl p-5 shadow-lg transition-all group">
        <p className="text-[11px] font-semibold uppercase tracking-wider text-muted group-hover:text-gold transition-colors">USDT market cap</p>
        <div className="mt-2 text-2xl font-bold font-mono text-[#F3F6F4]">
          {formatCurrencyBillionsOrTrillions(usdtCap)}
        </div>
        <p className="text-[11px] text-muted mt-1.5 truncate">
          {formatUtcTimestamp(overview?.usdt_market_cap_updated_at)}
        </p>
      </div>

      {/* 4. Fear and Greed Index */}
      <div className="bg-[#13222C]/90 backdrop-blur-md border border-gold/15 hover:border-gold/30 rounded-2xl p-5 shadow-lg transition-all group">
        <p className="text-[11px] font-semibold uppercase tracking-wider text-muted group-hover:text-gold transition-colors">Fear and greed index</p>
        <div className="mt-2 flex items-baseline gap-2.5">
          <span className="text-2xl font-bold font-mono text-[#F3F6F4]">{fgScore}</span>
          <span className={`text-[11px] font-semibold px-2 py-0.5 rounded-full border ${
            isGreed
              ? 'bg-emerald/15 text-emerald border-emerald/30'
              : 'bg-rose-500/15 text-rose-400 border-rose-500/30'
          }`}>
            {fgClass}
          </span>
        </div>
        <p className="text-[11px] text-muted mt-1.5">Market Sentiment Gauge</p>
      </div>
    </div>
  )
}
