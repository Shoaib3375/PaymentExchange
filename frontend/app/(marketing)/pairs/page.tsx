'use client'
import { useState, useMemo } from 'react'
import Link from 'next/link'
import { useQuery } from '@tanstack/react-query'
import { ExchangePairApi } from '@/lib/api'
import type { ExchangePair } from '@/lib/types'
import LandingNav from '../LandingNav'
import LandingFooter from '../LandingFooter'
import PairCard from '@/components/shared/PairCard'

// ── Provider meta ─────────────────────────────────────────────────────────────
const PROVIDERS = [
  { id: 'changenow',  label: 'ChangeNOW',  color: '#3B82F6' },
  { id: 'changelly',  label: 'Changelly',  color: '#F59E0B' },
  { id: 'simpleswap', label: 'SimpleSwap', color: '#10B981' },
]

// ── Skeleton card ─────────────────────────────────────────────────────────────
function SkeletonCard() {
  return (
    <div className="bg-white border border-paper2 rounded-xl p-4 space-y-3 animate-pulse">
      <div className="flex items-center gap-2">
        <div className="w-8 h-8 rounded-full bg-paper2" />
        <div className="w-4 h-3 bg-paper2 rounded" />
        <div className="w-8 h-8 rounded-full bg-paper2" />
      </div>
      <div className="h-4 bg-paper2 rounded w-3/4" />
      <div className="h-3 bg-paper2 rounded w-1/2" />
      <div className="h-3 bg-paper2 rounded w-2/3" />
    </div>
  )
}

// ── Stats bar ─────────────────────────────────────────────────────────────────
function StatsBar({ pairs }: { pairs: ExchangePair[] }) {
  const available = pairs.length
  const featured  = pairs.filter(p => p.is_featured).length
  const providers = new Set(pairs.flatMap(p => p.providers_supporting)).size

  return (
    <div className="flex flex-wrap gap-6 text-sm text-muted">
      <span><b className="text-ink font-mono text-lg">{available}</b> pairs available</span>
      <span><b className="text-gold font-mono text-lg">{featured}</b> featured</span>
      <span><b className="text-ink font-mono text-lg">{providers}</b> providers</span>
    </div>
  )
}

// ── Page ──────────────────────────────────────────────────────────────────────
export default function PairsPage() {
  const [search, setSearch]           = useState('')
  const [typeFilter, setTypeFilter]   = useState<'all' | 'stablecoin' | 'crypto'>('all')
  const [providerFilter, setProvider] = useState<string>('all')
  const [page, setPage]               = useState(1)
  const PER_PAGE = 48

  const { data, isLoading } = useQuery({
    queryKey: ['exchange-pairs', 'all'],
    queryFn: () => ExchangePairApi.list({ per_page: 500 }).then(r => r.data),
    staleTime: 5 * 60_000,
  })

  const allPairs: ExchangePair[] = useMemo(() => data?.data ?? data ?? [], [data])

  // Client-side filtering (500 pairs fits easily in memory)
  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase()
    return allPairs.filter(p => {
      if (q) {
        const inSell = p.sell_asset.toLowerCase().includes(q) || (p.sell_name ?? '').toLowerCase().includes(q)
        const inBuy  = p.buy_asset.toLowerCase().includes(q)  || (p.buy_name  ?? '').toLowerCase().includes(q)
        if (!inSell && !inBuy) return false
      }
      if (typeFilter !== 'all' && p.sell_type !== typeFilter) return false
      if (providerFilter !== 'all' && !p.providers_supporting.includes(providerFilter)) return false
      return true
    })
  }, [allPairs, search, typeFilter, providerFilter])

  const totalPages = Math.max(1, Math.ceil(filtered.length / PER_PAGE))
  const paginated  = filtered.slice((page - 1) * PER_PAGE, page * PER_PAGE)

  const resetFilters = () => { setSearch(''); setTypeFilter('all'); setProvider('all'); setPage(1) }
  const hasFilters   = search || typeFilter !== 'all' || providerFilter !== 'all'

  return (
    <div className="min-h-screen bg-paper text-ink antialiased">
      <LandingNav />

      {/* ── Header ────────────────────────────────────────────────────────── */}
      <div className="bg-ink text-paper border-b border-ink2">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12">
          <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
            <div>
              <div className="flex items-center gap-2 mb-2">
                <Link href="/" className="text-paper/40 hover:text-paper/70 text-sm transition-colors">Home</Link>
                <span className="text-paper/20">/</span>
                <span className="text-paper/70 text-sm">Exchange Pairs</span>
              </div>
              <h1 className="font-display text-3xl font-bold tracking-tight">Exchange Pairs</h1>
              <p className="text-paper/50 mt-2 text-sm max-w-xl">
                All currency pairs verified available via live provider APIs.
                Rates are indicative — get a real quote in the exchange.
              </p>
            </div>
            <Link
              href="/exchange"
              prefetch={false}
              className="shrink-0 bg-gold text-ink font-semibold px-5 py-2.5 rounded-lg text-sm hover:opacity-90 transition-opacity"
            >
              Start exchanging →
            </Link>
          </div>

          {/* Provider legend */}
          <div className="flex flex-wrap items-center gap-5 mt-8 text-xs text-paper/50">
            <span className="font-medium text-paper/70">Liquidity via:</span>
            {PROVIDERS.map(p => (
              <span key={p.id} className="flex items-center gap-1.5">
                <span className="w-2 h-2 rounded-full" style={{ background: p.color }} />
                {p.label}
              </span>
            ))}
          </div>
        </div>
      </div>

      <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

        {/* ── Filters ──────────────────────────────────────────────────────── */}
        <div className="bg-white border border-paper2 rounded-xl p-4 flex flex-wrap gap-3 items-end">
          {/* Search */}
          <div className="flex-1 min-w-[200px]">
            <label className="text-xs font-semibold text-muted mb-1 block">Search</label>
            <div className="flex items-center gap-2 border border-paper2 rounded-lg px-3 h-9 focus-within:border-gold transition-colors">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.8"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
              <input
                type="text"
                placeholder="BTC, ETH, USDT…"
                value={search}
                onChange={e => { setSearch(e.target.value); setPage(1) }}
                className="bg-transparent outline-none text-sm w-full placeholder:text-muted"
              />
              {search && (
                <button onClick={() => { setSearch(''); setPage(1) }} className="text-muted hover:text-ink text-lg leading-none">×</button>
              )}
            </div>
          </div>

          {/* Type filter */}
          <div>
            <label className="text-xs font-semibold text-muted mb-1 block">Asset type</label>
            <select
              value={typeFilter}
              onChange={e => { setTypeFilter(e.target.value as typeof typeFilter); setPage(1) }}
              className="border border-paper2 rounded-lg px-3 h-9 text-sm bg-white focus:border-gold outline-none"
            >
              <option value="all">All types</option>
              <option value="stablecoin">Stablecoins</option>
              <option value="crypto">Crypto</option>
            </select>
          </div>

          {/* Provider filter */}
          <div>
            <label className="text-xs font-semibold text-muted mb-1 block">Provider</label>
            <select
              value={providerFilter}
              onChange={e => { setProvider(e.target.value); setPage(1) }}
              className="border border-paper2 rounded-lg px-3 h-9 text-sm bg-white focus:border-gold outline-none"
            >
              <option value="all">All providers</option>
              {PROVIDERS.map(p => (
                <option key={p.id} value={p.id}>{p.label}</option>
              ))}
            </select>
          </div>

          {hasFilters && (
            <button
              onClick={resetFilters}
              className="h-9 px-3 text-sm text-brick border border-brick/20 rounded-lg hover:bg-brick/5 transition-colors"
            >
              Clear
            </button>
          )}

          <div className="ml-auto text-xs text-muted self-end pb-1">
            {isLoading ? 'Loading…' : `${filtered.length} pair${filtered.length !== 1 ? 's' : ''}`}
          </div>
        </div>

        {/* ── Stats ────────────────────────────────────────────────────────── */}
        {!isLoading && allPairs.length > 0 && <StatsBar pairs={allPairs} />}

        {/* ── Grid ─────────────────────────────────────────────────────────── */}
        {isLoading ? (
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-3">
            {Array.from({ length: 20 }).map((_, i) => <SkeletonCard key={i} />)}
          </div>
        ) : paginated.length === 0 ? (
          <div className="text-center py-20 space-y-3">
            <svg className="mx-auto text-muted opacity-30" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5">
              <circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>
            </svg>
            <p className="text-muted">No pairs match your filters.</p>
            <button onClick={resetFilters} className="text-sm text-emerald hover:underline">Clear filters</button>
          </div>
        ) : (
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-3">
            {paginated.map(pair => (
              <PairCard key={pair.id} pair={pair} href="/exchange" />
            ))}
          </div>
        )}

        {/* ── Pagination ───────────────────────────────────────────────────── */}
        {totalPages > 1 && (
          <div className="flex items-center justify-center gap-2 pt-4">
            <button
              onClick={() => setPage(p => Math.max(1, p - 1))}
              disabled={page === 1}
              className="px-4 py-2 text-sm border border-paper2 rounded-lg hover:bg-paper disabled:opacity-40 transition-colors"
            >
              ← Prev
            </button>
            <div className="flex items-center gap-1">
              {Array.from({ length: Math.min(5, totalPages) }, (_, i) => {
                // Show pages around current
                let p = i + 1
                if (totalPages > 5) {
                  if (page <= 3) p = i + 1
                  else if (page >= totalPages - 2) p = totalPages - 4 + i
                  else p = page - 2 + i
                }
                return (
                  <button
                    key={p}
                    onClick={() => setPage(p)}
                    className={`w-9 h-9 text-sm rounded-lg transition-colors ${
                      page === p
                        ? 'bg-gold text-ink font-bold'
                        : 'border border-paper2 hover:bg-paper'
                    }`}
                  >
                    {p}
                  </button>
                )
              })}
              {totalPages > 5 && page < totalPages - 2 && (
                <>
                  <span className="text-muted px-1">…</span>
                  <button onClick={() => setPage(totalPages)} className="w-9 h-9 text-sm border border-paper2 rounded-lg hover:bg-paper">
                    {totalPages}
                  </button>
                </>
              )}
            </div>
            <button
              onClick={() => setPage(p => Math.min(totalPages, p + 1))}
              disabled={page === totalPages}
              className="px-4 py-2 text-sm border border-paper2 rounded-lg hover:bg-paper disabled:opacity-40 transition-colors"
            >
              Next →
            </button>
          </div>
        )}

        {/* ── CTA ──────────────────────────────────────────────────────────── */}
        <div className="bg-ink rounded-2xl p-8 text-center mt-8">
          <h2 className="font-display text-xl font-bold text-paper mb-2">Ready to exchange?</h2>
          <p className="text-paper/50 text-sm mb-5">Get a live quote locked in 30 seconds. No commitment until you confirm.</p>
          <Link href="/exchange" prefetch={false} className="inline-flex items-center gap-2 bg-gold text-ink font-semibold px-6 py-3 rounded-lg hover:opacity-90 transition-opacity text-sm">
            Get a live quote →
          </Link>
        </div>
      </div>
      <LandingFooter />
    </div>
  )
}
