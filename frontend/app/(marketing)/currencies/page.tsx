'use client'
import { useState, useMemo, useEffect, useRef } from 'react'
import Link from 'next/link'
import { useQuery } from '@tanstack/react-query'
import { CurrencyApi } from '@/lib/api'
import type { Currency } from '@/lib/types'
import LandingNav from '../LandingNav'
import LandingFooter from '../LandingFooter'
import { getCurrencyImage } from '@/lib/utils'

const BATCH_SIZE = 60

const TYPE_COLORS: Record<string, string> = {
  stablecoin: 'bg-blue-50 text-blue-700',
  crypto:     'bg-orange-50 text-orange-700',
  fiat:       'bg-green-50 text-green-700',
}

function CurrencyRow({ c }: { c: Currency }) {
  const [failed, setFailed] = useState(false)
  const src = c.image_path && !failed ? getCurrencyImage(c) : null

  const ticker = c.code.split('-')[0]
  const network = c.code.includes('-') ? c.code.split('-').slice(1).join('-') : null

  return (
    <Link
      href={`/exchange?sell=${encodeURIComponent(c.code)}`}
      prefetch={false}
      className="flex items-center gap-3 px-4 py-3 hover:bg-paper/50 transition-colors border-b border-paper2 last:border-0 group"
    >
      {/* Avatar */}
      <span className="w-9 h-9 rounded-full shrink-0 overflow-hidden flex items-center justify-center bg-ink2 text-[10px] font-bold text-paper/60">
        {src
          ? <img src={src} alt="" loading="lazy" className="w-full h-full object-cover" onError={() => setFailed(true)} />
          : ticker.slice(0, 3)
        }
      </span>

      {/* Name + code */}
      <div className="flex-1 min-w-0">
        <div className="flex items-center gap-2 flex-wrap">
          <span className="font-mono font-semibold text-sm text-ink">{ticker}</span>
          {network && <span className="text-[10px] font-mono text-muted bg-paper border border-paper2 px-1.5 py-0.5 rounded">{network}</span>}
          <span className={`text-[10px] font-medium px-2 py-0.5 rounded-full ${TYPE_COLORS[c.type] ?? 'bg-gray-100 text-gray-600'}`}>{c.type}</span>
        </div>
        <p className="text-xs text-muted truncate mt-0.5">{c.name}</p>
      </div>

      {/* Arrow hint */}
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-muted opacity-0 group-hover:opacity-100 transition-opacity shrink-0">
        <path d="M9 18l6-6-6-6"/>
      </svg>
    </Link>
  )
}

export default function CurrenciesPage() {
  const [search, setSearch]         = useState('')
  const [typeFilter, setTypeFilter] = useState<'all' | 'stablecoin' | 'crypto' | 'fiat'>('all')
  const [visibleCount, setVisibleCount] = useState(BATCH_SIZE)
  const sentinelRef = useRef<HTMLDivElement | null>(null)

  const { data: raw, isLoading } = useQuery({
    queryKey: ['currencies-public'],
    queryFn: () => CurrencyApi.list().then(r => {
      const d = r.data.data ?? r.data
      return Array.isArray(d) ? (d as Currency[]) : []
    }),
    staleTime: 5 * 60_000,
  })

  const all: Currency[] = useMemo(() =>
    (raw ?? []).filter(c => c.status === 'active' && c.source === 'live'),
    [raw]
  )

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase()
    return all.filter(c => {
      if (typeFilter !== 'all' && c.type !== typeFilter) return false
      if (!q) return true
      return c.code.toLowerCase().includes(q) || c.name.toLowerCase().includes(q)
    })
  }, [all, search, typeFilter])

  // Reset pagination on filter or search change
  useEffect(() => {
    setVisibleCount(BATCH_SIZE)
  }, [search, typeFilter])

  // Visible items slice for smooth rendering
  const visibleCurrencies = useMemo(() => {
    return filtered.slice(0, visibleCount)
  }, [filtered, visibleCount])

  // Infinite scroll observer
  useEffect(() => {
    if (visibleCount >= filtered.length) return

    const observer = new IntersectionObserver(
      (entries) => {
        if (entries[0]?.isIntersecting) {
          setVisibleCount((prev) => Math.min(prev + BATCH_SIZE, filtered.length))
        }
      },
      { rootMargin: '300px' }
    )

    const currentSentinel = sentinelRef.current
    if (currentSentinel) {
      observer.observe(currentSentinel)
    }

    return () => {
      if (currentSentinel) {
        observer.unobserve(currentSentinel)
      }
      observer.disconnect()
    }
  }, [visibleCount, filtered.length])

  const stableCount = all.filter(c => c.type === 'stablecoin').length
  const cryptoCount = all.filter(c => c.type === 'crypto').length

  return (
    <div className="min-h-screen bg-paper text-ink antialiased">
      <LandingNav />

      {/* Header */}
      <div className="bg-ink text-paper border-b border-ink2">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
          <div className="flex items-center gap-2 mb-3 text-sm">
            <Link href="/" className="text-paper/40 hover:text-paper/70 transition-colors">Home</Link>
            <span className="text-paper/20">/</span>
            <span className="text-paper/70">Currencies</span>
          </div>
          <h1 className="font-display text-3xl font-bold tracking-tight">Supported Currencies</h1>
          <p className="text-paper/50 mt-2 max-w-xl text-sm">
            {all.length}+ assets synced live from ChangeNOW and SimpleSwap.
            Click any currency to start an exchange.
          </p>
          <div className="flex flex-wrap gap-5 mt-6 text-xs text-paper/50">
            <span><b className="text-paper font-mono text-lg">{all.length}</b> total assets</span>
            <span><b className="text-blue-400 font-mono text-lg">{stableCount}</b> stablecoins</span>
            <span><b className="text-orange-400 font-mono text-lg">{cryptoCount}</b> cryptocurrencies</span>
          </div>
        </div>
      </div>

      <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

        {/* Filters */}
        <div className="bg-white border border-paper2 rounded-xl p-4 flex flex-wrap gap-3 items-end">
          <div className="flex-1 min-w-[200px]">
            <label className="text-xs font-semibold text-muted mb-1 block">Search</label>
            <div className="flex items-center gap-2 border border-paper2 rounded-lg px-3 h-9 focus-within:border-gold transition-colors">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.8"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
              <input
                type="text"
                placeholder="BTC, Tether, USDT…"
                value={search}
                onChange={e => setSearch(e.target.value)}
                className="bg-transparent outline-none text-sm w-full placeholder:text-muted"
              />
              {search && <button onClick={() => setSearch('')} className="text-muted hover:text-ink text-lg leading-none">×</button>}
            </div>
          </div>
          <div>
            <label className="text-xs font-semibold text-muted mb-1 block">Type</label>
            <div className="flex gap-1">
              {(['all', 'stablecoin', 'crypto', 'fiat'] as const).map(t => (
                <button
                  key={t}
                  onClick={() => setTypeFilter(t)}
                  className={`px-3 h-9 text-sm rounded-lg border transition-colors ${
                    typeFilter === t
                      ? 'bg-gold text-ink border-gold font-semibold'
                      : 'border-paper2 text-muted hover:border-paper3'
                  }`}
                >
                  {t === 'all' ? 'All' : t.charAt(0).toUpperCase() + t.slice(1)}
                </button>
              ))}
            </div>
          </div>
          <div className="ml-auto text-xs text-muted self-end pb-1">
            {isLoading
              ? 'Loading…'
              : visibleCurrencies.length < filtered.length
                ? `Showing ${visibleCurrencies.length} of ${filtered.length} currencies`
                : `${filtered.length} currencies`}
          </div>
        </div>

        {/* Grid — 4 columns of scrollable lists */}
        {isLoading ? (
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
            {Array.from({ length: 8 }).map((_, i) => (
              <div key={i} className="bg-white border border-paper2 rounded-xl h-64 animate-pulse" />
            ))}
          </div>
        ) : filtered.length === 0 ? (
          <div className="text-center py-20 text-muted">
            <p>No currencies match your search.</p>
            <button onClick={() => { setSearch(''); setTypeFilter('all') }} className="text-sm text-emerald hover:underline mt-2">Clear filters</button>
          </div>
        ) : (
          <>
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
              {/* Split into columns of 15 */}
              {Array.from({ length: Math.ceil(visibleCurrencies.length / 15) }).map((_, colIdx) => {
                const slice = visibleCurrencies.slice(colIdx * 15, (colIdx + 1) * 15)
                return (
                  <div key={colIdx} className="bg-white border border-paper2 rounded-xl overflow-hidden">
                    {slice.map(c => <CurrencyRow key={c.id} c={c} />)}
                  </div>
                )
              })}
            </div>

            {/* Infinite Scroll Sentinel & Loader */}
            {visibleCount < filtered.length && (
              <div ref={sentinelRef} className="py-8 flex items-center justify-center gap-2 text-muted">
                <svg className="animate-spin h-4 w-4 text-gold" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                  <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
                  <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z" />
                </svg>
                <span className="text-xs">Loading more currencies ({visibleCurrencies.length} of {filtered.length})…</span>
              </div>
            )}

            {visibleCount >= filtered.length && filtered.length > BATCH_SIZE && (
              <div className="py-6 text-center text-xs text-muted">
                All {filtered.length} currencies loaded
              </div>
            )}
          </>
        )}

        {/* CTA */}
        <div className="bg-ink rounded-2xl p-8 text-center">
          <h2 className="font-display text-xl font-bold text-paper mb-2">See which pairs are tradeable</h2>
          <p className="text-paper/50 text-sm mb-5">Browse all verified exchange pairs across providers.</p>
          <div className="flex flex-col sm:flex-row gap-3 justify-center">
            <Link href="/pairs" className="inline-flex items-center gap-2 bg-gold text-ink font-semibold px-6 py-3 rounded-lg hover:opacity-90 text-sm">
              Browse exchange pairs →
            </Link>
            <Link href="/exchange" className="inline-flex items-center gap-2 border border-paper/20 text-paper font-medium px-6 py-3 rounded-lg hover:bg-ink2 text-sm">
              Start exchanging →
            </Link>
          </div>
        </div>
      </div>
      <LandingFooter />
    </div>
  )
}
