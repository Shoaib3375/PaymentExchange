'use client'
import { Suspense } from 'react'
import Link from 'next/link'
import { useSearchParams, useRouter, usePathname } from 'next/navigation'
import { useQuery } from '@tanstack/react-query'
import { useExchangeRequests } from '@/lib/hooks'
import StatusStamp from '@/components/shared/StatusStamp'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import { OrderApi } from '@/lib/api'
import type { ExchangeRequest, Order } from '@/lib/types'
import { currencyCode } from '@/lib/types'

// ── Helpers ───────────────────────────────────────────────────────────────────
function fmt(d: string) {
  return new Date(d).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
}

const ORDER_STATUS_PILL: Record<string, string> = {
  awaiting_deposit:            'bg-yellow-50 text-yellow-700',
  deposit_detected:            'bg-blue-50 text-blue-700',
  deposit_confirmed:           'bg-blue-100 text-blue-800',
  risk_review:                 'bg-orange-50 text-orange-700',
  provider_execution_pending:  'bg-blue-50 text-blue-700',
  provider_executed:           'bg-blue-100 text-blue-800',
  settlement_pending:          'bg-purple-50 text-purple-700',
  payout_pending:              'bg-purple-100 text-purple-800',
  payout_verified:             'bg-emerald-50 text-emerald-700',
  completed:                   'bg-emerald-100 text-emerald-700',
  failed:                      'bg-red-100 text-red-700',
  cancelled:                   'bg-gray-100 text-gray-500',
  refund_pending:              'bg-yellow-100 text-yellow-700',
  refunded:                    'bg-emerald-50 text-emerald-600',
  provider_hold:               'bg-orange-100 text-orange-700',
  amount_mismatch:             'bg-red-50 text-red-600',
  reconciliation_required:     'bg-orange-50 text-orange-700',
}

const ORDER_STATUS_LABEL: Record<string, string> = {
  awaiting_deposit:            'Awaiting deposit',
  deposit_detected:            'Detected',
  deposit_confirmed:           'Confirmed',
  risk_review:                 'Under review',
  provider_execution_pending:  'Processing',
  provider_executed:           'Executing',
  settlement_pending:          'Sending',
  payout_pending:              'Verifying payout',
  payout_verified:             'Payout confirmed',
  completed:                   'Completed',
  failed:                      'Failed',
  cancelled:                   'Cancelled',
  refund_pending:              'Refund pending',
  refunded:                    'Refunded',
  provider_hold:               'On hold',
  amount_mismatch:             'Amount issue',
  reconciliation_required:     'Under review',
}

// ── Live swap orders tab ──────────────────────────────────────────────────────
function SwapOrdersTab() {
  const { data, isLoading } = useQuery<{ data?: Order[]; meta?: { current_page: number; last_page: number; total: number } }>({
    queryKey: ['my-orders'],
    queryFn: () => OrderApi.list().then(r => r.data),
    staleTime: 30_000,
  })

  const orders: Order[] = data?.data ?? (Array.isArray(data) ? (data as Order[]) : [])

  if (isLoading) {
    return (
      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        <table className="w-full text-sm"><tbody className="divide-y divide-paper2">
          {Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={6} />)}
        </tbody></table>
      </div>
    )
  }

  if (orders.length === 0) {
    return (
      <div className="bg-white border border-paper2 rounded-lg p-10 text-center">
        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" className="mx-auto mb-3 text-muted opacity-40">
          <path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2"/>
          <rect x="9" y="3" width="6" height="4" rx="1"/>
        </svg>
        <p className="text-sm text-muted">No live swaps yet.</p>
        <Link href="/exchange" className="mt-3 inline-block text-sm font-medium text-emerald hover:underline">
          Start an exchange →
        </Link>
      </div>
    )
  }

  return (
    <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
      <div className="overflow-x-auto">
        <table className="w-full text-sm min-w-[640px]">
          <thead>
            <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
              <th className="font-medium px-5 py-3">Order ID</th>
              <th className="font-medium px-5 py-3">Pair</th>
              <th className="font-medium px-5 py-3">You sent</th>
              <th className="font-medium px-5 py-3">You received</th>
              <th className="font-medium px-5 py-3">Status</th>
              <th className="font-medium px-5 py-3">Date</th>
              <th className="font-medium px-5 py-3"></th>
            </tr>
          </thead>
          <tbody className="divide-y divide-paper2">
            {orders.map((o: Order) => (
              <tr key={o.order_id} className="hover:bg-paper/50">
                <td className="px-5 py-3 font-mono text-xs text-muted">{o.order_id.slice(0, 8)}…</td>
                <td className="px-5 py-3 font-medium text-sm">
                  {o.sell_asset}
                  {o.sell_network && <span className="text-[10px] text-muted ml-0.5">({o.sell_network})</span>}
                  {' '}→{' '}
                  <span className="text-emerald-700">{o.buy_asset}</span>
                  {o.buy_network && <span className="text-[10px] text-muted ml-0.5">({o.buy_network})</span>}
                </td>
                <td className="px-5 py-3 font-mono">{o.sell_amount}</td>
                <td className="px-5 py-3 font-mono text-emerald-700">
                  {o.status === 'completed' ? o.buy_amount : (
                    <span className="text-muted text-xs italic">
                      {['awaiting_deposit','deposit_detected','deposit_confirmed'].includes(o.status) ? 'Pending deposit' : 'In progress'}
                    </span>
                  )}
                </td>
                <td className="px-5 py-3">
                  <span className={`px-2 py-0.5 rounded-full text-[10px] font-medium whitespace-nowrap ${ORDER_STATUS_PILL[o.status] ?? 'bg-gray-100 text-gray-500'}`}>
                    {ORDER_STATUS_LABEL[o.status] ?? o.status}
                  </span>
                </td>
                <td className="px-5 py-3 text-muted font-mono text-xs">{fmt(o.created_at)}</td>
                <td className="px-5 py-3">
                  <Link href={`/orders/${o.order_id}`} className="text-xs font-medium text-gold hover:underline whitespace-nowrap">
                    {['awaiting_deposit','deposit_detected','deposit_confirmed','provider_execution_pending','provider_executed','settlement_pending','payout_pending'].includes(o.status)
                      ? 'Track →'
                      : 'View →'}
                  </Link>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  )
}

// ── Classic exchanges tab ─────────────────────────────────────────────────────
const STATUSES = ['', 'pending', 'approved', 'completed', 'rejected']

function ClassicExchangesTab() {
  const searchParams = useSearchParams()
  const router = useRouter()
  const pathname = usePathname()
  const status = searchParams.get('status') ?? ''
  const page = Number(searchParams.get('page') ?? 1)

  const { data, isLoading } = useExchangeRequests({ page })
  // The API does not filter by status (server-side filter reverted pending Guest Exchange
  // verification), so filter the fetched page client-side. Only rows on the current page are
  // filtered; pagination totals still reflect the unfiltered list.
  const rows = data?.data?.filter((ex: ExchangeRequest) => !status || ex.status?.toLowerCase() === status.toLowerCase())

  const setParam = (key: string, val: string) => {
    const p = new URLSearchParams(searchParams.toString())
    if (val) p.set(key, val); else p.delete(key)
    if (key !== 'page') p.delete('page')
    router.push(`${pathname}?${p.toString()}`)
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap gap-2">
        {STATUSES.map((s) => (
          <button key={s} onClick={() => setParam('status', s)}
            className={`text-xs font-mono px-3 py-1.5 rounded-full border transition-colors ${status === s ? 'bg-ink text-white border-ink' : 'border-paper2 text-muted hover:border-ink'}`}>
            {s ? s.charAt(0).toUpperCase() + s.slice(1) : 'All'}
          </button>
        ))}
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                <th className="font-medium px-5 py-3">Reference</th>
                <th className="font-medium px-5 py-3">Pair</th>
                <th className="font-medium px-5 py-3">Amount</th>
                <th className="font-medium px-5 py-3">Fee</th>
                <th className="font-medium px-5 py-3">Status</th>
                <th className="font-medium px-5 py-3">Date</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading ? (
                Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={6} />)
              ) : rows?.length === 0 ? (
                <tr><td colSpan={6} className="px-5 py-10 text-center text-sm text-muted">No transactions match.</td></tr>
              ) : rows?.map((ex: ExchangeRequest) => (
                <tr key={ex.id} className="hover:bg-paper/50">
                  <td className="px-5 py-3 font-mono text-xs text-muted">{ex.reference}</td>
                  <td className="px-5 py-3 font-medium">{currencyCode(ex.from_currency)} → {currencyCode(ex.to_currency)}</td>
                  <td className="px-5 py-3 font-mono font-tab">{ex.amount}</td>
                  <td className="px-5 py-3 font-mono text-muted">{ex.fee}</td>
                  <td className="px-5 py-3"><StatusStamp status={ex.status} /></td>
                  <td className="px-5 py-3 text-muted font-mono text-xs">{fmt(ex.created_at)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        {data?.meta && data.meta.last_page > 1 && (
          <div className="flex items-center justify-between px-5 py-3 border-t border-paper2 text-sm">
            <p className="text-muted text-xs">Page {data.meta.current_page} of {data.meta.last_page} · {data.meta.total} total</p>
            <div className="flex gap-2">
              <button disabled={page <= 1} onClick={() => setParam('page', String(page - 1))}
                className="px-3 py-1.5 border border-paper2 rounded-md text-xs disabled:opacity-40 hover:bg-paper transition-colors">Prev</button>
              <button disabled={page >= data.meta.last_page} onClick={() => setParam('page', String(page + 1))}
                className="px-3 py-1.5 border border-paper2 rounded-md text-xs disabled:opacity-40 hover:bg-paper transition-colors">Next</button>
            </div>
          </div>
        )}
      </div>
    </div>
  )
}

// ── Page ──────────────────────────────────────────────────────────────────────
type TabId = 'swaps' | 'classic'

const TABS: { id: TabId; label: string; badge: string }[] = [
  { id: 'swaps',   label: 'Live Swaps',        badge: 'ChangeNOW · Changelly · SimpleSwap' },
  { id: 'classic', label: 'Classic Exchanges',  badge: 'Manual' },
]

function TransactionsContent() {
  const searchParams = useSearchParams()
  const router = useRouter()
  const pathname = usePathname()
  const tab = (searchParams.get('tab') as TabId) ?? 'swaps'

  const setTab = (t: TabId) => {
    const p = new URLSearchParams()
    p.set('tab', t)
    router.push(`${pathname}?${p.toString()}`)
  }

  return (
    <div className="space-y-5">
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Transaction History</h1>
        <p className="text-sm text-muted mt-0.5">Your complete exchange and swap history</p>
      </div>

      {/* Tab bar */}
      <div className="flex gap-1 bg-paper2 rounded-xl p-1 w-fit">
        {TABS.map(t => (
          <button key={t.id} onClick={() => setTab(t.id)}
            className={`flex items-center gap-1.5 px-4 py-2 rounded-lg text-sm font-medium transition-all ${tab === t.id ? 'bg-white text-ink shadow-sm' : 'text-muted hover:text-ink'}`}>
            {t.label}
            <span className="text-[9px] font-mono bg-paper border border-paper2 px-1.5 py-0.5 rounded-full text-muted hidden sm:inline">
              {t.badge}
            </span>
          </button>
        ))}
      </div>

      {tab === 'swaps'   && <SwapOrdersTab />}
      {tab === 'classic' && <ClassicExchangesTab />}
    </div>
  )
}

export default function TransactionsPage() {
  return (
    <Suspense fallback={<div className="space-y-3">{Array.from({length:3}).map((_,i)=><div key={i} className="h-12 bg-paper2 rounded-lg animate-pulse" />)}</div>}>
      <TransactionsContent />
    </Suspense>
  )
}
