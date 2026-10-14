import Link from 'next/link'
import type { MarketCoin, MarketOverview } from '@/lib/types'
import MarketMetricsBar from '@/components/market/MarketMetricsBar'
import MarketTabs from '@/components/market/MarketTabs'
import CoinsTable from '@/components/market/CoinsTable'

export const revalidate = 60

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

async function getMarketCoins(): Promise<MarketCoin[]> {
  const base = process.env.API_BASE_URL_INTERNAL ?? process.env.NEXT_PUBLIC_API_BASE_URL ?? 'http://app:8000/api/v1'
  try {
    const res = await fetch(`${base}/market/coins`, { next: { revalidate: 60 } })
    if (!res.ok) return []
    const json = await res.json()
    return json.data ?? json
  } catch {
    return []
  }
}

export default async function MarketPage() {
  const overview = await getMarketOverview()
  const coins = await getMarketCoins()

  return (
    <div className="space-y-6">
      {/* Breadcrumb */}
      <nav className="flex items-center gap-2 text-xs text-muted">
        <Link href="/" className="hover:text-ink dark:hover:text-paper transition-colors">
          Home
        </Link>
        <span>/</span>
        <span className="text-ink dark:text-paper font-medium">Market</span>
      </nav>

      {/* Hero header */}
      <div>
        <h1 className="font-display text-3xl sm:text-4xl font-extrabold tracking-tight text-ink dark:text-paper">
          Crypto market today
        </h1>
        <p className="text-sm sm:text-base text-muted mt-2 max-w-2xl leading-relaxed">
          Prices, market cap and 24-hour change for popular coins. Open a coin to compare exchanger rates.
        </p>
      </div>

      {/* 4 Metric cards */}
      <MarketMetricsBar overview={overview} mode="global" />

      {/* Tab Navigation */}
      <div className="pt-2">
        <MarketTabs activeTab="coins" />
      </div>

      {/* Coins Data Table */}
      <CoinsTable initialCoins={coins} />
    </div>
  )
}
