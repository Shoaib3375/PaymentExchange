'use client'
import { useMarketTicker } from '@/lib/hooks'
import { formatTickerRate, tickerChange } from '@/lib/ticker'
import type { TickerItem } from '@/lib/types'

function Row({ items }: { items: TickerItem[] }) {
  return (
    <div className="flex items-center">
      {items.map((t) => {
        const ch = tickerChange(t.change_24h)
        return (
          <span key={t.pair} className="tick">
            {t.pair} <b className={ch?.color}>{formatTickerRate(t.rate)}</b>
            {ch && <>{' '}<i className={`${ch.color} not-italic`}>{ch.dir} {ch.pct}</i></>}
          </span>
        )
      })}
    </div>
  )
}

export default function TickerStrip() {
  const { data, isLoading } = useMarketTicker()

  if (isLoading) {
    return <div className="bg-ink overflow-hidden border-y border-ink2 h-[34px]" aria-hidden="true" />
  }
  if (!data || data.length === 0) return null

  return (
    <div className="bg-ink overflow-hidden border-y border-ink2">
      <div className="ticker-track py-1.5">
        <Row items={data} /><Row items={data} />
      </div>
    </div>
  )
}
