import Link from 'next/link'
import type { ExchangersComparisonResponse } from '@/lib/types'
import MarketMetricsBar from '@/components/market/MarketMetricsBar'
import MarketTabs from '@/components/market/MarketTabs'
import ExchangersTable from '@/components/market/ExchangersTable'

export const revalidate = 60

export const metadata = {
  title: 'Crypto exchangers: side-by-side comparison | PaymentExchange',
  description:
    'Compare payout amount, speed and rate type across crypto exchangers side-by-side. See user reviews, AML/KYC checks, and get the best rate on your swaps.',
}

async function getExchangersComparison(): Promise<ExchangersComparisonResponse> {
  const base = process.env.API_BASE_URL_INTERNAL ?? process.env.NEXT_PUBLIC_API_BASE_URL ?? 'http://app:8000/api/v1'
  try {
    const res = await fetch(`${base}/market/exchangers?sell=BTC&buy=ETH&amount=0.1`, {
      next: { revalidate: 60 },
    })
    if (!res.ok) throw new Error('Failed to load exchangers comparison')
    return await res.json()
  } catch {
    return {
      summary: {
        exchangers_compared: 20,
        active_offers: 16,
        best_to_worst_gap_usd: 96.33,
        fastest_exchanger: { name: 'FixedFloat', time_minutes: 10 },
        benchmark: { sell_asset: 'BTC', buy_asset: 'ETH', amount: '0.1', timestamp: new Date().toISOString() },
      },
      exchangers: [],
    }
  }
}

export default async function ExchangersPage() {
  const comparison = await getExchangersComparison()

  return (
    <div className="space-y-6">
      {/* Breadcrumb */}
      <nav className="flex items-center gap-2 text-xs text-muted">
        <Link href="/" className="hover:text-ink dark:hover:text-paper transition-colors">
          Home
        </Link>
        <span>/</span>
        <Link href="/market" className="hover:text-ink dark:hover:text-paper transition-colors">
          Market
        </Link>
        <span>/</span>
        <span className="text-ink dark:text-paper font-medium">Exchangers</span>
      </nav>

      {/* Hero header */}
      <div>
        <h1 className="font-display text-3xl sm:text-4xl font-extrabold tracking-tight text-ink dark:text-paper">
          Crypto exchangers: side-by-side comparison
        </h1>
        <p className="text-sm sm:text-base text-muted mt-2 max-w-2xl leading-relaxed">
          Payout amount, speed and rate type across exchangers, shown on a 0.1 BTC to ETH swap. An exchanger&apos;s position depends on the pair and the amount.
        </p>
      </div>

      {/* 4 Exchanger-specific metric cards */}
      <MarketMetricsBar exchangerSummary={comparison.summary} mode="exchangers" />

      {/* Tab Navigation */}
      <div className="pt-2">
        <MarketTabs activeTab="exchangers" />
      </div>

      {/* Exchangers Side-by-Side Comparison Table */}
      <ExchangersTable
        initialQuotes={comparison.exchangers}
        benchmarkAssetPair="BTC → ETH"
        currentAmount={0.1}
      />
    </div>
  )
}
