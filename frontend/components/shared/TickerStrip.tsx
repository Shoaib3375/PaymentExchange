'use client'
import type { Currency } from '@/lib/types'

interface Props { currencies?: Currency[] }

const FALLBACK = [
  { pair: 'USD / EUR', rate: '0.9241', dir: '▲', pct: '0.12%', color: 'text-emerald' },
  { pair: 'GBP / USD', rate: '1.2718', dir: '▼', pct: '0.08%', color: 'text-brick' },
  { pair: 'USD / JPY', rate: '157.42', dir: '▲', pct: '0.31%', color: 'text-emerald' },
  { pair: 'BTC / USD', rate: '64,120', dir: '▲', pct: '1.84%', color: 'text-emerald' },
  { pair: 'ETH / USD', rate: '3,412',  dir: '▲', pct: '0.92%', color: 'text-emerald' },
  { pair: 'EUR / GBP', rate: '0.8412', dir: '▼', pct: '0.04%', color: 'text-brick' },
  { pair: 'USD / AED', rate: '3.6725', dir: '—', pct: '0.00%', color: 'text-gold' },
]

export default function TickerStrip({ currencies }: Props) {
  const ticks = currencies?.length
    ? currencies.map((c) => ({ pair: `USD / ${c.code}`, rate: String(c.rate_to_base), dir: '▲', pct: '0.00%', color: 'text-emerald' }))
    : FALLBACK

  const Row = () => (
    <div className="flex items-center">
      {ticks.map((t) => (
        <span key={t.pair} className="tick">
          {t.pair} <b className={t.color}>{t.rate}</b>{' '}
          <i className={`${t.color} not-italic`}>{t.dir} {t.pct}</i>
        </span>
      ))}
    </div>
  )

  return (
    <div className="bg-ink overflow-hidden border-y border-ink2">
      <div className="ticker-track py-1.5">
        <Row /><Row />
      </div>
    </div>
  )
}
