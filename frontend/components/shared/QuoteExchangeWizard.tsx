'use client'
import { useState, useEffect, useCallback } from 'react'
import { toast } from 'sonner'
import {
  useRequestQuote,
  useAcceptQuote,
  useCreateOrder,
  useOrder,
  useCancelOrder,
  useNetworksForPair,
} from '@/lib/hooks'
import type { Currency, Quote, Order, Network } from '@/lib/types'

// ── Types ─────────────────────────────────────────────────────────────────────

type WizardStep = 'select' | 'quote' | 'accept' | 'order' | 'deposit' | 'done'

interface Props {
  currencies: Currency[]
}

// ── Small UI helpers ──────────────────────────────────────────────────────────

function CurrencyAvatar({ currency, size = 28 }: { currency: Currency; size?: number }) {
  const [failed, setFailed] = useState(false)
  const showImg = currency.image_path && !failed
  return (
    <span
      className="rounded-full flex items-center justify-center text-[11px] font-semibold shrink-0 overflow-hidden"
      style={{ width: size, height: size, background: showImg ? 'transparent' : '#1B323F' }}
    >
      {showImg ? (
        <img
          src={`${process.env.NEXT_PUBLIC_API_BASE_URL}/currencies/${currency.id}/image`}
          alt=""
          className="w-full h-full object-cover"
          onError={() => setFailed(true)}
        />
      ) : (
        currency.symbol
      )}
    </span>
  )
}

function CopyButton({ value, label = 'Copy' }: { value: string; label?: string }) {
  const [copied, setCopied] = useState(false)
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(value)
      setCopied(true)
      toast.success(`${label} copied`)
      setTimeout(() => setCopied(false), 1800)
    } catch {
      toast.error('Could not copy — select and copy manually')
    }
  }
  return (
    <button
      type="button"
      onClick={copy}
      aria-label={`Copy ${label}`}
      className="shrink-0 w-8 h-8 rounded-md flex items-center justify-center text-paper/50 hover:text-gold hover:bg-ink2 transition-colors"
    >
      {copied ? (
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#1F7A5C" strokeWidth="2.5">
          <path d="M20 6L9 17l-5-5" />
        </svg>
      ) : (
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
          <rect x="9" y="9" width="12" height="12" rx="2" />
          <path d="M5 15V5a2 2 0 012-2h10" />
        </svg>
      )}
    </button>
  )
}

function CopyBox({ label, value }: { label: string; value: string }) {
  return (
    <div className="space-y-1">
      <p className="text-xs text-paper/50 font-mono">{label}</p>
      <div className="bg-ink rounded-md px-3 py-2.5 border border-paper/10 flex items-center gap-2">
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
    <div className="flex items-center gap-1 mb-6" aria-label={`Step ${idx + 1} of ${steps.length}`}>
      {steps.map((s, i) => {
        const done = i < idx
        const active = i === idx
        return (
          <div key={s} className="flex items-center flex-1 last:flex-none">
            <div className="flex items-center gap-1.5">
              <span
                className={`w-6 h-6 rounded-full flex items-center justify-center text-[10px] font-mono shrink-0 transition-all ${
                  done ? 'bg-emerald text-white' : active ? 'bg-gold text-ink' : 'bg-ink2 text-paper/30'
                }`}
              >
                {done ? (
                  <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3">
                    <path d="M20 6L9 17l-5-5" />
                  </svg>
                ) : (
                  i + 1
                )}
              </span>
              <span className={`text-[11px] font-medium hidden sm:inline ${active ? 'text-paper' : 'text-paper/30'}`}>
                {labels[i]}
              </span>
            </div>
            {i < steps.length - 1 && (
              <div className={`h-px flex-1 mx-2 ${done ? 'bg-emerald/40' : 'bg-paper/10'}`} />
            )}
          </div>
        )
      })}
    </div>
  )
}

function CountdownBadge({ seconds }: { seconds: number }) {
  const [remaining, setRemaining] = useState(seconds)
  useEffect(() => {
    setRemaining(seconds)
  }, [seconds])
  useEffect(() => {
    if (remaining <= 0) return
    const t = setInterval(() => setRemaining((r) => Math.max(0, r - 1)), 1000)
    return () => clearInterval(t)
  }, [remaining])
  const pct = Math.max(0, (remaining / 30) * 100)
  const color = remaining > 10 ? 'bg-emerald' : 'bg-gold'
  return (
    <div className="flex items-center gap-2 text-xs">
      <div className="w-16 h-1.5 bg-ink2 rounded-full overflow-hidden">
        <div
          className={`h-full rounded-full transition-all ${color}`}
          style={{ width: `${pct}%` }}
        />
      </div>
      <span className={remaining <= 5 ? 'text-brick font-mono' : 'text-paper/50 font-mono'}>
        {remaining}s
      </span>
    </div>
  )
}

function OrderStatusBadge({ status }: { status: Order['status'] }) {
  const map: Record<string, { label: string; cls: string }> = {
    awaiting_deposit:           { label: 'Awaiting deposit',   cls: 'text-gold bg-gold/10 border-gold/20' },
    deposit_detected:           { label: 'Deposit detected',   cls: 'text-sky-400 bg-sky-400/10 border-sky-400/20' },
    deposit_confirmed:          { label: 'Deposit confirmed',  cls: 'text-sky-400 bg-sky-400/10 border-sky-400/20' },
    risk_review:                { label: 'Under review',       cls: 'text-gold bg-gold/10 border-gold/20' },
    provider_execution_pending: { label: 'Processing',         cls: 'text-sky-400 bg-sky-400/10 border-sky-400/20' },
    provider_executed:          { label: 'Executing',          cls: 'text-sky-400 bg-sky-400/10 border-sky-400/20' },
    settlement_pending:         { label: 'Settling',           cls: 'text-sky-400 bg-sky-400/10 border-sky-400/20' },
    completed:                  { label: 'Completed',          cls: 'text-emerald bg-emerald/10 border-emerald/20' },
    failed:                     { label: 'Failed',             cls: 'text-brick bg-brick/10 border-brick/20' },
    cancelled:                  { label: 'Cancelled',          cls: 'text-paper/40 bg-paper/5 border-paper/10' },
    refund_pending:             { label: 'Refund pending',     cls: 'text-gold bg-gold/10 border-gold/20' },
    refunded:                   { label: 'Refunded',           cls: 'text-emerald bg-emerald/10 border-emerald/20' },
  }
  const { label, cls } = map[status] ?? { label: status, cls: 'text-paper/50 bg-paper/5 border-paper/10' }
  return (
    <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full border text-[11px] font-mono ${cls}`}>
      {label}
    </span>
  )
}

// ── Currency selector panel ───────────────────────────────────────────────────

function CurrencyPanel({
  title,
  currencies,
  selected,
  onSelect,
  excluded,
}: {
  title: string
  currencies: Currency[]
  selected: string | null
  onSelect: (code: string) => void
  excluded: string | null
}) {
  const [search, setSearch] = useState('')
  const filtered = currencies
    .filter((c) => c.status === 'active' && c.code !== excluded)
    .filter((c) => {
      const q = search.trim().toLowerCase()
      return !q || c.code.toLowerCase().includes(q) || c.name.toLowerCase().includes(q)
    })

  return (
    <div className="flex-1 min-w-0 bg-ink2 rounded-xl p-4 space-y-3">
      <p className="text-xs font-mono text-paper/50 uppercase tracking-widest">{title}</p>
      <input
        type="search"
        placeholder="Search…"
        value={search}
        onChange={(e) => setSearch(e.target.value)}
        className="w-full bg-ink rounded-lg px-3 py-2 text-sm text-paper placeholder-paper/30 border border-paper/10 focus:outline-none focus:border-gold/50 transition-colors"
      />
      <div className="h-48 overflow-y-auto space-y-1 pr-1">
        {filtered.length === 0 && (
          <p className="text-xs text-paper/30 text-center py-6">No currencies found</p>
        )}
        {filtered.map((c) => (
          <button
            key={c.code}
            type="button"
            onClick={() => onSelect(c.code)}
            className={`w-full flex items-center gap-2.5 px-2.5 py-2 rounded-lg transition-colors text-left ${
              selected === c.code
                ? 'bg-gold/10 border border-gold/30 text-paper'
                : 'hover:bg-ink border border-transparent text-paper/70 hover:text-paper'
            }`}
          >
            <CurrencyAvatar currency={c} size={22} />
            <div className="flex-1 min-w-0">
              <p className="text-xs font-mono font-semibold leading-tight">{c.code}</p>
              <p className="text-[10px] text-paper/40 truncate leading-tight">{c.name}</p>
            </div>
            {selected === c.code && (
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#FFB84D" strokeWidth="3">
                <path d="M20 6L9 17l-5-5" />
              </svg>
            )}
          </button>
        ))}
      </div>
    </div>
  )
}

// ── Network selector ──────────────────────────────────────────────────────────

function NetworkSelect({
  label,
  networks,
  value,
  onChange,
}: {
  label: string
  networks: Network[]
  value: string
  onChange: (v: string) => void
}) {
  if (networks.length === 0) return null
  return (
    <div className="space-y-1.5">
      <label className="text-xs font-mono text-paper/50">{label}</label>
      <div className="flex flex-wrap gap-1.5">
        {networks.map((n) => (
          <button
            key={n.identifier}
            type="button"
            onClick={() => onChange(n.identifier)}
            className={`text-[11px] font-mono px-3 py-1.5 rounded-lg border transition-all ${
              value === n.identifier
                ? 'bg-gold text-ink border-gold'
                : 'bg-ink2 text-paper/60 border-paper/10 hover:border-paper/30'
            }`}
          >
            {n.identifier}
          </button>
        ))}
      </div>
    </div>
  )
}

// ── Row helper ────────────────────────────────────────────────────────────────

function Row({ label, value, mono = false }: { label: string; value: string; mono?: boolean }) {
  return (
    <div className="flex items-center justify-between py-2 border-b border-paper/5 last:border-0">
      <span className="text-xs text-paper/50">{label}</span>
      <span className={`text-sm text-paper ${mono ? 'font-mono' : ''}`}>{value}</span>
    </div>
  )
}

// ── Main wizard ───────────────────────────────────────────────────────────────

export default function QuoteExchangeWizard({ currencies }: Props) {
  // currencies prop contains only live currencies (filtered by page),
  // but guard against any stale cached data mixing in classic ones.
  const liveCurrencies = currencies.filter(c => (c as any).source === 'live')
  // ── State ───────────────────────────────────────────────────────────────────
  const [step, setStep] = useState<WizardStep>('select')
  const [sellCode, setSellCode] = useState<string | null>(null)
  const [buyCode, setBuyCode] = useState<string | null>(null)
  const [amount, setAmount] = useState('')
  const [sellNetwork, setSellNetwork] = useState('')
  const [buyNetwork, setBuyNetwork] = useState('')
  const [quote, setQuote] = useState<Quote | null>(null)
  const [order, setOrderState] = useState<Order | null>(null)
  const [destination, setDestination] = useState('')
  const [destinationMemo, setDestinationMemo] = useState('')

  const sellCurr = liveCurrencies.find((c) => c.code === sellCode)
  const buyCurr  = liveCurrencies.find((c) => c.code === buyCode)

  // ── Network options ─────────────────────────────────────────────────────────
  const { data: pairNetworks } = useNetworksForPair(sellCode, buyCode)
  const sellNetworkOptions: Network[] = pairNetworks?.sell_networks ?? []
  const buyNetworkOptions: Network[]  = pairNetworks?.buy_networks  ?? []

  // Auto-select first network when options load
  useEffect(() => {
    if (sellNetworkOptions.length > 0 && !sellNetwork) {
      setSellNetwork(sellNetworkOptions[0].identifier)
    }
  }, [sellNetworkOptions.length, sellNetwork])

  useEffect(() => {
    if (buyNetworkOptions.length > 0 && !buyNetwork) {
      setBuyNetwork(buyNetworkOptions[0].identifier)
    }
  }, [buyNetworkOptions.length, buyNetwork])

  // ── Mutations ───────────────────────────────────────────────────────────────
  const requestQuote  = useRequestQuote()
  const acceptQuote   = useAcceptQuote()
  const createOrder   = useCreateOrder()
  const cancelOrder   = useCancelOrder()

  // ── Order polling ───────────────────────────────────────────────────────────
  const { data: liveOrder } = useOrder(order?.order_id ?? null)
  useEffect(() => {
    if (liveOrder) setOrderState(liveOrder)
  }, [liveOrder])

  // ── Swap ────────────────────────────────────────────────────────────────────
  const swap = useCallback(() => {
    const tmp = sellCode
    setSellCode(buyCode)
    setBuyCode(tmp)
    setSellNetwork('')
    setBuyNetwork('')
    setAmount('')
  }, [sellCode, buyCode])

  // ── Handlers ────────────────────────────────────────────────────────────────

  const handleRequestQuote = async () => {
    if (!sellCode || !buyCode || !amount || parseFloat(amount) <= 0) {
      toast.error('Please select currencies and enter an amount')
      return
    }
    const result = await requestQuote.mutateAsync({
      sell_asset:   sellCode,
      buy_asset:    buyCode,
      sell_amount:  amount,
      sell_network: sellNetwork || undefined,
      buy_network:  buyNetwork  || undefined,
    })
    setQuote(result)
    setStep('quote')
  }

  const handleAccept = async () => {
    if (!quote) return
    const accepted = await acceptQuote.mutateAsync(quote.quote_id)
    setQuote(accepted)
    setStep('accept')
  }

  const handleCreateOrder = async () => {
    if (!quote || !destination.trim()) {
      toast.error('Please enter your destination wallet address')
      return
    }
    const newOrder = await createOrder.mutateAsync({
      quote_id:            quote.quote_id,
      destination_address: destination.trim(),
      destination_memo:    destinationMemo.trim() || undefined,
      idempotency_key:     `order-${quote.quote_id}`,
    })
    setOrderState(newOrder)
    setStep('deposit')
  }

  const handleCancel = async () => {
    if (!order) return
    await cancelOrder.mutateAsync({ orderId: order.order_id, reason: 'Cancelled by customer' })
    setOrderState((prev) => prev ? { ...prev, status: 'cancelled' } : null)
    setStep('done')
  }

  const reset = () => {
    setStep('select')
    setSellCode(null)
    setBuyCode(null)
    setAmount('')
    setSellNetwork('')
    setBuyNetwork('')
    setQuote(null)
    setOrderState(null)
    setDestination('')
    setDestinationMemo('')
  }

  // ── Terminal order statuses ─────────────────────────────────────────────────
  const isTerminal = order && ['completed', 'failed', 'refunded', 'cancelled'].includes(order.status)
  useEffect(() => {
    if (isTerminal && step === 'deposit') setStep('done')
  }, [isTerminal, step])

  // ── Render ──────────────────────────────────────────────────────────────────

  return (
    <div className="w-full space-y-4">
      {step !== 'done' && <StepDots step={step} />}

      {/* ── Step: select ──────────────────────────────────────────────── */}
      {step === 'select' && (
        <div className="space-y-4">
          <div className="flex items-center gap-2">
            <h2 className="text-sm font-semibold text-paper/70">Select assets</h2>
            <span className="inline-flex items-center gap-1 bg-gold/10 border border-gold/20 text-gold px-2 py-0.5 rounded-full text-[10px] font-mono">
              <span className="w-1.5 h-1.5 rounded-full bg-gold animate-pulse" />
              System: live
            </span>
          </div>

          {/* Currency pickers */}
          <div className="flex gap-3">
            <CurrencyPanel
              title="You send"
              currencies={liveCurrencies}
              selected={sellCode}
              onSelect={setSellCode}
              excluded={buyCode}
            />

            {/* Swap button */}
            <div className="flex items-center pt-8">
              <button
                type="button"
                onClick={swap}
                disabled={!sellCode || !buyCode}
                aria-label="Swap currencies"
                className="w-8 h-8 rounded-full bg-ink2 border border-paper/10 flex items-center justify-center text-paper/50 hover:text-gold hover:border-gold/40 transition-colors disabled:opacity-30"
              >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
                  <path d="M7 16V4m0 0L3 8m4-4l4 4M17 8v12m0 0l4-4m-4 4l-4-4" />
                </svg>
              </button>
            </div>

            <CurrencyPanel
              title="You receive"
              currencies={liveCurrencies}
              selected={buyCode}
              onSelect={setBuyCode}
              excluded={sellCode}
            />
          </div>

          {/* Network selection */}
          {sellCode && buyCode && (
            <div className="bg-ink2 rounded-xl p-4 space-y-3">
              <NetworkSelect
                label="Send network"
                networks={sellNetworkOptions}
                value={sellNetwork}
                onChange={setSellNetwork}
              />
              <NetworkSelect
                label="Receive network"
                networks={buyNetworkOptions}
                value={buyNetwork}
                onChange={setBuyNetwork}
              />
            </div>
          )}

          {/* Amount */}
          {sellCode && buyCode && (
            <div className="bg-ink2 rounded-xl p-4 space-y-2">
              <label className="text-xs font-mono text-paper/50">Amount to send ({sellCode})</label>
              <div className="relative">
                <input
                  type="number"
                  inputMode="decimal"
                  min="0"
                  step="any"
                  placeholder="0.00"
                  value={amount}
                  onChange={(e) => setAmount(e.target.value)}
                  className="w-full bg-ink rounded-lg px-4 py-3 text-lg font-mono text-paper placeholder-paper/20 border border-paper/10 focus:outline-none focus:border-gold/50 transition-colors pr-16"
                />
                <span className="absolute right-4 top-1/2 -translate-y-1/2 text-xs font-mono text-paper/40">
                  {sellCode}
                </span>
              </div>
              {sellCurr && (
                <p className="text-[11px] text-paper/30 font-mono">
                  Min {sellCurr.min_sell} · Max {sellCurr.max_sell}
                </p>
              )}
            </div>
          )}

          <button
            type="button"
            onClick={handleRequestQuote}
            disabled={!sellCode || !buyCode || !amount || requestQuote.isPending}
            className="w-full py-3 rounded-xl bg-gold text-ink font-semibold text-sm transition-opacity hover:opacity-90 disabled:opacity-40"
          >
            {requestQuote.isPending ? 'Getting quote…' : 'Get quote →'}
          </button>
        </div>
      )}

      {/* ── Step: quote ───────────────────────────────────────────────── */}
      {step === 'quote' && quote && (
        <div className="space-y-4">
          <div className="flex items-center justify-between">
            <h2 className="text-sm font-semibold text-paper/70">Your quote</h2>
            <CountdownBadge seconds={quote.seconds_until_expiry} />
          </div>

          {/* Summary card */}
          <div className="bg-ink2 rounded-xl p-4">
            {/* Visual pair */}
            <div className="flex items-center justify-between mb-4">
              <div className="flex items-center gap-2">
                {sellCurr && <CurrencyAvatar currency={sellCurr} size={32} />}
                <div>
                  <p className="text-base font-mono font-bold text-paper">{quote.sell_amount}</p>
                  <p className="text-xs text-paper/40">{quote.sell_asset} {quote.sell_network && `(${quote.sell_network})`}</p>
                </div>
              </div>
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" className="text-paper/30">
                <path d="M5 12h14M13 6l6 6-6 6" />
              </svg>
              <div className="flex items-center gap-2 text-right">
                <div>
                  <p className="text-base font-mono font-bold text-emerald">{quote.receive_amount}</p>
                  <p className="text-xs text-paper/40">{quote.buy_asset} {quote.buy_network && `(${quote.buy_network})`}</p>
                </div>
                {buyCurr && <CurrencyAvatar currency={buyCurr} size={32} />}
              </div>
            </div>

            {/* Detail rows */}
            <div className="space-y-0 border-t border-paper/5 pt-2">
              <Row label="Rate" value={`1 ${quote.sell_asset} = ${parseFloat(quote.rate).toFixed(6)} ${quote.buy_asset}`} mono />
              <Row label="Platform fee" value={`${quote.fee} ${quote.sell_asset}`} mono />
              {parseFloat(quote.network_cost) > 0 && (
                <Row label="Network cost" value={`${quote.network_cost} ${quote.sell_asset}`} mono />
              )}
              <Row label="You receive" value={`${quote.receive_amount} ${quote.buy_asset}`} mono />
            </div>
          </div>

          <p className="text-xs text-paper/30 text-center">
            This quote is valid for {quote.seconds_until_expiry}s. Accept it to lock the rate.
          </p>

          <div className="flex gap-3">
            <button
              type="button"
              onClick={() => setStep('select')}
              className="flex-1 py-3 rounded-xl bg-ink2 text-paper/70 text-sm font-medium hover:text-paper transition-colors"
            >
              ← Back
            </button>
            <button
              type="button"
              onClick={handleAccept}
              disabled={acceptQuote.isPending || quote.seconds_until_expiry <= 0}
              className="flex-[2] py-3 rounded-xl bg-gold text-ink font-semibold text-sm transition-opacity hover:opacity-90 disabled:opacity-40"
            >
              {acceptQuote.isPending ? 'Accepting…' : quote.seconds_until_expiry <= 0 ? 'Quote expired' : 'Accept quote →'}
            </button>
          </div>

          {quote.seconds_until_expiry <= 0 && (
            <button type="button" onClick={handleRequestQuote} className="w-full text-xs text-gold/80 hover:text-gold underline text-center">
              Get a new quote
            </button>
          )}
        </div>
      )}

      {/* ── Step: accept (destination) ────────────────────────────────── */}
      {step === 'accept' && quote && (
        <div className="space-y-4">
          <h2 className="text-sm font-semibold text-paper/70">Where to send your {quote.buy_asset}?</h2>

          {/* Quote summary pill */}
          <div className="bg-ink2 rounded-xl p-3 flex items-center justify-between">
            <div className="flex items-center gap-2 text-sm">
              <span className="font-mono text-paper">{quote.sell_amount} {quote.sell_asset}</span>
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-paper/30">
                <path d="M5 12h14M13 6l6 6-6 6" />
              </svg>
              <span className="font-mono text-emerald font-semibold">{quote.receive_amount} {quote.buy_asset}</span>
            </div>
            <span className="text-[10px] font-mono text-emerald border border-emerald/30 rounded-full px-2 py-0.5">
              Accepted
            </span>
          </div>

          {/* Destination address */}
          <div className="bg-ink2 rounded-xl p-4 space-y-3">
            <div className="space-y-1.5">
              <label htmlFor="dest-addr" className="text-xs font-mono text-paper/50">
                Your {quote.buy_asset} wallet address {quote.buy_network && `(${quote.buy_network})`}
              </label>
              <input
                id="dest-addr"
                type="text"
                placeholder={`Enter your ${quote.buy_asset} address…`}
                value={destination}
                onChange={(e) => setDestination(e.target.value)}
                className="w-full bg-ink rounded-lg px-4 py-3 text-sm font-mono text-paper placeholder-paper/20 border border-paper/10 focus:outline-none focus:border-gold/50 transition-colors"
              />
            </div>

            <div className="space-y-1.5">
              <label htmlFor="dest-memo" className="text-xs font-mono text-paper/50">
                Memo / Tag <span className="text-paper/30">(if required by your wallet)</span>
              </label>
              <input
                id="dest-memo"
                type="text"
                placeholder="Optional"
                value={destinationMemo}
                onChange={(e) => setDestinationMemo(e.target.value)}
                className="w-full bg-ink rounded-lg px-4 py-3 text-sm font-mono text-paper placeholder-paper/20 border border-paper/10 focus:outline-none focus:border-gold/50 transition-colors"
              />
            </div>
          </div>

          <p className="text-xs text-paper/30">
            Double-check the address and network. Funds sent to the wrong address cannot be recovered.
          </p>

          <div className="flex gap-3">
            <button
              type="button"
              onClick={() => setStep('quote')}
              className="flex-1 py-3 rounded-xl bg-ink2 text-paper/70 text-sm font-medium hover:text-paper transition-colors"
            >
              ← Back
            </button>
            <button
              type="button"
              onClick={handleCreateOrder}
              disabled={!destination.trim() || createOrder.isPending}
              className="flex-[2] py-3 rounded-xl bg-gold text-ink font-semibold text-sm transition-opacity hover:opacity-90 disabled:opacity-40"
            >
              {createOrder.isPending ? 'Creating order…' : 'Create order →'}
            </button>
          </div>
        </div>
      )}

      {/* ── Step: order / deposit ─────────────────────────────────────── */}
      {step === 'deposit' && order && (
        <div className="space-y-4">
          <div className="flex items-center justify-between">
            <h2 className="text-sm font-semibold text-paper/70">Send your funds</h2>
            <OrderStatusBadge status={order.status} />
          </div>

          {/* Deposit instructions */}
          {order.deposit_instructions ? (
            <div className="bg-ink2 rounded-xl p-4 space-y-4">
              <div className="flex items-center gap-2 text-xs text-gold">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                  <circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/>
                </svg>
                Send exactly <span className="font-mono font-bold">{order.sell_amount} {order.sell_asset}</span> to the address below
              </div>

              <CopyBox label="Deposit address" value={order.deposit_instructions.address} />
              {order.deposit_instructions.memo && (
                <CopyBox label="Memo / Tag (required)" value={order.deposit_instructions.memo} />
              )}

              <div className="flex gap-3 text-xs text-paper/40">
                <div className="flex-1 bg-ink rounded-lg p-2.5">
                  <p className="text-paper/30 mb-1">Asset</p>
                  <p className="font-mono text-paper">{order.deposit_instructions.asset}</p>
                </div>
                <div className="flex-1 bg-ink rounded-lg p-2.5">
                  <p className="text-paper/30 mb-1">Network</p>
                  <p className="font-mono text-paper">{order.deposit_instructions.network}</p>
                </div>
                <div className="flex-1 bg-ink rounded-lg p-2.5">
                  <p className="text-paper/30 mb-1">Amount</p>
                  <p className="font-mono text-paper">{order.deposit_instructions.amount}</p>
                </div>
              </div>
            </div>
          ) : (
            <div className="bg-ink2 rounded-xl p-4 flex items-center gap-3 text-paper/50">
              <div className="w-4 h-4 border-2 border-paper/20 border-t-gold rounded-full animate-spin shrink-0" />
              <div>
                <p className="text-sm text-paper/70">Generating your deposit address…</p>
                <p className="text-xs text-paper/30 mt-0.5">Connecting to liquidity provider — usually under 10 seconds</p>
              </div>
            </div>
          )}

          {/* Order summary */}
          <div className="bg-ink2 rounded-xl p-4 space-y-0">
            <p className="text-xs font-mono text-paper/40 mb-2 uppercase tracking-widest">Order summary</p>
            <Row label="Order ID" value={order.order_id.slice(0, 8) + '…'} mono />
            <Row label="You send" value={`${order.sell_amount} ${order.sell_asset}`} mono />
            <Row label="You receive" value={`${order.buy_amount} ${order.buy_asset}`} mono />
            <Row label="Destination" value={`${order.order_id ? (order as unknown as { destination_address?: string }).destination_address?.slice(0, 12) ?? '—' : '—'}…`} mono />
            {order.deposit_txid && (
              <Row label="Deposit tx" value={order.deposit_txid.slice(0, 12) + '…'} mono />
            )}
            {order.settlement_txid && (
              <Row label="Settlement tx" value={order.settlement_txid.slice(0, 12) + '…'} mono />
            )}
          </div>

          {/* Status updates */}
          {order.status === 'awaiting_deposit' && (
            <div className="flex items-center gap-2 text-xs text-paper/40 justify-center">
              <div className="w-3 h-3 border border-paper/20 border-t-gold rounded-full animate-spin" />
              Waiting for your deposit…
            </div>
          )}

          {order.status === 'awaiting_deposit' && (
            <button
              type="button"
              onClick={handleCancel}
              disabled={cancelOrder.isPending}
              className="w-full py-2.5 rounded-xl bg-ink2 text-brick text-xs font-medium border border-brick/20 hover:bg-brick/5 transition-colors"
            >
              {cancelOrder.isPending ? 'Cancelling…' : 'Cancel this order'}
            </button>
          )}
        </div>
      )}

      {/* ── Step: done ────────────────────────────────────────────────── */}
      {step === 'done' && order && (
        <div className="space-y-4 text-center py-4">
          {order.status === 'completed' ? (
            <>
              <div className="w-14 h-14 rounded-full bg-emerald/10 border border-emerald/30 flex items-center justify-center mx-auto">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#1F7A5C" strokeWidth="2.5">
                  <path d="M20 6L9 17l-5-5" />
                </svg>
              </div>
              <h2 className="text-lg font-semibold text-paper">Exchange complete!</h2>
              <p className="text-sm text-paper/50">
                <span className="font-mono text-paper">{order.buy_amount} {order.buy_asset}</span> has been sent to your wallet.
              </p>
              {order.settlement_txid && (
                <div className="bg-ink2 rounded-xl p-4 text-left">
                  <CopyBox label="Settlement TX" value={order.settlement_txid} />
                </div>
              )}
            </>
          ) : order.status === 'cancelled' ? (
            <>
              <div className="w-14 h-14 rounded-full bg-ink2 border border-paper/10 flex items-center justify-center mx-auto">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-paper/40">
                  <line x1="18" y1="6" x2="6" y2="18" /><line x1="6" y1="6" x2="18" y2="18" />
                </svg>
              </div>
              <h2 className="text-lg font-semibold text-paper/70">Order cancelled</h2>
              <p className="text-sm text-paper/40">No funds were moved.</p>
            </>
          ) : (
            <>
              <div className="w-14 h-14 rounded-full bg-brick/10 border border-brick/30 flex items-center justify-center mx-auto">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#E05252" strokeWidth="2">
                  <circle cx="12" cy="12" r="10" /><line x1="12" y1="8" x2="12" y2="12" /><line x1="12" y1="16" x2="12.01" y2="16" />
                </svg>
              </div>
              <h2 className="text-lg font-semibold text-paper">Something went wrong</h2>
              <p className="text-sm text-paper/40">Contact support with your order ID: <span className="font-mono">{order.order_id.slice(0, 8)}</span></p>
            </>
          )}

          <button
            type="button"
            onClick={reset}
            className="mt-4 px-6 py-2.5 rounded-xl bg-gold text-ink font-semibold text-sm hover:opacity-90 transition-opacity"
          >
            New exchange
          </button>
        </div>
      )}
    </div>
  )
}
