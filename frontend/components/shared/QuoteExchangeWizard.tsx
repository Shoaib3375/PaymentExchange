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
import { NetworkApi, GuestOrderApi } from '@/lib/api'
import { useGuestOrder } from '@/lib/hooks/useGuestOrder'
import { saveGuestToken, getGuestToken, getLatestGuestOrder, clearGuestOrder } from '@/lib/guestOrderStore'
import { guestFieldErrors } from '@/components/shared/QuoteWizardParts'
import { GuestManualReviewNotice } from '@/components/shared/GuestManualReviewNotice'
import { isGuestManualReview, GUEST_MANUAL_REVIEW_TITLE } from '@/lib/guestManualReview'
import { ProviderRow, ProviderLogo, NetBadge, GuestConfirmFields, fmtAmount, fmtUsd } from '@/components/shared/QuoteWizardParts'
import { useQuery } from '@tanstack/react-query'
import type { Currency, Quote, Order, Network, ProviderQuoteView } from '@/lib/types'
import { getCurrencyImage, currencyLabel, findNativeCurrency, assetDisplay } from '@/lib/utils'

// ── Types ─────────────────────────────────────────────────────────────────────
type WizardStep = 'select' | 'quote' | 'accept' | 'order' | 'deposit' | 'done'
interface Props {
  currencies: Currency[]
  initialSell?: string | null
  initialBuy?: string | null
  onStepChange?: (step: WizardStep) => void
  /** Guest mode: no login, no KYC. Orders go through /guest/orders with a per-order token. */
  guest?: boolean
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
  const exact = currencies.find(c => c.code.toUpperCase() === normalized)
  if (exact) return exact
  const { ticker } = splitAsset(raw)
  const t = ticker.toUpperCase()
  return currencies.find(c => c.code.toUpperCase() === t)
    ?? findNativeCurrency(currencies, t)
    ?? currencies.find(c => c.code.toUpperCase().startsWith(t + '-'))
    ?? null
}

// ── CSS vars (matches SwapDesk palette, applied via inline style on wrapper) ──
// We inject a style block once rather than polluting Tailwind class lists.
const SWAPDESK_VARS = `
  --sd-bg:#0f1b26; --sd-bg2:#142433; --sd-card:#182b3c; --sd-field:#0f1d2a; --sd-line:#27415a;
  --sd-text:#f2f6fa; --sd-muted:#a7b8c8; --sd-faint:#7f93a6;
  --sd-gold:#e8b830; --sd-gold-ink:#1b1500; --sd-gold-soft:rgba(232,184,48,.14);
  --sd-ok:#4cc38a; --sd-err:#ff7b72;
  --sd-shadow:0 20px 60px rgba(0,0,0,.45);
`

// ── Small helpers ─────────────────────────────────────────────────────────────
function esc(s: string) {
  return s.replace(/[&<>"]/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[m] ?? m))
}

function fmt(n: number, max?: number): string {
  if (!isFinite(n)) return '—'
  const d = max !== undefined ? max : n >= 1000 ? 2 : n >= 1 ? 4 : n >= 0.01 ? 6 : 8
  return n.toLocaleString('en-US', { maximumFractionDigits: d })
}

function formatRate(rateStr: string): string {
  const n = parseFloat(rateStr)
  if (!isFinite(n) || n === 0) return '0'
  if (n >= 1) return n.toPrecision(6).replace(/\.?0+$/, '')
  return n.toFixed(8).replace(/\.?0+$/, '')
}

function explorerUrl(txid: string, network?: string | null): string | null {
  if (!txid) return null
  const n = (network ?? '').toUpperCase()
  if (n.includes('TRC') || n === 'TRX')  return `https://tronscan.org/#/transaction/${txid}`
  if (n.includes('BEP') || n === 'BSC')  return `https://bscscan.com/tx/${txid}`
  if (n.includes('SOL'))                 return `https://solscan.io/tx/${txid}`
  if (n === 'BTC')                        return `https://mempool.space/tx/${txid}`
  return `https://etherscan.io/tx/${txid}`
}

// ── Currency avatar ───────────────────────────────────────────────────────────
function CurrencyAvatar({ currency, size = 32 }: { currency: Currency; size?: number }) {
  const [failed, setFailed] = useState(false)
  const showImg = currency.image_path && !failed
  const ticker = currency.code.split('-')[0].slice(0, 3)
  // Simple deterministic color per ticker
  const hue = ticker.split('').reduce((a, c) => a + c.charCodeAt(0), 0) % 360
  return (
    <span
      className="rounded-full flex items-center justify-center text-[11px] font-bold shrink-0 overflow-hidden text-white"
      style={{ width: size, height: size, background: showImg ? 'transparent' : `hsl(${hue},60%,35%)` }}
    >
      {showImg
        ? <img src={getCurrencyImage(currency) ?? ''} alt="" className="w-full h-full object-cover" onError={() => setFailed(true)} />
        : ticker}
    </span>
  )
}

// ── Copy button ───────────────────────────────────────────────────────────────
function CopyButton({ value, label = 'Copy' }: { value: string; label?: string }) {
  const [copied, setCopied] = useState(false)
  return (
    <button type="button"
      onClick={async () => { await navigator.clipboard.writeText(value); setCopied(true); toast.success(`${label} copied`); setTimeout(() => setCopied(false), 1800) }}
      style={{ color: 'var(--sd-muted)' }}
      className="shrink-0 w-8 h-8 rounded-lg flex items-center justify-center transition-colors hover:opacity-80">
      {copied
        ? <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--sd-ok)" strokeWidth="2.5"><path d="M20 6L9 17l-5-5"/></svg>
        : <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 012-2h10"/></svg>}
    </button>
  )
}

function CopyBox({ label, value, suffix }: { label: string; value: string; suffix?: string }) {
  return (
    <div className="space-y-1.5">
      <p style={{ color: 'var(--sd-muted)', fontSize: 13, fontWeight: 600 }}>{label}</p>
      <div style={{ background: 'var(--sd-field)', border: '1px solid var(--sd-line)', borderRadius: 12, padding: '11px 14px' }} className="flex items-center gap-2">
        <p style={{ fontFamily: 'monospace', fontSize: 14, color: 'var(--sd-text)', wordBreak: 'break-all', flex: 1, minWidth: 0, margin: 0 }}>{value || '—'}{value && suffix ? `\ ${suffix}` : ''}</p>
        {value && <CopyButton value={value} label={label} />}
      </div>
    </div>
  )
}

// ── Step progress bar (SwapDesk style) ────────────────────────────────────────
const STEP_LIST: WizardStep[] = ['select', 'quote', 'accept', 'order', 'deposit']
const STEP_LABELS = ['Select', 'Quote', 'Confirm', 'Order', 'Deposit']

function StepDots({ step, compact = false }: { step: WizardStep; compact?: boolean }) {
  const idx = STEP_LIST.indexOf(step)
  return (
    <nav className="flex items-center" style={{ margin: '8px 4px 22px' }} aria-label="Progress">
      {STEP_LIST.map((s, i) => {
        const done = i < idx
        const active = i === idx
        return (
          <div key={s} className="flex items-center" style={{ flex: i < STEP_LIST.length - 1 ? 1 : 'none' }}>
            <div
              className="flex items-center gap-2"
              style={{ color: active ? 'var(--sd-text)' : done ? 'var(--sd-muted)' : 'var(--sd-faint)', fontSize: 13, fontWeight: 600, whiteSpace: 'nowrap' }}
              {...(active ? { 'aria-current': 'step' } : {})}
            >
              <span style={{
                width: 26, height: 26, borderRadius: '50%', display: 'grid', placeItems: 'center',
                fontSize: 12, fontWeight: 800, flexShrink: 0,
                background: done ? 'var(--sd-ok)' : active ? 'var(--sd-gold)' : 'transparent',
                border: `1.5px solid ${done ? 'var(--sd-ok)' : active ? 'var(--sd-gold)' : 'var(--sd-line)'}`,
                color: done ? '#06210f' : active ? 'var(--sd-gold-ink)' : 'var(--sd-faint)',
              }}>
                {done
                  ? <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3.4" strokeLinecap="round" strokeLinejoin="round"><path d="M5 12l5 5L20 7"/></svg>
                  : i + 1}
              </span>
              {(!compact || active) && <span className={compact ? '' : 'hidden sm:inline'}>{STEP_LABELS[i]}</span>}
            </div>
            {i < STEP_LIST.length - 1 && (
              <span style={{
                flex: 1, height: 2, margin: '0 8px', borderRadius: 2,
                background: i < idx ? 'var(--sd-ok)' : 'var(--sd-line)',
                minWidth: 10,
              }} />
            )}
          </div>
        )
      })}
    </nav>
  )
}

// ── Countdown bar ─────────────────────────────────────────────────────────────
function CountdownBar({ seconds, totalSeconds }: { seconds: number; totalSeconds: number }) {
  const [remaining, setRemaining] = useState(seconds)
  useEffect(() => { setRemaining(seconds) }, [seconds])
  useEffect(() => {
    if (remaining <= 0) return
    const t = setInterval(() => setRemaining(r => Math.max(0, r - 1)), 1000)
    return () => clearInterval(t)
  }, [remaining])
  const divisor = totalSeconds > 0 ? totalSeconds : 120
  const pct = Math.max(0, (remaining / divisor) * 100)
  return (
    <div className="flex items-center gap-3" style={{ margin: '10px 0 0', fontSize: 13, color: 'var(--sd-muted)', fontWeight: 600 }}>
      <span style={{ color: remaining <= 10 ? 'var(--sd-err)' : 'var(--sd-muted)' }}>
        Rate locked for {remaining}s
      </span>
      <div style={{ flex: 1, height: 5, background: 'var(--sd-line)', borderRadius: 5, overflow: 'hidden' }}>
        <div style={{
          height: '100%', background: remaining <= 10 ? 'var(--sd-err)' : 'var(--sd-gold)',
          width: `${pct}%`, transition: 'width 1s linear', borderRadius: 5,
        }} />
      </div>
    </div>
  )
}

// ── Order status badge ────────────────────────────────────────────────────────
function OrderStatusBadge({ status }: { status: Order['status'] }) {
  const map: Record<string, { label: string; color: string; bg: string }> = {
    awaiting_deposit:            { label: 'Awaiting deposit',   color: 'var(--sd-gold)', bg: 'var(--sd-gold-soft)' },
    deposit_detected:            { label: 'Deposit detected',   color: '#60c8f5',        bg: 'rgba(96,200,245,.12)' },
    deposit_confirmed:           { label: 'Deposit confirmed',  color: '#60c8f5',        bg: 'rgba(96,200,245,.12)' },
    provider_execution_pending:  { label: 'Processing',         color: '#60c8f5',        bg: 'rgba(96,200,245,.12)' },
    provider_executed:           { label: 'Executing',          color: '#60c8f5',        bg: 'rgba(96,200,245,.12)' },
    settlement_pending:          { label: 'Sending funds',      color: '#b89bff',        bg: 'rgba(184,155,255,.12)' },
    payout_pending:              { label: 'Verifying payout',   color: '#b89bff',        bg: 'rgba(184,155,255,.12)' },
    payout_verified:             { label: 'Payout confirmed',   color: 'var(--sd-ok)',   bg: 'rgba(76,195,138,.12)' },
    completed:                   { label: 'Completed',          color: 'var(--sd-ok)',   bg: 'rgba(76,195,138,.12)' },
    failed:                      { label: 'Failed',             color: 'var(--sd-err)',  bg: 'rgba(255,123,114,.12)' },
    cancelled:                   { label: 'Cancelled',          color: 'var(--sd-muted)', bg: 'rgba(167,184,200,.08)' },
    refunded:                    { label: 'Refunded',           color: 'var(--sd-ok)',   bg: 'rgba(76,195,138,.12)' },
    provider_hold:               { label: 'Temporarily held',   color: 'var(--sd-gold)', bg: 'var(--sd-gold-soft)' },
    amount_mismatch:             { label: 'Amount mismatch',    color: 'var(--sd-err)',  bg: 'rgba(255,123,114,.12)' },
    reconciliation_required:     { label: 'Under review',       color: 'var(--sd-gold)', bg: 'var(--sd-gold-soft)' },
  }
  const { label, color, bg } = map[status] ?? { label: status, color: 'var(--sd-muted)', bg: 'rgba(167,184,200,.08)' }
  return (
    <span style={{
      display: 'inline-flex', alignItems: 'center', padding: '2px 10px', borderRadius: 999,
      border: `1px solid ${color}40`, background: bg, color, fontSize: 11, fontFamily: 'monospace', fontWeight: 700,
    }}>{label}</span>
  )
}

// ── Provider meta ─────────────────────────────────────────────────────────────
const PROVIDER_META: Record<string, { label: string; color: string }> = {
  changenow:  { label: 'ChangeNOW',  color: '#3B82F6' },
  changelly:  { label: 'Changelly',  color: '#F59E0B' },
  simpleswap: { label: 'SimpleSwap', color: '#10B981' },
  fixedfloat: { label: 'FixedFloat', color: '#A855F7' },
  sandbox:    { label: 'Sandbox',    color: '#6B7280' },
}

function ProviderBadge({ identifier }: { identifier: string | null | undefined }) {
  if (!identifier) return null
  const meta = PROVIDER_META[identifier] ?? { label: identifier, color: '#6B7280' }
  return (
    <span style={{
      display: 'inline-flex', alignItems: 'center', gap: 6, padding: '2px 10px',
      borderRadius: 999, border: `1px solid ${meta.color}40`, background: `${meta.color}12`,
      color: meta.color, fontSize: 11, fontFamily: 'monospace', fontWeight: 700,
    }}>
      <span style={{ width: 6, height: 6, borderRadius: '50%', background: meta.color, flexShrink: 0 }} />
      via {meta.label}
    </span>
  )
}

// ── Currency picker modal (SwapDesk style) ────────────────────────────────────
const TYPE_TABS = [
  { key: 'all',        label: 'All'        },
  { key: 'crypto',     label: 'Crypto'     },
  { key: 'stablecoin', label: 'Stablecoins'},
  { key: 'fiat',       label: 'Fiat'       },
]

const KNOWN_NETWORKS = [
  { key: 'all',      label: 'All networks' },
  { key: 'ETH',      label: 'Ethereum'  },
  { key: 'BTC',      label: 'Bitcoin'   },
  { key: 'BNB',      label: 'BNB Chain' },
  { key: 'TRC20',    label: 'Tron'      },
  { key: 'SOL',      label: 'Solana'    },
  { key: 'AVAXC',    label: 'Avalanche' },
  { key: 'MATIC',    label: 'Polygon'   },
  { key: 'ARBITRUM', label: 'Arbitrum'  },
  { key: 'BASE',     label: 'Base'      },
  { key: 'XRP',      label: 'XRP'       },
]

function extractNetworkQW(instruction: string | null | undefined): string | null {
  if (!instruction) return null
  const m = instruction.match(/\(([^)]+)\)$/)
  return m ? m[1].toUpperCase() : null
}

interface PickerProps {
  open: boolean
  title: string
  currencies: Currency[]
  selected: string | null
  excluded: string | null
  onSelect: (code: string) => void
  onClose: () => void
}

function CurrencyPickerModal({ open, title, currencies, selected, excluded, onSelect, onClose }: PickerProps) {
  const [search, setSearch]     = useState('')
  const [typeTab, setTypeTab]   = useState('all')
  const [network, setNetwork]   = useState('all')
  const BATCH = 30
  const [visible, setVisible]   = useState(BATCH)
  const listRef                 = useRef<HTMLDivElement>(null)
  const sentinelRef             = useRef<HTMLDivElement>(null)
  const searchRef               = useRef<HTMLInputElement>(null)

  // Reset on open
  useEffect(() => {
    if (open) {
      setSearch(''); setTypeTab('all'); setNetwork('all'); setVisible(BATCH)
      setTimeout(() => searchRef.current?.focus(), 30)
    }
  }, [open])

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase()
    const base = currencies.filter(c => {
      if (c.status !== 'active') return false
      if (c.code === excluded) return false
      if (typeTab !== 'all' && c.type !== typeTab) return false
      if (network !== 'all') {
        const n = extractNetworkQW((c as any).instruction)
        if (n !== network) return false
      }
      if (q && !c.code.toLowerCase().includes(q) && !currencyLabel(c).toLowerCase().includes(q) && !c.name.toLowerCase().includes(q)) return false
      return true
    })
    const sorted = q
      ? [...base].sort((a, b) => {
          const score = (c: Currency) => {
            const code = c.code.toLowerCase()
            if (currencyLabel(c).toLowerCase() === q || code === q) return 0
            if (code.startsWith(q))   return 1
            if (c.name.toLowerCase().startsWith(q)) return 2
            return 3
          }
          return score(a) - score(b)
        })
      : base
    return selected ? [...sorted.filter(c => c.code === selected), ...sorted.filter(c => c.code !== selected)] : sorted
  }, [currencies, excluded, search, selected, typeTab, network])

  useEffect(() => { setVisible(BATCH) }, [search, typeTab, network])

  useEffect(() => {
    if (visible >= filtered.length) return
    const sentinel = sentinelRef.current
    if (!sentinel) return
    const obs = new IntersectionObserver(
      ([e]) => { if (e.isIntersecting) setVisible(v => Math.min(v + BATCH, filtered.length)) },
      { root: listRef.current, rootMargin: '120px' }
    )
    obs.observe(sentinel)
    return () => obs.disconnect()
  }, [visible, filtered.length])

  const visibleItems = filtered.slice(0, visible)

  if (!open) return null

  return (
    <div
      role="dialog" aria-modal="true" aria-labelledby="picker-title"
      style={{ position: 'fixed', inset: 0, background: 'rgba(4,10,16,.65)', backdropFilter: 'blur(3px)', display: 'flex', alignItems: 'center', justifyContent: 'center', zIndex: 50, padding: 16 }}
      onMouseDown={e => { if (e.target === e.currentTarget) onClose() }}
    >
      <style>{`
        @media (max-width: 560px) {
          .sd-picker-modal { border-radius: 22px 22px 0 0 !important; max-width: none !important; max-height: 86% !important; }
          .sd-picker-scrim { align-items: flex-end !important; padding: 0 !important; }
        }
      `}</style>
      <div className="sd-picker-modal" style={{
        width: '100%', maxWidth: 460, maxHeight: 'min(680px, calc(100% - 8px))',
        background: 'var(--sd-card)', border: '1px solid var(--sd-line)', borderRadius: 22,
        display: 'flex', flexDirection: 'column', boxShadow: 'var(--sd-shadow)', overflow: 'hidden',
        animation: 'sd-pop .18s ease-out',
      }}>
        <style>{`@keyframes sd-pop{from{transform:translateY(10px);opacity:0}to{transform:none;opacity:1}}`}</style>

        {/* Header */}
        <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', padding: '18px 20px 8px', flexShrink: 0 }}>
          <h2 id="picker-title" style={{ margin: 0, fontSize: 18, fontWeight: 800, color: 'var(--sd-text)' }}>{title}</h2>
          <button type="button" onClick={onClose} aria-label="Close"
            style={{ background: 'transparent', border: 0, width: 34, height: 34, borderRadius: 10, display: 'grid', placeItems: 'center', color: 'var(--sd-muted)', cursor: 'pointer' }}>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>
          </button>
        </div>

        {/* Search */}
        <div style={{ margin: '6px 20px 0', position: 'relative', flexShrink: 0 }}>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--sd-faint)" strokeWidth="2" strokeLinecap="round"
            style={{ position: 'absolute', left: 13, top: '50%', transform: 'translateY(-50%)' }}>
            <circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>
          </svg>
          <input ref={searchRef} type="search" placeholder="Search by name or ticker" autoComplete="off"
            value={search} onChange={e => setSearch(e.target.value)}
            style={{ width: '100%', background: 'var(--sd-field)', border: '1px solid var(--sd-line)', borderRadius: 12, padding: '12px 14px 12px 40px', color: 'var(--sd-text)', fontSize: 15, fontWeight: 600, outline: 'none' }}
            onFocus={e => (e.target.style.borderColor = 'var(--sd-gold)')}
            onBlur={e => (e.target.style.borderColor = 'var(--sd-line)')}
          />
        </div>

        {/* Type tabs */}
        <div style={{ display: 'flex', gap: 6, padding: '12px 20px 0', flexShrink: 0, flexWrap: 'wrap' }}>
          {TYPE_TABS.map(t => (
            <button key={t.key} type="button" onClick={() => { setTypeTab(t.key); setNetwork('all') }}
              style={{
                border: `1px solid ${typeTab === t.key ? 'var(--sd-gold)' : 'var(--sd-line)'}`,
                background: typeTab === t.key ? 'var(--sd-gold-soft)' : 'transparent',
                borderRadius: 999, padding: '5px 12px', fontSize: 13, fontWeight: 700,
                color: typeTab === t.key ? 'var(--sd-gold)' : 'var(--sd-muted)', cursor: 'pointer',
              }}>
              {t.label}
            </button>
          ))}
        </div>

        {/* Network chips — always visible */}
        <div style={{ display: 'flex', gap: 6, padding: '10px 20px 0', overflowX: 'auto', scrollbarWidth: 'none', flexShrink: 0, minHeight: 40 }}>
          <style>{`.sd-nets::-webkit-scrollbar{display:none}`}</style>
          {KNOWN_NETWORKS.map(n => (
            <button key={n.key} type="button" onClick={() => setNetwork(n.key)}
              style={{
                flexShrink: 0, border: `1px solid ${network === n.key ? 'var(--sd-gold)' : 'var(--sd-line)'}`,
                background: network === n.key ? 'var(--sd-gold-soft)' : 'transparent',
                borderRadius: 999, padding: '4px 11px', fontSize: 12.5, fontWeight: 700, whiteSpace: 'nowrap',
                color: network === n.key ? 'var(--sd-gold)' : 'var(--sd-muted)', cursor: 'pointer',
              }}>
              {n.label}
            </button>
          ))}
        </div>

        {/* Count */}
        <p style={{ padding: '10px 20px 4px', fontSize: 12.5, color: 'var(--sd-faint)', fontWeight: 600, flexShrink: 0, margin: 0 }}>
          {filtered.length} {filtered.length === 1 ? 'coin' : 'coins'}
        </p>

        {/* List */}
        <div ref={listRef} style={{ overflowY: 'auto', padding: '0 10px 12px', flex: 1, minHeight: 160, overscrollBehavior: 'contain' }}>
          {filtered.length === 0 && (
            <p style={{ padding: '40px 20px', textAlign: 'center', color: 'var(--sd-muted)' }}>
              No coins match &ldquo;{search}&rdquo;
            </p>
          )}
          {visibleItems.map(c => {
            const disp = assetDisplay(c.code, [c])
            const net = disp.badge ?? extractNetworkQW((c as any).instruction)
            const isSel = c.code === selected
            return (
              <button key={c.code} type="button" onClick={() => { onSelect(c.code); onClose() }}
                data-selected={isSel ? 'true' : undefined}
                style={{
                  width: '100%', display: 'flex', alignItems: 'center', gap: 12, padding: 10,
                  border: 0, background: isSel ? 'var(--sd-gold-soft)' : 'transparent',
                  borderRadius: 12, textAlign: 'left', cursor: 'pointer',
                }}
                onMouseEnter={e => { if (!isSel) (e.currentTarget as HTMLButtonElement).style.background = 'var(--sd-field)' }}
                onMouseLeave={e => { if (!isSel) (e.currentTarget as HTMLButtonElement).style.background = 'transparent' }}
              >
                <CurrencyAvatar currency={c} size={38} />
                <div style={{ flex: 1, minWidth: 0 }}>
                  <p style={{ fontSize: 15, fontWeight: 700, color: 'var(--sd-text)', margin: 0 }}>{disp.ticker}</p>
                  <p style={{ fontSize: 12.5, color: 'var(--sd-faint)', margin: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                    {c.name}
                  </p>
                </div>
                <NetBadge label={net} />
              </button>
            )
          })}
          {visible < filtered.length && (
            <div ref={sentinelRef} style={{ padding: '12px 0', textAlign: 'center', fontSize: 12, color: 'var(--sd-faint)' }}>
              {filtered.length - visible} more…
            </div>
          )}
        </div>
      </div>
    </div>
  )
}

// ── Network Select ────────────────────────────────────────────────────────────
function NetworkSelect({ label, networks, value, onChange }: {
  label: string; networks: Network[]; value: string; onChange: (v: string) => void
}) {
  if (networks.length === 0) return null
  return (
    <div style={{ marginTop: 10 }}>
      <p style={{ fontSize: 12, color: 'var(--sd-faint)', fontWeight: 600, marginBottom: 6 }}>{label}</p>
      <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6 }}>
        {networks.map(n => (
          <button key={n.identifier} type="button" onClick={() => onChange(n.identifier)}
            style={{
              fontSize: 12, fontFamily: 'monospace', fontWeight: 700, padding: '4px 12px', borderRadius: 999,
              border: `1px solid ${value === n.identifier ? 'var(--sd-gold)' : 'var(--sd-line)'}`,
              background: value === n.identifier ? 'var(--sd-gold-soft)' : 'transparent',
              color: value === n.identifier ? 'var(--sd-gold)' : 'var(--sd-muted)', cursor: 'pointer',
            }}>
            {n.identifier}
          </button>
        ))}
      </div>
    </div>
  )
}

// ── Provider rows (public provider_quotes, fallback to legacy snapshot) ───────
function buildProviderRows(quote: Quote): ProviderQuoteView[] {
  if (quote.provider_quotes && quote.provider_quotes.length > 0) return quote.provider_quotes
  const snap = quote.provider_quotes_snapshot ?? {}
  const entries = Object.entries(snap)
  const best = entries.reduce((m, [, q]) => Math.max(m, parseFloat(q.buy_amount) || 0), 0)
  const selected = quote.selected_provider_identifier
  return entries
    .map(([id, q]) => ({
      provider: id,
      name: PROVIDER_META[id]?.label ?? id,
      logo_url: null,
      status: 'ok',
      reason: null,
      receive_amount: q.buy_amount,
      rate: q.rate,
      provider_fee: q.provider_fee,
      network_fee: q.network_cost,
      rate_type: 'floating',
      eta_minutes: null,
      min_amount: null,
      max_amount: null,
      is_selected: id === selected,
      is_best: (parseFloat(q.buy_amount) || 0) === best && best > 0,
    }))
    .sort((a, b) => parseFloat(b.receive_amount) - parseFloat(a.receive_amount))
}

// ── Compare Providers (collapsible) ───────────────────────────────────────────
type ProviderSnapshot = Record<string, { buy_amount: string; provider_fee: string; network_cost: string; rate: string }>

function CompareProviders({ snapshot, selected, buyAsset }: {
  snapshot: ProviderSnapshot; selected: string | null; buyAsset: string
}) {
  const [open, setOpen] = useState(false)
  const rows = Object.entries(snapshot).sort(([, a], [, b]) => parseFloat(b.buy_amount) - parseFloat(a.buy_amount))

  return (
    <div style={{ background: 'var(--sd-field)', border: '1px solid var(--sd-line)', borderRadius: 14 }}>
      <button type="button" onClick={() => setOpen(o => !o)}
        style={{ width: '100%', display: 'flex', alignItems: 'center', justifyContent: 'space-between', padding: '10px 14px', background: 'transparent', border: 0, cursor: 'pointer' }}>
        <span style={{ fontSize: 12.5, color: 'var(--sd-faint)', fontWeight: 600 }}>
          Compare all {rows.length} provider quotes
        </span>
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="var(--sd-faint)" strokeWidth="2"
          style={{ transform: open ? 'rotate(180deg)' : 'none', transition: 'transform .2s' }}>
          <path d="M6 9l6 6 6-6"/>
        </svg>
      </button>
      {open && (
        <div style={{ borderTop: '1px solid var(--sd-line)' }}>
          {rows.map(([id, q]) => {
            const meta = PROVIDER_META[id] ?? { label: id, color: '#6B7280' }
            const isWinner = id === selected
            return (
              <div key={id} style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 12, padding: '10px 14px', borderBottom: '1px solid var(--sd-line)', background: isWinner ? 'var(--sd-gold-soft)' : 'transparent' }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                  <span style={{ width: 8, height: 8, borderRadius: '50%', background: meta.color, flexShrink: 0 }} />
                  <span style={{ fontSize: 13, color: 'var(--sd-muted)', fontFamily: 'monospace', fontWeight: 700 }}>{meta.label}</span>
                  {isWinner && <span style={{ fontSize: 10, background: 'var(--sd-gold)', color: 'var(--sd-gold-ink)', padding: '1px 7px', borderRadius: 6, fontWeight: 800 }}>Best ★</span>}
                </div>
                <div style={{ textAlign: 'right' }}>
                  <p style={{ margin: 0, fontSize: 14, fontFamily: 'monospace', fontWeight: 700, color: isWinner ? 'var(--sd-ok)' : 'var(--sd-text)' }}>
                    {parseFloat(q.buy_amount).toFixed(8).replace(/\.?0+$/, '')} {buyAsset}
                  </p>
                  <p style={{ margin: 0, fontSize: 11, color: 'var(--sd-faint)', fontFamily: 'monospace' }}>fee {parseFloat(q.provider_fee).toFixed(6).replace(/\.?0+$/, '')}</p>
                </div>
              </div>
            )
          })}
          <p style={{ padding: '8px 14px', fontSize: 10.5, color: 'var(--sd-faint)', fontFamily: 'monospace', borderTop: '1px solid var(--sd-line)' }}>
            Amounts shown before platform fee deduction. Best rate selected automatically.
          </p>
        </div>
      )}
    </div>
  )
}

// ── Info row ──────────────────────────────────────────────────────────────────
function InfoRow({ label, value, highlight = false }: { label: string; value: string; highlight?: boolean }) {
  return (
    <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, padding: '7px 0', borderBottom: '1px solid var(--sd-line)', fontSize: 14 }}>
      <span style={{ color: 'var(--sd-muted)', flexShrink: 0 }}>{label}</span>
      <b title={value} style={{ color: highlight ? 'var(--sd-ok)' : 'var(--sd-text)', fontVariantNumeric: 'tabular-nums', textAlign: 'right', fontWeight: 700, minWidth: 0, overflowWrap: 'anywhere' }}>{value}</b>
    </div>
  )
}

function TxLink({ txid, network, label }: { txid: string; network?: string | null; label: string }) {
  const url = explorerUrl(txid, network)
  return (
    <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', padding: '7px 0', borderBottom: '1px solid var(--sd-line)' }}>
      <span style={{ fontSize: 13, color: 'var(--sd-muted)' }}>{label}</span>
      <div style={{ display: 'flex', alignItems: 'center', gap: 6 }}>
        <span style={{ fontFamily: 'monospace', fontSize: 12, color: 'var(--sd-text)' }}>{txid.slice(0, 14)}…</span>
        {url && (
          <a href={url} target="_blank" rel="noopener noreferrer" style={{ color: 'var(--sd-gold)' }} title="View on block explorer">
            <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
              <path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/>
              <polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>
            </svg>
          </a>
        )}
        <CopyButton value={txid} label={label} />
      </div>
    </div>
  )
}

// ── Amount line: asset on the left, amount right-aligned and truncating ───────
function AmountLine({ label, amount, ticker, badge, currency, tone, compact = false }: {
  label: string; amount: string; ticker: string; badge: string | null
  currency?: Currency; tone: 'text' | 'ok'; compact?: boolean
}) {
  const full = `${amount} ${ticker}`
  return (
    <div>
      <small style={{ color: 'var(--sd-faint)', fontSize: 12.5, fontWeight: 600, display: 'block' }}>{label}</small>
      <div style={{ display: 'flex', alignItems: 'center', gap: 10, marginTop: 4, minWidth: 0 }}>
        <span style={{ display: 'flex', alignItems: 'center', gap: 8, flexShrink: 0, color: 'var(--sd-muted)', fontSize: 13, fontWeight: 700 }}>
          {currency && <CurrencyAvatar currency={currency} size={compact ? 24 : 28} />}
          <span style={{ color: 'var(--sd-text)' }}>{ticker}</span>
          <NetBadge label={badge} />
        </span>
        <strong
          title={full}
          style={{
            flex: 1, minWidth: 0, textAlign: 'right', fontSize: compact ? 17 : 20, fontVariantNumeric: 'tabular-nums',
            color: tone === 'ok' ? 'var(--sd-ok)' : 'var(--sd-text)', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap',
          }}
        >
          {fmtAmount(amount, 8)}
        </strong>
      </div>
    </div>
  )
}

function InfoChip({ children, tone }: { children: React.ReactNode; tone?: 'ok' }) {
  const color = tone === 'ok' ? 'var(--sd-ok)' : 'var(--sd-muted)'
  return (
    <span style={{ fontSize: 12, fontWeight: 700, color, border: `1px solid ${tone === 'ok' ? 'rgba(76,195,138,.4)' : 'var(--sd-line)'}`, borderRadius: 999, padding: '2px 9px', whiteSpace: 'nowrap' }}>
      {children}
    </span>
  )
}

/** Controlled expiry timer (the parent owns the clock). */
function QuoteTimer({ left, total }: { left: number; total: number }) {
  const pct = Math.max(0, Math.min(100, total > 0 ? (left / total) * 100 : 0))
  const low = left <= 10
  return (
    <div className="flex items-center gap-3" style={{ fontSize: 13, color: 'var(--sd-muted)', fontWeight: 600 }}>
      <span role="timer" style={{ color: low ? 'var(--sd-err)' : 'var(--sd-muted)', whiteSpace: 'nowrap', fontVariantNumeric: 'tabular-nums' }}>
        {left > 0 ? `Rate locked for ${left}s` : 'Quote expired'}
      </span>
      <div style={{ flex: 1, height: 5, background: 'var(--sd-line)', borderRadius: 5, overflow: 'hidden' }}>
        <div style={{ height: '100%', background: low ? 'var(--sd-err)' : 'var(--sd-gold)', width: `${pct}%`, transition: 'width 1s linear', borderRadius: 5 }} />
      </div>
    </div>
  )
}

// ── POPULAR COINS ─────────────────────────────────────────────────────────────
const POPULAR = ['BTC', 'ETH', 'USDT', 'USDC', 'SOL', 'BNB']

// ── Main Wizard ───────────────────────────────────────────────────────────────
/** Width of an element, tracked with ResizeObserver (container-based breakpoints). */
function useElementWidth<T extends HTMLElement>() {
  const ref = useRef<T>(null)
  const [width, setWidth] = useState<number | null>(null)
  useEffect(() => {
    const el = ref.current
    if (!el) return
    setWidth(el.getBoundingClientRect().width)
    if (typeof ResizeObserver === 'undefined') return
    const ro = new ResizeObserver(entries => setWidth(entries[0].contentRect.width))
    ro.observe(el)
    return () => ro.disconnect()
  }, [])
  return [ref, width] as const
}

const SPLIT_MIN_WIDTH = 720   // summary + providers side by side only above this container width
const COMPACT_WIDTH = 480     // stepper labels collapse below this

function formatUsd(v: number | string | null | undefined) { return `$${fmtUsd(v)}` }

/** USD cap message for a guest provider row, or null when the amount is within the cap (or unknown). */
function guestCapMessage(limit: number | string | null | undefined, amountUsd: number | string | null | undefined): string | null {
  const l = typeof limit === 'string' ? parseFloat(limit) : limit
  const a = typeof amountUsd === 'string' ? parseFloat(amountUsd) : amountUsd
  if (l == null || a == null || !isFinite(l) || !isFinite(a)) return null
  return a > l ? `Amounts above ${formatUsd(l)} need verification` : null
}

export default function QuoteExchangeWizard({ currencies, initialSell, initialBuy, onStepChange, guest = false }: Props) {
  const [rootRef, rootWidth] = useElementWidth<HTMLDivElement>()
  const wide = rootWidth !== null && rootWidth >= SPLIT_MIN_WIDTH
  const compact = rootWidth !== null && rootWidth < COMPACT_WIDTH
  // Accept currencies already filtered by the caller, or fall back to all active ones.
  // Do NOT re-filter by source here — the caller decides which currencies to pass.
  const liveCurrencies = currencies.filter(c => c.status === 'active')

  const [step, setStep]             = useState<WizardStep>('select')

  const goStep = useCallback((s: WizardStep) => {
    setStep(s)
    onStepChange?.(s)
  }, [onStepChange])
  const [sellCode, setSellCode]     = useState<string | null>(() => {
    const fromUrl = matchCurrency(liveCurrencies, initialSell)?.code ?? null
    if (fromUrl) return fromUrl
    // Default to BTC
    return matchCurrency(liveCurrencies, 'BTC')?.code ?? null
  })
  const [buyCode, setBuyCode]       = useState<string | null>(() => {
    const buy  = matchCurrency(liveCurrencies, initialBuy)?.code ?? null
    const sell = matchCurrency(liveCurrencies, initialSell)?.code
      ?? matchCurrency(liveCurrencies, 'BTC')?.code ?? null
    if (buy && buy !== sell) return buy
    // Default to ETH, fallback to USDT
    const eth = matchCurrency(liveCurrencies, 'ETH')?.code ?? null
    if (eth && eth !== sell) return eth
    return matchCurrency(liveCurrencies, 'USDT')?.code ?? null
  })
  const [amount, setAmount]         = useState('')
  const [sellNetwork, setSellNetwork] = useState('')
  const [buyNetwork, setBuyNetwork]   = useState('')
  const [quote, setQuote]           = useState<Quote | null>(null)
  const [order, setOrderState]      = useState<Order | null>(null)
  const [destination, setDestination] = useState('')
  const [destinationMemo, setDestinationMemo] = useState('')
  const [refundAddress, setRefundAddress] = useState('')
  const [guestEmail, setGuestEmail] = useState('')
  const [guestError, setGuestError] = useState<{ message: string; code?: string } | null>(null)
  const [guestBusy, setGuestBusy] = useState(false)
  const [quoteNotice, setQuoteNotice] = useState<string | null>(null)
  const [nowTick, setNowTick] = useState(() => Date.now())

  // Picker state
  const [pickerOpen, setPickerOpen]   = useState(false)
  const [pickerSide, setPickerSide]   = useState<'sell' | 'buy'>('sell')
  const [flipSpin, setFlipSpin]       = useState(false)

  // Quote step: selected provider + sort order
  const [selectedProvider, setSelectedProvider] = useState<string | null>(null)
  const [providerSort, setProviderSort]         = useState<'best' | 'fast'>('best')

  const sellCurr = liveCurrencies.find(c => c.code === sellCode)
  const buyCurr  = liveCurrencies.find(c => c.code === buyCode)

  const { data: pairNetworks } = useNetworksForPair(sellCode, buyCode)
  const sellNetworkOptions: Network[] = pairNetworks?.sell_networks ?? []
  const buyNetworkOptions: Network[]  = pairNetworks?.buy_networks  ?? []

  const appliedPair = useRef(false)
  useEffect(() => {
    if (appliedPair.current || liveCurrencies.length === 0) return
    if (!initialSell && !initialBuy) { appliedPair.current = true; return }
    const sell = matchCurrency(liveCurrencies, initialSell)
    const buy  = matchCurrency(liveCurrencies, initialBuy)
    if (sell) setSellCode(sell.code)
    if (buy && buy.code !== sell?.code) setBuyCode(buy.code)
    appliedPair.current = true
  }, [liveCurrencies]) // eslint-disable-line

  const appliedSellNet = useRef(false)
  const appliedBuyNet  = useRef(false)

  useEffect(() => {
    if (sellNetworkOptions.length === 0) return
    if (sellNetwork && sellNetworkOptions.some(n => n.identifier === sellNetwork)) return
    if (!appliedSellNet.current) {
      appliedSellNet.current = true
      const pref = initialSell ? splitAsset(initialSell).network : ''
      if (pref) {
        const match = sellNetworkOptions.find(n => n.identifier.toUpperCase() === pref.toUpperCase())
        if (match) { setSellNetwork(match.identifier); return }
      }
    }
    setSellNetwork(sellNetworkOptions[0].identifier)
  }, [sellNetworkOptions]) // eslint-disable-line

  useEffect(() => {
    if (buyNetworkOptions.length === 0) return
    if (buyNetwork && buyNetworkOptions.some(n => n.identifier === buyNetwork)) return
    if (!appliedBuyNet.current) {
      appliedBuyNet.current = true
      const pref = initialBuy ? splitAsset(initialBuy).network : ''
      if (pref) {
        const match = buyNetworkOptions.find(n => n.identifier.toUpperCase() === pref.toUpperCase())
        if (match) { setBuyNetwork(match.identifier); return }
      }
    }
    setBuyNetwork(buyNetworkOptions[0].identifier)
  }, [buyNetworkOptions]) // eslint-disable-line

  const requestQuote = useRequestQuote()
  const acceptQuote  = useAcceptQuote()
  const createOrder  = useCreateOrder()
  const cancelOrder  = useCancelOrder()

  const { data: minAmountData } = useQuery({
    queryKey: ['min-amount', sellCode, buyCode, sellNetwork, buyNetwork],
    queryFn: () => NetworkApi.minAmount(sellCode!, buyCode!, sellNetwork || undefined, buyNetwork || undefined).then(r => r.data),
    enabled: !!sellCode && !!buyCode,
    staleTime: 5 * 60_000,
  })
  const minAmount: string | null = minAmountData?.min_amount ?? null

  const debouncedAmount = useDebouncedValue(amount, 400)

  const isBelowMin =
    minAmount !== null && !!amount && parseFloat(amount) > 0 && parseFloat(amount) < parseFloat(minAmount)

  const canEstimate = !!sellCode && !!buyCode && !!debouncedAmount && parseFloat(debouncedAmount) > 0 && !isBelowMin

  const { data: estimateData, isFetching: estimateLoading } = useQuery({
    queryKey: ['exchange-estimate', sellCode, buyCode, debouncedAmount, sellNetwork, buyNetwork],
    queryFn: () => NetworkApi.estimate(sellCode!, buyCode!, debouncedAmount, sellNetwork || undefined, buyNetwork || undefined).then(r => r.data),
    enabled: canEstimate,
    staleTime: 30_000,
  })

  const { data: liveOrder } = useOrder(guest ? null : (order?.order_id ?? null))
  useEffect(() => { if (liveOrder) setOrderState(liveOrder) }, [liveOrder])

  // Guest: poll GET /guest/orders/{id} with the per-order token (no SSE for guests)
  const guestToken = guest && order ? getGuestToken(order.order_id) : null
  const { data: guestLive } = useGuestOrder(guest ? (order?.order_id ?? null) : null, guestToken)
  useEffect(() => { if (guestLive) setOrderState(guestLive) }, [guestLive])

  // Guest: resume an in-progress order from this browser session
  useEffect(() => {
    if (!guest) return
    const saved = getLatestGuestOrder()
    if (!saved) return
    let cancelled = false
    GuestOrderApi.get(saved.orderId, saved.token)
      .then(r => {
        if (cancelled) return
        const o: Order = r.data.data ?? r.data
        if (['completed', 'failed', 'cancelled', 'refunded'].includes(o.status)) { clearGuestOrder(saved.orderId); return }
        setOrderState(o); goStep('deposit')
      })
      .catch(() => { if (!cancelled) clearGuestOrder(saved.orderId) })
    return () => { cancelled = true }
  }, []) // eslint-disable-line react-hooks/exhaustive-deps

  // Guest quotes live 30-120 s: tick locally so the confirm step can show expiry
  const [quoteAt, setQuoteAt] = useState(() => Date.now())
  useEffect(() => {
    if (!guest || !quote) return
    const t = setInterval(() => setNowTick(Date.now()), 1000)
    return () => clearInterval(t)
  }, [guest, quote])
  const quoteSecondsLeft = !quote ? 0
    : guest ? Math.max(0, quote.seconds_until_expiry - Math.floor((nowTick - quoteAt) / 1000))
    : quote.seconds_until_expiry
  const applyQuote = useCallback((q: Quote) => { setQuote(q); setQuoteAt(Date.now()); setNowTick(Date.now()) }, [])

  const providerCap = useCallback((r: ProviderQuoteView) => (guest ? guestCapMessage(r.guest_limit_usd, r.amount_usd) : null), [guest])
  const pickProvider = (q: Quote): string | null => {
    const sel = q.selected_provider_identifier ?? null
    if (!guest) return sel
    const rows = buildProviderRows(q)
    const selRow = rows.find(r => r.provider === sel)
    if (selRow && !providerCap(selRow)) return sel
    return rows.find(r => !providerCap(r))?.provider ?? sel
  }

  const swap = useCallback(() => {
    const tmp = sellCode; setSellCode(buyCode); setBuyCode(tmp)
    setSellNetwork(''); setBuyNetwork(''); setAmount('')
    setFlipSpin(s => !s)
  }, [sellCode, buyCode])

  const isTerminal = order && ['completed', 'refunded', 'cancelled'].includes(order.status)
  useEffect(() => { if (isTerminal && step === 'deposit') goStep('done') }, [isTerminal, step])
  useEffect(() => { if (order?.status === 'payout_verified' && step === 'deposit') goStep('done') }, [order?.status, step])

  const handleRequestQuote = async () => {
    if (!sellCode || !buyCode || !amount || parseFloat(amount) <= 0) { toast.error('Select currencies and enter an amount'); return }
    const confirmedSellNetwork = sellNetworkOptions.length > 0 && sellNetwork && sellNetworkOptions.some(n => n.identifier === sellNetwork) ? sellNetwork : undefined
    const confirmedBuyNetwork  = buyNetworkOptions.length > 0 && buyNetwork && buyNetworkOptions.some(n => n.identifier === buyNetwork) ? buyNetwork : undefined
    const result = await requestQuote.mutateAsync({ sell_asset: sellCode, buy_asset: buyCode, sell_amount: amount, sell_network: confirmedSellNetwork, buy_network: confirmedBuyNetwork })
    applyQuote(result); setSelectedProvider(pickProvider(result)); setQuoteNotice(null); setGuestError(null); goStep('quote')
  }

  /** Guest: fetch a fresh quote for the same pair/provider after expiry or a server-side rejection. */
  const refreshGuestQuote = async (notice: string) => {
    if (!quote) { goStep('select'); return }
    try {
      const result = await requestQuote.mutateAsync({
        sell_asset: quote.sell_asset, buy_asset: quote.buy_asset, sell_amount: quote.sell_amount,
        sell_network: quote.sell_network ?? undefined, buy_network: quote.buy_network ?? undefined,
        provider: selectedProvider ?? quote.selected_provider_identifier ?? undefined,
      })
      applyQuote(result); setSelectedProvider(pickProvider(result)); setQuoteNotice(notice); setGuestError(null); goStep('quote')
    } catch {
      goStep('select')
    }
  }

  const handleAccept = async () => {
    if (!quote) return
    let target = quote
    if (selectedProvider && selectedProvider !== quote.selected_provider_identifier) {
      const shown = buildProviderRows(quote).find(r => r.provider === selectedProvider)?.receive_amount ?? quote.receive_amount
      let result: Quote
      try {
        result = await requestQuote.mutateAsync({
          sell_asset: quote.sell_asset,
          buy_asset: quote.buy_asset,
          sell_amount: quote.sell_amount,
          sell_network: quote.sell_network ?? undefined,
          buy_network: quote.buy_network ?? undefined,
          provider: selectedProvider,
        })
      } catch {
        return // useRequestQuote already toasted the error
      }
      applyQuote(result); setSelectedProvider(result.selected_provider_identifier ?? null)
      if (parseFloat(result.receive_amount) !== parseFloat(shown)) {
        toast.info('Rate updated', { description: `You now receive ${result.receive_amount} ${assetDisplay(result.buy_asset, liveCurrencies).ticker}. Press Continue to confirm.` })
        return
      }
      target = result
    }
    if (guest) {
      // Guests never call /quotes/{id}/accept; POST /guest/orders consumes the quote.
      setQuoteNotice(null); setGuestError(null); goStep('accept')
      return
    }
    const accepted = await acceptQuote.mutateAsync(target.quote_id)
    setQuote(accepted); goStep('accept')
  }

  const guestValues = { destination, memo: destinationMemo, refund: refundAddress, email: guestEmail }
  const guestErrors = quote
    ? guestFieldErrors(guestValues, quote.buy_asset, quote.sell_asset, assetDisplay(quote.buy_asset, liveCurrencies).badge, assetDisplay(quote.sell_asset, liveCurrencies).badge)
    : {}

  const handleGuestCreate = async () => {
    if (!quote || guestBusy) return
    if (Object.keys(guestErrors).length > 0) { toast.error(Object.values(guestErrors)[0] as string); return }
    setGuestBusy(true); setGuestError(null)
    try {
      const res = await GuestOrderApi.create({
        quote_id: quote.quote_id,
        destination_address: destination.trim(),
        destination_memo: destinationMemo.trim() || null,
        refund_address: refundAddress.trim() || null,
        email: guestEmail.trim() || null,
      })
      const { guest_token, ...created } = res.data as Order
      if (guest_token) saveGuestToken(created.order_id, guest_token)
      setOrderState(created as Order); goStep('deposit')
    } catch (e) {
      const err = e as { response?: { status?: number; data?: { code?: string; message?: string; errors?: Record<string, string[]> } } }
      const status = err.response?.status
      const d = err.response?.data
      const code = d?.code
      if (code === 'QUOTE_EXPIRED' || code === 'QUOTE_ALREADY_ACCEPTED' || code === 'ORDER_EXISTS' || status === 404) {
        await refreshGuestQuote('Your quote expired, so we fetched a new one. Check the amount and continue.')
      } else if (code === 'RATE_CHANGED') {
        await refreshGuestQuote('The rate moved while you were confirming. Review the new amount and continue.')
      } else if (code === 'GUEST_LIMIT_EXCEEDED') {
        setGuestError({ code, message: d?.message ?? 'Amounts above the guest limit need verification.' })
      } else if (code === 'GUEST_LIMIT_UNVERIFIABLE') {
        setGuestError({ code, message: 'We could not verify the USD value of this amount, so a guest order cannot be created. Try a smaller amount or sign in.' })
      } else if (code === 'GUEST_NOT_AVAILABLE') {
        setGuestError({ code, message: 'This pair is only available on the Classic Exchange tab.' })
      } else if (code === 'GUEST_DISABLED') {
        setGuestError({ code, message: 'Guest exchange is temporarily unavailable. Please try again later or sign in.' })
      } else if (status === 429) {
        setGuestError({ code: 'RATE_LIMITED', message: 'Too many orders from this network. Please wait a while and try again.' })
      } else {
        const first = d?.errors ? Object.values(d.errors)[0]?.[0] : undefined
        setGuestError({ code, message: first ?? d?.message ?? 'Could not create the order. Please try again.' })
      }
    } finally {
      setGuestBusy(false)
    }
  }

  const handleCreateOrder = async () => {
    if (guest) { await handleGuestCreate(); return }
    if (!quote || !destination.trim()) { toast.error('Enter your destination wallet address'); return }
    const newOrder = await createOrder.mutateAsync({ quote_id: quote.quote_id, destination_address: destination.trim(), destination_memo: destinationMemo.trim() || undefined, idempotency_key: `order-${quote.quote_id}` })
    setOrderState(newOrder); goStep('deposit')
  }

  const handleCancel = async () => {
    if (!order) return
    if (guest) {
      const token = getGuestToken(order.order_id)
      if (!token) { toast.error('This order can only be cancelled from the browser session that created it.'); return }
      try {
        await GuestOrderApi.cancel(order.order_id, token)
        toast.success('Order cancelled')
        setOrderState(prev => prev ? { ...prev, status: 'cancelled' } : null); goStep('done')
      } catch (e) {
        const d = (e as { response?: { data?: { code?: string; message?: string } } }).response?.data
        toast.error(d?.code === 'ORDER_NOT_CANCELLABLE' ? 'This order can no longer be cancelled.' : (d?.message ?? 'Could not cancel the order'))
      }
      return
    }
    await cancelOrder.mutateAsync({ orderId: order.order_id, reason: 'Cancelled by customer' })
    setOrderState(prev => prev ? { ...prev, status: 'cancelled' } : null); goStep('done')
  }

  const reset = () => {
    if (guest && order) clearGuestOrder(order.order_id)
    goStep('select')
    setSellCode(matchCurrency(liveCurrencies, 'BTC')?.code ?? null)
    setBuyCode(matchCurrency(liveCurrencies, 'ETH')?.code ?? null)
    setAmount('')
    setSellNetwork(''); setBuyNetwork(''); setQuote(null); setOrderState(null)
    setDestination(''); setDestinationMemo(''); setRefundAddress(''); setGuestEmail('')
    setGuestError(null); setQuoteNotice(null)
  }
  // ── CTA disabled state ────────────────────────────────────────────────────
  const ctaDisabled = !sellCode || !buyCode || !amount || requestQuote.isPending ||
    (minAmount !== null && !!amount && parseFloat(amount) > 0 && parseFloat(amount) < parseFloat(minAmount))

  // ── Coin button renderer ──────────────────────────────────────────────────
  const CoinBtn = ({ side }: { side: 'sell' | 'buy' }) => {
    const c = side === 'sell' ? sellCurr : buyCurr
    const code = side === 'sell' ? sellCode : buyCode
    const net  = side === 'sell' ? sellNetwork : buyNetwork
    if (!c || !code) {
      return (
        <button type="button" onClick={() => { setPickerSide(side); setPickerOpen(true) }}
          style={{ background: 'var(--sd-gold)', color: 'var(--sd-gold-ink)', border: 0, borderRadius: 999, padding: '10px 16px', fontWeight: 700, fontSize: 15, cursor: 'pointer', flexShrink: 0 }}>
          Select coin
        </button>
      )
    }
    return (
      <button type="button" onClick={() => { setPickerSide(side); setPickerOpen(true) }}
        aria-label={`Choose ${side === 'sell' ? 'coin to send' : 'coin to receive'}`}
        style={{ display: 'flex', alignItems: 'center', gap: 9, background: 'var(--sd-card)', border: '1px solid var(--sd-line)', borderRadius: 999, padding: '6px 12px 6px 6px', fontWeight: 700, fontSize: 16, flexShrink: 0, cursor: 'pointer', transition: 'border-color .15s' }}
        onMouseEnter={e => (e.currentTarget.style.borderColor = 'var(--sd-gold)')}
        onMouseLeave={e => (e.currentTarget.style.borderColor = 'var(--sd-line)')}>
        <CurrencyAvatar currency={c} size={32} />
        <span style={{ lineHeight: 1.1, textAlign: 'left', color: 'var(--sd-text)' }}>
          {assetDisplay(code, liveCurrencies).ticker}
          {(assetDisplay(code, liveCurrencies).badge || net) && <span style={{ display: 'block', fontSize: 11, color: 'var(--sd-faint)', fontWeight: 600, lineHeight: 1.2, marginTop: 2 }}>{net || assetDisplay(code, liveCurrencies).badge}</span>}
        </span>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--sd-muted)" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round"><path d="M6 9l6 6 6-6"/></svg>
      </button>
    )
  }

  return (
    <div ref={rootRef} className="sd-root" style={{ fontFamily: 'Manrope, system-ui, sans-serif', minWidth: 0 } as React.CSSProperties}>
      {/* CSS vars + keyboard focus ring (inline styles cannot express :focus-visible) */}
      <style>{`:root{${SWAPDESK_VARS}}
.sd-root button:focus-visible,.sd-root a:focus-visible,.sd-root input:focus-visible,.sd-root [role=radio]:focus-visible{outline:2px solid var(--sd-gold)!important;outline-offset:2px}
.sd-root input{outline:none}
.sd-root input::placeholder{color:var(--sd-faint)}
.sd-root button:disabled{cursor:not-allowed}`}</style>

      {/* Picker modal */}
      <CurrencyPickerModal
        open={pickerOpen}
        title={pickerSide === 'sell' ? 'You send' : 'You receive'}
        currencies={liveCurrencies}
        selected={pickerSide === 'sell' ? sellCode : buyCode}
        excluded={pickerSide === 'sell' ? buyCode : sellCode}
        onSelect={code => {
          if (pickerSide === 'sell') {
            if (code === buyCode) setBuyCode(sellCode)
            setSellCode(code)
          } else {
            if (code === sellCode) setSellCode(buyCode)
            setBuyCode(code)
          }
        }}
        onClose={() => setPickerOpen(false)}
      />

      {/* Step progress */}
      {step !== 'done' && <StepDots step={step} compact={compact} />}

      {/* ── SELECT ─────────────────────────────────────────────────────── */}
      {step === 'select' && (
        <div>
          <h1 style={{ fontSize: 26, letterSpacing: '-.02em', margin: '0 0 4px', fontWeight: 800, color: 'var(--sd-text)' }}>Swap crypto</h1>
          <p style={{ margin: '0 0 18px', color: 'var(--sd-muted)', fontSize: 14, display: 'flex', alignItems: 'center', gap: 8 }}>
            <span style={{ display: 'inline-flex', alignItems: 'center', gap: 6, fontSize: 12, color: 'var(--sd-ok)', fontWeight: 700 }}>
              <i style={{ width: 7, height: 7, borderRadius: '50%', background: 'var(--sd-ok)', display: 'block', flexShrink: 0 }} />
              Rates live
            </span>
            <span>Pick a pair, enter an amount, get a quote.</span>
          </p>

          {/* Swap card */}
          <div style={{ background: 'var(--sd-card)', border: '1px solid var(--sd-line)', borderRadius: 22, padding: 10, boxShadow: 'var(--sd-shadow)' }}>

            {/* Send box */}
            <div id="box-from" style={{ background: 'var(--sd-field)', border: `1px solid ${isBelowMin ? 'var(--sd-err)' : 'transparent'}`, borderRadius: 16, padding: '14px 16px 12px', transition: 'border-color .15s' }}
              onFocusCapture={e => { const el = document.getElementById('box-from'); if (el) el.style.borderColor = 'var(--sd-gold)' }}
              onBlurCapture={e => { const el = document.getElementById('box-from'); if (el) el.style.borderColor = isBelowMin ? 'var(--sd-err)' : 'transparent' }}>
              <div style={{ display: 'flex', justifyContent: 'space-between', color: 'var(--sd-muted)', fontSize: 13, fontWeight: 600 }}>
                <span>You send</span>
                <span style={{ color: 'var(--sd-faint)' }}>{sellCurr?.name ?? ''}</span>
              </div>
              <div style={{ display: 'flex', alignItems: 'center', gap: 10, marginTop: 6 }}>
                <input
                  type="number" inputMode="decimal" min="0" step="any" placeholder="0.00"
                  value={amount} onChange={e => setAmount(e.target.value)}
                  aria-label="Amount to send"
                  style={{ flex: 1, minWidth: 0, background: 'transparent', border: 0, outline: 'none', color: 'var(--sd-text)', font: '700 32px/1.2 Manrope,sans-serif', letterSpacing: '-.02em', fontVariantNumeric: 'tabular-nums', padding: 0, width: '100%' }}
                />
                <CoinBtn side="sell" />
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginTop: 6, fontSize: 13, color: 'var(--sd-faint)', minHeight: 20 }}>
                <span>
                  {isBelowMin
                    ? <span style={{ color: 'var(--sd-err)', fontWeight: 600 }}>Minimum: {minAmount} {assetDisplay(sellCode, liveCurrencies).ticker}</span>
                    : ''}
                </span>
                <span>
                  {minAmount && !isBelowMin && (
                    <button type="button" onClick={() => setAmount(minAmount)}
                      style={{ color: 'var(--sd-gold)', fontSize: 12, fontWeight: 600, background: 'none', border: 0, cursor: 'pointer' }}>
                      Min: {minAmount}
                    </button>
                  )}
                </span>
              </div>
            </div>

            {/* Flip button — inline between boxes, always correctly centred */}
            <div style={{ display: 'flex', justifyContent: 'center', alignItems: 'center', height: 0, position: 'relative', zIndex: 2, margin: 0 }}>
              <button type="button" onClick={swap} aria-label="Swap send and receive coins"
                style={{ width: 40, height: 40, borderRadius: 12, background: 'var(--sd-card)', border: '4px solid var(--sd-card)', outline: '1px solid var(--sd-line)', display: 'grid', placeItems: 'center', color: 'var(--sd-gold)', cursor: 'pointer', transition: 'transform .25s, background .15s', transform: `rotate(${flipSpin ? 180 : 0}deg)`, position: 'absolute' }}
                onMouseEnter={e => { (e.currentTarget as HTMLButtonElement).style.background = 'var(--sd-gold)'; (e.currentTarget as HTMLButtonElement).style.color = 'var(--sd-gold-ink)' }}
                onMouseLeave={e => { (e.currentTarget as HTMLButtonElement).style.background = 'var(--sd-card)'; (e.currentTarget as HTMLButtonElement).style.color = 'var(--sd-gold)' }}>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.3" strokeLinecap="round" strokeLinejoin="round"><path d="M7 4v14M7 18l-3-3M7 18l3-3M17 20V6M17 6l-3 3M17 6l3 3"/></svg>
              </button>
            </div>

            {/* Receive box */}
            <div style={{ background: 'var(--sd-field)', border: '1px solid transparent', borderRadius: 16, padding: '14px 16px 12px', marginTop: 4 }}>
              <div style={{ display: 'flex', justifyContent: 'space-between', color: 'var(--sd-muted)', fontSize: 13, fontWeight: 600 }}>
                <span>You receive (estimated)</span>
                <span style={{ color: 'var(--sd-faint)' }}>{buyCurr?.name ?? ''}</span>
              </div>
              <div style={{ display: 'flex', alignItems: 'center', gap: 10, marginTop: 6 }}>
                <div style={{ flex: 1, minWidth: 0, color: 'var(--sd-text)', font: '700 32px/1.2 Manrope,sans-serif', letterSpacing: '-.02em', fontVariantNumeric: 'tabular-nums', padding: 0 }}>
                  {estimateLoading
                    ? <span style={{ fontSize: 18, color: 'var(--sd-faint)', fontWeight: 500 }}>Estimating…</span>
                    : estimateData?.estimated_amount
                      ? <span title={estimateData.estimated_amount} style={{ color: 'var(--sd-ok)', display: 'block', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{estimateData.estimated_amount}</span>
                      : <span style={{ color: 'var(--sd-faint)' }}>0.00</span>}
                </div>
                <CoinBtn side="buy" />
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginTop: 6, fontSize: 13, color: 'var(--sd-faint)', minHeight: 20 }}>
                <span>
                  {estimateData?.rate ? `1 ${assetDisplay(sellCode, liveCurrencies).ticker} ≈ ${formatRate(estimateData.rate)} ${assetDisplay(buyCode, liveCurrencies).ticker}` : ''}
                </span>
                <span>
                  {estimateData?.provider && (
                    <span style={{ fontSize: 11, color: 'var(--sd-faint)' }}>via {estimateData.provider}</span>
                  )}
                </span>
              </div>
            </div>

            {/* Popular chips */}
            <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', margin: '12px 6px 4px', alignItems: 'center' }}>
              <span style={{ fontSize: 13, color: 'var(--sd-faint)', marginRight: 2, fontWeight: 600 }}>Popular</span>
              {POPULAR.map(id => {
                const on = id === sellCode?.split('-')[0]
                return (
                  <button key={id} type="button"
                    onClick={() => {
                      const c = liveCurrencies.find(x => x.code === id || x.code.startsWith(id + '-'))
                      if (c) { if (c.code === buyCode) setBuyCode(sellCode); setSellCode(c.code) }
                    }}
                    style={{ border: `1px solid ${on ? 'var(--sd-gold)' : 'var(--sd-line)'}`, background: on ? 'var(--sd-gold-soft)' : 'transparent', borderRadius: 999, padding: '5px 12px', fontSize: 13, fontWeight: 700, color: on ? 'var(--sd-gold)' : 'var(--sd-muted)', cursor: 'pointer' }}>
                    {id}
                  </button>
                )
              })}
            </div>

            {/* Info panel */}
            <div style={{ margin: '10px 6px 6px', padding: '12px 14px', border: '1px dashed var(--sd-line)', borderRadius: 14, display: 'grid', gap: 8, fontSize: 14, opacity: canEstimate ? 1 : .55 }}>
              <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, color: 'var(--sd-muted)' }}>
                <span>Rate</span>
                <b style={{ color: 'var(--sd-text)', fontVariantNumeric: 'tabular-nums' }}>
                  {estimateData?.rate && sellCode && buyCode ? `1 ${assetDisplay(sellCode, liveCurrencies).ticker} ≈ ${formatRate(estimateData.rate)} ${assetDisplay(buyCode, liveCurrencies).ticker}` : '—'}
                </b>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, color: 'var(--sd-muted)' }}>
                <span>Platform fee</span>
                <b style={{ color: 'var(--sd-text)', fontVariantNumeric: 'tabular-nums' }}>0%</b>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, color: 'var(--sd-muted)' }}>
                <span>Estimated time</span>
                <b style={{ color: 'var(--sd-text)' }}>5–15 min</b>
              </div>
            </div>

            {/* Network selectors */}
            {(sellNetworkOptions.length > 0 || buyNetworkOptions.length > 0) && (
              <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 12, margin: '6px 6px 0' }}>
                <NetworkSelect label="Send network" networks={sellNetworkOptions} value={sellNetwork} onChange={setSellNetwork} />
                <NetworkSelect label="Receive network" networks={buyNetworkOptions} value={buyNetwork} onChange={setBuyNetwork} />
              </div>
            )}

            {/* CTA */}
            <button type="button" onClick={handleRequestQuote} disabled={ctaDisabled}
              style={{ width: 'calc(100% - 12px)', margin: '10px 6px 6px', padding: 16, borderRadius: 14, border: 0, fontWeight: 800, fontSize: 16, background: ctaDisabled ? 'var(--sd-line)' : 'var(--sd-gold)', color: ctaDisabled ? 'var(--sd-faint)' : 'var(--sd-gold-ink)', cursor: ctaDisabled ? 'not-allowed' : 'pointer', transition: 'filter .15s' }}>
              {requestQuote.isPending ? 'Getting live quote…' : ctaDisabled ? 'Enter an amount' : 'Get live quote →'}
            </button>
          </div>

          <p style={{ textAlign: 'center', color: 'var(--sd-faint)', fontSize: 12.5, marginTop: 14 }}>
            Rates sourced live from provider APIs. Final rate locked at acceptance.
          </p>
        </div>
      )}

      {/* ── QUOTE ──────────────────────────────────────────────────────── */}
      {step === 'quote' && quote && (() => {
        const rows = buildProviderRows(quote)
        const activeId = selectedProvider ?? quote.selected_provider_identifier
        const activeRow = rows.find(r => r.provider === activeId) ?? rows.find(r => r.is_selected) ?? rows[0]
        const activeLabel = activeRow ? (activeRow.name || PROVIDER_META[activeRow.provider]?.label || activeRow.provider) : (activeId ? (PROVIDER_META[activeId]?.label ?? activeId) : null)
        const sellD = assetDisplay(quote.sell_asset, liveCurrencies)
        const buyD  = assetDisplay(quote.buy_asset, liveCurrencies)

        const displayReceive = activeRow ? activeRow.receive_amount : quote.receive_amount
        const displayRate = `1 ${sellD.ticker} ≈ ${formatRate(activeRow ? activeRow.rate : quote.rate)} ${buyD.ticker}`
        const displayRateType = activeRow?.rate_type === 'fixed' ? 'Fixed' : 'Floating'
        const displayEta = activeRow?.eta_minutes != null ? `~${activeRow.eta_minutes} min` : null

        const activeCap = activeRow ? providerCap(activeRow) : null
        const allCapped = guest && rows.length > 0 && rows.every(r => !!providerCap(r))
        const bestAmount = Math.max(0, ...rows.map(r => parseFloat(r.receive_amount) || 0))
        const sortedRows = [...rows].sort((a, b) => {
          const byAmount = parseFloat(b.receive_amount) - parseFloat(a.receive_amount)
          if (providerSort === 'best') return byAmount
          const ea = a.eta_minutes ?? Number.POSITIVE_INFINITY
          const eb = b.eta_minutes ?? Number.POSITIVE_INFINITY
          if (ea !== eb) return ea < eb ? -1 : 1
          return byAmount
        })
        const expired = quoteSecondsLeft <= 0
        const continueDisabled = acceptQuote.isPending || requestQuote.isPending || expired || !!activeCap || allCapped
        const guestLimit = guest ? (activeRow?.guest_limit_usd ?? quote.guest_limit_usd ?? null) : null
        return (
          <div>
            <h1 style={{ fontSize: 26, letterSpacing: '-.02em', margin: '0 0 4px', fontWeight: 800, color: 'var(--sd-text)' }}>Choose your provider</h1>
            <p style={{ margin: '0 0 16px', color: 'var(--sd-muted)', fontSize: 14, overflowWrap: 'anywhere' }}>
              {rows.length} provider{rows.length !== 1 ? 's' : ''} quoted{' '}
              {quote.sell_amount} {sellD.ticker} → {buyD.ticker}. We pre-selected the best rate.
            </p>

            {quoteNotice && (
              <div role="status" style={{ margin: '0 0 12px', padding: '10px 14px', borderRadius: 12, background: 'var(--sd-gold-soft)', border: '1px solid rgba(232,184,48,.35)', color: 'var(--sd-text)', fontSize: 13.5, lineHeight: 1.4 }}>
                {quoteNotice}
              </div>
            )}

            {allCapped && (
              <div role="alert" style={{ margin: '0 0 12px', padding: '12px 14px', borderRadius: 12, background: 'rgba(255,123,114,.08)', border: '1px solid rgba(255,123,114,.35)', color: 'var(--sd-text)', fontSize: 13.5, lineHeight: 1.4 }}>
                <b style={{ color: 'var(--sd-err)' }}>This amount is above the guest limit.</b>{' '}
                {guestLimit != null ? `Amounts above ${formatUsd(guestLimit)} need verification. ` : ''}
                Reduce the amount or <a href="/auth" style={{ color: 'var(--sd-gold)', fontWeight: 700 }}>sign in</a> to continue.
              </div>
            )}

            {/* Summary + providers: side by side only when the container is wide enough */}
            <div style={{ display: 'grid', gridTemplateColumns: wide ? 'minmax(0,5fr) minmax(0,6fr)' : 'minmax(0,1fr)', gap: 14, alignItems: 'start' }}
              data-testid="quote-split" data-layout={wide ? 'split' : 'stacked'}>

              {/* ── Summary card ── */}
              <div style={{ background: 'var(--sd-card)', border: '1px solid var(--sd-line)', borderRadius: 22, padding: 10, boxShadow: 'var(--sd-shadow)', position: wide ? 'sticky' : 'static', top: 16, order: wide ? 0 : 1, minWidth: 0 }}>

                {/* Amount summary: stacked rows so long amounts never collide with the arrow */}
                <div style={{ padding: '12px 14px', background: 'var(--sd-field)', borderRadius: 16, marginBottom: 4 }}>
                  <AmountLine label="You send" amount={quote.sell_amount} ticker={sellD.ticker} badge={sellD.badge} currency={sellCurr} tone="text" />
                  <div style={{ display: 'flex', alignItems: 'center', gap: 10, margin: '6px 0' }} aria-hidden="true">
                    <span style={{ flex: 1, height: 1, background: 'var(--sd-line)' }} />
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--sd-gold)" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round"><path d="M12 5v14M6 13l6 6 6-6"/></svg>
                    <span style={{ flex: 1, height: 1, background: 'var(--sd-line)' }} />
                  </div>
                  <AmountLine label="You receive" amount={displayReceive} ticker={buyD.ticker} badge={buyD.badge} currency={buyCurr} tone="ok" />
                </div>

                {/* Breakdown */}
                <div style={{ margin: '8px 4px 4px', padding: '10px 14px', border: '1px dashed var(--sd-line)', borderRadius: 14 }}>
                  {activeLabel && <InfoRow label="Provider" value={activeLabel} />}
                  <InfoRow label="Rate" value={displayRate} />
                  <InfoRow label="Rate type" value={displayRateType} />
                  {displayEta && <InfoRow label="Estimated time" value={displayEta} />}
                  {activeRow && parseFloat(activeRow.provider_fee) > 0 && (
                    <InfoRow label="Provider fee" value={`${parseFloat(activeRow.provider_fee).toFixed(8).replace(/\.?0+$/, '')} ${buyD.ticker}`} />
                  )}
                  <InfoRow label="Platform fee" value={parseFloat(quote.platform_fee ?? '0') > 0 ? `− ${quote.platform_fee} ${buyD.ticker}` : '0 (free)'} />
                  {parseFloat(quote.network_cost) > 0 && <InfoRow label="Network cost" value={`${quote.network_cost} ${sellD.ticker}`} />}
                  <InfoRow label="You receive" value={`${fmtAmount(displayReceive, 8)} ${buyD.ticker}`} highlight />
                </div>

                {/* Countdown */}
                <div style={{ margin: '4px 4px 0' }}>
                  {guest
                    ? <QuoteTimer left={quoteSecondsLeft} total={quote.seconds_until_expiry} />
                    : <CountdownBar seconds={quote.seconds_until_expiry} totalSeconds={quote.seconds_until_expiry} />}
                </div>

                {activeCap && (
                  <p role="alert" style={{ margin: '10px 6px 0', fontSize: 13, lineHeight: 1.4, color: 'var(--sd-gold)', fontWeight: 700 }}>
                    {activeCap}. Choose another provider, reduce the amount, or{' '}
                    <a href="/auth" style={{ color: 'var(--sd-gold)', textDecoration: 'underline' }}>sign in</a>.
                  </p>
                )}

                {/* Buttons */}
                <div style={{ display: 'flex', gap: 8, margin: '12px 4px 4px' }}>
                  <button type="button" onClick={() => goStep('select')}
                    style={{ flex: '1 1 0', minWidth: 0, padding: '14px 8px', borderRadius: 14, border: '1px solid var(--sd-line)', background: 'transparent', color: 'var(--sd-muted)', fontWeight: 700, fontSize: 14, cursor: 'pointer' }}>
                    Change amount
                  </button>
                  <button type="button" onClick={handleAccept} disabled={continueDisabled}
                    style={{ flex: '2 1 0', minWidth: 0, padding: '14px 8px', borderRadius: 14, border: 0, background: continueDisabled ? 'var(--sd-line)' : 'var(--sd-gold)', color: continueDisabled ? 'var(--sd-muted)' : 'var(--sd-gold-ink)', fontWeight: 800, fontSize: 15, cursor: continueDisabled ? 'not-allowed' : 'pointer', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                    {requestQuote.isPending ? 'Updating rate…' : acceptQuote.isPending ? 'Accepting…' : expired ? 'Quote expired' : `Continue with ${activeLabel ?? '…'}`}
                  </button>
                </div>

                {expired && (
                  <button type="button" onClick={handleRequestQuote}
                    style={{ width: '100%', padding: '8px 0', background: 'transparent', border: 0, color: 'var(--sd-gold)', fontSize: 13, fontWeight: 700, cursor: 'pointer', textDecoration: 'underline' }}>
                    Get a new quote
                  </button>
                )}
              </div>

              {/* ── Provider list ── */}
              <div style={{ background: 'var(--sd-card)', border: '1px solid var(--sd-line)', borderRadius: 22, padding: 10, boxShadow: 'var(--sd-shadow)', order: wide ? 0 : -1, minWidth: 0 }}>
                <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: 8, padding: '8px 6px 10px' }}>
                  <h2 style={{ margin: 0, fontSize: 17, fontWeight: 800, color: 'var(--sd-text)' }}>Providers</h2>
                  <div style={{ display: 'flex', gap: 6 }}>
                    {(['best', 'fast'] as const).map(s => (
                      <button key={s} type="button" onClick={() => setProviderSort(s)} aria-pressed={providerSort === s}
                        style={{ border: `1px solid ${providerSort === s ? 'var(--sd-gold)' : 'var(--sd-line)'}`, background: providerSort === s ? 'var(--sd-gold-soft)' : 'transparent', borderRadius: 999, padding: '5px 12px', fontSize: 13, fontWeight: 700, color: providerSort === s ? 'var(--sd-gold)' : 'var(--sd-muted)', cursor: 'pointer' }}>
                        {s === 'best' ? 'Best rate' : 'Fastest'}
                      </button>
                    ))}
                  </div>
                </div>

                <div style={{ display: 'grid', gap: 6 }} role="radiogroup" aria-label="Select provider">
                  {sortedRows.map(row => {
                    const id = row.provider
                    const meta = PROVIDER_META[id] ?? { label: row.name || id, color: '#6B7280' }
                    const amt = parseFloat(row.receive_amount)
                    return (
                      <ProviderRow key={id}
                        label={row.name || meta.label} color={meta.color} logoUrl={row.logo_url}
                        isSelected={activeRow?.provider === id} isBest={row.is_best}
                        rateType={row.rate_type} etaMinutes={row.eta_minutes}
                        receiveAmount={row.receive_amount} rate={formatRate(row.rate)}
                        sellTicker={sellD.ticker} buyTicker={buyD.ticker}
                        diffPct={bestAmount > 0 ? ((amt / bestAmount) - 1) * 100 : 0}
                        capMessage={providerCap(row)}
                        onSelect={() => setSelectedProvider(id)}
                      />
                    )
                  })}
                  {rows.length === 0 && (
                    <div style={{ padding: '20px 14px', color: 'var(--sd-muted)', fontSize: 13, textAlign: 'center' }}>
                      Quote via <ProviderBadge identifier={quote.selected_provider_identifier} />
                    </div>
                  )}
                </div>
                {guest && guestLimit != null && (
                  <p style={{ margin: '10px 6px 4px', fontSize: 12.5, color: 'var(--sd-faint)', lineHeight: 1.4 }}>
                    Guest orders: no account or KYC up to {formatUsd(guestLimit)} per order with the selected provider.
                  </p>
                )}
              </div>
            </div>
          </div>
        )
      })()}

      {/* ── ACCEPT (confirm) ───────────────────────────────────────────── */}
      {step === 'accept' && quote && (() => {
        const sellD = assetDisplay(quote.sell_asset, liveCurrencies)
        const buyD  = assetDisplay(quote.buy_asset, liveCurrencies)
        const providerId = selectedProvider ?? quote.selected_provider_identifier
        const providerLabel = providerId ? (PROVIDER_META[providerId]?.label ?? providerId) : null
        const expired = quoteSecondsLeft <= 0
        const hasErrors = Object.keys(guestErrors).length > 0
        const busy = guest ? guestBusy : createOrder.isPending
        const createDisabled = guest ? (busy || hasErrors || expired) : (!destination.trim() || busy)
        return (
        <div>
          <h1 style={{ fontSize: 26, letterSpacing: '-.02em', margin: '0 0 4px', fontWeight: 800, color: 'var(--sd-text)' }}>
            {guest ? 'Confirm your order' : 'Where should we send it?'}
          </h1>
          <p style={{ margin: '0 0 18px', color: 'var(--sd-muted)', fontSize: 14, overflowWrap: 'anywhere' }}>
            You will receive about <b style={{ color: 'var(--sd-text)' }}>{fmtAmount(quote.receive_amount, 8)} {buyD.ticker}</b>
            {buyD.badge ? ` on ${buyD.badge}` : ''}.
          </p>

          <div style={{ background: 'var(--sd-card)', border: '1px solid var(--sd-line)', borderRadius: 22, padding: 10, boxShadow: 'var(--sd-shadow)' }}>
            {/* Order summary */}
            <div style={{ padding: '10px 14px', background: 'var(--sd-field)', borderRadius: 14, marginBottom: 8 }} data-testid="confirm-summary">
              <AmountLine label="You send" amount={quote.sell_amount} ticker={sellD.ticker} badge={sellD.badge} currency={sellCurr} tone="text" compact />
              <div style={{ height: 8 }} />
              <AmountLine label="You receive" amount={quote.receive_amount} ticker={buyD.ticker} badge={buyD.badge} currency={buyCurr} tone="ok" compact />
              <div style={{ display: 'flex', alignItems: 'center', flexWrap: 'wrap', gap: 6, marginTop: 10 }}>
                {providerLabel && <InfoChip>Provider: {providerLabel}</InfoChip>}
                <InfoChip tone="ok">{guest ? 'Rate locked on order' : 'Rate locked'}</InfoChip>
              </div>
              {guest && <div style={{ marginTop: 8 }}><QuoteTimer left={quoteSecondsLeft} total={quote.seconds_until_expiry} /></div>}
            </div>

            {guest ? (
              <GuestConfirmFields
                values={guestValues}
                onChange={p => {
                  if (p.destination !== undefined) setDestination(p.destination)
                  if (p.memo !== undefined) setDestinationMemo(p.memo)
                  if (p.refund !== undefined) setRefundAddress(p.refund)
                  if (p.email !== undefined) setGuestEmail(p.email)
                }}
                buyTicker={buyD.ticker} buyNetworkLabel={buyD.badge} sellTicker={sellD.ticker}
                errors={guestErrors}
              />
            ) : (
              <>
                <div style={{ margin: '10px 6px 0' }}>
                  <label htmlFor="dest-address" style={{ fontSize: 13, color: 'var(--sd-muted)', fontWeight: 600, display: 'block', marginBottom: 6 }}>
                    Your {buyD.ticker} address{buyD.badge ? ` (${buyD.badge})` : ''}
                  </label>
                  <input id="dest-address" type="text" placeholder={`Paste your ${buyD.ticker} address…`}
                    value={destination} onChange={e => setDestination(e.target.value)}
                    style={{ width: '100%', background: 'var(--sd-field)', border: '1px solid var(--sd-line)', borderRadius: 12, padding: '13px 14px', color: 'var(--sd-text)', font: '600 15px Manrope,sans-serif', boxSizing: 'border-box' }}
                  />
                </div>
                <div style={{ margin: '10px 6px 0' }}>
                  <label htmlFor="dest-memo" style={{ fontSize: 13, color: 'var(--sd-muted)', fontWeight: 600, display: 'block', marginBottom: 6 }}>
                    Memo / Tag <span style={{ color: 'var(--sd-faint)', fontWeight: 400 }}>(optional)</span>
                  </label>
                  <input id="dest-memo" type="text" placeholder="Optional — only if required by your wallet"
                    value={destinationMemo} onChange={e => setDestinationMemo(e.target.value)}
                    style={{ width: '100%', background: 'var(--sd-field)', border: '1px solid var(--sd-line)', borderRadius: 12, padding: '11px 14px', color: 'var(--sd-text)', font: '600 14px Manrope,sans-serif', boxSizing: 'border-box' }}
                  />
                </div>
              </>
            )}

            {guestError && (
              <div role="alert" style={{ margin: '12px 6px 0', padding: '12px 14px', borderRadius: 12, background: 'rgba(255,123,114,.08)', border: '1px solid rgba(255,123,114,.35)', color: 'var(--sd-text)', fontSize: 13.5, lineHeight: 1.4, overflowWrap: 'anywhere' }}>
                <b style={{ color: 'var(--sd-err)', display: 'block', marginBottom: 2 }}>
                  {guestError.code === 'GUEST_LIMIT_EXCEEDED' ? 'Verification needed for this amount' : 'Could not create the order'}
                </b>
                {guestError.message}
                {(guestError.code === 'GUEST_LIMIT_EXCEEDED' || guestError.code === 'GUEST_LIMIT_UNVERIFIABLE' || guestError.code === 'GUEST_DISABLED') && (
                  <> <a href="/auth" style={{ color: 'var(--sd-gold)', fontWeight: 700 }}>Sign in</a></>
                )}
              </div>
            )}

            <p style={{ textAlign: 'left', margin: '12px 6px 4px', color: 'var(--sd-faint)', fontSize: 12.5, lineHeight: 1.4 }}>
              ⚠ Double-check the address and network. Crypto transfers cannot be reversed.
            </p>

            {guest && expired ? (
              <div style={{ margin: '8px 6px 6px' }}>
                <button type="button" onClick={() => refreshGuestQuote('Your quote expired, so we fetched a new one. Check the amount and continue.')} disabled={requestQuote.isPending}
                  style={{ width: '100%', padding: '14px 0', borderRadius: 14, border: 0, background: 'var(--sd-gold)', color: 'var(--sd-gold-ink)', fontWeight: 800, fontSize: 15, cursor: 'pointer' }}>
                  {requestQuote.isPending ? 'Getting a new quote…' : 'Quote expired. Get a new quote'}
                </button>
              </div>
            ) : (
              <div style={{ display: 'flex', gap: 8, margin: '8px 6px 6px' }}>
                <button type="button" onClick={() => goStep('quote')}
                  style={{ flex: '1 1 0', minWidth: 0, padding: '14px 0', borderRadius: 14, border: '1px solid var(--sd-line)', background: 'transparent', color: 'var(--sd-muted)', fontWeight: 700, fontSize: 15, cursor: 'pointer' }}>
                  ← Back
                </button>
                <button type="button" onClick={handleCreateOrder} disabled={createDisabled}
                  style={{ flex: '2 1 0', minWidth: 0, padding: '14px 0', borderRadius: 14, border: 0, background: createDisabled ? 'var(--sd-line)' : 'var(--sd-gold)', color: createDisabled ? 'var(--sd-muted)' : 'var(--sd-gold-ink)', fontWeight: 800, fontSize: 16, cursor: createDisabled ? 'not-allowed' : 'pointer' }}>
                  {busy ? 'Creating order…' : 'Create order →'}
                </button>
              </div>
            )}
          </div>
        </div>
        )
      })()}

      {/* ── DEPOSIT ────────────────────────────────────────────────────── */}
      {step === 'deposit' && order && (() => {
        const sellD = assetDisplay(order.sell_asset, liveCurrencies)
        const buyD  = assetDisplay(order.buy_asset, liveCurrencies)
        const dep = order.deposit_instructions
        const depNetwork = dep?.network ?? sellD.badge
        // Guest manual review (backend flag, default off): never show deposit UI for this order.
        const manualReview = isGuestManualReview(order) && order.status === 'awaiting_deposit'
        return (
        <div>
          <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: 8, marginBottom: 16 }}>
            <h1 style={{ fontSize: 22, letterSpacing: '-.02em', margin: 0, fontWeight: 800, color: 'var(--sd-text)' }}>{manualReview ? GUEST_MANUAL_REVIEW_TITLE : 'Send your funds'}</h1>
            <div style={{ display: 'flex', alignItems: 'center', flexWrap: 'wrap', gap: 8 }}>
              <ProviderBadge identifier={order.provider ?? quote?.selected_provider_identifier} />
              <OrderStatusBadge status={order.status} />
            </div>
          </div>

          <div style={{ background: 'var(--sd-card)', border: '1px solid var(--sd-line)', borderRadius: 22, padding: 10, boxShadow: 'var(--sd-shadow)' }}>
            {order.status === 'failed' ? (
              <div role="alert" style={{ margin: '6px', padding: 16, background: 'rgba(255,123,114,.08)', border: '1px solid rgba(255,123,114,.3)', borderRadius: 14 }}>
                <p style={{ color: 'var(--sd-err)', fontWeight: 700, fontSize: 14, margin: '0 0 8px' }}>Order could not be provisioned</p>
                <p style={{ color: 'var(--sd-muted)', fontSize: 13, margin: '0 0 12px' }}>
                  {order.events?.slice(-1)[0]?.reason ?? 'The provider rejected this order. Please try again.'}
                </p>
                <button type="button" onClick={reset}
                  style={{ width: '100%', padding: '12px 0', borderRadius: 12, border: 0, background: 'var(--sd-gold)', color: 'var(--sd-gold-ink)', fontWeight: 800, fontSize: 15, cursor: 'pointer' }}>
                  Try again
                </button>
              </div>
            ) : manualReview ? (
              <GuestManualReviewNotice orderId={order.order_id} messageKey={order.manual_review_message_key}
                onCancel={handleCancel} cancelling={cancelOrder.isPending} />
            ) : dep ? (
              <div style={{ margin: '6px', padding: 16, background: 'var(--sd-field)', borderRadius: 14 }}>
                <p style={{ color: 'var(--sd-gold)', fontWeight: 700, fontSize: 14, margin: '0 0 12px', lineHeight: 1.4, overflowWrap: 'anywhere' }}>
                  Send exactly <span style={{ fontFamily: 'monospace' }}>{order.sell_amount} {sellD.ticker}</span>{depNetwork ? ` (${depNetwork})` : ''} to this address
                </p>
                <CopyBox label="Amount to send" value={order.sell_amount} suffix={sellD.ticker} />
                <div style={{ height: 10 }} />
                <CopyBox label="Deposit address" value={dep.address} />
                {dep.memo && (
                  <div style={{ marginTop: 10 }}>
                    <CopyBox label="Memo / Tag (required)" value={dep.memo} />
                  </div>
                )}
                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(120px, 1fr))', gap: 8, marginTop: 12 }}>
                  <div style={{ background: 'var(--sd-bg)', borderRadius: 10, padding: '10px 12px', minWidth: 0 }}>
                    <p style={{ margin: 0, fontSize: 11, color: 'var(--sd-faint)' }}>Asset</p>
                    <p style={{ margin: 0, fontFamily: 'monospace', fontWeight: 700, color: 'var(--sd-text)', fontSize: 13, overflowWrap: 'anywhere' }}>{assetDisplay(dep.asset, liveCurrencies).ticker || sellD.ticker}</p>
                  </div>
                  <div style={{ background: 'var(--sd-bg)', borderRadius: 10, padding: '10px 12px', minWidth: 0 }}>
                    <p style={{ margin: 0, fontSize: 11, color: 'var(--sd-faint)' }}>Network</p>
                    <p style={{ margin: 0, fontFamily: 'monospace', fontWeight: 700, color: 'var(--sd-text)', fontSize: 13, overflowWrap: 'anywhere' }}>{depNetwork ?? '—'}</p>
                  </div>
                </div>
                <p style={{ margin: '12px 0 0', fontSize: 12.5, color: 'var(--sd-muted)', lineHeight: 1.4 }}>
                  Send only {sellD.ticker}{depNetwork ? ` on the ${depNetwork} network` : ''}. Other assets or networks may be lost. Send the exact amount in a single transfer.
                </p>
              </div>
            ) : (
              <div role="status" style={{ margin: '6px', padding: 20, background: 'var(--sd-field)', borderRadius: 14, display: 'flex', alignItems: 'center', gap: 14 }}>
                <div style={{ width: 24, height: 24, border: '2px solid var(--sd-line)', borderTopColor: 'var(--sd-gold)', borderRadius: '50%', animation: 'spin 1s linear infinite', flexShrink: 0 }} />
                <style>{`@keyframes spin{to{transform:rotate(360deg)}}`}</style>
                <div>
                  <p style={{ margin: 0, fontWeight: 600, color: 'var(--sd-text)' }}>Generating your deposit address…</p>
                  <p style={{ margin: 0, fontSize: 13, color: 'var(--sd-faint)', marginTop: 2 }}>Usually under 10 seconds</p>
                </div>
              </div>
            )}

            {/* Order summary */}
            <div style={{ margin: '8px 6px 0', padding: '12px 14px', border: '1px dashed var(--sd-line)', borderRadius: 14 }}>
              <p style={{ fontSize: 11, fontFamily: 'monospace', color: 'var(--sd-faint)', textTransform: 'uppercase', letterSpacing: '0.08em', margin: '0 0 8px' }}>Order summary</p>
              <InfoRow label="Order ID" value={order.order_id.slice(0, 8) + '…'} />
              <InfoRow label={manualReview ? 'Quoted amount (do not send)' : 'You send'} value={`${order.sell_amount} ${sellD.ticker}`} />
              <InfoRow label="You receive" value={`${fmtAmount(order.buy_amount, 8)} ${buyD.ticker}`} />
              {order.deposit_txid && <TxLink txid={order.deposit_txid} network={order.sell_network} label="Deposit TX" />}
              {order.settlement_txid && <TxLink txid={order.settlement_txid} network={order.buy_network} label="Settlement TX" />}
            </div>

            {guest && !manualReview && (
              <div style={{ margin: '8px 6px 0' }}>
                <CopyBox label="Order reference (keep this)" value={order.order_id} />
                <p style={{ margin: '6px 2px 0', fontSize: 12.5, color: 'var(--sd-faint)', lineHeight: 1.4 }}>
                  Your order is tracked in this browser session. Keep this tab open, or save the reference above in case you need support.
                </p>
              </div>
            )}

            {/* Watching spinner */}
            {order.status === 'awaiting_deposit' && !manualReview && (
              <div role="status" style={{ display: 'flex', alignItems: 'center', gap: 8, justifyContent: 'center', margin: '10px 0 4px', fontSize: 12.5, color: 'var(--sd-muted)' }}>
                <div style={{ width: 12, height: 12, border: '1.5px solid var(--sd-line)', borderTopColor: 'var(--sd-gold)', borderRadius: '50%', animation: 'spin 1s linear infinite' }} />
                {guest ? 'Waiting for your deposit. Status refreshes every 5 seconds.' : 'Watching for your deposit on-chain…'}
              </div>
            )}

            {/* Special states */}
            {(order.status === 'settlement_pending' || order.status === 'payout_pending') && (
              <div style={{ margin: '8px 6px 0', padding: 14, background: 'rgba(184,155,255,.08)', border: '1px solid rgba(184,155,255,.2)', borderRadius: 14 }}>
                <p style={{ margin: '0 0 6px', fontSize: 14, fontWeight: 700, color: '#b89bff', display: 'flex', alignItems: 'center', gap: 8 }}>
                  <span style={{ width: 14, height: 14, border: '2px solid rgba(184,155,255,.3)', borderTopColor: '#b89bff', borderRadius: '50%', animation: 'spin 1s linear infinite', display: 'inline-block' }} />
                  Verifying payout
                </p>
                <p style={{ margin: 0, fontSize: 12.5, color: 'var(--sd-muted)' }}>Your funds have been sent. Confirming on-chain — usually 1–3 minutes.</p>
              </div>
            )}

            {order.status === 'provider_hold' && (
              <div style={{ margin: '8px 6px 0', padding: 14, background: 'var(--sd-gold-soft)', border: '1px solid rgba(232,184,48,.3)', borderRadius: 14 }}>
                <p style={{ margin: '0 0 4px', fontSize: 14, fontWeight: 700, color: 'var(--sd-gold)' }}>Transaction temporarily held</p>
                <p style={{ margin: 0, fontSize: 12.5, color: 'var(--sd-muted)' }}>Your funds are safe — provider is running a security check.</p>
              </div>
            )}

            {order.status === 'amount_mismatch' && (
              <div role="alert" style={{ margin: '8px 6px 0', padding: 14, background: 'rgba(255,123,114,.08)', border: '1px solid rgba(255,123,114,.2)', borderRadius: 14 }}>
                <p style={{ margin: '0 0 4px', fontSize: 14, fontWeight: 700, color: 'var(--sd-err)' }}>Payment amount issue</p>
                <p style={{ margin: 0, fontSize: 12.5, color: 'var(--sd-muted)' }}>On-chain amount differs from expected. Contact support: {order.order_id.slice(0, 8)}</p>
              </div>
            )}

            {order.status === 'awaiting_deposit' && !manualReview && (
              <button type="button" onClick={handleCancel} disabled={cancelOrder.isPending}
                style={{ width: 'calc(100% - 12px)', margin: '8px 6px 6px', padding: '11px 0', borderRadius: 14, border: '1px solid rgba(255,123,114,.35)', background: 'transparent', color: 'var(--sd-err)', fontSize: 14, fontWeight: 700, cursor: cancelOrder.isPending ? 'not-allowed' : 'pointer' }}>
                {cancelOrder.isPending ? 'Cancelling…' : 'Cancel this order'}
              </button>
            )}
          </div>
        </div>
        )
      })()}

      {/* ── DONE ───────────────────────────────────────────────────────── */}
      {step === 'done' && order && (
        <div style={{ background: 'var(--sd-card)', border: '1px solid var(--sd-line)', borderRadius: 22, padding: 10, boxShadow: 'var(--sd-shadow)' }}>
          <div style={{ textAlign: 'center', padding: '28px 18px' }}>
            {order.status === 'completed' ? (
              <>
                <div style={{ width: 56, height: 56, borderRadius: '50%', background: 'var(--sd-ok)', color: '#06210f', display: 'grid', placeItems: 'center', margin: '0 auto 14px' }}>
                  <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round"><path d="M5 12l5 5L20 7"/></svg>
                </div>
                <h2 style={{ fontSize: 22, fontWeight: 800, color: 'var(--sd-text)', margin: '0 0 8px' }}>Exchange complete!</h2>
                <p style={{ color: 'var(--sd-muted)', fontSize: 14, margin: '0 0 16px' }}>
                  <span style={{ fontFamily: 'monospace', fontWeight: 700, color: 'var(--sd-text)' }}>{order.buy_amount} {order.buy_asset}</span> sent to your wallet.
                </p>
                {order.settlement_txid && (
                  <div style={{ marginBottom: 16 }}>
                    <CopyBox label="Settlement TX" value={order.settlement_txid} />
                    {explorerUrl(order.settlement_txid, order.buy_network) && (
                      <a href={explorerUrl(order.settlement_txid, order.buy_network)!} target="_blank" rel="noopener noreferrer"
                        style={{ display: 'inline-flex', alignItems: 'center', gap: 6, fontSize: 12, color: 'var(--sd-gold)', textDecoration: 'none', marginTop: 8 }}>
                        View on block explorer →
                      </a>
                    )}
                  </div>
                )}
              </>
            ) : order.status === 'cancelled' ? (
              <>
                <div style={{ width: 56, height: 56, borderRadius: '50%', background: 'var(--sd-field)', border: '1px solid var(--sd-line)', display: 'grid', placeItems: 'center', margin: '0 auto 14px' }}>
                  <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="var(--sd-muted)" strokeWidth="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                </div>
                <h2 style={{ fontSize: 22, fontWeight: 800, color: 'var(--sd-muted)', margin: '0 0 8px' }}>Order cancelled</h2>
                <p style={{ color: 'var(--sd-faint)', fontSize: 14, margin: '0 0 16px' }}>No funds were moved.</p>
              </>
            ) : (
              <>
                <div style={{ width: 56, height: 56, borderRadius: '50%', background: 'rgba(255,123,114,.1)', border: '1px solid rgba(255,123,114,.3)', display: 'grid', placeItems: 'center', margin: '0 auto 14px' }}>
                  <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="var(--sd-err)" strokeWidth="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                </div>
                <h2 style={{ fontSize: 22, fontWeight: 800, color: 'var(--sd-text)', margin: '0 0 8px' }}>Something went wrong</h2>
                <p style={{ color: 'var(--sd-faint)', fontSize: 13, margin: '0 0 16px' }}>Contact support: <span style={{ fontFamily: 'monospace' }}>{order.order_id.slice(0, 8)}</span></p>
              </>
            )}

            <div style={{ display: 'flex', gap: 8 }}>
              {!guest && (
                <a href={`/orders/${order.order_id}`}
                  style={{ flex: 1, padding: '13px 0', borderRadius: 14, border: '1px solid var(--sd-line)', background: 'transparent', color: 'var(--sd-muted)', fontSize: 14, fontWeight: 700, textDecoration: 'none', display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
                  View order →
                </a>
              )}
              <button type="button" onClick={reset}
                style={{ flex: 1, padding: '13px 0', borderRadius: 14, border: 0, background: 'var(--sd-gold)', color: 'var(--sd-gold-ink)', fontWeight: 800, fontSize: 15, cursor: 'pointer' }}>
                New exchange
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
