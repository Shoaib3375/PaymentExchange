'use client'
import { useState, useEffect, useCallback, useRef, useMemo } from 'react'
import { toast } from 'sonner'
import {
  useRequestQuote,
  useAcceptQuote,
  useCreateOrder,
  useOrder,
  useCancelOrder,
  useNetworksForPair,
} from '@/lib/hooks'
import { useDebouncedValue } from '@/lib/hooks/useDebouncedValue'
import { NetworkApi } from '@/lib/api'
import { useQuery } from '@tanstack/react-query'
import type { Currency, Quote, Order, Network } from '@/lib/types'
import { getCurrencyImage } from '@/lib/utils'

// ── Types ─────────────────────────────────────────────────────────────────────
type WizardStep = 'select' | 'quote' | 'accept' | 'order' | 'deposit' | 'done'
interface Props {
  currencies: Currency[]
  /** Pre-select "You send" from a pair deep-link (`?sell=`). May include a network suffix, e.g. USDT-TRC20. */
  initialSell?: string | null
  /** Pre-select "You receive" from a pair deep-link (`?buy=`). */
  initialBuy?: string | null
}

function splitAsset(raw: string): { ticker: string; network: string } {
  const value = raw.trim()
  const i = value.indexOf('-')
  if (i > 0) return { ticker: value.slice(0, i), network: value.slice(i + 1) }
  return { ticker: value, network: '' }
}

function matchCurrency(currencies: Currency[], raw: string | null | undefined): Currency | null {
  if (!raw) return null
  const normalized = raw.trim().toUpperCase()
  // 1. Exact code match ("USDT-TRC20" → finds "USDT-TRC20")
  const exact = currencies.find(c => c.code.toUpperCase() === normalized)
  if (exact) return exact
  // 2. Ticker-only match ("BTC" → finds "BTC", "ETH" → finds "ETH-ERC20" etc.)
  const { ticker } = splitAsset(raw)
  const t = ticker.toUpperCase()
  return currencies.find(c => c.code.toUpperCase() === t)
    ?? currencies.find(c => c.code.toUpperCase().startsWith(t + '-'))
    ?? null
}

// ── Helpers ───────────────────────────────────────────────────────────────────
function CurrencyAvatar({ currency, size = 30 }: { currency: Currency; size?: number }) {
  const [failed, setFailed] = useState(false)
  const showImg = currency.image_path && !failed
  return (
    <span className="rounded-full flex items-center justify-center text-[11px] font-bold shrink-0 overflow-hidden"
      style={{ width: size, height: size, background: showImg ? 'transparent' : '#1B323F' }}>
      {showImg
        ? <img src={getCurrencyImage(currency) ?? ''} alt="" className="w-full h-full object-cover" onError={() => setFailed(true)} />
        : currency.symbol}
    </span>
  )
}

function CopyButton({ value, label = 'Copy' }: { value: string; label?: string }) {
  const [copied, setCopied] = useState(false)
  return (
    <button type="button" onClick={async () => { await navigator.clipboard.writeText(value); setCopied(true); toast.success(`${label} copied`); setTimeout(() => setCopied(false), 1800) }}
      className="shrink-0 w-8 h-8 rounded-md flex items-center justify-center text-paper/50 hover:text-gold hover:bg-ink2 transition-colors">
      {copied
        ? <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#1F7A5C" strokeWidth="2.5"><path d="M20 6L9 17l-5-5"/></svg>
        : <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 012-2h10"/></svg>}
    </button>
  )
}

function CopyBox({ label, value }: { label: string; value: string }) {
  return (
    <div className="space-y-1">
      <p className="text-xs text-paper/50 font-mono">{label}</p>
      <div className="bg-ink rounded-lg px-3 py-2.5 border border-paper/10 flex items-center gap-2">
        <p className="font-mono text-sm text-paper break-all flex-1">{value || '—'}</p>
        {value && <CopyButton value={value} label={label} />}
      </div>
    </div>
  )
}

function StepDots({ step }: { step: WizardStep }) {
  const steps: WizardStep[] = ['select', 'quote', 'accept', 'order', 'deposit']
  const labels = ['Select', 'Quote', 'Confirm', 'Order', 'Deposit']
  const idx = steps.indexOf(step)
  return (
    <div className="flex items-center gap-1 mb-2" aria-label={`Step ${idx + 1} of ${steps.length}`}>
      {steps.map((s, i) => {
        const done = i < idx; const active = i === idx
        return (
          <div key={s} className="flex items-center flex-1 last:flex-none">
            <div className="flex items-center gap-1.5">
              <span className={`w-7 h-7 rounded-full flex items-center justify-center text-xs font-bold shrink-0 transition-all ${done ? 'bg-emerald text-white' : active ? 'bg-gold text-ink' : 'bg-ink2 text-paper/30'}`}>
                {done ? <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3"><path d="M20 6L9 17l-5-5"/></svg> : i + 1}
              </span>
              <span className={`text-xs font-medium hidden sm:inline ${active ? 'text-paper' : 'text-paper/30'}`}>{labels[i]}</span>
            </div>
            {i < steps.length - 1 && <div className={`h-px flex-1 mx-2 ${done ? 'bg-emerald/40' : 'bg-paper/10'}`} />}
          </div>
        )
      })}
    </div>
  )
}

function CountdownBadge({ seconds, totalSeconds }: { seconds: number; totalSeconds: number }) {
  const [remaining, setRemaining] = useState(seconds)
  useEffect(() => { setRemaining(seconds) }, [seconds])
  useEffect(() => {
    if (remaining <= 0) return
    const t = setInterval(() => setRemaining(r => Math.max(0, r - 1)), 1000)
    return () => clearInterval(t)
  }, [remaining])
  const divisor = totalSeconds > 0 ? totalSeconds : 30
  const pct = Math.max(0, (remaining / divisor) * 100)
  return (
    <div className="flex items-center gap-2 text-xs">
      <div className="w-20 h-1.5 bg-ink2 rounded-full overflow-hidden">
        <div className={`h-full rounded-full transition-all ${remaining > 10 ? 'bg-emerald' : 'bg-gold'}`} style={{ width: `${pct}%` }} />
      </div>
      <span className={`font-mono font-bold ${remaining <= 5 ? 'text-brick' : 'text-paper/50'}`}>{remaining}s</span>
    </div>
  )
}

function OrderStatusBadge({ status }: { status: Order['status'] }) {
  const map: Record<string, { label: string; cls: string }> = {
    awaiting_deposit: { label: 'Awaiting deposit', cls: 'text-gold bg-gold/10 border-gold/20' },
    deposit_detected: { label: 'Deposit detected', cls: 'text-sky-400 bg-sky-400/10 border-sky-400/20' },
    deposit_confirmed: { label: 'Deposit confirmed', cls: 'text-sky-400 bg-sky-400/10 border-sky-400/20' },
    risk_review: { label: 'Under review', cls: 'text-gold bg-gold/10 border-gold/20' },
    provider_execution_pending: { label: 'Processing', cls: 'text-sky-400 bg-sky-400/10 border-sky-400/20' },
    provider_executed: { label: 'Executing', cls: 'text-sky-400 bg-sky-400/10 border-sky-400/20' },
    settlement_pending: { label: 'Sending funds', cls: 'text-purple-400 bg-purple-400/10 border-purple-400/20' },
    payout_pending: { label: 'Verifying payout', cls: 'text-purple-400 bg-purple-400/10 border-purple-400/20' },
    payout_verified: { label: 'Payout confirmed', cls: 'text-emerald bg-emerald/10 border-emerald/20' },
    completed: { label: 'Completed', cls: 'text-emerald bg-emerald/10 border-emerald/20' },
    failed: { label: 'Failed', cls: 'text-brick bg-brick/10 border-brick/20' },
    cancelled: { label: 'Cancelled', cls: 'text-paper/40 bg-paper/5 border-paper/10' },
    refund_pending: { label: 'Refund pending', cls: 'text-gold bg-gold/10 border-gold/20' },
    refunded: { label: 'Refunded', cls: 'text-emerald bg-emerald/10 border-emerald/20' },
    provider_hold: { label: 'Temporarily held', cls: 'text-gold bg-gold/10 border-gold/20' },
    amount_mismatch: { label: 'Payment amount issue', cls: 'text-brick bg-brick/10 border-brick/20' },
    reconciliation_required: { label: 'Under review', cls: 'text-gold bg-gold/10 border-gold/20' },
  }
  const { label, cls } = map[status] ?? { label: status, cls: 'text-paper/50 bg-paper/5 border-paper/10' }
  return <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full border text-[11px] font-mono ${cls}`}>{label}</span>
}

function Row({ label, value, mono = false, highlight = false }: { label: string; value: string; mono?: boolean; highlight?: boolean }) {
  return (
    <div className="flex items-center justify-between py-2 border-b border-paper/5 last:border-0">
      <span className="text-xs text-paper/50">{label}</span>
      <span className={`text-sm font-medium ${mono ? 'font-mono' : ''} ${highlight ? 'text-emerald' : 'text-paper'}`}>{value}</span>
    </div>
  )
}

// ── Rate formatter ────────────────────────────────────────────────────────────
// Shows enough significant figures without unnecessary trailing zeros.
// e.g. 763.01 → "763.01"   0.00001234 → "0.00001234"   1.000000 → "1"
function formatRate(rateStr: string): string {
  const n = parseFloat(rateStr)
  if (!isFinite(n) || n === 0) return '0'
  // For large rates (≥ 1), show up to 6 significant digits
  if (n >= 1) {
    const s = n.toPrecision(6)
    // Strip trailing zeros after decimal point
    return s.includes('.') ? s.replace(/\.?0+$/, '') : s
  }
  // For small rates (< 1), show up to 8 decimal places, strip trailing zeros
  return n.toFixed(8).replace(/\.?0+$/, '')
}

// ── Block Explorer Link ───────────────────────────────────────────────────────
function explorerUrl(txid: string, network?: string | null): string | null {
  if (!txid) return null
  const n = (network ?? '').toUpperCase()
  if (n.includes('TRC') || n === 'TRX')  return `https://tronscan.org/#/transaction/${txid}`
  if (n.includes('BEP') || n === 'BSC')  return `https://bscscan.com/tx/${txid}`
  if (n.includes('SOL'))                 return `https://solscan.io/tx/${txid}`
  if (n.includes('MATIC') || n === 'POLYGON') return `https://polygonscan.com/tx/${txid}`
  if (n.includes('ARB') || n === 'ARBITRUM')  return `https://arbiscan.io/tx/${txid}`
  if (n.includes('OP') || n === 'OPTIMISM')   return `https://optimistic.etherscan.io/tx/${txid}`
  if (n === 'BTC')                        return `https://mempool.space/tx/${txid}`
  if (n === 'XRP')                        return `https://xrpscan.com/tx/${txid}`
  if (n === 'LTC')                        return `https://litecoinspace.org/tx/${txid}`
  // Default to Etherscan for ERC20 / ETH / unknown
  return `https://etherscan.io/tx/${txid}`
}

function TxLink({ txid, network, label }: { txid: string; network?: string | null; label: string }) {
  const url = explorerUrl(txid, network)
  return (
    <div className="flex items-center justify-between py-2 border-b border-paper/5 last:border-0">
      <span className="text-xs text-paper/50">{label}</span>
      <div className="flex items-center gap-1.5">
        <span className="font-mono text-xs text-paper">{txid.slice(0, 14)}…</span>
        {url && (
          <a href={url} target="_blank" rel="noopener noreferrer"
            className="text-gold/70 hover:text-gold transition-colors shrink-0" title="View on block explorer">
            <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
              <path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/>
              <polyline points="15 3 21 3 21 9"/>
              <line x1="10" y1="14" x2="21" y2="3"/>
            </svg>
          </a>
        )}
        <CopyButton value={txid} label={label} />
      </div>
    </div>
  )
}

// ── Network helpers (shared with CurrencyPicker) ─────────────────────────────
const KNOWN_NETWORKS_QW = [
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
  { key: 'XRP',       label: 'XRP' },
  { key: 'DOGE',      label: 'Dogecoin' },
  { key: 'LTC',       label: 'Litecoin' },
] as const

function extractNetworkQW(instruction: string | null | undefined): string | null {
  if (!instruction) return null
  const m = instruction.match(/\(([^)]+)\)$/)
  return m ? m[1].toUpperCase() : null
}

const TYPE_TABS_QW = [
  { key: 'all',        label: 'All' },
  { key: 'crypto',     label: 'Crypto' },
  { key: 'stablecoin', label: 'Stable' },
  { key: 'fiat',       label: 'Fiat' },
] as const

// ── Currency Panel — with scroll-to-load (batch 30, more on scroll) ──────────
function CurrencyPanel({ title, currencies, selected, onSelect, excluded }: {
  title: string; currencies: Currency[]; selected: string | null
  onSelect: (code: string) => void; excluded: string | null
}) {
  const BATCH = 30
  const [search, setSearch]       = useState('')
  const [typeFilter, setTypeFilter] = useState<string>('all')
  const [network, setNetwork]     = useState<string>('all')
  const [visibleCount, setVisibleCount] = useState(BATCH)
  const listRef    = useRef<HTMLDivElement>(null)
  const sentinelRef = useRef<HTMLDivElement>(null)
  const netScrollRef = useRef<HTMLDivElement>(null)

  // Networks actually present in this panel's currency list
  const availableNetworks = useMemo(() => {
    const seen = new Set<string>()
    currencies.forEach(c => {
      const n = extractNetworkQW((c as any).instruction)
      if (n) seen.add(n)
    })
    return KNOWN_NETWORKS_QW.filter(n => n.key === 'all' || seen.has(n.key))
  }, [currencies])

  // Filter + sort: selected floats to top, excluded hidden
  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase()
    const base = currencies.filter(c => {
      if (c.status !== 'active') return false
      if (c.code === excluded) return false
      if (typeFilter !== 'all' && c.type !== typeFilter) return false
      if (network !== 'all') {
        const n = extractNetworkQW((c as any).instruction)
        if (n !== network) return false
      }
      if (q && !c.code.toLowerCase().includes(q) && !c.name.toLowerCase().includes(q)) return false
      return true
    })

    // Rank by relevance when searching
    const ranked = q
      ? [...base].sort((a, b) => {
          const ac = a.code.toLowerCase(), bc = b.code.toLowerCase()
          const an = a.name.toLowerCase(), bn = b.name.toLowerCase()
          const score = (code: string, name: string) => {
            if (code === q)            return 0   // exact code match
            if (code.startsWith(q))    return 1   // code prefix
            if (name.startsWith(q))    return 2   // name prefix
            if (code.includes(q))      return 3   // code contains
            return 4                               // name contains
          }
          return score(ac, an) - score(bc, bn)
        })
      : base

    // Float selected to top
    if (!selected) return ranked
    return [...ranked.filter(c => c.code === selected), ...ranked.filter(c => c.code !== selected)]
  }, [currencies, excluded, search, selected, typeFilter, network])

  // Reset batch when filters change
  useEffect(() => { setVisibleCount(BATCH) }, [search, typeFilter, network])

  // Scroll selected into view on mount / selection change
  useEffect(() => {
    const el = listRef.current?.querySelector('[data-selected="true"]')
    el?.scrollIntoView({ block: 'nearest' })
  }, [selected])

  // IntersectionObserver — load next batch when sentinel scrolls into view
  useEffect(() => {
    if (visibleCount >= filtered.length) return
    const sentinel = sentinelRef.current
    if (!sentinel) return
    const observer = new IntersectionObserver(
      ([entry]) => { if (entry.isIntersecting) setVisibleCount(v => Math.min(v + BATCH, filtered.length)) },
      { root: listRef.current, rootMargin: '120px' }
    )
    observer.observe(sentinel)
    return () => observer.disconnect()
  }, [visibleCount, filtered.length])

  const visible = filtered.slice(0, visibleCount)

  const scrollNets = (dir: 'l' | 'r') => {
    netScrollRef.current?.scrollBy({ left: dir === 'r' ? 120 : -120, behavior: 'smooth' })
  }

  return (
    <div className="flex-1 min-w-0 bg-ink2 rounded-xl p-4 space-y-3">
      <p className="text-xs font-mono text-paper/50 uppercase tracking-widest">{title}</p>

      {/* Search */}
      <input type="search" placeholder="Search currency…" value={search}
        onChange={e => setSearch(e.target.value)}
        className="w-full bg-ink rounded-lg px-3 py-2.5 text-sm text-paper placeholder-paper/30 border border-paper/10 focus:outline-none focus:border-gold/50 transition-colors" />

      {/* Type tabs */}
      <div className="flex gap-1.5">
        {TYPE_TABS_QW.map(t => (
          <button key={t.key} type="button" onClick={() => { setTypeFilter(t.key); setNetwork('all') }}
            className={`px-2.5 py-1 rounded-full text-[11px] font-semibold border transition-colors ${
              typeFilter === t.key
                ? 'bg-gold text-ink border-gold'
                : 'bg-transparent text-paper/45 border-paper/12 hover:border-paper/28 hover:text-paper/70'
            }`}>
            {t.label}
          </button>
        ))}
      </div>

      {/* Network chips — hidden for fiat */}
      {typeFilter !== 'fiat' && availableNetworks.length > 1 && (
        <div className="flex items-center gap-1">
          <button type="button" onClick={() => scrollNets('l')}
            className="shrink-0 w-5 h-5 rounded-full bg-ink/60 flex items-center justify-center text-paper/40 hover:text-paper/80 transition-colors">
            <svg width="8" height="8" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3"><path d="M15 18l-6-6 6-6"/></svg>
          </button>
          <div ref={netScrollRef}
            className="flex gap-1.5 overflow-x-auto flex-1"
            style={{ scrollbarWidth: 'none', msOverflowStyle: 'none' }}>
            {availableNetworks.map(n => (
              <button key={n.key} type="button" onClick={() => setNetwork(n.key)}
                className={`shrink-0 px-2 py-0.5 rounded-full text-[10px] font-semibold border transition-colors whitespace-nowrap ${
                  network === n.key
                    ? 'bg-ink text-emerald border-emerald/50'
                    : 'bg-transparent text-paper/35 border-paper/10 hover:border-paper/25 hover:text-paper/65'
                }`}>
                {n.label}
              </button>
            ))}
          </div>
          <button type="button" onClick={() => scrollNets('r')}
            className="shrink-0 w-5 h-5 rounded-full bg-ink/60 flex items-center justify-center text-paper/40 hover:text-paper/80 transition-colors">
            <svg width="8" height="8" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3"><path d="M9 18l6-6-6-6"/></svg>
          </button>
        </div>
      )}

      {/* Count */}
      <p className="text-[10px] text-paper/25 font-mono -mt-1">
        {filtered.length} {filtered.length === 1 ? 'coin' : 'coins'}
      </p>

      <div ref={listRef} className="h-64 overflow-y-auto space-y-0.5 pr-1 scrollbar-thin">
        {filtered.length === 0 && (
          <p className="text-xs text-paper/30 text-center py-8">No currencies found</p>
        )}
        {visible.map(c => {
          const net = extractNetworkQW((c as any).instruction)
          return (
          <button key={c.code} type="button" onClick={() => onSelect(c.code)}
            data-selected={selected === c.code ? 'true' : undefined}
            className={`w-full flex items-center gap-3 px-3 py-2.5 rounded-lg transition-colors text-left ${
              selected === c.code
                ? 'bg-gold/10 border border-gold/30 text-paper'
                : 'hover:bg-ink border border-transparent text-paper/70 hover:text-paper'
            }`}>
            <CurrencyAvatar currency={c} size={26} />
            <div className="flex-1 min-w-0">
              <p className="text-sm font-mono font-semibold leading-tight">{c.code}</p>
              <p className="text-[11px] text-paper/40 truncate leading-tight">
                {c.name}
                {net && net !== c.code && <span className="ml-1 text-paper/25">· {net}</span>}
              </p>
            </div>
            {selected === c.code && (
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#FFB84D" strokeWidth="3">
                <path d="M20 6L9 17l-5-5"/>
              </svg>
            )}
          </button>
          )
        })}
        {/* Sentinel — triggers next batch load */}
        {visibleCount < filtered.length && (
          <div ref={sentinelRef} className="flex items-center justify-center py-3">
            <span className="text-[10px] text-paper/20 font-mono">
              {filtered.length - visibleCount} more…
            </span>
          </div>
        )}
      </div>
    </div>
  )
}

// ── Network Selector ──────────────────────────────────────────────────────────
function NetworkSelect({ label, networks, value, onChange }: {
  label: string; networks: Network[]; value: string; onChange: (v: string) => void
}) {
  if (networks.length === 0) return null
  return (
    <div className="space-y-2">
      <label className="text-xs font-mono text-paper/50">{label}</label>
      <div className="flex flex-wrap gap-2">
        {networks.map(n => (
          <button key={n.identifier} type="button" onClick={() => onChange(n.identifier)}
            className={`text-xs font-mono px-3 py-1.5 rounded-lg border transition-all ${
              value === n.identifier ? 'bg-gold text-ink border-gold' : 'bg-ink2 text-paper/60 border-paper/10 hover:border-paper/30'
            }`}>
            {n.identifier}
          </button>
        ))}
      </div>
    </div>
  )
}

// ── Provider Badge ────────────────────────────────────────────────────────────
const PROVIDER_META: Record<string, { label: string; color: string }> = {
  changenow:   { label: 'ChangeNOW',   color: '#3B82F6' },
  changelly:   { label: 'Changelly',   color: '#F59E0B' },
  simpleswap:  { label: 'SimpleSwap',  color: '#10B981' },
  fixedfloat:  { label: 'FixedFloat',  color: '#A855F7' },
  sandbox:     { label: 'Sandbox',     color: '#6B7280' },
}

function ProviderBadge({ identifier }: { identifier: string | null | undefined }) {
  if (!identifier) return null
  const meta = PROVIDER_META[identifier] ?? { label: identifier, color: '#6B7280' }
  return (
    <span
      className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full border text-[11px] font-mono font-semibold"
      style={{ color: meta.color, borderColor: meta.color + '40', background: meta.color + '12' }}
      title={`Liquidity via ${meta.label}`}
    >
      <span className="w-1.5 h-1.5 rounded-full" style={{ background: meta.color }} />
      via {meta.label}
    </span>
  )
}

// ── Compare Providers ─────────────────────────────────────────────────────────
type ProviderSnapshot = Record<string, { buy_amount: string; provider_fee: string; network_cost: string; rate: string }>

function CompareProviders({ snapshot, selected, buyAsset }: {
  snapshot: ProviderSnapshot
  selected: string | null
  buyAsset: string
}) {
  const [open, setOpen] = useState(false)

  const rows = Object.entries(snapshot).sort(([, a], [, b]) =>
    parseFloat(b.buy_amount) - parseFloat(a.buy_amount)
  )

  return (
    <div className="bg-ink2 rounded-xl overflow-hidden">
      <button
        type="button"
        onClick={() => setOpen(o => !o)}
        className="w-full flex items-center justify-between px-4 py-3 text-left hover:bg-ink transition-colors"
      >
        <span className="text-xs font-mono text-paper/50">
          Compare all {rows.length} provider quotes
        </span>
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"
          className={`text-paper/30 transition-transform ${open ? 'rotate-180' : ''}`}>
          <path d="M6 9l6 6 6-6"/>
        </svg>
      </button>

      {open && (
        <div className="border-t border-paper/5 divide-y divide-paper/5">
          {rows.map(([identifier, q]) => {
            const meta = PROVIDER_META[identifier] ?? { label: identifier, color: '#6B7280' }
            const isWinner = identifier === selected
            return (
              <div key={identifier}
                className={`px-4 py-3 flex items-center justify-between gap-3 ${isWinner ? 'bg-gold/5' : ''}`}>
                <div className="flex items-center gap-2 min-w-0">
                  <span className="w-2 h-2 rounded-full shrink-0" style={{ background: meta.color }} />
                  <span className="text-xs font-mono text-paper/70">{meta.label}</span>
                  {isWinner && (
                    <span className="text-[9px] font-mono bg-gold/20 text-gold px-1.5 py-0.5 rounded-full shrink-0">
                      Best ★
                    </span>
                  )}
                </div>
                <div className="text-right shrink-0">
                  <p className={`text-sm font-mono font-semibold ${isWinner ? 'text-emerald' : 'text-paper/60'}`}>
                    {parseFloat(q.buy_amount).toFixed(8).replace(/\.?0+$/, '')} {buyAsset}
                  </p>
                  <p className="text-[10px] text-paper/30 font-mono">
                    fee {parseFloat(q.provider_fee).toFixed(6).replace(/\.?0+$/, '')}
                  </p>
                </div>
              </div>
            )
          })}
          <p className="px-4 py-2 text-[10px] text-paper/20 font-mono">
            Amounts shown before platform fee deduction. Best rate selected automatically.
          </p>
        </div>
      )}
    </div>
  )
}

// ── Main Wizard ───────────────────────────────────────────────────────────────
export default function QuoteExchangeWizard({ currencies, initialSell, initialBuy }: Props) {
  const liveCurrencies = currencies.filter(c => (c as any).source === 'live')

  const [step, setStep]               = useState<WizardStep>('select')
  const [sellCode, setSellCode]        = useState<string | null>(() => matchCurrency(liveCurrencies, initialSell)?.code ?? null)
  const [buyCode, setBuyCode]          = useState<string | null>(() => {
    const buy = matchCurrency(liveCurrencies, initialBuy)?.code ?? null
    const sell = matchCurrency(liveCurrencies, initialSell)?.code ?? null
    return buy && buy !== sell ? buy : null
  })
  const [amount, setAmount]            = useState('')
  // Network state: only pre-populate from URL if the currency code does NOT already
  // embed the network. E.g. sell=ETH-ERC20 → ETH-ERC20 is the full code, network=''.
  // sell=ETH → ETH is just the ticker, network from URL hint is used.
  // This prevents sending sell_network=ERC20 with sell_asset=ETH-ERC20, which the
  // backend rejects as "Deposits not supported" (the network is already in the code).
  const [sellNetwork, setSellNetwork]  = useState('')
  const [buyNetwork, setBuyNetwork]    = useState('')
  const [quote, setQuote]              = useState<Quote | null>(null)
  const [order, setOrderState]         = useState<Order | null>(null)
  const [destination, setDestination]  = useState('')
  const [destinationMemo, setDestinationMemo] = useState('')

  const sellCurr = liveCurrencies.find(c => c.code === sellCode)
  const buyCurr  = liveCurrencies.find(c => c.code === buyCode)

  const { data: pairNetworks } = useNetworksForPair(sellCode, buyCode)
  const sellNetworkOptions: Network[] = pairNetworks?.sell_networks ?? []
  const buyNetworkOptions: Network[]  = pairNetworks?.buy_networks  ?? []

  const appliedPair = useRef(false)
  useEffect(() => {
    if (appliedPair.current || liveCurrencies.length === 0) return
    if (!initialSell && !initialBuy) { appliedPair.current = true; return }

    // Match the full code first (e.g. "ETH-ERC20" → exact), then fallback to ticker
    const sell = matchCurrency(liveCurrencies, initialSell)
    const buy  = matchCurrency(liveCurrencies, initialBuy)

    if (sell) setSellCode(sell.code)
    if (buy && buy.code !== sell?.code) setBuyCode(buy.code)

    appliedPair.current = true
  }, [liveCurrencies]) // eslint-disable-line react-hooks/exhaustive-deps

  // ── Network auto-selection ────────────────────────────────────────────────
  // When pairNetworks arrives, pick the best default network.
  // Priority: (1) URL hint, (2) currently selected if still valid, (3) first option.
  // Never force a network that isn't in the available list — that causes
  // "Deposits not supported" errors from the backend.
  const appliedSellNetwork = useRef(false)
  const appliedBuyNetwork  = useRef(false)

  useEffect(() => {
    if (sellNetworkOptions.length === 0) return

    // If the currently selected network is still valid, keep it
    if (sellNetwork && sellNetworkOptions.some(n => n.identifier === sellNetwork)) return

    // Try the URL-supplied network hint (only on first apply)
    if (!appliedSellNetwork.current) {
      appliedSellNetwork.current = true
      const pref = initialSell ? splitAsset(initialSell).network : ''
      if (pref) {
        const match = sellNetworkOptions.find(
          n => n.identifier.toUpperCase() === pref.toUpperCase()
        )
        if (match) { setSellNetwork(match.identifier); return }
      }
    }

    // Fall back to first available network
    setSellNetwork(sellNetworkOptions[0].identifier)
  }, [sellNetworkOptions])   // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    if (buyNetworkOptions.length === 0) return

    if (buyNetwork && buyNetworkOptions.some(n => n.identifier === buyNetwork)) return

    if (!appliedBuyNetwork.current) {
      appliedBuyNetwork.current = true
      const pref = initialBuy ? splitAsset(initialBuy).network : ''
      if (pref) {
        const match = buyNetworkOptions.find(
          n => n.identifier.toUpperCase() === pref.toUpperCase()
        )
        if (match) { setBuyNetwork(match.identifier); return }
      }
    }

    setBuyNetwork(buyNetworkOptions[0].identifier)
  }, [buyNetworkOptions])   // eslint-disable-line react-hooks/exhaustive-deps

  const requestQuote = useRequestQuote()
  const acceptQuote  = useAcceptQuote()
  const createOrder  = useCreateOrder()
  const cancelOrder  = useCancelOrder()

  // Fetch real minimum amount from ChangeNOW for the selected pair
  const { data: minAmountData } = useQuery({
    queryKey: ['min-amount', sellCode, buyCode, sellNetwork, buyNetwork],
    queryFn: () => NetworkApi.minAmount(sellCode!, buyCode!, sellNetwork || undefined, buyNetwork || undefined)
      .then(r => r.data),
    enabled: !!sellCode && !!buyCode,
    staleTime: 5 * 60_000,
  })
  const minAmount: string | null = minAmountData?.min_amount ?? null

  const debouncedAmount = useDebouncedValue(amount, 400)

  const isBelowMin =
    minAmount !== null &&
    !!amount &&
    parseFloat(amount) > 0 &&
    parseFloat(amount) < parseFloat(minAmount)

  const canEstimate =
    !!sellCode &&
    !!buyCode &&
    !!debouncedAmount &&
    parseFloat(debouncedAmount) > 0 &&
    !isBelowMin

  const {
    data: estimateData,
    isFetching: estimateLoading,
  } = useQuery({
    queryKey: ['exchange-estimate', sellCode, buyCode, debouncedAmount, sellNetwork, buyNetwork],
    queryFn: () =>
      NetworkApi.estimate(
        sellCode!,
        buyCode!,
        debouncedAmount,
        sellNetwork || undefined,
        buyNetwork || undefined
      ).then(r => r.data),
    enabled: canEstimate,
    staleTime: 30_000,
  })

  const { data: liveOrder } = useOrder(order?.order_id ?? null)
  useEffect(() => { if (liveOrder) setOrderState(liveOrder) }, [liveOrder])

  const swap = useCallback(() => {
    const tmp = sellCode; setSellCode(buyCode); setBuyCode(tmp)
    setSellNetwork(''); setBuyNetwork(''); setAmount('')
  }, [sellCode, buyCode])

  const isTerminal = order && ['completed','refunded','cancelled'].includes(order.status)
  // M11/M12: payout_verified and done transitions
  useEffect(() => { if (isTerminal && step === 'deposit') setStep('done') }, [isTerminal, step])
  // Also move to done when payout is verified and we're still on deposit
  useEffect(() => {
    if (order?.status === 'payout_verified' && step === 'deposit') setStep('done')
  }, [order?.status, step])

  const handleRequestQuote = async () => {
    if (!sellCode || !buyCode || !amount || parseFloat(amount) <= 0) { toast.error('Select currencies and enter an amount'); return }

    // Only send sell_network / buy_network when explicitly available from pairNetworks.
    // Never send a network that's embedded in the currency code (e.g. ETH-ERC20 → no separate ERC20).
    const confirmedSellNetwork = sellNetworkOptions.length > 0 && sellNetwork &&
      sellNetworkOptions.some(n => n.identifier === sellNetwork) ? sellNetwork : undefined
    const confirmedBuyNetwork  = buyNetworkOptions.length > 0 && buyNetwork &&
      buyNetworkOptions.some(n => n.identifier === buyNetwork)   ? buyNetwork  : undefined

    const result = await requestQuote.mutateAsync({
      sell_asset:   sellCode,
      buy_asset:    buyCode,
      sell_amount:  amount,
      sell_network: confirmedSellNetwork,
      buy_network:  confirmedBuyNetwork,
    })
    setQuote(result); setStep('quote')
  }
  const handleAccept = async () => {
    if (!quote) return
    const accepted = await acceptQuote.mutateAsync(quote.quote_id)
    setQuote(accepted); setStep('accept')
  }
  const handleCreateOrder = async () => {
    if (!quote || !destination.trim()) { toast.error('Enter your destination wallet address'); return }
    const newOrder = await createOrder.mutateAsync({ quote_id: quote.quote_id, destination_address: destination.trim(), destination_memo: destinationMemo.trim() || undefined, idempotency_key: `order-${quote.quote_id}` })
    setOrderState(newOrder); setStep('deposit')
  }
  const handleCancel = async () => {
    if (!order) return
    await cancelOrder.mutateAsync({ orderId: order.order_id, reason: 'Cancelled by customer' })
    setOrderState(prev => prev ? { ...prev, status: 'cancelled' } : null); setStep('done')
  }
  const reset = () => {
    setStep('select'); setSellCode(null); setBuyCode(null); setAmount('')
    setSellNetwork(''); setBuyNetwork(''); setQuote(null); setOrderState(null)
    setDestination(''); setDestinationMemo('')
  }

  return (
    <div className="w-full space-y-5">
      {/* Step progress */}
      {step !== 'done' && <StepDots step={step} />}

      {/* ── SELECT ────────────────────────────────────────────────────── */}
      {step === 'select' && (
        <div className="space-y-5">
          {/* Header */}
          <div className="flex items-center gap-2">
            <h2 className="font-semibold text-paper">Select assets &amp; amount</h2>
            <span className="inline-flex items-center gap-1 bg-gold/10 border border-gold/20 text-gold px-2 py-0.5 rounded-full text-[10px] font-mono">
              <span className="w-1.5 h-1.5 rounded-full bg-gold animate-pulse" />System: live
            </span>
          </div>

          {/* Two currency panels side-by-side on sm+, stacked on mobile */}
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <CurrencyPanel title="You send" currencies={liveCurrencies} selected={sellCode} onSelect={setSellCode} excluded={buyCode} />
            <CurrencyPanel title="You receive" currencies={liveCurrencies} selected={buyCode} onSelect={setBuyCode} excluded={sellCode} />
          </div>

          {/* Swap + Network row */}
          <div className="flex items-center gap-3">
            <button type="button" onClick={swap} disabled={!sellCode || !buyCode} aria-label="Swap"
              className="flex items-center gap-2 px-3 py-2 rounded-lg bg-ink2 border border-paper/10 text-paper/60 hover:text-gold hover:border-gold/30 transition-colors disabled:opacity-30 text-sm font-medium">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M7 16V4m0 0L3 8m4-4l4 4M17 8v12m0 0l4-4m-4 4l-4-4"/></svg>
              Swap
            </button>
            {sellCode && buyCode && (
              <div className="flex-1 grid grid-cols-2 gap-3">
                <NetworkSelect label="Send network" networks={sellNetworkOptions} value={sellNetwork} onChange={setSellNetwork} />
                <NetworkSelect label="Receive network" networks={buyNetworkOptions} value={buyNetwork} onChange={setBuyNetwork} />
              </div>
            )}
          </div>

          {/* Amount input & Estimated receive — responsive 2-column layout */}
          {sellCode && buyCode && (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
              {/* Left: Amount to send */}
              <div className="bg-ink2 rounded-xl p-5 space-y-3 flex flex-col justify-between">
                <div>
                  <div className="flex items-center justify-between mb-2">
                    <label className="text-sm font-semibold text-paper">Amount to send</label>
                    {sellNetwork && (
                      <span className="text-[10px] font-mono text-paper/40 uppercase tracking-wider">{sellNetwork}</span>
                    )}
                  </div>
                  <div className="relative">
                    <input
                      type="number"
                      inputMode="decimal"
                      min="0"
                      step="any"
                      placeholder="0.00"
                      value={amount}
                      onChange={e => setAmount(e.target.value)}
                      className="w-full bg-ink rounded-xl px-4 py-3.5 text-xl font-mono font-bold text-paper placeholder-paper/20 border border-paper/10 focus:outline-none focus:border-gold/50 transition-colors pr-24"
                    />
                    <div className="absolute right-3 top-1/2 -translate-y-1/2 flex items-center gap-1.5 bg-ink2/80 px-2 py-1 rounded-lg border border-paper/5">
                      {sellCurr && <CurrencyAvatar currency={sellCurr} size={20} />}
                      <span className="text-xs font-mono font-bold text-paper/70">{sellCode}</span>
                    </div>
                  </div>
                </div>

                {/* Min amount info & warnings */}
                <div className="flex items-center justify-between text-xs text-paper/30 font-mono pt-1">
                  {minAmount !== null ? (
                    <span>
                      Min <button type="button" onClick={() => setAmount(minAmount)}
                        className="text-gold hover:underline font-semibold">{minAmount}</button> {sellCode}
                      {minAmountData?.source === 'changenow' && <span className="ml-1 text-paper/20">· via ChangeNOW</span>}
                    </span>
                  ) : (
                    sellCurr && <span>Min {sellCurr.min_sell} · Max {sellCurr.max_sell} {sellCode}</span>
                  )}
                  {isBelowMin && (
                    <span className="text-brick font-semibold">↑ Below min</span>
                  )}
                </div>
              </div>

              {/* Right: You receive (estimated) */}
              <div className="bg-ink2 rounded-xl p-5 space-y-3 flex flex-col justify-between">
                <div>
                  <div className="flex items-center justify-between mb-2">
                    <label className="text-sm font-semibold text-paper">You receive (estimated)</label>
                    {buyNetwork && (
                      <span className="text-[10px] font-mono text-paper/40 uppercase tracking-wider">{buyNetwork}</span>
                    )}
                  </div>
                  <div className="relative">
                    <div className="w-full bg-ink rounded-xl px-4 py-3.5 text-xl font-mono font-bold border border-paper/10 flex items-center pr-24 overflow-hidden min-h-[58px]">
                      {isBelowMin ? (
                        <span className="text-paper/20 text-base font-normal font-sans">Enter min amount</span>
                      ) : (estimateLoading || (amount && debouncedAmount !== amount)) ? (
                        <span className="text-paper/40 text-sm font-sans font-normal flex items-center gap-2">
                          <svg className="animate-spin h-4 w-4 text-gold" viewBox="0 0 24 24" fill="none">
                            <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
                            <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                          </svg>
                          Estimating…
                        </span>
                      ) : estimateData?.estimated_amount ? (
                        <span className="text-emerald truncate" title={estimateData.estimated_amount}>
                          {estimateData.estimated_amount}
                        </span>
                      ) : (
                        <span className="text-paper/20">0.00</span>
                      )}
                    </div>
                    <div className="absolute right-3 top-1/2 -translate-y-1/2 flex items-center gap-1.5 bg-ink2/80 px-2 py-1 rounded-lg border border-paper/5">
                      {buyCurr && <CurrencyAvatar currency={buyCurr} size={20} />}
                      <span className="text-xs font-mono font-bold text-paper/70">{buyCode}</span>
                    </div>
                  </div>
                </div>

                {/* Live rate & provider info */}
                <div className="flex items-center justify-between text-xs text-paper/40 font-mono pt-1">
                  {estimateData?.rate ? (
                    <span className="truncate">
                      1 {sellCode} ≈ {formatRate(estimateData.rate)} {buyCode}
                    </span>
                  ) : (
                    <span>Live market rate</span>
                  )}
                  {estimateData?.provider && (
                    <span className="text-[10px] text-paper/30 shrink-0">via {estimateData.provider}</span>
                  )}
                </div>
              </div>
            </div>
          )}

          <button type="button" onClick={handleRequestQuote}
            disabled={!sellCode || !buyCode || !amount || requestQuote.isPending ||
              (minAmount !== null && !!amount && parseFloat(amount) > 0 && parseFloat(amount) < parseFloat(minAmount))
            }
            className="w-full py-4 rounded-xl bg-gold text-ink font-bold text-base transition-opacity hover:opacity-90 disabled:opacity-40">
            {requestQuote.isPending ? 'Getting live quote…' : 'Get live quote →'}
          </button>
        </div>
      )}

      {/* ── QUOTE ─────────────────────────────────────────────────────── */}
      {step === 'quote' && quote && (
        <div className="space-y-4">
          <div className="flex items-center justify-between">
            <div className="flex items-center gap-2">
              <h2 className="font-semibold text-paper">Live quote</h2>
              <ProviderBadge identifier={quote.selected_provider_identifier} />
            </div>
            <CountdownBadge seconds={quote.seconds_until_expiry} totalSeconds={quote.seconds_until_expiry} />
          </div>

          {/* Quote card */}
          <div className="bg-ink2 rounded-xl p-5">
            <div className="flex items-center justify-between mb-5">
              <div className="flex items-center gap-3">
                {sellCurr && <CurrencyAvatar currency={sellCurr} size={40} />}
                <div>
                  <p className="text-xl font-mono font-bold text-paper">{quote.sell_amount}</p>
                  <p className="text-sm text-paper/40">{quote.sell_asset}{quote.sell_network && ` · ${quote.sell_network}`}</p>
                </div>
              </div>
              <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" className="text-paper/30"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
              <div className="flex items-center gap-3 text-right">
                <div>
                  <p className="text-xl font-mono font-bold text-emerald">{quote.receive_amount}</p>
                  <p className="text-sm text-paper/40">{quote.buy_asset}{quote.buy_network && ` · ${quote.buy_network}`}</p>
                </div>
                {buyCurr && <CurrencyAvatar currency={buyCurr} size={40} />}
              </div>
            </div>
            <div className="border-t border-paper/5 pt-3 space-y-0">
              <Row label="Rate" value={`1 ${quote.sell_asset} = ${formatRate(quote.rate)} ${quote.buy_asset}`} mono />
              <div className="flex items-center justify-between py-2 border-b border-paper/5">
                <span className="flex items-center gap-1.5 text-xs text-paper/50">
                  Platform fee
                  <span className="relative group cursor-default">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-paper/30 hover:text-paper/60 transition-colors">
                      <circle cx="12" cy="12" r="10"/><path d="M12 8v4m0 4h.01"/>
                    </svg>
                    <span className="absolute bottom-full left-1/2 -translate-x-1/2 mb-1.5 w-52 bg-ink border border-paper/10 text-paper/70 text-[10px] leading-relaxed rounded-lg px-3 py-2 pointer-events-none opacity-0 group-hover:opacity-100 transition-opacity z-10 text-left shadow-lg">
                      0.5% of the received amount, deducted from your {quote.buy_asset} output. The &quot;You receive&quot; amount already reflects this.
                    </span>
                  </span>
                </span>
                {parseFloat(quote.platform_fee ?? '0') > 0
                  ? <span className="text-sm text-paper/70 font-mono">− {quote.platform_fee} {quote.buy_asset}</span>
                  : <span className="text-sm text-paper/40 font-mono">0.00000000 {quote.buy_asset}</span>
                }
              </div>
              {parseFloat(quote.network_cost) > 0 && <Row label="Network cost" value={`${quote.network_cost} ${quote.sell_asset}`} mono />}
              <Row label="You receive" value={`${quote.receive_amount} ${quote.buy_asset}`} mono highlight />
            </div>
          </div>

          <p className="text-xs text-paper/30 text-center">Rate locks for 30s after you accept. No re-pricing after acceptance.</p>

          {/* Compare Providers — collapsible */}
          {quote.provider_quotes_snapshot && Object.keys(quote.provider_quotes_snapshot).length > 1 && (
            <CompareProviders
              snapshot={quote.provider_quotes_snapshot}
              selected={quote.selected_provider_identifier}
              buyAsset={quote.buy_asset}
            />
          )}

          <div className="flex gap-3">
            <button type="button" onClick={() => setStep('select')} className="flex-1 py-3.5 rounded-xl bg-ink2 text-paper/70 font-medium hover:text-paper transition-colors">← Back</button>
            <button type="button" onClick={handleAccept} disabled={acceptQuote.isPending || quote.seconds_until_expiry <= 0}
              className="flex-[2] py-3.5 rounded-xl bg-gold text-ink font-bold text-base transition-opacity hover:opacity-90 disabled:opacity-40">
              {acceptQuote.isPending ? 'Accepting…' : quote.seconds_until_expiry <= 0 ? 'Expired — get new quote' : 'Accept & lock rate →'}
            </button>
          </div>
          {quote.seconds_until_expiry <= 0 && (
            <button type="button" onClick={handleRequestQuote} className="w-full text-xs text-gold/80 hover:text-gold underline text-center">Get a new quote</button>
          )}
        </div>
      )}

      {/* ── ACCEPT (destination) ──────────────────────────────────────── */}
      {step === 'accept' && quote && (
        <div className="space-y-4">
          <h2 className="font-semibold text-paper">Where should we send your {quote.buy_asset}?</h2>

          {/* Accepted summary pill */}
          <div className="bg-ink2 rounded-xl p-4 flex items-center justify-between">
            <div className="flex items-center gap-3 text-sm">
              <span className="font-mono font-bold text-paper">{quote.sell_amount} {quote.sell_asset}</span>
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-paper/30"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
              <span className="font-mono font-bold text-emerald">{quote.receive_amount} {quote.buy_asset}</span>
            </div>
            <div className="flex items-center gap-2">
              <ProviderBadge identifier={quote.selected_provider_identifier} />
              <span className="text-[10px] font-mono text-emerald border border-emerald/30 rounded-full px-2 py-0.5 bg-emerald/5">Rate locked</span>
            </div>
          </div>

          <div className="bg-ink2 rounded-xl p-5 space-y-4">
            <div className="space-y-2">
              <label className="text-sm font-semibold text-paper">Your {quote.buy_asset} wallet address{quote.buy_network && ` (${quote.buy_network})`}</label>
              <input type="text" placeholder={`Paste your ${quote.buy_asset} address here…`}
                value={destination} onChange={e => setDestination(e.target.value)}
                className="w-full bg-ink rounded-xl px-4 py-3.5 text-sm font-mono text-paper placeholder-paper/20 border border-paper/10 focus:outline-none focus:border-gold/50 transition-colors" />
            </div>
            <div className="space-y-2">
              <label className="text-sm text-paper/60">Memo / Tag <span className="text-paper/30 text-xs">(optional — only if required by your wallet)</span></label>
              <input type="text" placeholder="Optional" value={destinationMemo} onChange={e => setDestinationMemo(e.target.value)}
                className="w-full bg-ink rounded-xl px-4 py-3 text-sm font-mono text-paper placeholder-paper/20 border border-paper/10 focus:outline-none focus:border-gold/50 transition-colors" />
            </div>
          </div>

          <div className="bg-gold/5 border border-gold/20 rounded-xl p-3 text-xs text-paper/50">
            ⚠ Double-check your address and network. Funds sent to the wrong address cannot be recovered.
          </div>

          <div className="flex gap-3">
            <button type="button" onClick={() => setStep('quote')} className="flex-1 py-3.5 rounded-xl bg-ink2 text-paper/70 font-medium hover:text-paper transition-colors">← Back</button>
            <button type="button" onClick={handleCreateOrder} disabled={!destination.trim() || createOrder.isPending}
              className="flex-[2] py-3.5 rounded-xl bg-gold text-ink font-bold text-base transition-opacity hover:opacity-90 disabled:opacity-40">
              {createOrder.isPending ? 'Creating order…' : 'Create order →'}
            </button>
          </div>
        </div>
      )}

      {/* ── DEPOSIT ───────────────────────────────────────────────────── */}
      {step === 'deposit' && order && (
        <div className="space-y-4">
          <div className="flex items-center justify-between">
            <h2 className="font-semibold text-paper">Send your funds</h2>
            <div className="flex items-center gap-2">
              {quote && <ProviderBadge identifier={quote.selected_provider_identifier} />}
              <OrderStatusBadge status={order.status} />
            </div>
          </div>

          {order.status === 'failed' ? (
            // Provisioning failed — show reason from latest event
            <div className="bg-brick/10 border border-brick/30 rounded-xl p-5 space-y-2">
              <div className="flex items-center gap-2 text-brick font-semibold text-sm">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                Order could not be provisioned
              </div>
              <p className="text-sm text-paper/70">
                {order.events?.slice(-1)[0]?.reason ?? 'The provider rejected this order. Please create a new order with a valid wallet address.'}
              </p>
              <button type="button" onClick={reset}
                className="mt-2 w-full py-2.5 rounded-xl bg-gold text-ink text-sm font-bold hover:opacity-90 transition-opacity">
                Try again
              </button>
            </div>
          ) : order.deposit_instructions ? (            <div className="bg-ink2 rounded-xl p-5 space-y-4">
              <div className="flex items-center gap-2 text-sm text-gold font-semibold">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/></svg>
                Send exactly <span className="font-mono">{order.sell_amount} {order.sell_asset}</span> to this address
              </div>
              <CopyBox label="Deposit address" value={order.deposit_instructions.address} />
              {order.deposit_instructions.memo && <CopyBox label="Memo / Tag (required)" value={order.deposit_instructions.memo} />}
              <div className="grid grid-cols-3 gap-3 text-xs">
                {[['Asset', order.deposit_instructions.asset], ['Network', order.deposit_instructions.network], ['Amount', order.deposit_instructions.amount]].map(([k, v]) => (
                  <div key={k} className="bg-ink rounded-lg p-3">
                    <p className="text-paper/30 mb-1">{k}</p>
                    <p className="font-mono font-semibold text-paper">{v}</p>
                  </div>
                ))}
              </div>
            </div>
          ) : (
            <div className="bg-ink2 rounded-xl p-6 flex items-center gap-4">
              <div className="w-6 h-6 border-2 border-paper/20 border-t-gold rounded-full animate-spin shrink-0" />
              <div>
                <p className="font-medium text-paper">Generating your deposit address…</p>
                <p className="text-sm text-paper/40 mt-0.5">
                  {quote?.selected_provider_identifier
                    ? `Connecting to ${PROVIDER_META[quote.selected_provider_identifier]?.label ?? quote.selected_provider_identifier} — usually under 10 seconds`
                    : 'Connecting to liquidity provider — usually under 10 seconds'}
                </p>
              </div>
            </div>
          )}

          {/* Order summary */}
          <div className="bg-ink2 rounded-xl p-4 space-y-0">
            <p className="text-xs font-mono text-paper/40 mb-3 uppercase tracking-widest">Order summary</p>
            <Row label="Order ID" value={order.order_id.slice(0, 8) + '…'} mono />
            <Row label="You send" value={`${order.sell_amount} ${order.sell_asset}`} mono />
            <Row label="You receive" value={`${order.buy_amount} ${order.buy_asset}`} mono />
            {order.deposit_txid && <TxLink txid={order.deposit_txid} network={order.sell_network} label="Deposit TX" />}
            {order.settlement_txid && <TxLink txid={order.settlement_txid} network={order.buy_network} label="Settlement TX" />}
          </div>

          {order.status === 'awaiting_deposit' && (
            <div className="flex items-center gap-2 justify-center text-xs text-paper/40">
              <div className="w-3 h-3 border border-paper/20 border-t-gold rounded-full animate-spin" />
              Watching for your deposit on-chain…
            </div>
          )}
          {order.status === 'awaiting_deposit' && (
            <button type="button" onClick={handleCancel} disabled={cancelOrder.isPending}
              className="w-full py-2.5 rounded-xl bg-ink2 text-brick text-sm font-medium border border-brick/20 hover:bg-brick/5 transition-colors">
              {cancelOrder.isPending ? 'Cancelling…' : 'Cancel this order'}
            </button>
          )}

          {/* M11: Payout verification in progress */}
          {(order.status === 'settlement_pending' || order.status === 'payout_pending') && (
            <div className="bg-purple-500/10 border border-purple-500/20 rounded-xl p-4 space-y-1.5">
              <div className="flex items-center gap-2 text-sm font-semibold text-purple-300">
                <div className="w-4 h-4 border-2 border-purple-400/30 border-t-purple-400 rounded-full animate-spin shrink-0" />
                Verifying payout
              </div>
              <p className="text-xs text-paper/50 leading-relaxed">
                Your payment has been received. We are confirming that your {order.buy_asset} reached the destination address. This usually takes 1–3 minutes.
              </p>
              <p className="text-[10px] text-paper/30">You don&apos;t need to do anything — do not send the payment again.</p>
            </div>
          )}

          {/* M6: Provider hold */}
          {order.status === 'provider_hold' && (
            <div className="bg-gold/10 border border-gold/20 rounded-xl p-4 space-y-1.5">
              <div className="flex items-center gap-2 text-sm font-semibold text-gold">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="12" r="10"/><path d="M12 8v4m0 4h.01"/></svg>
                Transaction temporarily held
              </div>
              <p className="text-xs text-paper/50 leading-relaxed">
                Your transaction is undergoing an additional security check. Your funds are safe. This is usually resolved within a few hours.
              </p>
              <p className="text-[10px] text-paper/30">Reference: {order.order_id.slice(0, 8)}</p>
            </div>
          )}

          {/* M9: Amount mismatch */}
          {order.status === 'amount_mismatch' && (
            <div className="bg-brick/10 border border-brick/20 rounded-xl p-4 space-y-1.5">
              <div className="flex items-center gap-2 text-sm font-semibold text-brick">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                Payment amount issue
              </div>
              <p className="text-xs text-paper/50 leading-relaxed">
                The amount we detected on-chain is different from the expected amount. Your funds have been received and our team is reviewing this.
              </p>
              <p className="text-[10px] text-paper/30">Do not send another payment. Contact support with reference: {order.order_id.slice(0, 8)}</p>
            </div>
          )}

          {/* M12: Reconciliation required */}
          {order.status === 'reconciliation_required' && (
            <div className="bg-gold/10 border border-gold/20 rounded-xl p-4 space-y-1.5">
              <div className="flex items-center gap-2 text-sm font-semibold text-gold">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="12" r="10"/><path d="M12 8v4m0 4h.01"/></svg>
                We&apos;re verifying your transaction
              </div>
              <p className="text-xs text-paper/50 leading-relaxed">
                Your payment has been received. We are currently confirming the final payout with the liquidity provider.
              </p>
              <p className="text-[10px] text-paper/30">You don&apos;t need to send the payment again. Reference: {order.order_id.slice(0, 8)}</p>
            </div>
          )}
        </div>
      )}

      {/* ── DONE ──────────────────────────────────────────────────────── */}
      {step === 'done' && order && (
        <div className="space-y-5 text-center py-6">
          {order.status === 'completed' ? (
            <>
              <div className="w-16 h-16 rounded-full bg-emerald/10 border border-emerald/30 flex items-center justify-center mx-auto">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#1F7A5C" strokeWidth="2.5"><path d="M20 6L9 17l-5-5"/></svg>
              </div>
              <h2 className="text-xl font-bold text-paper">Exchange complete!</h2>
              <p className="text-paper/50"><span className="font-mono font-bold text-paper">{order.buy_amount} {order.buy_asset}</span> sent to your wallet.</p>
              {order.settlement_txid && (
                <div className="bg-ink2 rounded-xl p-4 text-left space-y-3">
                  <CopyBox label="Settlement TX" value={order.settlement_txid} />
                  {explorerUrl(order.settlement_txid, order.buy_network) && (
                    <a href={explorerUrl(order.settlement_txid, order.buy_network)!}
                      target="_blank" rel="noopener noreferrer"
                      className="flex items-center justify-center gap-2 text-xs text-gold hover:underline">
                      <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                        <path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/>
                        <polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>
                      </svg>
                      View on block explorer
                    </a>
                  )}
                </div>
              )}
              <div className="flex gap-3">
                <a href={`/orders/${order.order_id}`}
                  className="flex-1 py-3 rounded-xl bg-ink2 text-paper/70 text-sm font-medium hover:text-paper transition-colors text-center">
                  View order →
                </a>
                <button type="button" onClick={reset}
                  className="flex-1 py-3 rounded-xl bg-gold text-ink font-bold text-sm hover:opacity-90 transition-opacity">
                  New exchange
                </button>
              </div>
            </>
          ) : order.status === 'cancelled' ? (
            <>
              <div className="w-16 h-16 rounded-full bg-ink2 border border-paper/10 flex items-center justify-center mx-auto">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-paper/40"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
              </div>
              <h2 className="text-xl font-bold text-paper/70">Order cancelled</h2>
              <p className="text-paper/40">No funds were moved.</p>
              <button type="button" onClick={reset} className="mt-2 px-8 py-3 rounded-xl bg-gold text-ink font-bold text-base hover:opacity-90 transition-opacity">
                New exchange
              </button>
            </>
          ) : (
            <>
              <div className="w-16 h-16 rounded-full bg-brick/10 border border-brick/30 flex items-center justify-center mx-auto">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#E05252" strokeWidth="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
              </div>
              <h2 className="text-xl font-bold text-paper">Something went wrong</h2>
              <p className="text-paper/40 text-sm">Contact support with order ID: <span className="font-mono">{order.order_id.slice(0, 8)}</span></p>
              <div className="flex gap-3">
                <a href={`/orders/${order.order_id}`}
                  className="flex-1 py-3 rounded-xl bg-ink2 text-paper/70 text-sm font-medium hover:text-paper transition-colors text-center">
                  View order →
                </a>
                <button type="button" onClick={reset}
                  className="flex-1 py-3 rounded-xl bg-gold text-ink font-bold text-sm hover:opacity-90 transition-opacity">
                  New exchange
                </button>
              </div>
            </>
          )}
        </div>
      )}
    </div>
  )
}
