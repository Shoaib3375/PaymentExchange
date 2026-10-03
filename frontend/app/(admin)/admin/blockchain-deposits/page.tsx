'use client'
import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { AdminOrderApi } from '@/lib/api/admin'

type BlockchainDeposit = {
  tx_hash: string | null
  network: string
  currency: string
  received_amount: string | null
  expected_amount: string
  confirmations: number
  required: number
  status: 'detected' | 'confirming' | 'confirmed' | 'mismatch' | 'overpaid' | 'underpaid'
  detected_at: string | null
}

type OrderRow = {
  order_id: string
  sell_asset: string
  buy_asset: string
  status: string
  created_at: string
  user?: { email: string }
}

const DEPOSIT_STATUS_COLORS: Record<string, string> = {
  detected:   'bg-blue-50 text-blue-700',
  confirming: 'bg-yellow-50 text-yellow-700',
  confirmed:  'bg-emerald-100 text-emerald-700',
  mismatch:   'bg-red-100 text-red-700',
  overpaid:   'bg-orange-100 text-orange-700',
  underpaid:  'bg-red-50 text-red-600',
}

// ── Order row with expandable deposit details ─────────────────────────────────
function OrderDepositRow({ order }: { order: OrderRow }) {
  const [expanded, setExpanded] = useState(false)

  const { data: timeline, isLoading } = useQuery({
    queryKey: ['swap-timeline', order.order_id],
    queryFn: () => AdminOrderApi.swapTimeline(order.order_id).then(r => r.data),
    enabled: expanded,
  })

  const deposits: BlockchainDeposit[] = timeline?.blockchain_deposits ?? []

  return (
    <>
      <tr className="hover:bg-paper/50">
        <td className="px-4 py-3 font-mono text-xs text-muted">
          <button onClick={() => setExpanded(!expanded)} className="flex items-center gap-1 text-muted hover:text-ink">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className={`transition-transform ${expanded ? 'rotate-90' : ''}`}><path d="M9 18l6-6-6-6"/></svg>
            {order.order_id.slice(0, 8)}…
          </button>
        </td>
        <td className="px-4 py-3 text-xs">{order.user?.email ?? '—'}</td>
        <td className="px-4 py-3 font-mono text-xs">
          <span className="font-semibold">{order.sell_asset}</span>
          <span className="text-muted mx-1">→</span>
          <span className="font-semibold text-emerald-700">{order.buy_asset}</span>
        </td>
        <td className="px-4 py-3">
          <span className="px-2 py-0.5 rounded-full text-[10px] font-medium bg-paper border border-paper2">{order.status}</span>
        </td>
        <td className="px-4 py-3 text-xs text-muted">{new Date(order.created_at).toLocaleDateString()}</td>
      </tr>
      {expanded && (
        <tr>
          <td colSpan={5} className="px-4 pb-3 bg-paper/50">
            {isLoading ? (
              <div className="animate-pulse h-10 bg-paper2 rounded mx-8" />
            ) : deposits.length === 0 ? (
              <p className="text-xs text-muted ml-8 py-2">No blockchain deposits recorded for this order.</p>
            ) : (
              <div className="ml-8 space-y-2 py-2">
                {deposits.map((d, i) => (
                  <div key={i} className="bg-white border border-paper2 rounded-lg p-3 text-xs">
                    <div className="flex items-center justify-between mb-2">
                      <div className="flex items-center gap-2">
                        <span className={`px-2 py-0.5 rounded-full text-[10px] font-medium ${DEPOSIT_STATUS_COLORS[d.status] ?? 'bg-gray-100 text-gray-600'}`}>{d.status}</span>
                        <span className="font-mono font-semibold">{d.received_amount ?? '?'} {d.currency}</span>
                        <span className="text-muted">on {d.network}</span>
                      </div>
                      <div className="flex items-center gap-3 text-muted">
                        <span>{d.confirmations}/{d.required} confs</span>
                        {d.detected_at && <span>{new Date(d.detected_at).toLocaleString()}</span>}
                      </div>
                    </div>
                    <div className="flex gap-4 font-mono text-[11px]">
                      <span><span className="text-muted">Expected: </span>{d.expected_amount}</span>
                      {d.tx_hash && (
                        <span className="flex items-center gap-1">
                          <span className="text-muted">TX: </span>
                          <span>{d.tx_hash.slice(0, 20)}…</span>
                          <a href={`https://mempool.space/tx/${d.tx_hash}`} target="_blank" rel="noopener noreferrer" className="text-gold hover:underline">↗</a>
                        </span>
                      )}
                    </div>
                  </div>
                ))}
              </div>
            )}
          </td>
        </tr>
      )}
    </>
  )
}

export default function BlockchainDepositsPage() {
  const [filters, setFilters] = useState({ status: 'deposit_detected', network: '' })

  const { data, isLoading } = useQuery({
    queryKey: ['blockchain-deposits-orders', filters],
    queryFn: () => AdminOrderApi.list({
      status: filters.status || undefined,
    }).then(r => r.data),
    refetchInterval: 30_000,
  })
  const orders: OrderRow[] = data?.data ?? data ?? []

  const MONITORABLE = [
    'awaiting_deposit', 'deposit_detected', 'deposit_confirmed',
    'provider_execution_pending', 'provider_executed', 'settlement_pending',
    'payout_pending', 'amount_mismatch', 'reconciliation_required',
  ]

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-ink">Blockchain Deposits</h1>
        <p className="text-sm text-muted mt-0.5">On-chain deposit transactions per order — expand a row to see confirmation details</p>
      </div>

      {/* Filters */}
      <div className="flex flex-wrap gap-2">
        <select value={filters.status} onChange={e => setFilters(f => ({ ...f, status: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm">
          <option value="">All active</option>
          {MONITORABLE.map(s => <option key={s} value={s}>{s}</option>)}
        </select>
        <div className="text-xs text-muted self-center">Expand any row to see its on-chain deposits</div>
      </div>

      {isLoading ? <div className="animate-pulse h-64 bg-paper2 rounded-xl" /> : (
        <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-paper border-b border-paper2">
              <tr>
                {['Order ID', 'User', 'Pair', 'Order Status', 'Created'].map(h => (
                  <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase whitespace-nowrap">{h}</th>
                ))}
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {orders.map(o => <OrderDepositRow key={o.order_id} order={o} />)}
            </tbody>
          </table>
          {orders.length === 0 && <p className="text-center text-muted py-10 text-sm">No orders match this filter.</p>}
        </div>
      )}
    </div>
  )
}
