import Link from 'next/link'
import type { MarketOverview, MarketPair } from '@/lib/types'
import MarketMetricsBar from '@/components/market/MarketMetricsBar'
import MarketTabs from '@/components/market/MarketTabs'
import PairsTable from '@/components/market/PairsTable'

export const revalidate = 60

export const metadata = {
  title: 'Exchange rates for popular crypto pairs | PaymentExchange',
  description:
    'Compare exchange rates for popular crypto pairs across leading liquidity providers. See best rates, number of offers, and average swap times.',
}

async function getMarketOverview(): Promise<MarketOverview | null> {
  const base = process.env.API_BASE_URL_INTERNAL ?? process.env.NEXT_PUBLIC_API_BASE_URL ?? 'http://app:8000/api/v1'
  try {
    const res = await fetch(`${base}/market/overview`, { next: { revalidate: 60 } })
    if (!res.ok) return null
    const json = await res.json()
    return json.data ?? json
  } catch {
    return null
  }
}

async function getMarketPairs(): Promise<MarketPair[]> {
  const base = process.env.API_BASE_URL_INTERNAL ?? process.env.NEXT_PUBLIC_API_BASE_URL ?? 'http://app:8000/api/v1'
  try {
    const res = await fetch(`${base}/market/pairs`, { next: { revalidate: 60 } })
    if (!res.ok) return []
    const json = await res.json()
    return json.data ?? json
  } catch {
    return []
  }
}

export default async function MarketPairsPage() {
  const overview = await getMarketOverview()
  const pairs = await getMarketPairs()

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
        <span className="text-ink dark:text-paper font-medium">Pairs</span>
      </nav>

      {/* Hero header */}
      <div>
        <h1 className="font-display text-3xl sm:text-4xl font-extrabold tracking-tight text-ink dark:text-paper">
          Exchange rates for popular crypto pairs
        </h1>
        <p className="text-sm sm:text-base text-muted mt-2 max-w-2xl leading-relaxed">
          The best rate per coin across exchangers, the number of offers and the average swap time for every pair.
        </p>
      </div>

      {/* 4 Metric cards */}
      <MarketMetricsBar overview={overview} mode="global" />

      {/* Tab Navigation */}
      <div className="pt-2">
        <MarketTabs activeTab="pairs" />
      </div>

      {/* Pairs Data Table */}
      <PairsTable initialPairs={pairs} />
    </div>
  )
}
