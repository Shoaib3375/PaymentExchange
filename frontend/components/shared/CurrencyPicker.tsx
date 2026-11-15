'use client'
import { useState, useRef, useEffect, useMemo } from 'react'
import type { Currency } from '@/lib/types'
import { getCurrencyImage } from '@/lib/utils'

interface Props {
  currencies: Currency[]
  value: string
  onChange: (code: string) => void
  label?: string
  align?: 'left' | 'right'
  excluded?: string   // code to exclude from list (the other selected currency)
}

// ── Type tabs ─────────────────────────────────────────────────────────────────
const TYPE_TABS = [
  { key: 'all',        label: 'All' },
  { key: 'crypto',     label: 'Crypto' },
  { key: 'stablecoin', label: 'Stable' },
  { key: 'fiat',       label: 'Fiat' },
] as const
type TypeKey = typeof TYPE_TABS[number]['key']

// ── Known networks (derived from instruction field pattern) ───────────────────
const KNOWN_NETWORKS = [
  { key: 'all',       label: 'All' },
  { key: 'ETH',       label: 'Ethereum' },
  { key: 'BTC',       label: 'Bitcoin' },
  { key: 'BNB',       label: 'BNB Chain' },
  { key: 'TRC20',     label: 'Tron' },
  { key: 'SOL',       label: 'Solana' },
  { key: 'AVAXC',     label: 'Avalanche' },
  { key: 'MATIC',     label: 'Polygon' },
  { key: 'ARBITRUM',  label: 'Arbitrum' },
  { key: 'BASE',      label: 'Base' },
  { key: 'ADA',       label: 'Cardano' },
  { key: 'ATOM',      label: 'Cosmos' },
  { key: 'DOT',       label: 'Polkadot' },
  { key: 'XRP',       label: 'XRP' },
  { key: 'DOGE',      label: 'Dogecoin' },
  { key: 'LTC',       label: 'Litecoin' },
] as const
type NetworkKey = typeof KNOWN_NETWORKS[number]['key']

/** Extract the network identifier from the instruction string.
 *  "Sourced from ChangeNOW (ETH)" → "ETH"
 *  "Sourced from SimpleSwap (eth)" → "ETH" (normalised)
 *  Returns null for fiat / classic entries.
 */
function extractNetwork(instruction: string | null | undefined): string | null {
  if (!instruction) return null
  const m = instruction.match(/\(([^)]+)\)$/)
  return m ? m[1].toUpperCase() : null
}

export default function CurrencyPicker({ currencies, value, onChange, label, align = 'left', excluded }: Props) {
  const [open, setOpen]       = useState(false)
  const [type, setType]       = useState<TypeKey>('all')
  const [network, setNetwork] = useState<NetworkKey>('all')
  const [q, setQ]             = useState('')
  const ref                   = useRef<HTMLDivElement>(null)
  const inputRef              = useRef<HTMLInputElement>(null)
  const netScrollRef          = useRef<HTMLDivElement>(null)

  const selected = currencies.find((c) => c.code === value)

  const BATCH = 30
  const [visible, setVisible] = useState(BATCH)
  const listRef = useRef<HTMLDivElement>(null)
  const sentinelRef = useRef<HTMLDivElement>(null)

  // ── Build the set of networks that actually exist in the current currency list
  const availableNetworks = useMemo(() => {
    const seen = new Set<string>()
    currencies.forEach((c) => {
      const n = extractNetwork(c.instruction)
      if (n) seen.add(n)
    })
    return KNOWN_NETWORKS.filter((n) => n.key === 'all' || seen.has(n.key))
  }, [currencies])

  // ── Filtered list
  const filtered = useMemo(() => {
    const ql = q.trim().toLowerCase()
    const base = currencies.filter((c) => {
      if (excluded && c.code === excluded) return false
      if (type !== 'all' && c.type !== type) return false
      if (network !== 'all') {
        const n = extractNetwork(c.instruction)
        if (n !== network) return false
      }
      if (ql && !c.code.toLowerCase().includes(ql) && !c.name.toLowerCase().includes(ql)) return false
      return true
    })

    // Rank by relevance when there is a query
    return ql
      ? [...base].sort((a, b) => {
          const ac = a.code.toLowerCase(), bc = b.code.toLowerCase()
          const an = a.name.toLowerCase(), bn = b.name.toLowerCase()
          const score = (code: string, name: string) => {
            if (code === ql)           return 0
            if (code.startsWith(ql))   return 1
            if (name.startsWith(ql))   return 2
            if (code.includes(ql))     return 3
            return 4
          }
          return score(ac, an) - score(bc, bn)
        })
      : base
  }, [currencies, type, network, q, excluded])

  // Reset pagination on filter/search or open
  useEffect(() => {
    setVisible(BATCH)
  }, [q, type, network, open])

  // Infinite scroll intersection observer (same as QuoteExchangeWizard)
  useEffect(() => {
    if (!open || visible >= filtered.length) return
    const sentinel = sentinelRef.current
    if (!sentinel) return
    if (typeof IntersectionObserver === 'undefined') return

    const obs = new IntersectionObserver(
      ([entry]) => {
        if (entry.isIntersecting) {
          setVisible((v) => Math.min(v + BATCH, filtered.length))
        }
      },
      { root: listRef.current, rootMargin: '120px' }
    )
    obs.observe(sentinel)
    return () => obs.disconnect()
  }, [open, visible, filtered.length])

  const visibleItems = filtered.slice(0, visible)

  // ── Close on outside click
  useEffect(() => {
    const handler = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false)
    }
    document.addEventListener('mousedown', handler)
    return () => document.removeEventListener('mousedown', handler)
  }, [])

  // ── Auto-focus search on open
  useEffect(() => {
    if (open) setTimeout(() => inputRef.current?.focus(), 60)
  }, [open])

  // ── Reset filters on open
  const handleOpen = () => {
    setType('all')
    setNetwork('all')
    setQ('')
    setOpen((o) => !o)
  }

  // ── Scroll network chips left/right
  const scrollNets = (dir: 'l' | 'r') => {
    if (netScrollRef.current) netScrollRef.current.scrollBy({ left: dir === 'r' ? 120 : -120, behavior: 'smooth' })
  }

  return (
    <div className="relative" ref={ref}>
      {label && <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">{label}</label>}

      {/* ── Trigger button ─────────────────────────────────────────────────── */}
      <button
        type="button"
        onClick={handleOpen}
        className="w-full flex items-center gap-2 bg-[#182B3C] hover:bg-[#20374D] border border-white/10 hover:border-gold/30 rounded-xl px-3 py-2 transition-all shadow-sm group"
      >
        <CurrencyAvatar currency={selected} />
        <span className="text-sm font-mono font-bold text-[#F3F6F4] group-hover:text-gold transition-colors">{value || <span className="text-muted/60 font-normal">Select</span>}</span>
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="ml-auto shrink-0 text-[#8FA3AD] group-hover:text-gold transition-colors"><path d="M6 9l6 6 6-6"/></svg>
      </button>

      {/* ── Modal ──────────────────────────────────────────────────────────── */}
      {open && (
        <div
          className="absolute z-50 top-[calc(100%+6px)] bg-[#0E1B23] border border-[#1B323F] rounded-2xl shadow-2xl flex flex-col"
          style={{
            width: 360,
            maxHeight: 520,
            ...(align === 'right' ? { right: 0 } : { left: 0 }),
          }}
        >
          {/* Header */}
          <div className="px-4 pt-4 pb-3 border-b border-[#1B323F] shrink-0">
            <p className="text-paper font-semibold text-sm mb-3">Choose a coin</p>

            {/* Search */}
            <div className="relative">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="rgba(242,244,239,0.35)" strokeWidth="2" className="absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none">
                <circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>
              </svg>
              <input
                ref={inputRef}
                type="text"
                value={q}
                onChange={(e) => setQ(e.target.value)}
                placeholder="Name, ticker…"
                className="w-full bg-ink rounded-lg pl-9 pr-3 py-2 text-sm text-paper placeholder:text-paper/30 outline-none focus:ring-1 focus:ring-gold"
              />
            </div>

            {/* Type tabs */}
            <div className="flex gap-1.5 mt-3">
              {TYPE_TABS.map((t) => (
                <button
                  key={t.key}
                  type="button"
                  onClick={() => setType(t.key)}
                  className={`px-3 py-1 rounded-full text-xs font-semibold border transition-colors ${
                    type === t.key
                      ? 'bg-gold text-ink border-gold'
                      : 'bg-transparent text-paper/50 border-paper/15 hover:border-paper/30 hover:text-paper/80'
                  }`}
                >
                  {t.label}
                </button>
              ))}
            </div>

            {/* Network chips (only shown for crypto/stable/all) */}
            {type !== 'fiat' && availableNetworks.length > 1 && (
              <div className="mt-2.5 relative flex items-center gap-1">
                {/* Left scroll */}
                <button
                  type="button"
                  onClick={() => scrollNets('l')}
                  className="shrink-0 w-6 h-6 rounded-full bg-ink flex items-center justify-center text-paper/50 hover:text-paper transition-colors"
                  aria-label="Scroll left"
                >
                  <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5"><path d="M15 18l-6-6 6-6"/></svg>
                </button>

                <div
                  ref={netScrollRef}
                  className="flex gap-1.5 overflow-x-auto flex-1 scrollbar-hide"
                  style={{ scrollbarWidth: 'none', msOverflowStyle: 'none' }}
                >
                  {availableNetworks.map((n) => (
                    <button
                      key={n.key}
                      type="button"
                      onClick={() => setNetwork(n.key as NetworkKey)}
                      className={`shrink-0 px-2.5 py-1 rounded-full text-[11px] font-semibold border transition-colors whitespace-nowrap ${
                        network === n.key
                          ? 'bg-[#1B323F] text-emerald border-emerald/50'
                          : 'bg-transparent text-paper/40 border-paper/10 hover:border-paper/25 hover:text-paper/70'
                      }`}
                    >
                      {n.label}
                    </button>
                  ))}
                </div>

                {/* Right scroll */}
                <button
                  type="button"
                  onClick={() => scrollNets('r')}
                  className="shrink-0 w-6 h-6 rounded-full bg-ink flex items-center justify-center text-paper/50 hover:text-paper transition-colors"
                  aria-label="Scroll right"
                >
                  <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5"><path d="M9 18l6-6-6-6"/></svg>
                </button>
              </div>
            )}

            {/* Result count */}
            <p className="text-[10px] text-paper/30 mt-2 font-mono">
              {filtered.length} {filtered.length === 1 ? 'coin' : 'coins'}
              {network !== 'all' ? ` · ${KNOWN_NETWORKS.find(n => n.key === network)?.label}` : ''}
            </p>
          </div>

          {/* Currency list */}
          <div ref={listRef} className="overflow-y-auto flex-1 p-1.5 overscroll-contain">
            {filtered.length === 0 ? (
              <p className="py-10 text-center text-xs text-paper/40">No currencies match.</p>
            ) : (
              <>
                {visibleItems.map((c) => {
                  const net = extractNetwork(c.instruction)
                  return (
                    <div
                      key={c.code}
                      onClick={() => { onChange(c.code); setOpen(false); setQ('') }}
                      className="flex items-center gap-3 px-3 py-2.5 rounded-lg cursor-pointer hover:bg-[#1B323F] transition-colors"
                    >
                      <CurrencyAvatar currency={c} size={32} />
                      <div className="flex-1 min-w-0">
                        <p className="text-sm font-medium text-paper leading-tight truncate">{c.name}</p>
                        <p className="text-[11px] text-paper/40 font-mono leading-tight">
                          {c.code}
                          {net && net !== c.code ? <span className="ml-1.5 text-paper/25">· {net}</span> : null}
                        </p>
                      </div>
                      {c.code === value && (
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2.5"><path d="M20 6L9 17l-5-5"/></svg>
                      )}
                    </div>
                  )
                })}
                {visible < filtered.length && (
                  <div ref={sentinelRef} className="py-2.5 flex items-center justify-center text-[11px] font-mono text-paper/40 gap-1.5">
                    <span className="w-2.5 h-2.5 rounded-full border-2 border-gold/40 border-t-gold animate-spin" />
                    Loading more...
                  </div>
                )}
              </>
            )}
          </div>
        </div>
      )}
    </div>
  )
}

// ── Shared avatar component ────────────────────────────────────────────────────
function CurrencyAvatar({ currency, size = 24 }: { currency?: Currency | null; size?: number }) {
  const [imgFailed, setImgFailed] = useState(false)
  const imgSrc = currency ? getCurrencyImage(currency) : null

  return (
    <span
      className="rounded-full flex items-center justify-center text-[10px] font-semibold shrink-0 text-white overflow-hidden"
      style={{ width: size, height: size, background: imgSrc && !imgFailed ? 'transparent' : '#1B323F' }}
    >
      {imgSrc && !imgFailed ? (
        <img
          src={imgSrc}
          alt={currency?.code ?? ''}
          className="w-full h-full object-cover"
          onError={() => setImgFailed(true)}
        />
      ) : (
        <span style={{ fontSize: size * 0.42 }}>{currency?.symbol ?? '?'}</span>
      )}
    </span>
  )
}
