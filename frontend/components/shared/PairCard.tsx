'use client'
import { useState } from 'react'
import Link from 'next/link'
import type { ExchangePair } from '@/lib/types'

const PROVIDER_COLORS: Record<string, string> = {
  changenow:  '#3B82F6',
  changelly:  '#F59E0B',
  simpleswap: '#10B981',
}

function CurrencyIcon({ imageId, imagePath, code, size = 32 }: {
  imageId: number | null; imagePath: string | null; code: string; size?: number
}) {
  const [failed, setFailed] = useState(false)
  const isExternal = (imagePath ?? '').startsWith('http')
  const src = imageId && !failed
    ? (isExternal ? imagePath! : `${process.env.NEXT_PUBLIC_API_BASE_URL}/currencies/${imageId}/image`)
    : null

  return (
    <span
      className="rounded-full flex items-center justify-center text-[10px] font-bold shrink-0 overflow-hidden bg-ink2"
      style={{ width: size, height: size }}
    >
      {src
        ? <img src={src} alt="" className="w-full h-full object-cover" onError={() => setFailed(true)} />
        : <span className="text-paper/60">{code.slice(0, 2)}</span>
      }
    </span>
  )
}

function formatRate(rate: string | null, sellCode: string, buyCode: string): string {
  if (!rate) return '—'
  const n = parseFloat(rate)
  if (!isFinite(n) || n === 0) return '—'
  const formatted = n >= 1
    ? n.toPrecision(6).replace(/\.?0+$/, '')
    : n.toFixed(8).replace(/\.?0+$/, '')
  return `1 ${sellCode.split('-')[0]} ≈ ${formatted} ${buyCode.split('-')[0]}`
}

export default function PairCard({ pair, href }: { pair: ExchangePair; href?: string }) {
  const sellTicker = pair.sell_asset.split('-')[0]
  const buyTicker  = pair.buy_asset.split('-')[0]
  const sellNet    = pair.sell_asset.includes('-') ? pair.sell_asset.split('-').slice(1).join('-') : null
  const buyNet     = pair.buy_asset.includes('-')  ? pair.buy_asset.split('-').slice(1).join('-')  : null

  // Build a deep-link that pre-selects the pair in the exchange wizard
  const pairHref = href
    ? `${href}?sell=${encodeURIComponent(pair.sell_asset)}&buy=${encodeURIComponent(pair.buy_asset)}`
    : undefined

  const content = (
    <div className="group bg-white border border-paper2 rounded-xl p-4 hover:border-gold/40 hover:shadow-sm transition-all cursor-pointer space-y-3">
      {/* Pair avatars */}
      <div className="flex items-center gap-2">
        <CurrencyIcon imageId={pair.sell_image_id} imagePath={pair.sell_image_path} code={sellTicker} size={34} />
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="2" className="shrink-0">
          <path d="M5 12h14M13 6l6 6-6 6"/>
        </svg>
        <CurrencyIcon imageId={pair.buy_image_id} imagePath={pair.buy_image_path} code={buyTicker} size={34} />
        {pair.is_featured && (
          <span className="ml-auto text-[9px] font-mono bg-gold/10 text-gold border border-gold/20 px-1.5 py-0.5 rounded-full">
            Popular
          </span>
        )}
      </div>

      {/* Codes */}
      <div>
        <p className="font-mono font-bold text-sm text-ink">
          {sellTicker}
          {sellNet && <span className="text-muted font-normal text-xs"> ({sellNet})</span>}
          <span className="text-muted font-normal mx-1">→</span>
          {buyTicker}
          {buyNet && <span className="text-muted font-normal text-xs"> ({buyNet})</span>}
        </p>
        {pair.sell_name && (
          <p className="text-xs text-muted truncate mt-0.5">{pair.sell_name}</p>
        )}
      </div>

      {/* Rate */}
      <p className="text-xs font-mono text-muted">
        {formatRate(pair.estimated_rate, pair.sell_asset, pair.buy_asset)}
      </p>

      {/* Provider dots */}
      {pair.providers_supporting.length > 0 && (
        <div className="flex items-center gap-1.5">
          {pair.providers_supporting.map(p => (
            <span
              key={p}
              className="w-1.5 h-1.5 rounded-full"
              style={{ background: PROVIDER_COLORS[p] ?? '#6B7280' }}
              title={p}
            />
          ))}
          <span className="text-[10px] text-muted ml-0.5">
            {pair.providers_supporting.length} provider{pair.providers_supporting.length !== 1 ? 's' : ''}
          </span>
        </div>
      )}
    </div>
  )

  if (pairHref) return <Link href={pairHref}>{content}</Link>
  return content
}
