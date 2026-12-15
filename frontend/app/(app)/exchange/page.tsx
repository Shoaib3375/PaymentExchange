'use client'
import { Suspense, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useSearchParams } from 'next/navigation'
import { CurrencyApi } from '@/lib/api'
import { useOrders } from '@/lib/hooks'
import type { Currency, Order } from '@/lib/types'
import QuoteExchangeWizard from '@/components/shared/QuoteExchangeWizard'
import AuthenticatedExchangeWizard from '@/components/shared/AuthenticatedExchangeWizard'

// ── Tab type ──────────────────────────────────────────────────────────────────
type Tab = 'exchange' | 'classic' | 'orders'

const TABS: { id: Tab; label: string; badge?: string }[] = [
  { id: 'exchange', label: 'Live Exchange',   badge: 'Live' },
  { id: 'classic',  label: 'Classic Exchange', badge: 'Manual'   },
  { id: 'orders',   label: 'My Orders'  },
]

// ── Order status display ──────────────────────────────────────────────────────
function OrderStatusBadge({ status }: { status: Order['status'] }) {
  const map: Record<string, { label: string; cls: string }> = {
    awaiting_deposit:           { label: 'Awaiting deposit',   cls: 'text-gold bg-gold/10' },
    deposit_detected:           { label: 'Deposit detected',   cls: 'text-sky-400 bg-sky-400/10' },
    deposit_confirmed:          { label: 'Deposit confirmed',  cls: 'text-sky-400 bg-sky-400/10' },
    risk_review:                { label: 'Under review',       cls: 'text-gold bg-gold/10' },
    provider_execution_pending: { label: 'Processing',         cls: 'text-sky-400 bg-sky-400/10' },
    provider_executed:          { label: 'Executing',          cls: 'text-sky-400 bg-sky-400/10' },
    settlement_pending:         { label: 'Settling',           cls: 'text-sky-400 bg-sky-400/10' },
    completed:                  { label: 'Completed',          cls: 'text-emerald bg-emerald/10' },
    failed:                     { label: 'Failed',             cls: 'text-brick bg-brick/10' },
    cancelled:                  { label: 'Cancelled',          cls: 'text-paper/40 bg-paper/5' },
    refund_pending:             { label: 'Refund pending',     cls: 'text-gold bg-gold/10' },
    refunded:                   { label: 'Refunded',           cls: 'text-emerald bg-emerald/10' },
  }
  const { label, cls } = map[status] ?? { label: status, cls: 'text-paper/50 bg-paper/5' }
  return (
    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-mono ${cls}`}>
      {label}
    </span>
  )
}

// ── Orders tab ────────────────────────────────────────────────────────────────
function OrdersTab() {
  const { data: orders, isLoading } = useOrders()

  if (isLoading) {
    return (
      <div className="space-y-3">
        {[1, 2, 3].map((i) => (
          <div key={i} className="bg-ink2 rounded-xl p-4 animate-pulse h-20" />
        ))}
      </div>
    )
  }

  if (!orders?.length) {
    return (
      <div className="text-center py-16 text-paper/40">
        <svg className="mx-auto mb-3 opacity-30" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5">
          <path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2" />
          <rect x="9" y="3" width="6" height="4" rx="1" />
        </svg>
        <p className="text-sm">No orders yet</p>
        <p className="text-xs mt-1">Use the Exchange tab to get started</p>
      </div>
    )
  }

  return (
    <div className="space-y-3">
      {orders.map((order: Order) => (
        <div key={order.order_id} className="bg-ink2 rounded-xl p-4 space-y-2">
          <div className="flex items-start justify-between gap-2">
            <div>
              <div className="flex items-center gap-2 flex-wrap">
                <span className="text-sm font-mono font-semibold text-paper">
                  {order.sell_amount} {order.sell_asset}
                </span>
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-paper/30">
                  <path d="M5 12h14M13 6l6 6-6 6" />
                </svg>
                <span className="text-sm font-mono font-semibold text-emerald">
                  {order.buy_amount} {order.buy_asset}
                </span>
              </div>
              <p className="text-[11px] text-paper/30 font-mono mt-1">{order.order_id.slice(0, 8)}…</p>
            </div>
            <OrderStatusBadge status={order.status} />
          </div>

          {/* Networks */}
          {(order.sell_network || order.buy_network) && (
            <p className="text-[11px] text-paper/30 font-mono">
              {order.sell_network && `via ${order.sell_network}`}
              {order.sell_network && order.buy_network && ' → '}
              {order.buy_network && order.buy_network}
            </p>
          )}

          {/* Deposit instructions shortcut */}
          {order.status === 'awaiting_deposit' && order.deposit_instructions && (
            <div className="bg-ink rounded-lg px-3 py-2 flex items-center gap-2 border border-gold/20">
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#FFB84D" strokeWidth="2">
                <circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/>
              </svg>
              <span className="text-[11px] text-gold font-mono">
                Send {order.deposit_instructions.amount} {order.deposit_instructions.asset} to{' '}
                <span className="font-semibold">{order.deposit_instructions.address.slice(0, 10)}…</span>
              </span>
            </div>
          )}

          {/* Timestamps */}
          <p className="text-[10px] text-paper/20 text-right">
            {new Date(order.created_at).toLocaleString()}
          </p>
        </div>
      ))}
    </div>
  )
}

// ── Page ──────────────────────────────────────────────────────────────────────
export default function ExchangePage() {
  return (
    <Suspense fallback={<div className="px-4 py-6 max-w-4xl mx-auto"><div className="bg-ink2 rounded-xl p-4 animate-pulse h-32" /></div>}>
      <ExchangePageInner />
    </Suspense>
  )
}

function ExchangePageInner() {
  const searchParams = useSearchParams()
  const initialSell = searchParams.get('sell')
  const initialBuy = searchParams.get('buy')
  const [tab, setTab] = useState<Tab>('exchange')
  const [wizardStep, setWizardStep] = useState<string>('select')

  const { data: currenciesRaw, isLoading: currenciesLoading } = useQuery<Currency[]>({
    queryKey: ['currencies'],
    queryFn: () => CurrencyApi.list().then((r) => {
      const d = r.data.data ?? r.data
      return Array.isArray(d) ? d : []
    }),
    staleTime: 5 * 60_000,
  })

  const currencies: Currency[] = (Array.isArray(currenciesRaw) ? currenciesRaw : [])
    .filter((c) => c.status === 'active')
    .map((c) => ({
      ...c,
      wallet_fields:
        typeof c.wallet_fields === 'string'
          ? (() => { try { return JSON.parse(c.wallet_fields) } catch { return [] } })()
          : Array.isArray(c.wallet_fields) ? c.wallet_fields : [],
    }))

  // Split by source — each wizard receives only its own currencies
  const classicCurrencies = currencies.filter(c => c.source === 'classic' || !c.source)
  const liveCurrencies    = currencies.filter(c => c.source === 'live')

  // Classic tab: header, tabs and wizard share one container width.
  const width = tab === 'classic' ? 'max-w-5xl' : null

  return (
    // The (app) layout body is light (bg-paper); this page is built for a dark
    // surface, so bleed an ink background over the layout's <main> padding.
    <div className="-mx-4 sm:-mx-6 lg:-mx-8 -my-6 px-4 sm:px-6 lg:px-8 py-6 min-h-[calc(100vh-4rem)] bg-ink text-paper space-y-6">
      {/* Page header */}
      <div className={`${width ?? 'max-w-4xl'} mx-auto`}>
        <h1 className="text-xl font-semibold text-paper">Exchange</h1>
        <p className="text-sm text-paper/40 mt-0.5">Convert between digital assets instantly</p>
      </div>

      {/* Tab bar */}
      <div className={`${width ?? 'max-w-4xl'} mx-auto`}>
        <div className="flex gap-1 bg-ink2 rounded-xl p-1" role="tablist">
          {TABS.map((t) => (
            <button
              key={t.id}
              type="button"
              role="tab"
              aria-selected={tab === t.id}
              onClick={() => setTab(t.id)}
              className={`flex-1 flex items-center justify-center gap-1.5 py-2.5 px-3 rounded-lg text-sm font-medium transition-all ${
                tab === t.id
                  ? 'bg-ink text-paper shadow-sm'
                  : 'text-paper/50 hover:text-paper/80'
              }`}
            >
              {t.label}
              {t.badge && (
                <span className="text-[9px] font-mono bg-gold/20 text-gold px-1.5 py-0.5 rounded-full">
                  {t.badge}
                </span>
              )}
            </button>
          ))}
        </div>
      </div>

      {/* Tab content */}
      <div className={`${
        width ?? (tab === 'exchange' && wizardStep === 'quote' ? 'max-w-7xl' : 'max-w-2xl')
      } mx-auto`}>
        {tab === 'exchange' && (
          currenciesLoading ? (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
              {[1, 2, 3, 4].map((i) => (
                <div key={i} className="bg-ink2 rounded-xl p-4 animate-pulse h-32" />
              ))}
            </div>
          ) : (
            <QuoteExchangeWizard
                currencies={liveCurrencies}
                initialSell={initialSell}
                initialBuy={initialBuy}
                onStepChange={setWizardStep}
              />
          )
        )}

        {tab === 'classic' && (
          currenciesLoading ? (
            <div className="space-y-3">
              {[1, 2, 3].map((i) => (
                <div key={i} className="bg-ink2 rounded-xl p-4 animate-pulse h-24" />
              ))}
            </div>
          ) : (
            <AuthenticatedExchangeWizard currencies={classicCurrencies} />
          )
        )}

        {tab === 'orders' && <OrdersTab />}
      </div>
    </div>
  )
}
